<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Terminal;
use App\Models\VerificationResult;
use App\Models\VerificationSession;
use App\Services\Credentials\InjiVerifyClient;
use App\Services\Credentials\SdJwtPresentationVerifier;
use App\Services\Credentials\VerificationFailure;
use App\Support\Audit;
use App\Support\Jose;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Terminal-bound clock-in/out sessions (implementation plan section 6).
 *
 * A session is bound to one terminal, site and action and expires quickly. A
 * successful presentation is consumed exactly once, atomically with the attendance
 * event insert. Nothing is recorded for a failure except the rejected result.
 */
class KioskSessionService
{
    public function __construct(
        private readonly InjiVerifyClient $verifier,
        private readonly SdJwtPresentationVerifier $presentations,
    ) {}

    /** @return array{session: VerificationSession, qr: string} */
    public function create(Terminal $terminal, string $action): array
    {
        $nonce = Jose::b64url(random_bytes(32));
        $request = $this->verifier->createRequest($nonce);
        $now = Carbon::now('UTC');
        $session = VerificationSession::create([
            'terminal_id' => $terminal->id,
            'action' => $action,
            'nonce_hash' => hash('sha256', $nonce),
            'verifier_request_id' => $request['request_id'],
            'verifier_transaction_id' => $request['transaction_id'],
            'state' => 'pending',
            'expires_at' => $now->copy()->addSeconds((int) config('attendance.session_ttl')),
        ]);
        Audit::record('terminal:'.$terminal->id, 'session.created', 'session:'.$session->id, ['action' => $action]);

        return ['session' => $session, 'qr' => $request['qr']];
    }

    /** Advance a pending session if the wallet has responded, then describe it. */
    public function poll(VerificationSession $session): array
    {
        if ($session->state === 'pending') {
            $session = $this->advance($session);
        }

        return $this->describe($session);
    }

    private function advance(VerificationSession $session): VerificationSession
    {
        if (Carbon::now('UTC')->greaterThanOrEqualTo($session->expires_at)) {
            return $this->finish($session->id, fn () => ['state' => 'expired', 'failure_code' => 'SESSION_EXPIRED']);
        }

        try {
            $result = $this->verifier->result($session->verifier_transaction_id);
        } catch (\Throwable $e) {
            Log::warning('Verifier unavailable while polling', ['session' => $session->id, 'error' => $e->getMessage()]);

            return $session; // still pending; the kiosk keeps polling until expiry
        }

        return match ($result['state']) {
            'pending' => $session,
            'wallet_error' => $this->finish($session->id, fn () => [
                'state' => 'failed',
                'failure_code' => $result['code'] === 'access_denied' ? 'WALLET_DECLINED' : 'WALLET_ERROR',
            ]),
            'submitted' => $this->finish($session->id, fn (VerificationSession $locked) => $this->evaluate($locked, $result)),
        };
    }

    /**
     * Decide the outcome for a submitted presentation. Runs inside the session lock.
     *
     * @return array{state: string, failure_code?: string, employee_id?: string, credential_ref?: string, expires_at?: int}
     */
    private function evaluate(VerificationSession $session, array $result): array
    {
        try {
            if (count($result['credentials']) !== 1) {
                throw new VerificationFailure('PRESENTATION_UNEXPECTED', 'Exactly one credential must be presented.');
            }
            $credential = $result['credentials'][0];
            // Inji Verify's own result must be a success...
            $verifierCode = match (strtoupper($credential['status'])) {
                'SUCCESS' => null,
                'EXPIRED' => 'CREDENTIAL_EXPIRED',
                'REVOKED' => 'CREDENTIAL_REVOKED',
                default => 'VERIFIER_REJECTED',
            };
            if ($verifierCode !== null || strtoupper($result['status']) !== 'SUCCESS') {
                throw new VerificationFailure($verifierCode ?? 'VERIFIER_REJECTED');
            }
            // ...and so must the attendance policy (issuer pin, holder binding, nonce, audience).
            $verified = $this->presentations->verify(
                $credential['vc'], $session->nonce_hash, (string) config('attendance.verifier.client_id'));

            // Current employment is checked independently of the credential.
            $employee = Employee::find($verified['employee_id']);
            if (! $employee) {
                throw new VerificationFailure('EMPLOYEE_UNKNOWN');
            }
            if (! $employee->isActive()) {
                throw new VerificationFailure('EMPLOYEE_INELIGIBLE');
            }

            return ['state' => 'completed'] + $verified;
        } catch (VerificationFailure $failure) {
            Log::notice('Presentation rejected', ['session' => $session->id, 'code' => $failure->reason, 'detail' => $failure->getMessage()]);

            return ['state' => 'failed', 'failure_code' => $failure->reason];
        }
    }

