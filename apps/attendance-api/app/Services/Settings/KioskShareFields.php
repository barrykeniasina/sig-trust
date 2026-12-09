<?php

namespace App\Services\Settings;

use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which credential fields the kiosk asks the wallet to share at clock-in/out.
 *
 * The SIG Trust Wallet shares exactly these fields automatically (no field picker), so
 * this list is the whole disclosure. Employee ID is always included: attendance is
 * recorded against it. Only claims every SIG employee credential carries are offered,
 * because the wallet treats every requested field as required.
 */
class KioskShareFields
{
    public const KEY = 'kiosk.shared_fields';

    /** Claim => label, in display order. Must match CredentialOfferService::claimsFor(). */
    public const AVAILABLE = [
        'employee_id' => 'Employee ID',
        'full_name' => 'Full name',
        'organisation' => 'Organisation',
        'division' => 'Division',
        'department' => 'Department',
    ];

    public const REQUIRED = ['employee_id'];

    public const DEFAULT = ['employee_id', 'full_name'];

    /** @return list<string> */
    public function get(): array
    {
        $raw = DB::table('settings')->where('key', self::KEY)->value('value');
        $fields = is_string($raw) ? json_decode($raw, true) : null;

        return $this->normalise(is_array($fields) ? $fields : self::DEFAULT);
    }

    /** @param list<string> $fields @return list<string> */
    public function set(array $fields, string $actor): array
    {
        $fields = $this->normalise($fields);
        $before = $this->get();
        DB::table('settings')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode($fields), 'updated_by' => $actor, 'updated_at' => Carbon::now('UTC')],
        );
        Audit::record($actor, 'settings.kiosk_shared_fields', 'setting:'.self::KEY, ['from' => $before, 'to' => $fields]);

        return $fields;
    }

    /** Known claims only, in display order, with the required ones always present. */
    private function normalise(array $fields): array
    {
        $wanted = array_merge(self::REQUIRED, array_map('strval', $fields));

        return array_values(array_filter(array_keys(self::AVAILABLE), fn ($claim) => in_array($claim, $wanted, true)));
    }
}
