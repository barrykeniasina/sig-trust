<?php

namespace App\Services\Identity;

use App\Support\Jose;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Entra ID: OpenID Connect sign-in (authorization code + PKCE, confidential
 * client) and Microsoft Graph directory reads (client credentials).
 */
class EntraClient
{
    private ?string $reportingToken = null;

    /** Keep reporting-only credentials and tokens isolated from sign-in and employee sync. */
    public function forReporting(): self
    {
        $tenant = config('reporting.tenant_id');
        $client = config('reporting.client_id');
        $secret = config('reporting.client_secret');
        if (! $tenant && ! $client && ! $secret) {
            return $this;
        }
        if (! \Illuminate\Support\Str::isUuid($tenant) || ! \Illuminate\Support\Str::isUuid($client) || ! filled($secret)) {
            throw new EntraException('REPORTING_SCOPE_INVALID');
        }
        $reader = clone $this;
        $reader->reportingToken = $this->requestAppToken(
            "https://login.microsoftonline.com/$tenant/oauth2/v2.0/token", $client, $secret
        );

        return $reader;
    }

    public static function enabled(): bool
    {
        $c = config('attendance.entra');

        return filled($c['tenant_id']) && filled($c['client_id']) && filled($c['client_secret']);
    }

    public function authorizeUrl(string $state, string $nonce, string $codeVerifier): string
    {
        return $this->discovery()['authorization_endpoint'].'?'.http_build_query([
            'client_id' => config('attendance.entra.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('attendance.entra.redirect_uri'),
            'response_mode' => 'query',
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Jose::b64url(hash('sha256', $codeVerifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Redeem the authorization code and return the validated ID token claims. */
    public function redeemCode(string $code, string $codeVerifier, string $expectedNonce): array
    {
        $response = Http::asForm()->timeout(15)->post($this->discovery()['token_endpoint'], [
            'client_id' => config('attendance.entra.client_id'),
            'client_secret' => config('attendance.entra.client_secret'),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('attendance.entra.redirect_uri'),
            'code_verifier' => $codeVerifier,
            'scope' => 'openid profile email',
        ]);
        if (! $response->ok() || ! is_string($response->json('id_token'))) {
            throw new EntraException('TOKEN_EXCHANGE_FAILED', 'HTTP '.$response->status().' '.$response->json('error'));
        }

        return $this->validateIdToken($response->json('id_token'), $expectedNonce);
    }

    public function validateIdToken(string $jwt, string $expectedNonce, ?int $now = null): array
    {
        $now ??= time();
        try {
            [$header, $claims, $signingInput, $signature] = Jose::parse($jwt);
        } catch (\Throwable) {
            throw new EntraException('ID_TOKEN_INVALID', 'malformed');
        }
        if (($header['alg'] ?? '') !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            throw new EntraException('ID_TOKEN_INVALID', 'unexpected alg');
        }
        $key = $this->signingKey($header['kid']);
        if (openssl_verify($signingInput, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new EntraException('ID_TOKEN_INVALID', 'signature');
        }
        $skew = 120;
        $checks = [
            'issuer' => ($claims['iss'] ?? null) === $this->discovery()['issuer'],
            'audience' => ($claims['aud'] ?? null) === config('attendance.entra.client_id'),
            'expiry' => is_int($claims['exp'] ?? null) && $claims['exp'] > $now - $skew,
            'not before' => ! isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf'] <= $now + $skew),
            'nonce' => is_string($claims['nonce'] ?? null) && hash_equals($expectedNonce, $claims['nonce']),
            'object id' => is_string($claims['oid'] ?? null) && $claims['oid'] !== '',
        ];
        foreach ($checks as $name => $ok) {
            if (! $ok) {
                throw new EntraException('ID_TOKEN_INVALID', $name);
            }
        }

        return $claims;
    }

    /** One directory user by object ID, or null when not found or outside the sync group. */
    public function user(string $objectId): ?array
    {
        if (! preg_match('/^[0-9a-fA-F-]{36}$/', $objectId)) {
            return null;
        }
        $group = config('attendance.entra.sync_group_id');
        if ($group) {
            $member = $this->graph()->post("/users/$objectId/checkMemberGroups", ['groupIds' => [$group]]);
            if (! $member->ok() || ! in_array($group, $member->json('value') ?? [], true)) {
                return null;
            }
        }
        $response = $this->graph()->get("/users/$objectId", ['$select' => $this->selectFields()]);
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->ok()) {
            throw new EntraException('GRAPH_UNAVAILABLE', 'HTTP '.$response->status());
        }

        return $response->json();
    }

    /**
     * A group's name, to attach it to a unit. null: no such group. Needs GroupMember.Read.All
     * (or Group.Read.All).
     *
     * @return array{id: string, displayName: string}|null
     */
    public function group(string $groupId): ?array
    {
        $response = $this->graph()->get('/groups/'.rawurlencode($groupId), ['$select' => 'id,displayName']);
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->ok()) {
            throw new EntraException('GRAPH_UNAVAILABLE', 'group HTTP '.$response->status().' '.$response->json('error.code'));
        }

        return ['id' => (string) $response->json('id'), 'displayName' => (string) ($response->json('displayName') ?? $groupId)];
    }

    /**
     * Which of these groups the user belongs to, also through nested groups (Graph
     * checkMemberGroups, 20 groups per request).
     *
     * @param  list<string>  $groupIds
     * @return list<string> the groups the user is in (lower case)
     */
    public function memberOf(string $objectId, array $groupIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($groupIds)), 20) as $chunk) {
            $response = $this->graph()->post('/users/'.rawurlencode($objectId).'/checkMemberGroups', ['groupIds' => $chunk]);
            if (! $response->ok()) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'checkMemberGroups HTTP '.$response->status());
            }
            foreach ($response->json('value') ?? [] as $id) {
                $found[] = strtolower((string) $id);
            }
        }

        return $found;
    }

