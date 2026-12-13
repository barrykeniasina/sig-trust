<?php

namespace App\Services\Attendance;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * Renders the YearSummaryService result as one A4 page (PDF) for a Director or Permanent
 * Secretary. Plain HTML and CSS that dompdf supports; no remote files, no scripts.
 */
final class SummaryPdf
{
    public static function render(array $s): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());
        $options->setFontCache(sys_get_temp_dir());
        $pdf = new Dompdf($options);
        $pdf->loadHtml(self::html($s), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** The SIG TIME logo as a data URI (dompdf reads no remote files). */
    private static function logo(): string
    {
        $file = resource_path('branding/sig-time-logo.png');

        return is_file($file) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($file)) : '';
    }

    public static function html(array $s): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 2).'%';
        $num = fn ($v) => number_format((int) $v);
        $hm = fn ($minutes) => \App\Http\Controllers\Api\AttendanceController::hm((int) $minutes);
        $t = $s['totals'];
        $period = $s['to']
            ? Carbon::parse($s['from'])->format('j M Y').' to '.Carbon::parse($s['to'])->format('j M Y')
            : 'no days yet';

        $tiles = [
            ['Attendance rate', $pct($t['attendance_rate']), 'of days due, leave excluded'],
            ['Unexplained absent days', $num($t['unexplained']), $pct($t['unexplained_rate']).' of days due'],
            ['Explained absences', $num($t['explained']), 'accepted reasons'],
            ['Leave and duty days', $num($t['leave']), 'approved'],
            ['Hours worked', $hm($t['worked_minutes']), 'of '.$hm($t['expected_minutes']).' expected ('.$pct($t['hours_rate']).')'],
            ['Late arrivals', $num($t['late']), $num($t['late_explained']).' with an accepted reason'],
            ['Missing clock-outs', $num($t['missing_out']), 'days'],
            ['Days due', $num($t['due']), $num($s['staff']).' staff'],
        ];
        $tileRows = '';
        foreach (array_chunk($tiles, 4) as $row) {
            $tileRows .= '<tr>';
            foreach ($row as [$label, $value, $sub]) {
                $tileRows .= '<td class="tile"><div class="tl">'.$e($label).'</div><div class="tv">'.$e($value).'</div><div class="ts">'.$e($sub).'</div></td>';
            }
            $tileRows .= '</tr>';
        }

        // Monthly attendance rate as small bars (40 px = 100%).
        $bars = $rates = $unexplained = $heads = '';
        foreach ($s['months'] as $m) {
            $heads .= '<th>'.$e($m['month']).'</th>';
            $height = $m['rate'] === null ? 0 : max(1, (int) round($m['rate'] * 0.4));
            $bars .= '<td class="bar">'.($m['rate'] === null ? '' : '<div style="height:'.$height.'px"></div>').'</td>';
            $rates .= '<td>'.($m['future'] || $m['rate'] === null ? '—' : $e(number_format($m['rate'], 2).'%')).'</td>';
            $unexplained .= '<td>'.($m['future'] ? '—' : $num($m['unexplained'])).'</td>';
        }

        $unitRows = '';
        foreach ($s['units'] as $u) {
            $unitRows .= '<tr><td>'.$e($u['unit']).'</td><td class="r">'.$num($u['staff']).'</td><td class="r">'.$pct($u['rate']).'</td><td class="r">'.$num($u['unexplained']).'</td></tr>';
        }
        $unitRows = $unitRows ?: '<tr><td colspan="4" class="muted">No working days in this period.</td></tr>';
        $more = $s['unit_count'] > count($s['units']) ? '<div class="muted">'.$num(count($s['units'])).' of '.$num($s['unit_count']).' units shown.</div>' : '';

        $peopleRows = '';
        foreach ($s['people'] as $p) {
            $peopleRows .= '<tr><td>'.$e($p['name']).'<br><span class="muted">'.$e($p['unit']).'</span></td><td class="r">'.$num($p['unexplained']).'</td><td class="r">'.$pct($p['rate']).'</td></tr>';
        }
        $peopleRows = $peopleRows ?: '<tr><td colspan="3" class="muted">Nobody has unexplained absent days.</td></tr>';

        $reasons = collect($s['explained_by_reason'])->map(fn ($r) => $e($r['label']).': '.$num($r['days']))->implode(' · ') ?: 'None.';
        $pending = $t['pending_reason'] ? ' '.$num($t['pending_reason']).' of the unexplained days have a reason waiting for a decision.' : '';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
