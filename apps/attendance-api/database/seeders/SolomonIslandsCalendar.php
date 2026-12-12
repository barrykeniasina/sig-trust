<?php

namespace Database\Seeders;

use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Solomon Islands public holidays and an optional four-day-week schedule.
 *
 * 2026: as gazetted under the Public Holidays Act (Cap. 151), Gazette Notice No. 805 of 2025
 * (extra-ordinary gazette of 5 November 2025), amended by Gazette No. 114 of 10 August 2026
 * (Malaita Province: 18 November). King's Birthday: Friday 12 June 2026.
 *
 * 2027: provisional until the 2027 notice is gazetted. Fixed dates from the Act, Easter-based
 * dates from the church calendar, King's Birthday on the Friday before the second Saturday in
 * June, provincial days on their usual anniversaries. Days observed instead of a weekend date
 * are not guessed: add them when the notice is published.
 *
 * Added once: a holiday that already exists for that date and province, or that someone
 * removed (Deleted items), is left as it is.
 */
class SolomonIslandsCalendar extends Seeder
{
    /** [date, name, province|null] */
    public const HOLIDAYS = [
        // 2026 (Gazette Notice No. 805 of 2025; Gazette No. 114 of 2026)
        ['2026-01-01', "New Year's Day", null],
        ['2026-04-03', 'Good Friday', null],
        ['2026-04-04', 'Holy Saturday', null],
        ['2026-04-06', 'Easter Monday', null],
        ['2026-05-25', 'Whit Monday', null],
        ['2026-06-12', "King's Birthday", null],
        ['2026-07-07', 'Independence Day', null],
        ['2026-12-25', 'Christmas Day', null],
        ['2026-12-26', 'National Day of Thanksgiving', null],
        ['2026-02-25', 'Choiseul Province Day', 'Choiseul'],
        ['2026-06-02', 'Isabel Province Day', 'Isabel'],
        ['2026-06-08', 'Temotu Province Day', 'Temotu'],
        ['2026-06-29', 'Central Province Day', 'Central'],
        ['2026-07-20', 'Rennell and Bellona Province Day', 'Rennell and Bellona'],
        ['2026-07-31', 'Guadalcanal Province Day (observed for 1 August)', 'Guadalcanal'],
        ['2026-08-03', 'Makira-Ulawa Province Day', 'Makira-Ulawa'],
        ['2026-11-18', 'Malaita Province Day (moved by Gazette No. 114 of 2026)', 'Malaita'],
        ['2026-12-07', 'Western Province Day', 'Western'],
        // 2027 (provisional until gazetted)
        ['2027-01-01', "New Year's Day (provisional)", null],
        ['2027-03-26', 'Good Friday (provisional)', null],
        ['2027-03-27', 'Holy Saturday (provisional)', null],
        ['2027-03-29', 'Easter Monday (provisional)', null],
        ['2027-05-17', 'Whit Monday (provisional)', null],
        ['2027-06-11', "King's Birthday (provisional)", null],
        ['2027-07-07', 'Independence Day (provisional)', null],
        ['2027-12-25', 'Christmas Day (provisional)', null],
        ['2027-12-26', 'National Day of Thanksgiving (provisional)', null],
        ['2027-02-25', 'Choiseul Province Day (provisional)', 'Choiseul'],
        ['2027-06-02', 'Isabel Province Day (provisional)', 'Isabel'],
        ['2027-06-08', 'Temotu Province Day (provisional)', 'Temotu'],
        ['2027-06-29', 'Central Province Day (provisional)', 'Central'],
        ['2027-07-20', 'Rennell and Bellona Province Day (provisional)', 'Rennell and Bellona'],
        ['2027-08-01', 'Guadalcanal Province Day (provisional)', 'Guadalcanal'],
        ['2027-08-03', 'Makira-Ulawa Province Day (provisional)', 'Makira-Ulawa'],
        ['2027-08-15', 'Malaita Province Day (provisional)', 'Malaita'],
        ['2027-12-07', 'Western Province Day (provisional)', 'Western'],
    ];

    public function run(): void
    {
        $by = User::where('username', 'admin')->value('id') ?? User::orderBy('id')->value('id');
        if (! $by) {
            return;
        }
        $added = 0;
        foreach (self::HOLIDAYS as [$date, $name, $province]) {
            $exists = PublicHoliday::withTrashed()->whereDate('holiday_date', $date)
                ->where(fn ($q) => $province === null ? $q->whereNull('province') : $q->where('province', $province))->exists();
            if (! $exists) {
                PublicHoliday::create(['holiday_date' => $date, 'name' => $name, 'province' => $province, 'created_by' => $by]);
                $added++;
            }
        }
        if ($added) {
            \App\Support\Audit::record('system:seed', 'holiday.seeded', null, ['added' => $added, 'source' => 'Gazette Notice 805/2025, Gazette 114/2026; 2027 provisional']);
        }

        // Optional compressed week for units that agree one (no SIG-wide four-day week exists):
        // Monday to Thursday, 07:30-17:30 with a one-hour break. Assigned to nobody.
        Shift::firstOrCreate(['name' => 'Four-day week (Mon-Thu 07:30-17:30)'], [
            'start_local' => '07:30', 'end_local' => '17:30', 'grace_minutes' => 10, 'is_default' => false,
            'work_days' => '1,2,3,4', 'break_minutes' => 60, 'active' => true,
        ]);
    }
}
