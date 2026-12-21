<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Employee;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Registry adapter: import minimal employee attributes from the (synthetic)
 * registry CSV shared with the issuer. Registry employees missing from the file are
 * marked "removed", never deleted (attendance history keeps its references).
 * Employees from Entra ID or self-registration are not touched unless listed.
 * Optional column "email": the work email, used to link a Microsoft account that has no
 * employee number in Entra ID. Empty keeps the email HR entered in the app.
 */
class RegistrySync extends Command
{
    protected $signature = 'sig:registry-sync {--file= : CSV path (default from config)}';

    protected $description = 'Synchronise employees and departments from the registry CSV';

    public function handle(): int
    {
        $path = $this->option('file') ?: config('attendance.registry_csv');
        if (! is_readable($path)) {
            $this->warn("Registry file $path not readable; skipped");

            return self::SUCCESS;
        }
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle, escape: '');
        $required = ['id', 'fullName', 'department', 'employmentStatus'];
        if (! $header || array_diff($required, $header)) {
            $this->error('Registry CSV must have columns: '.implode(', ', $required));

            return self::FAILURE;
        }
        $seen = [];
        $counts = ['created' => 0, 'updated' => 0, 'removed' => 0];
        $problems = [];
        DB::transaction(function () use ($handle, $header, &$seen, &$counts, &$problems) {
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if ($row === [null] || count($row) !== count($header)) {
                    continue;
                }
                $record = array_map('trim', array_combine($header, $row));
                if ($record['id'] === '') {
                    continue;
                }
                $department = $record['department'] !== '' ? Department::firstOrCreate(['name' => $record['department']]) : null;
                $employee = Employee::find($record['id']) ?? new Employee(['employee_id' => $record['id']]);
                if ($employee->isDeleted()) {
                    $seen[] = $record['id']; // deleted by HR in the app: left as it is
                    continue;
                }
                $email = strtolower($record['email'] ?? '');
                if ($email !== '' && (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
                    $problems[] = "{$record['id']}: \"{$record['email']}\" is not an email address; kept the old one";
                    $email = '';
                } elseif ($email !== '' && Employee::whereRaw('LOWER(email) = ?', [$email])->where('employee_id', '!=', $record['id'])->exists()) {
                    $problems[] = "{$record['id']}: $email belongs to another employee already; kept the old one";
                    $email = '';
                }
                // The HR registry is authoritative over Entra ID and self-registration.
                $employee->fill([
                    'hr_reference' => $record['id'],
                    'display_name' => $record['fullName'],
                    // No unit in the registry: keep the one HR placed the person in.
                    'department_id' => $department?->id ?? $employee->department_id,
                    // Disabled or deleted by HR in the app: the status stays as HR set it.
                    'employment_status' => $employee->isHeld() ? $employee->employment_status : (strtolower($record['employmentStatus']) ?: 'unknown'),
                    'source' => 'registry',
                    'organisation' => ($record['organisation'] ?? '') ?: null,
                    'division' => ($record['division'] ?? '') ?: null,
                    'position_title' => ($record['positionTitle'] ?? '') ?: $employee->position_title,
                    'email' => $email ?: $employee->email,
                ]);
                if ($employee->isDirty() || ! $employee->exists) {
                    $counts[$employee->exists ? 'updated' : 'created']++;
                    $employee->save();
                }
                $seen[] = $record['id'];
            }
            // Only registry employees can leave through the registry file.
            $counts['removed'] = Employee::where('source', 'registry')
                ->whereNull('status_hold')
                ->whereNotIn('employee_id', $seen ?: [''])
                ->where('employment_status', '!=', 'removed')
                ->update(['employment_status' => 'removed', 'updated_at' => now()->format('Y-m-d H:i:s.v')]);
        });
        fclose($handle);
        foreach ($problems as $problem) {
            $this->warn($problem);
        }
        if (array_sum($counts) > 0) {
            Audit::record('system:registry-sync', 'registry.synced', null, $counts);
        }
        $this->info(sprintf('Registry: %d records, %d created, %d updated, %d removed',
            count($seen), $counts['created'], $counts['updated'], $counts['removed']));

        return self::SUCCESS;
    }
}
