<?php

namespace App\Http\Controllers\Api;

use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraException;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SigApplicationController
{
    public function __construct(private EntraClient $entra) {}

    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
    }

    private function catalogue()
    {
        return DB::table('sig_applications')->orderBy('display_order')->orderBy('name');
    }

    public function index(Request $request)
    {
        $this->admin($request);

        return $this->catalogue()->get()->map(function ($row) {
            $row->access_groups = json_decode($row->access_groups);
            $row->featured = (bool) $row->featured;

            return $row;
        });
    }

    private function tenant(): string
    {
        return strtolower((string) (config('attendance.entra.tenant_id') ?: config('reporting.tenant_id')));
    }

    private function directory(callable $read)
    {
        $primary = EntraClient::enabled();
        abort_unless($primary || (config('reporting.enabled') && config('reporting.tenant_id')
            && $this->tenant() === strtolower(config('reporting.tenant_id'))), 503);
        try {
            return $read($primary ? $this->entra : $this->entra->forReporting());
        } catch (EntraException|HttpClientException $e) {
            abort(503);
        }
    }

    public function groups(Request $request)
    {
        $this->admin($request);
        $q = $request->validate(['q' => 'required|string|min:2|max:100'])['q'];

        return $this->directory(fn ($reader) => $reader->findReportingGroups($q));
    }

    public function save(Request $request, ?int $id = null)
    {
        $this->admin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('sig_applications')->ignore($id)],
            'category' => 'required|string|max:80',
            'owner' => 'required|string|max:120',
            'description' => 'nullable|string|max:300',
            'icon' => 'required|in:apps,finance,people,support,files,security,assets',
            'url' => ['required', 'url:https', 'max:500', 'not_regex:~[?#\\\\]~'],
            'status' => 'required|in:draft,published,maintenance,disabled',
            'display_order' => 'required|integer|min:0|max:99999',
            'featured' => 'required|boolean',
            'group_match' => 'sometimes|required|in:any,all',
            'logo' => 'nullable|string|max:700000',
            'group_ids' => 'present|array|max:25',
            'group_ids.*' => 'required|uuid|distinct:ignore_case',
            'revision' => $id ? 'required|integer|min:1' : 'prohibited',
        ]);
        if (parse_url($data['url'], PHP_URL_USER) !== null) {
            throw ValidationException::withMessages(['url' => 'Remove credentials from the URL.']);
        }
        $current = $id ? $this->catalogue()->find($id) : null;
        abort_if($id && ! $current, 404);
        if (isset($data['logo']) && $data['logo'] !== ($current->logo ?? null)) {
            $data['logo'] = $this->normalizeLogo($data['logo']);
        }
        $live = in_array($data['status'], ['published', 'maintenance'], true);
        if ($live && ! $data['group_ids']) {
            throw ValidationException::withMessages(['group_ids' => 'Select at least one Entra group.']);
        }
        $previous = collect(json_decode($current->access_groups ?? '[]', true))->keyBy('id');
        $groups = [];
        foreach ($data['group_ids'] as $groupId) {
            $groupId = strtolower($groupId);
            // Always allow withdrawal, including during an outage or after group deletion.
            $group = ! $live && $previous->has($groupId) ? $previous[$groupId]
                : $this->directory(fn ($reader) => $reader->group($groupId));
            if (! $group || strtolower($group['id']) !== $groupId) {
                throw ValidationException::withMessages(['group_ids' => 'Choose an existing Entra group.']);
            }
            $groups[] = ['id' => $groupId, 'displayName' => $group['displayName']];
        }
        unset($data['group_ids']);
        $data['tenant_id'] = $live ? $this->tenant() : null;
        $data['access_groups'] = json_encode($groups, JSON_THROW_ON_ERROR);
        $data['updated_at'] = now();
        DB::transaction(function () use ($request, $data, $id) {
            if ($id) {
                $query = DB::table('sig_applications')->where('id', $id)->where('revision', $data['revision']);
                $data['revision']++;
                abort_unless($query->update($data), 409);
            } else {
                $id = DB::table('sig_applications')->insertGetId($data + ['created_at' => now()]);
            }
            Audit::record(Audit::actorFor($request->user()), 'sig_application.saved', 'application:'.$id,
                ['status' => $data['status'], 'revision' => $data['revision'] ?? 1]);
        });

        return response()->noContent();
    }

    // Re-encode a bounded raster image, preserving transparency and discarding metadata.
    private function normalizeLogo(string $input): string
    {
        $invalid = ValidationException::withMessages(['logo' => 'Choose a PNG or JPEG up to 512 KB and 2048 × 2048 pixels.']);
        if (! preg_match('~^data:image/(png|jpeg);base64,~', $input, $match)) {
            throw $invalid;
        }
        $bytes = base64_decode(substr($input, strlen($match[0])), true);
        $size = $bytes ? @getimagesizefromstring($bytes) : false;
        if (! $size || strlen($bytes) > 524288 || $size['mime'] !== 'image/'.$match[1]
            || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 2048) {
            throw $invalid;
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw $invalid;
        }
        $scale = min(1, 256 / max($size[0], $size[1]));
        $w = max(1, (int) round($size[0] * $scale));
        $h = max(1, (int) round($size[1] * $scale));
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    public function mine(Request $request)
    {
        $user = $request->user();
        $oid = $user->applicationIdentity();
        abort_unless($oid && (! $user->employee_id || ($user->employee?->isActive() && ! $user->employee->status_hold)), 403);
        abort_unless(EntraClient::enabled() || ! $request->session()->has('sig_apps_oid'), 503);
        $rows = $this->catalogue()->where('tenant_id', $this->tenant())->whereIn('status', ['published', 'maintenance'])->get();
        if ($rows->isEmpty()) {
            return response()->json([])->header('Cache-Control', 'private, no-store');
        }
        $key = 'sig-apps:'.$this->tenant().':'.$oid;
        $groups = Cache::remember($key, 900, fn () => $this->directory(fn ($reader) => $reader->launcherGroups($oid)));
        $visible = [];
        foreach ($rows as $row) {
            $required = array_column(json_decode($row->access_groups, true), 'id');
            $matches = array_intersect($required, $groups);
            if (! $matches || ($row->group_match === 'all' && count($matches) !== count($required))) {
                continue;
            }
            $visible[] = [
                'id' => $row->id, 'name' => $row->name, 'description' => $row->description,
                'category' => $row->category, 'icon' => $row->icon, 'logo' => $row->logo, 'featured' => (bool) $row->featured,
                'url' => $row->status === 'published' ? $row->url : null,
            ];
        }

        return response()->json($visible)->header('Cache-Control', 'private, no-store');
    }
}
