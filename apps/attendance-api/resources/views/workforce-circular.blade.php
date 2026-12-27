<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $notice->title }}</title>
<style>
@page { margin: 54pt; }
body { font: 11pt/1.65 "DejaVu Sans", sans-serif; color: #18324d; word-wrap: break-word; }
header { color: #0055a3; border-bottom: 2pt solid #016ccb; padding-bottom: 12pt; }
img { vertical-align: middle; margin-right: 12pt; width: 48pt; }
h1 { font-size: 17pt; line-height: 1.35; }
small { color: #526b84; }
</style></head><body>
<header><img src="{{ $logo }}" alt="SIG">Solomon Islands Government · Public Service Circular</header>
@if(app()->environment('local', 'testing'))<strong>LOCAL TEST</strong><br>@endif
<small>{{ $notice->reference }} · {{ $notice->starts_on }} · {{ $audience }}</small>
<h1>{{ $notice->title }}</h1>
{!! nl2br(e($notice->body)) !!}
</body></html>
