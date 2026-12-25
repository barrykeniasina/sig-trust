<?php

namespace App\Services\Attendance;

use App\Http\Controllers\Api\AttendanceController;
use Illuminate\Support\Carbon;

/**
 * One person's attendance snapshot (PeriodSummaryService::person) as an A4 PDF. Absence reasons
 * by category only: no notes, no documents.
 */
final class PersonPdf
{
    /** Calendar letters: code => [meaning, background, text colour]. */
    public const CODES = [
        'P' => ['present', '#e3f3ea', '#1d7a46'],
        'C' => ['present by computer sign-in', '#f1faf4', '#4f9a6c'],
        'L' => ['late, no reason', '#fff3d6', '#8a5a00'],
        'A' => ['unexplained absence', '#fde4e1', '#b3261e'],
        'E' => ['explained absence', '#e1ecf9', '#1f4f8b'],
        'V' => ['leave or duty', '#ebe4f8', '#5b3a9b'],
        'R' => ['leave requested, waiting', '#f5f1fb', '#7a62a8'],
        'H' => ['public holiday', '#e9edf1', '#4b5a68'],
        'W' => ['worked on a day off', '#dff3f5', '#0b6470'],
    ];

    public static function render(array $s): string
    {
        return SummaryPdf::pdf(self::html($s));
    }

    public static function html(array $s): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1).'%';
        $band = fn (?string $b) => $b ? '<span class="b b-'.$b.'">'.ucfirst($b).'</span>' : '<span class="muted">not enough days</span>';
        $t = $s['totals'];
        $p = $s['previous']['totals'];
        $who = $s['employee'];
        $before = fn (string $v) => $e($s['previous']['label']).': '.$v;

        $tiles = '';
        foreach ([
            ['Attendance rate', $pct($t['attendance_rate']), 'attendance_rate', $before($pct($p['attendance_rate']))],
            ['Unexplained absent days', $t['unexplained'], 'unexplained', $before((string) $p['unexplained'])],
            ['Late without a reason', $pct($t['late_unexplained_rate']), 'late', $before($pct($p['late_unexplained_rate']))
                .($t['average_late_minutes'] === null ? '' : '<br>'.$t['average_late_minutes'].' min late on average')],
            ['Hours of expected', $pct($t['hours_rate']), 'hours', AttendanceController::hm($t['worked_minutes']).' of '.AttendanceController::hm($t['expected_minutes'])
                .($t['hours_left_out'] ? '<br>'.$t['hours_left_out'].' days without a leaving time left out' : '')],
            ['No clock-out', $pct($t['no_clock_out_rate']), 'no_clock_out', $t['no_clock_out'].' of '.$t['clock_out_days'].' days'],
            ['Unaccounted hours', number_format((float) $t['unaccounted_hours'], 1).' h', null, number_format((float) $t['unaccounted_days'], 1).' working days'],
        ] as [$label, $value, $key, $sub]) {
            $tiles .= '<td class="tile" style="width:16.6%"><div class="tl">'.$e($label).'</div><div class="tv">'.$e($value).'</div><div>'.($key ? $band($t['bands'][$key]) : '').'</div><div class="ts">'.$sub.'</div></td>';
        }

        // One row for each month: 31 squares.
        $months = [];
        foreach ($s['calendar'] as $day) {
            $months[substr($day['date'], 0, 7)][(int) substr($day['date'], 8, 2)] = $day['code'];
        }
        $calendar = '<tr><th></th>';
        for ($d = 1; $d <= 31; $d++) {
            $calendar .= '<th>'.$d.'</th>';
        }
        $calendar .= '</tr>';
        foreach ($months as $month => $days) {
            $calendar .= '<tr><td class="m">'.Carbon::parse($month.'-01')->format('M Y').'</td>';
            for ($d = 1; $d <= 31; $d++) {
                $code = $days[$d] ?? '';
                $calendar .= isset(self::CODES[$code]) ? '<td style="background:'.self::CODES[$code][1].';color:'.self::CODES[$code][2].'">'.$code.'</td>' : '<td></td>';
            }
            $calendar .= '</tr>';
        }
        $legend = collect(self::CODES)->map(fn ($c, $code) => '<b>'.$code.'</b> '.$c[0])->implode(' &nbsp; ');

        $heads = $rates = $late = '';
        foreach ($s['months'] as $m) {
            $heads .= '<th>'.$e($m['month']).'</th>';
            $rates .= '<td>'.$pct($m['attendance_rate']).'</td>';
            $late .= '<td>'.$pct($m['late_rate']).'</td>';
        }
        $list = fn ($rows) => collect($rows)->map(fn ($r) => $e($r['label']).': '.$r['days'])->implode(' · ') ?: 'None.';
        $methods = collect($s['methods'])->filter(fn ($m) => $m['days'] > 0)->map(fn ($m) => $e($m['label']).': '.$m['days'])->implode(' · ') ?: 'None.';
        $why = array_merge($t['concerns'], $t['watches']);
        $w = $s['waiting'];
        $range = $s['to'] ? Carbon::parse($s['from'])->format('j M Y').' to '.Carbon::parse($s['to'])->format('j M Y') : 'no days yet';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'.SummaryPdf::CSS.'
.cal th { font-size: 6pt; color: #6b7a88; font-weight: normal; text-align: center; }
.cal td { width: 2.8%; height: 12px; text-align: center; font-size: 7pt; font-weight: bold; border: 1px solid #ffffff; }
.cal td.m { width: 13%; text-align: left; font-weight: normal; }
</style></head><body>
<div class="head">
  <div class="to">Attendance snapshot<br>Prepared by '.$e($s['prepared_by']).'<br>'.$e($s['generated_at']).'</div>
  <img class="logo" src="'.SummaryPdf::logo().'" alt="SIG Workforce"><div class="org">SOLOMON ISLANDS GOVERNMENT · SIG Workforce</div>
  <h1>'.$e($who['name']).' · '.$e($s['label']).'</h1>
  <div class="sub">'.$e($who['employee_id']).' · '.$e($who['unit'] ?? 'No unit').' · '.$e($range).'</div>
</div>
<div>Overall: '.$band($t['band']).' '.$e(implode('; ', $why)).'</div>
<table class="tiles" style="margin-top:6px"><tr>'.$tiles.'</tr></table>
<h2>Day by day</h2>
<table class="cal">'.$calendar.'</table>
<div class="muted">'.$legend.' &nbsp; empty: not due</div>
<h2>Month by month</h2>
<table class="months"><tr><th class="lbl"></th>'.$heads.'</tr><tr><td class="lbl">Attendance</td>'.$rates.'</tr><tr><td class="lbl">Late</td>'.$late.'</tr></table>
<h2>Usual times and how days were recorded</h2>
<div>Usual first IN '.($t['usual_in'] ?? '—').' · usual clock-out '.($t['usual_out'] ?? '—').' · '.$methods.'</div>
<h2>Leave and duty days</h2><div>'.$list($s['leave_by_type']).'</div>
<h2>Explained absences by reason</h2><div>'.$list($s['explained_by_reason']).'</div>
<h2>Waiting for a decision now</h2>
<div>Reasons: '.$w['reasons'].' · leave requests: '.$w['leave'].' · corrections: '.$w['corrections'].'</div>
<div class="notes"><b>A prompt for a conversation, not a decision.</b> '.$t['attended'].' days attended of '.$t['due'].' due. '.SummaryPdf::definitions($s['bands']).'</div>
<div class="foot">SIG Workforce · Attendance snapshot · '.$e($who['name']).' · '.$e($s['label']).'</div>
</body></html>';
    }
}