    /**
     * @param  string|null  $group  a group's Object ID: its users, also through nested groups.
     *                              null: the sync group of ENTRA_SYNC_GROUP_ID, or the whole tenant.
     * @return \Generator<array>
     */
    public function users(?string $group = null): \Generator
    {
        $group ??= config('attendance.entra.sync_group_id');
        $path = $group ? "/groups/$group/transitiveMembers/microsoft.graph.user" : '/users';
        $url = config('attendance.entra.graph_url').$path.'?'.http_build_query(['$select' => $this->selectFields(), '$top' => 999]);
        while ($url) {
            $response = $this->graph(false)->get($url);
            if (! $response->ok()) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'HTTP '.$response->status().' '.$response->json('error.code'));
            }
            foreach ($response->json('value') ?? [] as $user) {
                yield $user;
            }
            $next = $response->json()['@odata.nextLink'] ?? null; // not json('@odata.nextLink'): the dot is not a path
            // Only follow paging links back to Graph itself.
            $url = is_string($next) && str_starts_with($next, config('attendance.entra.graph_url').'/') ? $next : null;
        }
    }

    /** Return only group metadata. Always recheck the object ID before linking. */
    public function findReportingGroups(string $search): array
    {
        if (\Illuminate\Support\Str::isUuid($search)) {
            $group = $this->group($search);

            return $group ? [$group] : [];
        }
        $prefix = str_replace("'", "''", $search);
        $response = $this->graph()->get('/groups', [
            '$filter' => "startsWith(displayName,'$prefix')", '$select' => 'id,displayName', '$top' => 25,
        ]);
        if (! $response->ok() || ! is_array($response->json('value'))) {
            throw new EntraException('GRAPH_UNAVAILABLE');
        }

        return $response->json('value');
    }

    /** Strict, minimal group read for the ICTS chart. Never use the employee sync fallback. */
    public function reportingMembers(string $group, bool $directory = true): \Generator
    {
        if (! \Illuminate\Support\Str::isUuid($group)) {
            throw new EntraException('REPORTING_SCOPE_INVALID');
        }
        $path = config('attendance.entra.graph_url')."/groups/$group/transitiveMembers/microsoft.graph.user";
        $url = $path.'?'.http_build_query([
            '$select' => 'id,displayName,accountEnabled,jobTitle'.($directory ? ',mail,employeeId' : ''),
            '$count' => 'true', '$top' => 999,
        ]);
        $seen = [];
        do {
            $seen[$url] = true;
            $response = $this->graph(false)->withHeaders(['ConsistencyLevel' => 'eventual'])->get($url);
            $page = $response->json();
            if (! $response->ok() || ! is_array($page['value'] ?? null) || ! array_is_list($page['value'])) {
                throw new EntraException(in_array($response->status(), [401, 403, 404], true) ? 'REPORTING_ACCESS_REVOKED' : 'GRAPH_UNAVAILABLE', 'Invalid membership page HTTP '.$response->status());
            }
            yield from $page['value'];
            if (! array_key_exists('@odata.nextLink', $page)) {
                return;
            }
            $url = $page['@odata.nextLink'];
            if (! is_string($url) || ! str_starts_with($url, $path.'?') || isset($seen[$url])) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'Invalid membership continuation');
            }
        } while (true);
    }

    /**
     * An application's access group with its direct members. Nested groups are counted, never expanded.
     * Every page must be complete, so a partial answer can never look like a removal.
     *
     * @return array{name: string, security: bool, synced: bool, nested: int, other: int, members: array<string, array{name: string, mail: ?string, enabled: bool}>}
     */
    public function accessGroup(string $group): array
    {
        if (! \Illuminate\Support\Str::isUuid($group)) {
            throw new EntraException('GROUP_INVALID');
        }
        $refuse = fn (int $status) => throw new EntraException(match (true) {
            $status === 404 => 'GROUP_NOT_FOUND', in_array($status, [401, 403], true) => 'ACCESS_REFUSED', default => 'GRAPH_UNAVAILABLE',
        }, 'access group HTTP '.$status);
        $path = config('attendance.entra.graph_url')."/groups/$group";
        $response = $this->graph(false)->get($path, ['$select' => 'id,displayName,securityEnabled,onPremisesSyncEnabled']);
        if (! $response->ok()) {
            $refuse($response->status());
        }
        if (strtolower((string) $response->json('id')) !== strtolower($group)) {
            throw new EntraException('GRAPH_INCOMPLETE');
        }
        $out = ['name' => (string) ($response->json('displayName') ?? $group), 'security' => $response->json('securityEnabled') === true,
            'synced' => $response->json('onPremisesSyncEnabled') === true, 'nested' => 0, 'other' => 0, 'members' => []];
        $url = $path.'/members?'.http_build_query(['$select' => 'id,displayName,mail,accountEnabled', '$top' => 999]);
        $seen = [];
        while (true) {
            $seen[$url] = true;
            $response = $this->graph(false)->get($url);
            if (! $response->ok()) {
                $refuse($response->status());
            }
            $page = $response->json();
            if (! is_array($page['value'] ?? null) || ! array_is_list($page['value'])) {
                throw new EntraException('GRAPH_INCOMPLETE');
            }
            foreach ($page['value'] as $m) {
                $type = $m['@odata.type'] ?? null;
                if ($type === '#microsoft.graph.user') {
                    if (! \Illuminate\Support\Str::isUuid($m['id'] ?? null) || ! is_bool($m['accountEnabled'] ?? null)) {
                        throw new EntraException('GRAPH_INCOMPLETE', 'member without id or account state');
                    }
                    $out['members'][strtolower($m['id'])] = ['name' => (string) ($m['displayName'] ?? $m['id']),
                        'mail' => $m['mail'] ?? null, 'enabled' => $m['accountEnabled']];
                } elseif (is_string($type)) {
                    $out[$type === '#microsoft.graph.group' ? 'nested' : 'other']++;
                } else {
                    throw new EntraException('GRAPH_INCOMPLETE', 'member without a type');
                }
            }
            if (! array_key_exists('@odata.nextLink', $page)) {
                return $out;
            }
            $url = $page['@odata.nextLink'];
            if (! is_string($url) || ! str_starts_with($url, $path.'/members?') || isset($seen[$url])) {
                throw new EntraException('GRAPH_INCOMPLETE', 'invalid continuation');
            }
        }
    }

    /**
     * Each user's manager in Entra ID, 20 users per Graph batch request.
     *
     * @param  list<string>  $objectIds
     * @return array<string, ?string> user object ID => manager object ID (null: no manager)
     */
    public function managers(array $objectIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($objectIds)), 20) as $chunk) {
            $requests = array_map(fn ($id, $i) => ['id' => (string) $i, 'method' => 'GET', 'url' => "/users/$id/manager?\$select=id"],
                $chunk, array_keys($chunk));
            $response = $this->graph()->post('/$batch', ['requests' => $requests]);
            if (! $response->ok()) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'manager batch HTTP '.$response->status());
            }
            $answers = $response->json('responses');
            if (! is_array($answers) || ! array_is_list($answers) || count($answers) !== count($chunk)) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'Incomplete manager batch');
            }
            foreach ($answers as $answer) {
                $key = $answer['id'] ?? null;
                $id = is_string($key) ? ($chunk[$key] ?? null) : null;
                $status = $answer['status'] ?? 0;
                if ($id === null || array_key_exists($id, $out)) {
                    throw new EntraException('GRAPH_UNAVAILABLE', 'Invalid manager batch reference');
                }
                if ($status === 404) {
                    $out[$id] = null;
                } elseif ($status === 200 && is_string($answer['body']['id'] ?? null)) {
                    $out[$id] = $answer['body']['id'];
                } else {
                    // A failed lookup must not clear anyone's supervisor: stop here.
                    throw new EntraException('GRAPH_UNAVAILABLE', 'Invalid manager response');
                }
            }
        }

        return $out;
    }

    /**
     * Successful sign-ins to the given Entra ID applications since a time, oldest first is not
     * guaranteed (Graph returns newest first). Needs the AuditLog.Read.All application permission
     * and Entra ID P1. A Graph failure stops the whole read: nothing half-read is stored.
     *
     * @param  list<string>  $appIds
     * @return \Generator<array> sign-in records (id, createdDateTime, userId, appId, appDisplayName, ipAddress, deviceDetail)
     */
    /** Successful sign-ins to the applications since a time; of one person only if $userId is given. */
    public function signIns(\DateTimeInterface $since, array $appIds, ?string $userId = null): \Generator
    {
        $apps = implode(' or ', array_map(fn ($id) => "appId eq '".str_replace("'", "''", $id)."'", $appIds));
        $filter = 'createdDateTime ge '.\Illuminate\Support\Carbon::instance($since)->utc()->format('Y-m-d\TH:i:s\Z')
            .' and status/errorCode eq 0'.($apps !== '' ? " and ($apps)" : '')
            .($userId !== null ? " and userId eq '".str_replace("'", "''", $userId)."'" : '');
        $url = config('attendance.entra.graph_url').'/auditLogs/signIns?'.http_build_query([
            '$filter' => $filter, '$top' => 999,
        ]);
        while ($url) {
            $response = $this->graph(false)->get($url);
            if (! $response->ok()) {
                throw new EntraException('GRAPH_UNAVAILABLE', 'sign-ins HTTP '.$response->status().' '.$response->json('error.code'));
            }
            foreach ($response->json('value') ?? [] as $signIn) {
                yield $signIn;
            }
            $next = $response->json()['@odata.nextLink'] ?? null; // not json('@odata.nextLink'): the dot is not a path
            $url = is_string($next) && str_starts_with($next, config('attendance.entra.graph_url').'/') ? $next : null;
        }
    }

    public function employeeIdOf(array $graphUser): ?string
    {
        $value = data_get($graphUser, config('attendance.entra.employee_id_attribute'));
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^[A-Za-z0-9._-]{1,50}$/', $value) ? $value : null;
    }

    private function selectFields(): string
    {
        $attribute = explode('.', config('attendance.entra.employee_id_attribute'))[0];

        return implode(',', array_unique(['id', 'displayName', 'mail', 'userPrincipalName', 'accountEnabled',
            'department', 'companyName', 'jobTitle', $attribute]));
    }

    /** Direct memberships only. Nested groups cannot grant an enterprise app assignment. */
    public function launcherGroups(string $oid): array
    {
        $graph = $this->graph();
        $path = '/users/'.rawurlencode($oid);
        $account = $graph->get($path, ['$select' => 'id,accountEnabled'])->throw()->json();
        if (($account['accountEnabled'] ?? false) !== true || strtolower($account['id'] ?? '') !== $oid) {
            return [];
        }
        $base = config('attendance.entra.graph_url').$path.'/memberOf';
        $url = $base.'?$select=id&$top=999';
        $ids = [];
        do {
            $page = $this->graph(false)->get($url)->throw()->json();
            if (! is_array($page['value'] ?? null)) {
                throw new EntraException('GRAPH_UNAVAILABLE');
            }
            foreach ($page['value'] as $item) {
                if (($item['@odata.type'] ?? '') === '#microsoft.graph.group') {
                    $ids[] = strtolower($item['id']);
                }
            }
            $url = $page['@odata.nextLink'] ?? null;
            if ($url && ! str_starts_with($url, $base.'?')) {
                throw new EntraException('GRAPH_UNAVAILABLE');
            }
        } while ($url);

        return $ids;
    }

    private function graph(bool $withBase = true)
    {
        $client = Http::withToken($this->reportingToken ?? $this->appToken())->acceptJson()->timeout(20);

        return $withBase ? $client->baseUrl(config('attendance.entra.graph_url')) : $client;
    }

    private function appToken(): string
    {
        return Cache::remember('entra:app-token', 3000, fn () => $this->requestAppToken(
            $this->discovery()['token_endpoint'], config('attendance.entra.client_id'), config('attendance.entra.client_secret')
        ));
    }

    private function requestAppToken(string $endpoint, ?string $client, ?string $secret): string
    {
        $response = Http::asForm()->timeout(15)->post($endpoint, [
            'client_id' => $client,
            'client_secret' => $secret,
            'grant_type' => 'client_credentials',
            'scope' => 'https://graph.microsoft.com/.default',
        ]);
        if (! $response->ok() || ! is_string($response->json('access_token'))) {
            throw new EntraException('GRAPH_UNAVAILABLE', 'app token HTTP '.$response->status().' '.$response->json('error'));
        }

        return $response->json('access_token');
    }

    private function discovery(): array
    {
        return Cache::remember('entra:discovery', 86400, function () {
            $tenant = rawurlencode(config('attendance.entra.tenant_id'));
            $response = Http::timeout(15)->get(config('attendance.entra.authority')."/$tenant/v2.0/.well-known/openid-configuration");
            $doc = $response->json();
            foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $field) {
                if (! $response->ok() || ! is_string($doc[$field] ?? null)) {
                    throw new EntraException('ENTRA_UNAVAILABLE', 'discovery HTTP '.$response->status());
                }
            }

            return $doc;
        });
    }

    private function signingKey(string $kid): \OpenSSLAsymmetricKey
    {
        foreach ([false, true] as $refresh) {
            if ($refresh) {
                Cache::forget('entra:jwks');
            }
            $keys = Cache::remember('entra:jwks', 3600, function () {
                $response = Http::timeout(15)->get($this->discovery()['jwks_uri']);
                if (! $response->ok()) {
                    throw new EntraException('ENTRA_UNAVAILABLE', 'jwks HTTP '.$response->status());
                }

                return $response->json('keys') ?? [];
            });
            foreach ($keys as $jwk) {
                if (($jwk['kid'] ?? null) === $kid && is_string($jwk['x5c'][0] ?? null)) {
                    $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($jwk['x5c'][0], 64, "\n").'-----END CERTIFICATE-----';
                    $key = openssl_pkey_get_public($pem);
                    if ($key) {
                        return $key;
                    }
                }
            }
        }
        throw new EntraException('ID_TOKEN_INVALID', 'unknown signing key');
    }
}
