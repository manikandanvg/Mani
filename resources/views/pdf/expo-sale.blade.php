{{-- Receipt of an expo checkout (A5). --}}
@php $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v); @endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 28px 30px; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; color: #111827; }
    h1 { margin: 0; color: #ab222f; font-size: 15px; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, .grid td { border-bottom: 1px solid #e5e7eb; padding: 5px 4px; text-align: left; vertical-align: top; }
    th { color: #ab222f; }
    .n { text-align: right !important; white-space: nowrap; }
    .b td { font-weight: bold; }
</style>
</head>
<body>
    <table style="margin:0"><tr>
        <td><h1>{{ $sale->expo->name }}</h1>{{ implode(', ', array_filter([$sale->expo->venue, $sale->expo->city])) }}</td>
        <td class="n"><b>{{ $sale->sale_no }}</b><br>{{ $sale->created_at->format('d M Y H:i') }}<br>{{ $sale->invoice ? 'Tax invoice ' . $sale->invoice->invoice_no : '' }}</td>
    </tr></table>
    @if ($sale->cancelled_at)
        <p style="color:#dc2626;font-weight:bold">CANCELLED on {{ $sale->cancelled_at->format('d M Y H:i') }} — {{ $sale->cancel_reason }}</p>
    @endif
    <p><b>{{ $sale->member?->name }}</b> ({{ $sale->member?->member_code }}) · {{ $sale->member?->phone }}<br>{{ $sale->branch?->name }}</p>
    <table class="grid">
        <tr><th>Jewellery</th><th>Store</th><th class="n">Net weight</th><th class="n">Rate</th><th class="n">MC + WC</th><th class="n">GST</th><th class="n">Amount</th></tr>
        @foreach ($sale->lines as $l)
            <tr><td>{{ $l->description }}</td><td>{{ $l->store ?: '—' }}</td><td class="n">{{ (float) $l->net_weight > 0 ? \App\Services\ExpoService::grams((float) $l->net_weight) . ' g' : '—' }}</td><td class="n">{{ $money($l->rate) }}</td><td class="n">{{ $money((float) $l->making + (float) $l->wastage) }}</td><td class="n">{{ $money($l->gst) }}</td><td class="n">{{ $money($l->amount) }}</td></tr>
        @endforeach
        <tr class="b"><td colspan="6">Total</td><td class="n">{{ $money($sale->total) }}</td></tr>
    </table>
    <table class="grid">
        <tr><th>Paid with</th><th class="n">Amount</th></tr>
        @foreach ($sale->paid_with ?? [] as $i)
            <tr><td>{{ $i['label'] }}{{ empty($i['of']) ? '' : ' — ' . $i['of'] }}</td><td class="n">{{ $money($i['amount']) }}</td></tr>
        @endforeach
        @foreach ($sale->payments ?? [] as $p)
            <tr><td>{{ $sale->modeLabel($p['mode']) }} {{ $p['reference'] ?? '' }}</td><td class="n">{{ $money($p['amount']) }}</td></tr>
        @endforeach
        @if (abs($off = round((float) $sale->credit_used + (float) $sale->collected - (float) $sale->total, 2)) >= 0.005 && abs($off) <= 0.5)
            <tr><td>Round off</td><td class="n">{{ ($off < 0 ? '−' : '+') . $money(abs($off)) }}</td></tr>
        @endif
        <tr class="b"><td>Total paid</td><td class="n">{{ $money((float) $sale->credit_used + (float) $sale->collected) }}</td></tr>
    </table>
    @if ((float) $sale->cash_returned > 0)
        <p>Added to the cash wallet: <b>{{ $money($sale->cash_returned) }}</b></p>
    @endif
</body>
</html>
