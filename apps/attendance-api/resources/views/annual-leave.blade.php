<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Annual leave certificate and approval letter</title>
<style>
@page { margin: 155pt 47pt 58pt; }
body { font: 10pt/1.45 "DejaVu Sans", sans-serif; color: #1e3042; margin: 0; overflow-wrap: anywhere; }
header, footer { position: fixed; left: 0; right: 0; font-size: 8.5pt; }
header { top: -123pt; border-bottom: 1.5pt solid #b29648; height: 99pt; }
header img { height: 58pt; width: auto; vertical-align: middle; }
/* Account for the transparent border around the coat of arms. */
header img.arms { height: 63pt; margin-left: -14pt; }
/* Never float inside header or footer: dompdf then narrows every line of the page body. */
header div { position: absolute; top: 0; right: 0; text-align: center; width: 62%; }
footer span.ref { position: absolute; top: 7pt; right: 0; }
footer { bottom: -35pt; border-top: .6pt solid #bdcad7; padding-top: 7pt; color: #475f77; }
.right { float: right; }
.center { text-align: center; }
.test { color: #9d301c; font-weight: bold; }
h1, h2, strong { color: #103d6e; }
h1 { font-size: 16pt; margin: 4pt 0; }
h2 { font-size: 12pt; text-decoration: underline; }
p { margin: 10pt 0; }
table { width: 100%; border-collapse: collapse; table-layout: fixed; word-wrap: break-word; }
td { border-bottom: .5pt solid #d7dfe7; padding: 5pt 7pt; vertical-align: top; }
td:first-child { width: 36%; color: #455969; }
.sign { margin-top: 36pt; padding: 16pt; background: #f0f5fa; }
.letter { page-break-before: always; font-size: 9pt; }
.letter td { padding: 2pt 6pt; }
.letter td:first-child { width: 51%; }
</style>
</head>
<body>
<header>
<div><strong>{{ $ministry }}</strong><br>
@if($moft) P.O. Box 26<br>Honiara<br>Solomon Islands<br>Telephone 677 28791 &nbsp; | &nbsp; Facsimile 677 27855
@else Solomon Islands Government @endif</div>
<img src="{{ $logo }}" alt="SIG Workforce"><img class="arms" src="{{ $coatOfArms }}" alt="Solomon Islands coat of arms"><br>Solomon Islands Government
</header>
<footer>
<span class="ref">{{ $reference }}</span>
@if($test)<span class="test">LOCAL TEST &nbsp; · &nbsp; </span>@endif SIG Workforce &nbsp; / &nbsp; Annual leave
</footer>
<div class="center">SOLOMON ISLANDS
<h1>ANNUAL LEAVE CERTIFICATE</h1>
(G.O. J203.6)</div>
<p style="margin-top:28pt">This certifies that <strong>{{ $name }}</strong> has been granted
<strong>{{ $days }} working {{ $days == 1 ? 'day' : 'days' }}</strong> of annual leave with effect from <strong>{{ $start }}</strong>.</p>
<table>
<tr><td>Grade / appointment</td><td>{{ $appointment }}</td></tr>
<tr><td>Division</td><td>{{ $division ?? 'Not recorded' }}</td></tr>
<tr><td>Travel time as submitted</td><td>{{ $form['travel_time'] ?? '—' }}</td></tr>
<tr><td>Leaving from</td><td>{{ $form['departure_place'] ?? $form['station'] ?? '—' }}</td></tr>
<tr><td>Destination</td><td>{{ $form['destination'] ?? '—' }}</td></tr>
<tr><td>Departure date</td><td>{{ $departure }}</td></tr>
<tr><td>Leave expires</td><td><strong>{{ $expires }}</strong></td></tr>
@if(!empty($form['station']))<tr><td>Duty station</td><td>{{ $form['station'] }}</td></tr>@endif
<tr><td>Resume duty</td><td><strong>{{ $resume }}</strong></td></tr>
</table>
<div class="center sign">
<strong>{{ $approval }}</strong><br>Officer granting leave<br>
@if($approval !== $final) Final check by {{ $final }}<br>@endif
Electronically completed on {{ $issued }}<br>{{ $ministry }}
</div>
<div class="letter">
<div class="right">Ref. {{ $reference }}<br>{{ $issued }}</div>
<strong>{{ $name }}</strong><br>
@if($division){{ $division }}<br>@endif
{{ $ministry }}<br>@if($moft) P.O. Box 26, Honiara @endif
<p>Dear {{ $name }},</p>
<h2>{{ $year }} ANNUAL LEAVE CERTIFICATE</h2>
<p>Your responsible officers have approved {{ $days }} working {{ $days == 1 ? 'day' : 'days' }} of annual leave from <strong>{{ $start }}</strong>.</p>
<p>Leave calculation as submitted (days) for {{ $form['years'] ?? $year }}</p>
<table>
@foreach(['entitlement'=>'Leave entitlement', 'applied'=>'Days applied for', 'deferred'=>'Plus deferred leave', 'travel_time'=>'Plus travelling time', 'recuperation'=>'Leave recuperation', 'earned'=>'Total leave earned', 'debits'=>'Less leave debits', 'due'=>'Total leave due'] as $key => $label)
<tr><td>{{ $label }}</td><td>{{ $form[$key] ?? '—' }}</td></tr>
@endforeach
</table>
<p>Your leave expires on <strong>{{ $expires }}</strong>.<br>
@if(isset($form['resume_date']))You should resume duty on <strong>{{ $resume }}</strong>.
@else Please confirm your return date with your supervisor. @endif</p>
<p>For travel arrangements, contact the Corporate Services Division. Please refer to G.O. J203 on late return from leave.</p>
<p>Yours sincerely,</p>
<strong>{{ $final }}</strong><br>Final workflow officer · {{ $issued }}<br>{{ $ministry }}
<p>@if($division)Cc &nbsp; Director, {{ $division }}<br>@endif Cc &nbsp; CAO, Corporate Services Division</p>
</div>
</body>
</html>