@page { margin: 14mm 13mm 12mm 13mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 8.6pt; color: #1d2a36; }
.band { border-bottom: 2.5px solid #1f5f8b; padding-bottom: 6px; margin-bottom: 8px; }
.logo { float: left; width: 46px; height: 46px; margin: 0 10px 0 0; }
.org { font-size: 7.6pt; letter-spacing: 0.6px; color: #1f5f8b; font-weight: bold; }
h1 { font-size: 15pt; margin: 3px 0 2px; }
.sub { font-size: 8.6pt; color: #4b5a68; }
.to { float: right; text-align: right; font-size: 7.8pt; color: #4b5a68; }
h2 { font-size: 9.6pt; margin: 10px 0 4px; color: #1f5f8b; border-bottom: 1px solid #d5dee6; padding-bottom: 2px; }
table { border-collapse: collapse; width: 100%; }
.tiles td.tile { width: 25%; border: 1px solid #d5dee6; padding: 5px 6px; vertical-align: top; }
.tl { font-size: 7.2pt; color: #4b5a68; }
.tv { font-size: 14pt; font-weight: bold; margin-top: 1px; }
.ts { font-size: 6.8pt; color: #6b7a88; }
.months th, .months td { text-align: center; font-size: 7.6pt; padding: 1px 0; }
.months td.bar { height: 42px; vertical-align: bottom; }
.months td.bar div { width: 16px; margin: 0 auto; background: #1f5f8b; }
.months .lbl { text-align: left; color: #4b5a68; width: 80px; }
.list th { text-align: left; font-size: 7.4pt; color: #4b5a68; border-bottom: 1px solid #d5dee6; padding: 2px 3px; }
.list td { padding: 2px 3px; border-bottom: 1px solid #eef2f5; font-size: 8pt; vertical-align: top; }
.r { text-align: right; }
.muted { color: #6b7a88; font-size: 7.2pt; }
.cols td.col { width: 50%; vertical-align: top; padding: 0 6px 0 0; }
.cols td.col + td.col { padding: 0 0 0 6px; }
.notes { margin-top: 10px; font-size: 6.9pt; color: #4b5a68; border-top: 1px solid #d5dee6; padding-top: 4px; }
.foot { position: fixed; bottom: -4mm; left: 0; right: 0; font-size: 6.8pt; color: #6b7a88; }
</style></head><body>
<div class="band">
  <div class="to">For the Director / Permanent Secretary<br>Prepared by '.$e($s['prepared_by']).'<br>'.$e($s['generated_at']).'</div>
  <img class="logo" src="'.self::logo().'" alt="SIG TIME"><div class="org">SOLOMON ISLANDS GOVERNMENT · SIG TIME</div>
  <h1>Attendance summary '.$e($s['year']).'</h1>
  <div class="sub">'.$e($s['organisation']).' · '.$e($period).' · '.$num($s['staff']).' staff</div>
</div>
<table class="tiles">'.$tileRows.'</table>
<h2>Attendance rate by month</h2>
<table class="months"><tr><th class="lbl"></th>'.$heads.'</tr>
<tr><td class="lbl"></td>'.$bars.'</tr>
<tr><td class="lbl">Attendance</td>'.$rates.'</tr>
<tr><td class="lbl">Unexplained days</td>'.$unexplained.'</tr></table>
<table class="cols"><tr>
<td class="col"><h2>Units: most unexplained absent days</h2>
<table class="list"><tr><th>Unit</th><th class="r">Staff</th><th class="r">Attendance</th><th class="r">Unexpl.</th></tr>'.$unitRows.'</table>'.$more.'</td>
<td class="col"><h2>Staff: most unexplained absent days</h2>
<table class="list"><tr><th>Name and unit</th><th class="r">Days</th><th class="r">Attendance</th></tr>'.$peopleRows.'</table></td>
</tr></table>
<h2>Explained absences by reason</h2>
<div>'.$reasons.'</div><div class="muted">'.$e(trim($pending)).'</div>
<div class="notes"><b>How to read this page.</b> Days due: working days in each person\'s schedule, public holidays excluded, from the day the person was added to the system.
Attendance rate: days with a clock-in, divided by days due less approved leave and duty days. Explained absence: no clock-in,
with an absence reason (for example a doctor\'s report) accepted by a supervisor or HR. Unexplained absence: no clock-in,
no leave and no accepted reason. It includes forgotten clock-ins, so it shows where to follow up and is not proof of absence.
Hours are paired clock-in and clock-out times, in hours and minutes. Worked on public holidays or days off: '.$num($t['worked_days_off']).' days (not counted as days due).</div>
<div class="foot">SIG TIME · attendance summary '.$e($s['year']).' · '.$e($s['organisation']).' · pilot data</div>
</body></html>';
    }
}