    /**
     * Apply an outcome exactly once: lock the session, re-check that it is still
     * pending and unexpired, write the result and event, and consume it.
     */
    private function finish(string $sessionId, callable $decide): VerificationSession
    {
        return DB::transaction(function () use ($sessionId, $decide) {
            /** @var VerificationSession $session */
            $session = VerificationSession::lockForUpdate()->findOrFail($sessionId);
            if ($session->state !== 'pending') {
                return $session; // another poll finished it first
            }
            $now = Carbon::now('UTC');
            $outcome = $now->greaterThanOrEqualTo($session->expires_at)
                ? ['state' => 'expired', 'failure_code' => 'SESSION_EXPIRED']
                : $decide($session);

            if (in_array($outcome['state'], ['completed', 'failed'], true)) {
                $result = VerificationResult::create([
                    'session_id' => $session->id,
                    'employee_id' => $outcome['state'] === 'completed' ? $outcome['employee_id'] : null,
                    'verified_at' => $now,
                    'policy_version' => config('attendance.policy_version'),
                    'outcome' => $outcome['state'] === 'completed' ? 'accepted' : 'rejected',
                    'failure_code' => $outcome['failure_code'] ?? null,
                    'credential_ref' => $outcome['credential_ref'] ?? null,
                ]);
            }

            if ($outcome['state'] === 'completed') {
                [$event, $duplicate] = $this->recordEvent($session, $result, $outcome, $now);
                $session->event_id = $event->id;
                $session->duplicate = $duplicate;
            }
            $session->state = $outcome['state'];
            $session->failure_code = $outcome['failure_code'] ?? null;
            $session->consumed_at = $now;
            $session->save();

            Audit::record('terminal:'.$session->terminal_id, 'session.'.$outcome['state'], 'session:'.$session->id, array_filter([
                'action' => $session->action,
                'failure_code' => $session->failure_code,
                'event' => $session->event_id,
                'duplicate' => $session->duplicate ?: null,
            ]));

            return $session;
        });
    }

    /** @return array{0: AttendanceEvent, 1: bool} event and whether it was an existing duplicate */
    private function recordEvent(VerificationSession $session, VerificationResult $result, array $outcome, Carbon $now): array
    {
        $employeeId = $outcome['employee_id'];
        // Serialise events per officer so the duplicate check cannot race.
        DB::statement("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 5000; IF @r < 0 THROW 51000, 'attendance lock timeout', 1;",
            ['sig-attendance:'.$employeeId]);

        $window = (int) config('attendance.duplicate_window');
        $existing = AttendanceEvent::effective()
            ->where('employee_id', $employeeId)
            ->where('event_type', $session->action)
            ->where('occurred_at', '>=', $now->copy()->subSeconds($window))
            ->orderByDesc('occurred_at')
            ->first();
        if ($existing) {
            return [$existing, true];
        }

        $terminal = $session->terminal()->firstOrFail();
        $event = AttendanceEvent::create([
            'verification_id' => $result->id,
            'employee_id' => $employeeId,
            'site_id' => $terminal->site_id,
            'terminal_id' => $terminal->id,
            'event_type' => $session->action,
            'occurred_at' => $now,
            'source' => 'credential',
            'recorded_at' => $now,
        ]);

        $nowSql = $now->format('Y-m-d H:i:s.v');
        DB::statement(
            "MERGE credential_references WITH (HOLDLOCK) AS t USING (SELECT ? AS credential_ref) AS s ON t.credential_ref = s.credential_ref
             WHEN MATCHED THEN UPDATE SET last_seen_at = ?
             WHEN NOT MATCHED THEN INSERT (credential_ref, employee_id, issuer_id, status, expiry_at, first_seen_at, last_seen_at)
                  VALUES (?, ?, ?, 'seen', ?, ?, ?);",
            [$outcome['credential_ref'], $nowSql, $outcome['credential_ref'], $employeeId, config('attendance.issuer.url'),
                $outcome['expires_at'] ? Carbon::createFromTimestamp($outcome['expires_at'], 'UTC')->format('Y-m-d H:i:s.v') : null,
                $nowSql, $nowSql]
        );

        return [$event, false];
    }

    /** Minimal kiosk view: no claims beyond the display name, cleared by the kiosk after a few seconds. */
    public function describe(VerificationSession $session): array
    {
        $body = [
            'id' => $session->id,
            'action' => $session->action,
            'state' => $session->state,
            'expires_at' => $session->expires_at->toIso8601ZuluString(),
            'seconds_left' => max(0, (int) ceil(Carbon::now('UTC')->diffInSeconds($session->expires_at, false))),
        ];
        if ($session->state === 'failed' || $session->state === 'expired') {
            $body['failure_code'] = $session->failure_code;
        }
        if ($session->state === 'completed' && $session->event_id) {
            $event = AttendanceEvent::with('employee')->find($session->event_id);
            $tz = config('attendance.timezone');
            $body['duplicate'] = $session->duplicate;
            $body['display_name'] = $event?->employee?->display_name;
            $body['recorded_at_local'] = $event?->occurred_at->setTimezone($tz)->format('H:i');
            $body['event_type'] = $event?->event_type;
        }

        return $body;
    }
}
