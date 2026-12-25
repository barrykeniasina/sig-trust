<?php

namespace App\Services\Attendance;

use App\Services\Microsoft\CalendarHistory;
use App\Services\Microsoft\OutlookNotices;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * Renders the PeriodSummaryService result (the Summary report) as an A4 PDF. Plain HTML and
 * CSS that dompdf supports; no remote files, no scripts.
 */
final class SummaryPdf
{
    public const CSS = '@page { margin: 13mm 12mm 12mm 12mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 8.4pt; color: #1d2a36; }
.head { border-bottom: 2.5px solid #016ccb; padding-bottom: 6px; margin-bottom: 8px; }
.logo { float: left; width: 46px; height: 46px; margin: 0 10px 0 0; }
.org { font-size: 7.6pt; letter-spacing: 0.6px; color: #016ccb; font-weight: bold; }
h1 { font-size: 15pt; margin: 3px 0 2px; }
.sub { font-size: 8.4pt; color: #4b5a68; }
.to { float: right; text-align: right; font-size: 7.8pt; color: #4b5a68; }
h2 { font-size: 9.4pt; margin: 9px 0 4px; color: #016ccb; border-bottom: 1px solid #d5dee6; padding-bottom: 2px; }
table { border-collapse: collapse; width: 100%; }
.tiles td.tile { width: 25%; border: 1px solid #d5dee6; padding: 5px 6px; vertical-align: top; }
.tl { font-size: 7pt; color: #4b5a68; }
.tv { font-size: 13pt; font-weight: bold; margin-top: 1px; }
.ts { font-size: 6.8pt; color: #6b7a88; }
.up { color: #1d7a46; } .down { color: #b3261e; }
.b { font-size: 6.4pt; padding: 0 3px; border-radius: 2px; font-weight: bold; }
.b-good { background: #e3f3ea; color: #1d7a46; } .b-watch { background: #fff3d6; color: #8a5a00; } .b-concern { background: #fde4e1; color: #b3261e; }
.months th, .months td { text-align: center; font-size: 7.2pt; padding: 1px 0; }
.months td.bar { height: 42px; vertical-align: bottom; }
.months td.bar div { width: 14px; margin: 0 auto; background: #016ccb; }
.months .lbl { text-align: left; color: #4b5a68; width: 70px; }
.methods td.method { border: 1px solid #d5dee6; padding: 3px 5px; font-size: 7.4pt; }
.list th { text-align: left; font-size: 7.2pt; color: #4b5a68; border-bottom: 1px solid #d5dee6; padding: 2px 3px; }
.list td { padding: 2px 3px; border-bottom: 1px solid #eef2f5; font-size: 7.8pt; vertical-align: top; }
.r { text-align: right; }
.muted { color: #6b7a88; font-size: 7pt; }
.notes { margin-top: 9px; font-size: 6.7pt; color: #4b5a68; border-top: 1px solid #d5dee6; padding-top: 4px; }
.foot { position: fixed; bottom: -4mm; left: 0; right: 0; font-size: 6.6pt; color: #6b7a88; }
';

    public static function render(array $s): string
    {
        return self::pdf(self::html($s));
    }

    /** Filtered daily attendance. Keep the activity text out of the performance summary. */
    public static function daily(array $report): string
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>'.self::CSS.'
            .day { border-bottom: 1px solid #d5dee6; padding: 4px 0; overflow-wrap: anywhere; }
            .calendar { color: #016ccb; font-size: 7.7pt; }</style></head><body>
            <div class="head"><div class="org">SIG Workforce · DAILY ATTENDANCE</div><h1>'
            .e($report['from']).' – '.e($report['to']).'</h1>'
            .count($report['days']).' officer-days · Solomon Islands time</div>';
        if ($report['calendar']) {
            $html .= '<p>Outlook entries are self-reported. Confirmation acknowledges the report for that day only. Leave approval is separate. Reconciliation compares notices with approved records and pending requests.</p>';
        }
        $html .= '<div class="foot">SIG Workforce · Confidential attendance report</div>';
        foreach ($report['days'] as $row) {
            $status = ucfirst(str_replace('_', ' ', $row['status']));
            if ($row['leave']) {
                $status .= ' ('.str_replace('_', ' ', $row['leave']).')';
            }
            $html .= '<div class="day"><b>'.e($row['date']).' · '.e($row['display_name']).'</b> ('.e($row['employee_id']).') · '
                .e($row['department'] ?? '').'<br>'.e($status).' · IN '.e($row['first_in'] ?? '—').' · OUT '.e($row['last_out'] ?? '—')
                .' · '.e(implode(', ', $row['flags']));
            if ($report['calendar']) {
                $html .= '<div class="calendar">Outlook · '.e(CalendarHistory::text($row)).'</div>';
                if ($text = OutlookNotices::text($row)) {
                    $html .= '<div class="calendar">Reconciliation · '.e($text).'</div>';
                }
            }
            $html .= '</div>';
        }

        return self::pdf($html.'</body></html>');
    }

    /** "123.5 h (15.4 days)": unaccounted hours, and the same in working days. */
    public static function unaccounted(array $m): string
    {
        return number_format((float) $m['unaccounted_hours'], 1).' h ('.number_format((float) $m['unaccounted_days'], 1).' days)';
    }

    /** How the measures and bands work, for the foot of a report. */
    public static function definitions(array $b): string
    {
        return 'Attendance rate: days with a clock-in, divided by days due less approved leave and duty days. Unexplained absence: no clock-in, no leave and no accepted reason;
it includes forgotten clock-ins, so it shows where to follow up and is not proof of absence. Late: first clock-in after the start and the grace minutes, without an accepted reason.
Hours: attended days without a known leaving time are left out ("Missing OUT", and computer sign-ins without an official clock-out).
Unaccounted hours: the scheduled hours of unexplained absent days, plus time short of the schedule on attended days with a known leaving time (not on days with an accepted late reason); in brackets, the same in working days of the average scheduled length.
No clock-out: days ending with "Missing OUT" or the official clock-out; computer sign-in days are left out, because Windows records no sign-out. Recorded by: how the first clock-in of each attended day was made.
<b>Bands</b> (prompts for a conversation, not decisions; at least '.PeriodSummaryService::MIN_DAYS.' days needed): attendance Good ≥ '.$b['attendance_rate']['good'].'%, Watch ≥ '.$b['attendance_rate']['watch'].'%;
unexplained absence Good ≤ '.$b['unexplained_per_quarter']['good'].', Watch ≤ '.$b['unexplained_per_quarter']['watch'].' days a quarter; late Good ≤ '.$b['late_rate']['good'].'%, Watch ≤ '.$b['late_rate']['watch'].'%;
hours Good ≥ '.$b['hours_rate']['good'].'%, Watch ≥ '.$b['hours_rate']['watch'].'%; no clock-out Good ≤ '.$b['no_clock_out_rate']['good'].'%, otherwise Watch. For the other measures, worse is Concern.';
    }

    /** An HTML page as an A4 PDF. */
    public static function pdf(string $html): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());
        $options->setFontCache(sys_get_temp_dir());
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** The SIG Workforce logo as a data URI (dompdf reads no remote files). */
    public static function logo(): string
    {
        $file = resource_path('branding/sig-time-logo.png');

        return is_file($file) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($file)) : '';
    }

    public static function html(array $s): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1).'%';
        $num = fn ($v) => number_format((int) $v);
        $hm = fn ($minutes) => \App\Http\Controllers\Api\AttendanceController::hm((int) $minutes);
        $band = fn (?string $b) => $b ? '<span class="b b-'.$b.'">'.ucfirst($b).'</span>' : '<span class="muted">—</span>';
        $t = $s['totals'];
        $p = $s['previous']['totals'];
        $range = $s['to'] ? Carbon::parse($s['from'])->format('j M Y').' to '.Carbon::parse($s['to'])->format('j M Y') : 'no days yet';
        // Change from the period before, in percentage points (an arrow and the number).
        $change = function (?float $now, ?float $before, bool $higherIsBetter) {
            if ($now === null || $before === null) {
                return '';
            }
            $d = round($now - $before, 1);
            if (abs($d) < 0.05) {
                return 'same as before';
            }
            $good = $higherIsBetter ? $d > 0 : $d < 0;

            return '<span class="'.($good ? 'up' : 'down').'">'.($d > 0 ? '▲ ' : '▼ ').number_format(abs($d), 1).' pts</span> vs before';
        };

        $tiles = [
            ['Attendance rate', $pct($t['attendance_rate']), $t['bands']['attendance_rate'], $change($t['attendance_rate'], $p['attendance_rate'] ?? null, true)],
            ['Unexplained absent days', $num($t['unexplained']), $t['bands']['unexplained'], $pct($t['unexplained_rate']).' of days due'],
            ['Unaccounted hours', self::unaccounted($t), null, 'unexplained absent days, late arrivals and early departures'],
            ['Late without a reason', $pct($t['late_unexplained_rate']), $t['bands']['late'], $change($t['late_unexplained_rate'], $p['late_unexplained_rate'] ?? null, false)],
            ['Hours worked of expected', $pct($t['hours_rate']), $t['bands']['hours'], $hm($t['worked_minutes']).' of '.$hm($t['expected_minutes']).($t['hours_left_out'] ? '<br>'.$num($t['hours_left_out']).' days without a leaving time left out' : '')],
            ['No clock-out', $pct($t['no_clock_out_rate']), $t['bands']['no_clock_out'], $num($t['no_clock_out']).' of '.$num($t['clock_out_days']).' days'],
            ['Leave and duty days', $num($t['leave']), null, $num($t['explained']).' explained absences'],
            ['Usual times', ($t['usual_in'] ?? '—').' – '.($t['usual_out'] ?? '—'), null, 'average first IN and real clock-out'],
            ['Days due', $num($t['due']), null, $num($s['staff']).' staff'],
        ];
        $tileRows = '';
        foreach (array_chunk($tiles, 3) as $row) {
            $tileRows .= '<tr>';
            foreach ($row as [$label, $value, $b, $sub]) {
                $tileRows .= '<td class="tile"><div class="tl">'.$e($label).' '.($b ? $band($b) : '').'</div><div class="tv">'.$e($value).'</div><div class="ts">'.$sub.'</div></td>';
            }
            $tileRows .= '</tr>';
        }

        $heads = $bars = $rates = $late = '';
        foreach ($s['months'] as $m) {
            $heads .= '<th>'.$e($m['month']).'</th>';
            $height = $m['attendance_rate'] === null ? 0 : max(1, (int) round($m['attendance_rate'] * 0.4));
            $bars .= '<td class="bar">'.($m['attendance_rate'] === null ? '' : '<div style="height:'.$height.'px"></div>').'</td>';
            $rates .= '<td>'.($m['future'] ? '—' : $pct($m['attendance_rate'])).'</td>';
            $late .= '<td>'.($m['future'] ? '—' : $pct($m['late_rate'])).'</td>';
        }

        $methods = '';
        foreach ($s['methods'] as $m) {
            $methods .= '<td class="method"><b>'.$e($m['label']).'</b><br>'.$num($m['days']).' days · '.$pct($m['share']).'</td>';
        }

        $unitRows = '';
        foreach (array_slice(is_array($s['units']) ? $s['units'] : $s['units']->all(), 0, 12) as $u) {
            $unitRows .= '<tr><td>'.$e($u['unit']).'</td><td class="r">'.$num($u['staff']).'</td><td class="r">'.$pct($u['attendance_rate']).'</td><td class="r">'.$num($u['unexplained'])
                .'</td><td class="r">'.$e(self::unaccounted($u)).'</td><td class="r">'.$pct($u['late_unexplained_rate']).'</td><td class="r">'.$pct($u['hours_rate']).'</td><td>'.$band($u['band']).'</td></tr>';
        }
        $unitRows = $unitRows ?: '<tr><td colspan="8" class="muted">No working days in this period.</td></tr>';
        $unitCount = count(is_array($s['units']) ? $s['units'] : $s['units']->all());
        $moreUnits = $unitCount > 12 ? '<div class="muted">12 of '.$num($unitCount).' units shown (Concern first). The CSV download has all.</div>' : '';

        $people = '';
        if ($s['per_person']) {
            $c = $s['band_counts'];
            $rows = '';
            $watch = is_array($s['watch']) ? $s['watch'] : $s['watch']->all();
            foreach (array_slice($watch, 0, 15) as $w) {
                $rows .= '<tr><td>'.$e($w['name']).'<br><span class="muted">'.$e($w['unit']).'</span></td><td>'.$e(implode('; ', $w['concerns'])).'</td></tr>';
            }
            $rows = $rows ?: '<tr><td colspan="2" class="muted">Nobody is in the Concern band.</td></tr>';
            $more = count($watch) > 15 ? '<div class="muted">15 of '.$num(count($watch)).' shown. The CSV download has everyone.</div>' : '';
            $people = '<h2>Staff by band</h2><div>'.$band('good').' '.$num($c['good']).' &nbsp; '.$band('watch').' '.$num($c['watch']).' &nbsp; '
                .$band('concern').' '.$num($c['concern']).' &nbsp; <span class="muted">not enough days: '.$num($c['not_enough']).'</span></div>'
                .'<h2>Watch list: staff in the Concern band</h2><table class="list"><tr><th>Name and unit</th><th>Why</th></tr>'.$rows.'</table>'.$more;
        }

        $reasons = collect($s['explained_by_reason'])->map(fn ($r) => $e($r['label']).': '.$num($r['days']))->implode(' · ') ?: 'None.';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'.self::CSS.'</style></head><body>
<div class="head">
  <div class="to">Summary report<br>Prepared by '.$e($s['prepared_by']).'<br>'.$e($s['generated_at']).'</div>
  <img class="logo" src="'.self::logo().'" alt="SIG Workforce"><div class="org">SOLOMON ISLANDS GOVERNMENT · SIG Workforce</div>
  <h1>Summary report · '.$e($s['label']).'</h1>
  <div class="sub">'.$e($s['organisation']).' · '.$e($range).' · '.$num($s['staff']).' staff · compared with '.$e($s['previous']['label']).'</div>
</div>
<table class="tiles">'.$tileRows.'</table>
<h2>Month by month</h2>
<table class="months"><tr><th class="lbl"></th>'.$heads.'</tr><tr><td class="lbl"></td>'.$bars.'</tr>
<tr><td class="lbl">Attendance</td>'.$rates.'</tr><tr><td class="lbl">Late</td>'.$late.'</tr></table>
<h2>How attended days were recorded</h2>
<table class="methods"><tr>'.$methods.'</tr></table>
<h2>Units</h2>
<table class="list"><tr><th>Unit</th><th class="r">Staff</th><th class="r">Attendance</th><th class="r">Unexpl. days</th><th class="r">Unaccounted</th><th class="r">Late</th><th class="r">Hours</th><th>Band</th></tr>'.$unitRows.'</table>'.$moreUnits.'
'.$people.'
<h2>Explained absences by reason</h2><div>'.$reasons.'</div>
<div class="notes"><b>How to read this report.</b> Days due: working days in each person\'s schedule, public holidays excluded, from the day the person was added.
'.self::definitions($s['bands']).'
Worked on public holidays or days off: '.$num($t['worked_days_off']).' days (not days due).</div>
<div class="foot">SIG Workforce · Summary report · '.$e($s['label']).' · '.$e($s['organisation']).'</div>
</body></html>';
    }
}
