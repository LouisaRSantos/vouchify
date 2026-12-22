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
    <h1 style="font-size:28px;line-height:1.15;margin:0 0 12px;letter-spacing:-.3px;">{{ $hasPassword ? 'Set a new password' : 'Welcome, '.$name }}</h1>
    <p style="font-size:16px;line-height:1.5;color:#4a372a;margin:0 0 20px;">
        @if ($hasPassword)
            An admin sent you a link to set a new password for Vouchify.
        @else
            You have been invited to Vouchify as <b style="color:#2b1a0d;">{{ $role }}</b>. Choose a password to get started.
        @endif
    </p>
    <a href="{{ $link }}" style="display:inline-block;background:#ff9a00;color:#2b1a0d;text-decoration:none;font-weight:800;font-size:16px;border-radius:12px;padding:14px 28px;">Set your password</a>
    <p style="font-size:13px;line-height:1.5;color:#6f5d50;margin:20px 0 0;">The link works once and expires on <b style="color:#2b1a0d;">{{ $expires }}</b>.</p>
</td></tr>

<tr><td align="center" style="padding:18px 28px 6px;{{ $font }}font-size:12px;line-height:1.6;color:#8a776a;">
    If the button does not open, copy this address into your browser:<br>
    <span style="word-break:break-all;color:#4a372a;">{{ $link }}</span>
</td></tr>

<tr><td align="center" style="border-top:1px solid #f1ebe4;padding:14px 28px 20px;font-size:12px;line-height:1.6;color:#8a776a;{{ $font }}">
    @if ($google) You can also choose <b>Continue with Google</b> on the sign-in page with this email address.<br> @endif
    Did not expect this email? You can ignore it; nothing changes until you set a password.
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
