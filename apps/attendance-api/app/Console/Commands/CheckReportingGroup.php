<?php

namespace App\Console\Commands;

use App\Services\Identity\EntraException;
use App\Services\Organisation\ReportingLines;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** One local read with process-only credentials. Never publish staff or enable sign-in. */
final class CheckReportingGroup extends Command
{
    protected $signature = 'workforce:check-group';

    protected $description = 'Read group settings from stdin and print only reporting hierarchy counts';

    public function handle(ReportingLines $lines): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('This diagnostic is for local development only.');

            return self::FAILURE;
        }
        $settings = [];
        while (($line = fgets(STDIN)) !== false) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $settings[trim($key)] = trim($value);
            }
        }
        $missing = [];
        foreach (['ENTRA_TENANT_ID', 'ENTRA_CLIENT_ID', 'ENTRA_CLIENT_SECRET', 'WORKFORCE_ICTS_GROUP_IDS'] as $key) {
            if (empty($settings[$key])) {
                $missing[] = $key;
            }
        }
        if ($missing) {
            $this->error('Missing settings: '.implode(', ', $missing));

            return self::FAILURE;
        }
        if (! Str::isUuid($settings['ENTRA_CLIENT_ID'])) {
            $this->error('Invalid ENTRA_CLIENT_ID.');

            return self::FAILURE;
        }

        config([
            'cache.default' => 'array',
            'reporting.tenant_id' => $settings['ENTRA_TENANT_ID'],
            'reporting.client_id' => $settings['ENTRA_CLIENT_ID'],
            'reporting.client_secret' => $settings['ENTRA_CLIENT_SECRET'],
            'attendance.entra.graph_url' => 'https://graph.microsoft.com/v1.0',
            'attendance.entra.authority' => 'https://login.microsoftonline.com',
            'reporting.enabled' => true, 'reporting.demo' => false, 'reporting.director' => null,
        ]);
        try {
            $groups = explode(',', $settings['WORKFORCE_ICTS_GROUP_IDS']);
            $chart = $lines->preview(array_map(fn ($group) => ['group_id' => trim($group)], $groups), true);
        } catch (\Throwable $error) {
            $this->error($error instanceof EntraException ? $error->reason : 'Directory request failed.');

            return self::FAILURE;
        }

        $issues = [];
        foreach ($chart['connected'] + $chart['unresolved'] as $person) {
            foreach ($person['issues'] as $field => $reason) {
                $issues[] = "$field.$reason";
            }
        }
        $this->line(json_encode([
            'active' => count($chart['connected']) + count($chart['unresolved']),
            'roots' => count($chart['roots']), 'in_branches' => count($chart['connected']),
            'unresolved' => count($chart['unresolved']), 'issues' => array_count_values($issues),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
