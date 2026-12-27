<!doctype html>
<html lang="en"><body style="margin:0;background:#f0f5fb;color:#162f49;font:15px/1.55 'Segoe UI',Arial,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:24px 10px">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:590px;background:white;border-top:5px solid #016ccb;border-radius:8px">
<tr><td style="padding:22px 28px;border-bottom:1px solid #dae5ef">
<table role="presentation" cellspacing="0" cellpadding="0"><tr>
<td><img src="{{ $logo ?? 'cid:sig-workforce' }}"  width="56" height="56" alt="SIG"></td>
<td style="padding-left:14px;font-size:19px;color:#004e95"><strong>SIG Workforce</strong><br>
<span style="font-size:13px;color:#526b84">Solomon Islands Government</span></td>
</tr></table></td></tr>
<tr><td style="padding:24px 28px">
@if($test)<strong style="font-size:12px;color:#915309">TEST NOTIFICATION</strong>@endif
<h1 style="font-size:21px;line-height:1.3;margin:6px 0 18px">{{ $title }}</h1>
@if($body)<p style="white-space:pre-wrap">{{ $body }}</p>@endif
@if($details)
<table width="100%" cellspacing="0" cellpadding="0" style="font-size:14px;background:#f3f8fd">
@foreach($details as $label => $value)
<tr><th align="left" style="padding:8px 12px;color:#365879">{{ $label }}</th><td style="padding:8px 12px">{{ $value }}</td></tr>
@endforeach
</table>
@endif
<table role="presentation" cellspacing="0" cellpadding="0" style="margin-top:22px"><tr>
<td bgcolor="#016ccb" style="border-radius:5px;padding:11px 20px"><a href="{{ $url }}" style="color:#fff;font-weight:bold;text-decoration:none">{{ $button ?? ($details ? 'Open request' : 'Open SIG Workforce') }}</a></td>
</tr></table>
<p style="color:#526b84;font-size:13px;margin:18px 0 0">Sign in with your Workforce account to see the latest details.</p>
</td></tr></table></td></tr></table></body></html>
