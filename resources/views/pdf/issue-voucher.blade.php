{{-- ISSUE VOUCHER (board 2026-12-17): $v = PurchaseAdvance, $from = Head Office branch. Laid out like the vouchers the vendors give us. --}}
@php
    use App\Models\PurchaseAdvance;
    use App\Models\PurchaseAdvancePayment;

    $logoFile = public_path('images/logo-pdf.png');
    $logo = is_file($logoFile) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoFile)) : null;
    $to = $v->vendor;
    $gst = strtoupper(trim((string) $to?->gst_no));
    $tn = 'Tamil Nadu';
    $state = $to?->state ?: (str_starts_with($gst, '33') ? $tn : '—');
    $pan = strtoupper((string) $to?->pan) ?: (strlen($gst) === 15 ? substr($gst, 2, 10) : '—');
    $date = $v->voucher_date?->format('d/m/Y');
    $money = fn ($n) => '₹' . \App\Support\Money::group((float) $n);
    $pieces = $v->unit === 'pcs' ? (float) $v->quantity : 0.0;
    $grams = $v->unit === 'pcs' ? $pieces * (float) $v->catalogProduct?->default_weight : (float) $v->quantity;
    $wt = fn ($n) => number_format((float) $n, 3, '.', '');
    $qty = rtrim(rtrim(number_format($pieces, 4, '.', ''), '0'), '.') ?: '0';
    $hsn = $v->catalogProduct?->hsn_code ?: (['gold' => '71082000', 'silver' => '71189000'][$v->material] ?? '');
    $numbers = [$qty, $wt($grams), $wt(0), $wt($grams), $wt(0), $wt(0), $wt(0)];
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $v->voucher_no }}</title>
    <style>
        @page { margin: 8mm 9mm; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { margin: 0; font-size: 8px; color: #111; line-height: 1.25; }
        table { border-collapse: collapse; width: 100%; }
        .b { font-weight: bold; }
        .c { text-align: center; }
        .r { text-align: right; }
        .box, .box > tbody > tr > td, .items th, .items td { border: 0.7px solid #222; }
        .box > tbody > tr > td { padding: 2px 4px; vertical-align: top; }
        .kv td { padding: 0.5px 0; vertical-align: top; border: 0; }
        .items { margin-top: -0.7px; }
        .items th { padding: 2px; font-size: 7.5px; }
        .items td { padding: 2px 3px; height: 10px; }
        .void { position: absolute; top: 45mm; left: 0; width: 100%; text-align: center; font-size: 60px; font-weight: bold; color: #dc2626; opacity: 0.2; transform: rotate(-18deg); }
    </style>
</head>
<body>
    @if ($v->status === PurchaseAdvance::STATUS_CANCELLED)
        <div class="void">CANCELLED</div>
    @endif

    <table style="margin-bottom:4px"><tr>
        <td class="b" style="vertical-align:bottom;font-size:8.5px">
            <div style="font-size:12px">{{ $from->name }}</div>
            <div>{{ implode(', ', array_filter([$from->address, trim($from->city . ($from->pincode ? ' - ' . $from->pincode : ''))])) }}</div>
            <div>Phone: {{ $from->phone }}</div>
            <div>State: {{ $tn }}</div>
            <div>State Code: {{ substr((string) $from->gst_no, 0, 2) }}</div>
            <div>GSTIN: {{ $from->gst_no }}</div>
        </td>
        <td class="r" style="width:30mm;vertical-align:middle">@if ($logo)<img src="{{ $logo }}" style="width:21mm;height:21mm" alt="">@endif</td>
    </tr></table>

    <table class="box">
        <tr><td class="b" style="width:50%">DETAILS OF CONSIGNEE</td><td class="b">VOUCHER DETAILS</td></tr>
        <tr>
            <td><table class="kv">
                @foreach (['Consignee' => $to?->name, 'Address' => $to?->address ?: '—', 'City' => $to?->city ?: '—', 'State' => $state, 'Phone' => $to?->phone ?: '—', 'PAN' => $pan, 'GSTIN' => $gst ?: '—'] as $k => $x)
                    <tr><td style="width:17mm">{{ $k }}</td><td class="b">{{ $x }}</td></tr>
                @endforeach
            </table></td>
            <td><table class="kv">
                @foreach (['Voucher No' => $v->voucher_no, 'Ref No' => $v->purchase?->ref_no ?: $v->voucher_no, 'Voucher Date' => $date, 'Place of supply' => $state, 'Receipt Type' => 'ISSUE VOUCHER', 'State' => $tn, 'Expected delivery' => $v->expected_on?->format('d/m/Y') ?: '—'] as $k => $x)
                    <tr><td style="width:28mm">{{ $k }}</td><td class="b">{{ $x }}</td></tr>
                @endforeach
            </table></td>
        </tr>
        <tr><td colspan="2" class="c b">ISSUE VOUCHER</td></tr>
        <tr><td colspan="2" class="c">ADVANCE PAYMENT (NOT AS SUPPLY)</td></tr>
        <tr><td colspan="2" class="c">ORIGINAL</td></tr>
    </table>

    <table class="items">
        <thead><tr>
            <th style="width:8mm">S.No</th><th>Description</th><th style="width:19mm">Barcode.No</th><th style="width:17mm">HSN/SAC</th><th style="width:10mm">Qty</th>
            <th style="width:18mm">Gr.Wt(g)</th><th style="width:15mm">St.Wt(g)</th><th style="width:18mm">N.Wt(g)</th><th style="width:17mm">Wastage(g)</th><th style="width:13mm">D.Cts</th><th style="width:17mm">Pure.Wt(g)</th>
        </tr></thead>
        <tbody>
            <tr>
                <td class="c">1</td>
                <td>{{ $v->job_title }}{{ $v->purity ? ' (' . $v->purity . ')' : '' }}</td>
                <td></td>
                <td class="c">{{ $hsn }}</td>
                @foreach ($numbers as $n)<td class="r">{{ $n }}</td>@endforeach
            </tr>
            @for ($i = 0; $i < 3; $i++)
                <tr>@for ($c = 0; $c < 11; $c++)<td></td>@endfor</tr>
            @endfor
            <tr class="b"><td colspan="2">TOTAL</td><td></td><td></td>@foreach ($numbers as $n)<td class="r">{{ $n }}</td>@endforeach</tr>
            <tr><td colspan="11">
                Rate <b>{{ $money($v->rate) }}</b> &nbsp;·&nbsp; Net total <b>{{ $money($v->net_total) }}</b> &nbsp;·&nbsp; Advance paid <b>{{ $money($v->paid_amount) }}</b> &nbsp;·&nbsp; Balance <b>{{ $money($v->balance()) }}</b>
                @if ($v->refunded_amount !== null) &nbsp;·&nbsp; Returned by the vendor <b>{{ $money($v->refunded_amount) }}</b>@endif
                <br>{{ $v->payments->map(fn ($p) => $p->paid_on?->format('d/m/Y') . ' ' . (PurchaseAdvancePayment::MODES[$p->mode] ?? $p->mode) . ($p->materialLabel() ? ' (' . $p->materialLabel() . ')' : '') . ($p->reference_no ? ' ' . $p->reference_no : '') . ' ' . $money($p->amount))->implode('; ') }}
            </td></tr>
            <tr><td colspan="11">Remarks: {{ $v->notes }}</td></tr>
        </tbody>
    </table>
    <table class="box" style="margin-top:-0.7px"><tr>
        <td style="width:50%;height:15mm;vertical-align:bottom" class="b">Signature of Consignee</td>
        <td style="vertical-align:bottom" class="b r"><div style="margin-bottom:9mm">For {{ $from->name }}</div>Authorized Signatory</td>
    </tr></table>
</body>
</html>
