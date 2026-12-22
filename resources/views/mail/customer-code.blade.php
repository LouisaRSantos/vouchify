<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
</head>
@php $font = "font-family:Arial,Helvetica,sans-serif;"; @endphp
<body style="margin:0;padding:0;background:#f4efe9;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background:#f4efe9;">
<tr><td align="center" style="padding:24px 12px;">
<table width="600" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;max-width:600px;background:#ffffff;border-radius:18px;overflow:hidden;{{ $font }}color:#2b1a0d;">

<tr><td bgcolor="#ff9a00" align="center" style="background:#ff9a00;padding:22px 28px;{{ $font }}font-size:22px;font-weight:800;letter-spacing:-.3px;">Vouchify</td></tr>

<tr><td align="center" style="padding:28px 28px 8px;{{ $font }}">
    <h1 style="font-size:28px;line-height:1.15;margin:0 0 12px;letter-spacing:-.3px;">Set up your account</h1>
    <p style="font-size:16px;line-height:1.5;color:#4a372a;margin:0 0 18px;">Enter this code on the Vouchify page to choose your password.</p>
    <table cellpadding="0" cellspacing="0" role="presentation" width="100%" style="background:#2b1a0d;border-radius:14px;"><tr><td align="center" style="padding:18px 16px;">
        <div style="font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#cbbbad;">Your code</div>
        <div style="font-family:'Courier New',monospace;font-size:40px;font-weight:700;letter-spacing:8px;color:#ff9a00;margin-top:4px;">{{ $code }}</div>
    </td></tr></table>
    <p style="font-size:13px;line-height:1.5;color:#6f5d50;margin:18px 0 0;">The code works for <b style="color:#2b1a0d;">{{ $minutes }} {{ $minutes === 1 ? 'minute' : 'minutes' }}</b>.</p>
</td></tr>

<tr><td align="center" style="border-top:1px solid #f1ebe4;margin-top:18px;padding:16px 28px 20px;font-size:12px;line-height:1.6;color:#8a776a;{{ $font }}">
    Did not ask for this? Ignore this email; nothing changes on your account. Never share this code with anyone.
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
