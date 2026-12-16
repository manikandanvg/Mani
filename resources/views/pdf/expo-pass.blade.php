{{-- Premium Pass: one 320 × 600 px (240 × 450 pt) ticket, made to be shown on a phone. --}}
@php
    $same = $expo->starts_at->isSameDay($expo->ends_at);
    $dates = $same ? $expo->starts_at->format('d M Y') : $expo->starts_at->format('d M') . ' – ' . $expo->ends_at->format('d M Y');
    $fullDay = $expo->starts_at->format('H:i') === '00:00' && $expo->ends_at->format('H:i') === '23:59';
    $address = implode(', ', array_filter([trim((string) $expo->address) !== trim((string) $expo->venue) ? $expo->address : null, $expo->city]));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: "DejaVu Sans", sans-serif; color: #fff; }
    .abs { position: absolute; }
    .center { text-align: center; }
    .gold { color: #e9c46a; }
    .k { font-size: 6.5px; letter-spacing: 1.2px; color: #e9c46a; }
    .v { font-size: 10px; font-weight: bold; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 0; }
</style>
</head>
<body>
    <div class="abs" style="left:0;top:0;width:320px;height:600px;background:#4a0b14"></div>
    <div class="abs" style="left:0;top:0;width:320px;height:128px;background:#7d1522"></div>
    <div class="abs" style="left:0;top:128px;width:320px;height:3px;background:#e9c46a"></div>
    <div class="abs" style="left:10px;top:10px;width:300px;height:580px;border:1px solid #c9973f;border-radius:14px"></div>

    <div class="abs center" style="left:20px;top:22px;width:280px"><img src="{{ $logo }}" style="width:50px;height:50px"></div>
    <div class="abs center gold" style="left:20px;top:78px;width:280px;font-size:21px;font-weight:bold;letter-spacing:4px">PREMIUM PASS</div>
    <div class="abs center" style="left:20px;top:107px;width:280px;font-size:7px;letter-spacing:2.5px">LORD JEWELLER · EXPO MELA</div>

    <div class="abs center" style="left:24px;top:142px;width:272px;font-size:{{ mb_strlen($expo->name) > 32 ? 12 : 16 }}px;font-weight:bold;line-height:1.15">{{ mb_strtoupper($expo->name) }}</div>
    <div class="abs" style="left:28px;top:188px;width:264px">
        <table><tr>
            <td style="width:50%"><div class="k">DATE</div><div class="v">{{ $dates }}</div></td>
            <td style="width:50%"><div class="k">TIME</div><div class="v">{{ $fullDay ? 'Full day' : $expo->starts_at->format('h:i A') . ' – ' . $expo->ends_at->format('h:i A') }}</div></td>
        </tr></table>
        <div class="k" style="margin-top:8px">VENUE</div>
        <div class="v">{{ \Illuminate\Support\Str::limit($expo->venue, 70) }}</div>
        <div style="font-size:8.5px;line-height:1.35">{{ \Illuminate\Support\Str::limit($address, 130) }}</div>
    </div>

    {{-- the perforation between the event and its holder --}}
    <div class="abs" style="left:0;top:290px;width:16px;height:16px;border-radius:8px;background:#fff;margin-left:-8px"></div>
    <div class="abs" style="left:312px;top:290px;width:16px;height:16px;border-radius:8px;background:#fff"></div>
    <div class="abs" style="left:18px;top:297px;width:284px;border-top:1.5px dashed #c9973f"></div>

    <div class="abs center" style="left:24px;top:310px;width:272px;font-size:{{ mb_strlen($member->name) > 24 ? 12 : 16 }}px;font-weight:bold">{{ $member->name }}</div>
    <div class="abs" style="left:28px;top:336px;width:264px">
        <table><tr>
            <td style="width:50%"><div class="k">USER ID</div><div class="v">{{ $member->member_code }}</div></td>
            <td style="width:50%"><div class="k">PHONE</div><div class="v">{{ $member->phone ?: '—' }}</div></td>
        </tr></table>
    </div>

    <div class="abs center" style="left:81px;top:374px;width:158px;height:158px;background:#fff;border:3px solid #e9c46a;border-radius:10px"></div>
    <img class="abs" src="{{ $qr }}" style="left:86px;top:379px;width:154px;height:154px">
    <div class="abs center gold" style="left:20px;top:549px;width:280px;font-size:10px;font-weight:bold;letter-spacing:1px">{{ $pass->pass_no }}</div>
    <div class="abs center" style="left:20px;top:566px;width:280px;font-size:7px">{{ \Illuminate\Support\Str::limit((string) $branch?->name, 60) }} · ADMITS ONE</div>
</body>
</html>
