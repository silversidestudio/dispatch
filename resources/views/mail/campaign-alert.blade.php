<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background-color:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#20252b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f3f4f6;"><tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #dce1e5;">
<tr><td style="background-color:{{ $primary }};height:5px;font-size:1px;line-height:5px;">&nbsp;</td></tr>
<tr><td style="padding:24px 28px 12px;">
@if($logo)<img src="{{ $logo }}" alt="{{ $organisationName }}" width="140" style="display:block;max-width:140px;height:auto;border:0;margin-bottom:12px;">@endif
<p style="margin:0;font-size:13px;color:#59636d;">{{ $organisationName }}</p>
<h1 style="margin:10px 0 0;font-size:23px;line-height:1.3;color:#20252b;">{{ $subject }}</h1>
</td></tr>
<tr><td style="padding:8px 28px 24px;">
@foreach($paragraphs as $paragraph)<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">{!! nl2br(e($paragraph)) !!}</p>@endforeach
@if($action)<table role="presentation" cellpadding="0" cellspacing="0"><tr><td style="background-color:{{ $button }};border-radius:5px;"><a href="{{ $action }}" style="display:inline-block;padding:12px 18px;color:{{ $buttonText }};font-weight:bold;text-decoration:none;font-size:14px;">Review in {{ config('app.name') }}</a></td></tr></table>@endif
</td></tr>
<tr><td style="border-top:1px solid #dce1e5;padding:16px 28px;font-size:12px;line-height:1.5;color:#59636d;">{{ $footer ?: config('app.name').' · System notification' }}</td></tr>
</table></td></tr></table>
</body></html>
