<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f4f5;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #e4e4e7;border-radius:12px;">
        <tr><td style="padding:32px 28px;">
          <p style="margin:0 0 8px;color:#71717a;font-size:14px;">{{ $organisationName }}</p>
          <h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;">Confirm your subscription</h1>
          <p style="font-size:16px;line-height:1.6;">You asked to subscribe to <strong>{{ $listName }}</strong> from <strong>{{ $organisationName }}</strong>.</p>
          <p style="font-size:16px;line-height:1.6;">If you confirm, the email address and any name you provided will be added to {{ $organisationName }}’s contact records for this list and used to send you emails about it.</p>
          @if (!empty($privacyPolicyUrl))
            <p style="font-size:14px;line-height:1.6;"><a href="{{ $privacyPolicyUrl }}" style="color:#6d28d9;">Read {{ $organisationName }}’s privacy notice</a>.</p>
          @endif
          <p style="margin:28px 0;">
            <a href="{{ $confirmationUrl }}" style="display:inline-block;background:#6d28d9;color:#ffffff;text-decoration:none;font-size:16px;font-weight:bold;padding:14px 22px;border-radius:7px;">Confirm subscription</a>
          </p>
          <p style="color:#71717a;font-size:13px;line-height:1.6;">If you didn’t ask to join this list, you can ignore this message. This link expires in 48 hours.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
