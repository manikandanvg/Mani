@php
    $t = $this->totals();
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $cart = [[__('Value'), $t['value']], [__('MC + WC'), $t['charges']], [__('GST'), $t['gst']]];
    $boxes = [[__('Jewellery total'), $t['total'], ''], [__('Paid by invoice / QR / wallet / Spot Booker'), $t['credit'], ''], [__('Balance to collect'), $t['balance'], $t['balance'] > 0 ? '#ab222f' : '']];
    if ($t['cash'] > 0 && $t['total'] > 0) {
        $boxes[] = [__('Unused value → cash wallet'), $t['cash'], '#16a34a'];
    }
    if ($t['digi'] > 0 && $t['total'] > 0) {
        $boxes[] = [__('Unused value → Digi wallet'), $t['digi'], '#16a34a'];
    }
    if ($t['spot'] > 0 && $t['total'] > 0) {
        $boxes[] = [__('Unused value → branch cash stock'), $t['spot'], '#16a34a'];
    }
@endphp
<div class="flex flex-wrap text-sm" style="gap:2.5rem;margin-bottom:1rem">
    @foreach ($cart as [$label, $value])
        <span>{{ $label }} <b>{{ $money($value) }}</b></span>
    @endforeach
</div>
<div class="flex flex-wrap" style="gap:2.5rem">
    @foreach ($boxes as [$label, $value, $color])
        <div>
            <div class="text-xs text-gray-500">{{ $label }}</div>
            <div style="font-size:1.4rem;font-weight:700;{{ $color ? 'color:' . $color : '' }}">{{ $money($value) }}</div>
        </div>
    @endforeach
</div>
@if ($t['idle'] && $t['total'] > 0)
    <p class="mt-2 text-sm" style="color:#dc2626;font-weight:600">{{ \App\Models\ExpoEntryItem::TYPES[$t['idle']->type] }} {{ $t['idle']->reference }} {{ __('is not needed for this amount — untick it.') }}</p>
@endif
