<?php

namespace App\Services\Attendance;

use App\Models\Shift;
use Illuminate\Support\Carbon;

/** Add live categories without changing historical reports or performance scores. */
final class TodaySummary
{
    public static function classify(array $row, ?Shift $shift, ?string $kind, Carbon $now): array
    {
        $date = $row['date'];
        $tz = $now->timezoneName;
        $due = ! $shift || $now->gte(Carbon::parse($date.' '.$shift->start(), $tz)->addMinutes($shift->grace_minutes));
        $duty = $kind === 'duty' || ($kind === null && in_array($row['leave'], ['official_duty', 'remote'], true));
        $row['category'] = match (true) {
            ! $row['work_day'] => 'unscheduled',
            $row['leave'] !== null => $duty ? 'duty' : 'leave',
            $row['first_in'] !== null => 'present',
            ! $due => 'later',
            $row['absence'] && $row['absence']['status'] === 'accepted' => 'explained',
            default => 'missing',
        };
        $row['due'] = $row['work_day'] && $row['leave'] === null && $due;
        if ($shift && $now->lt($shift->officialEnd($date, $tz))) {
            $row['flags'] = array_values(array_diff($row['flags'], ['missing_out']));
        }
        if ($row['leave'] !== null && $row['events']) {
            $row['flags'][] = 'leave_activity';
        }
        $row['review'] = (bool) array_diff($row['flags'], [
            'manual_or_corrected', 'holiday', 'off_day', 'late_explained', 'computer_sign_in', 'official_clock_out',
        ]);

        return $row;
    }
}
