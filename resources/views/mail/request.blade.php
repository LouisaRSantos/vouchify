<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
</head>
@php
    $bg = ['received' => '#ff9a00', 'returned' => '#ff9a00', 'rejected' => '#ff8391', 'voucher' => '#2b1a0d', 'photo' => '#ff9a00'][$kind];
    $again = $kind === 'returned' && ($d['old'] ?? false); // from the Google Form: it stays closed
    $dup = $again && ($d['dup'] ?? false); // and this one must not be filed again
    $title = ['received' => 'Request received', 'returned' => $dup ? 'Already filed' : ($again ? 'Please file it again' : 'Needs a quick fix'), 'rejected' => 'Request rejected', 'voucher' => 'Voucher ready', 'photo' => 'We need a photo'][$kind];
    $font = "font-family:Arial,Helvetica,sans-serif;";
@endphp
<body style="margin:0;padding:0;background:#f4efe9;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background:#f4efe9;">
<tr><td align="center" style="padding:24px 12px;">
<table width="600" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;max-width:600px;background:#ffffff;border-radius:18px;overflow:hidden;{{ $font }}color:#2b1a0d;">

<tr><td bgcolor="{{ $bg }}" style="background:{{ $bg }};line-height:0;font-size:0;">
    <img src="{{ $message->embed($hero) }}" width="600" alt="Bounty Eggs" style="display:block;width:100%;max-width:600px;height:auto;border:0;">
</td></tr>

<tr><td align="center" style="padding:26px 28px 8px;{{ $font }}">
@if ($kind === 'voucher')
    <div style="font-size:48px;line-height:1;font-weight:800;letter-spacing:-1px;">&#8369;{{ number_format((float) $d['amount'], 2) }}</div>
    <div style="font-size:12px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ff9a00;margin:8px 0 18px;">Voucher ready</div>
    <table cellpadding="0" cellspacing="0" role="presentation" width="100%" style="background:#2b1a0d;border-radius:14px;"><tr><td align="center" style="padding:18px 16px;">
        <div style="font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#cbbbad;">Your code</div>
        <div style="font-family:'Courier New',monospace;font-size:36px;font-weight:700;letter-spacing:5px;color:#ff9a00;margin-top:4px;">{{ $d['code'] }}</div>
    </td></tr></table>
    <p style="font-size:15px;line-height:1.5;color:#4a372a;margin:16px 0 8px;">Enter it at checkout. <b style="color:#2b1a0d;">One use, your account only.</b></p>
@else
    <h1 style="font-size:30px;line-height:1.15;margin:0 0 10px;letter-spacing:-.3px;">{{ $title }}</h1>
    @if ($kind === 'received')
        <p style="font-size:16px;line-height:1.5;color:#4a372a;margin:0 0 6px;">We're checking your claim. We'll email you the result.</p>
    @elseif ($kind === 'photo')
        <p style="font-size:16px;line-height:1.5;color:#4a372a;margin:0 0 16px;">Please add a photo of the eggs and your signed delivery receipt, so we can check your claim.</p>
        <p style="margin:0 0 14px;"><a href="{{ url('/my-requests/'.($d['id'] ?? '')) }}" style="display:inline-block;background:#ff9a00;color:#2b1a0d;font-weight:700;font-size:16px;text-decoration:none;border-radius:999px;padding:12px 26px;">Add a photo</a></p>
        <p style="font-size:14px;color:#4a372a;margin:0 0 6px;">Or <b style="color:#2b1a0d;">reply to this email</b> with it.</p>
    @else
        <table cellpadding="0" cellspacing="0" role="presentation" width="100%" style="margin:6px 0 14px;"><tr>
            <td style="background:{{ $kind === 'rejected' ? '#ffecee' : '#fff4e0' }};border-left:5px solid {{ $kind === 'rejected' ? '#ff8391' : '#ff9a00' }};border-radius:8px;padding:14px 16px;text-align:left;{{ $font }}">
                <div style="font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#6f5d50;margin-bottom:4px;">{{ $kind === 'rejected' ? 'Reason' : 'From our team' }}</div>
                <div style="font-size:16px;line-height:1.45;">{!! nl2br(e($d['note'])) !!}</div>
            </td></tr></table>
        <p style="font-size:14px;color:#4a372a;margin:0 0 6px;">
            @if ($dup) This delivery was already filed, so this request is closed. <b style="color:#2b1a0d;">Reply to this email</b> if that is wrong.
            @elseif ($again) This request is closed. <b style="color:#2b1a0d;">Please file it again</b> @if ($d['form'] ?? null) with <a href="{{ $d['form'] }}" style="color:#2b1a0d;">the claim form</a>. @else with the same claim form. @endif
            @elseif ($kind === 'returned') Open your request and press <b style="color:#2b1a0d;">Fix and resend</b>.
            @else Think this is a mistake? <b style="color:#2b1a0d;">Reply to this email.</b> @endif
        </p>
        @if ($kind === 'returned' && ! $again)
            <p style="margin:14px 0 6px;"><a href="{{ url('/my-requests/'.($d['id'] ?? '')) }}" style="display:inline-block;background:#ff9a00;color:#2b1a0d;font-weight:700;font-size:16px;text-decoration:none;border-radius:999px;padding:12px 26px;">Open my request</a></p>
        @endif
    @endif
@endif
</td></tr>

<tr><td align="center" style="padding:10px 28px 22px;{{ $font }}">
    <span style="display:inline-block;background:#fff4e0;border:1px solid #ffd9a0;border-radius:999px;padding:6px 14px;font-family:'Courier New',monospace;font-size:13px;font-weight:700;">{{ $d['ticket'] }}</span>
</td></tr>

<tr><td align="center" style="border-top:1px solid #f1ebe4;padding:14px 28px 20px;font-size:12px;line-height:1.6;color:#8a776a;{{ $font }}">
    @if ($kind === 'received') {{ $d['pcs'] }} pcs &middot; {{ $d['issue'] }} &middot; DR {{ $d['dr'] }}<br>Questions? Reply to this email.
    @else DR {{ $d['dr'] }} @endif
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
