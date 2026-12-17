{{-- An expo cart: $items (ExpoEntryItem), $totals; $remove = a closure giving the remove button of a row. --}}
@php
    $svc = \App\Services\ExpoService::class;
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $remove ??= null;
    $th = 'px-3 py-2 text-left font-semibold whitespace-nowrap';
    $td = 'px-3 py-2 align-top';
    $num = 'text-align:right;white-space:nowrap';
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead><tr class="border-b border-gray-200 dark:border-white/10">
            <th class="{{ $th }}">{{ __('Name') }}</th>
            <th class="{{ $th }}">{{ __('User ID') }}</th>
            <th class="{{ $th }}">{{ __('Type') }}</th>
            <th class="{{ $th }}">{{ __('Items') }}</th>
            <th class="{{ $th }}" style="{{ $num }}">{{ __('Net weight') }}</th>
            <th class="{{ $th }}" style="{{ $num }}">{{ __('Amount') }}</th>
            @if ($remove)
                <th></th>
            @endif
        </tr></thead>
        <tbody>
            @forelse ($items as $i)
                <tr class="border-b border-gray-100 dark:border-white/5" wire:key="expo-item-{{ $i->id }}">
                    <td class="{{ $td }} font-medium">{{ $i->member?->name }}</td>
                    <td class="{{ $td }} whitespace-nowrap">{{ $i->member?->member_code }}</td>
                    <td class="{{ $td }}">
                        {{ __(\App\Models\ExpoEntryItem::TYPES[$i->type] ?? $i->type) }}
                        @if ($i->reference)
                            <div class="text-xs text-gray-500">{{ $i->reference }}</div>
                        @endif
                        @if ($i->expo_sale_id)
                            <div class="text-xs font-semibold" style="color:#16a34a">{{ __('Used') }} · {{ $i->sale?->sale_no }}</div>
                        @elseif (($approved ?? false) && ! $i->held_at)
                            <div class="text-xs font-semibold" style="color:#6b7280">{{ __('Released') }}</div>
                        @endif
                    </td>
                    <td class="{{ $td }}">
                        @foreach ($i->lines ?? [] as $l)
                            <div>{{ (empty($l['pieces']) ? '' : $svc::grams((float) $l['pieces']) . ' × ') . $l['name'] }}</div>
                        @endforeach
                    </td>
                    <td class="{{ $td }}" style="{{ $num }}">{{ $svc::weight((float) $i->gold_grams, (float) $i->silver_grams) }}</td>
                    <td class="{{ $td }} font-medium" style="{{ $num }}">{{ $money($i->amount) }}</td>
                    @if ($remove)
                        <td class="{{ $td }}" style="text-align:right">{{ $remove($i->id) }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="7" class="{{ $td }} text-gray-500">{{ __('The cart is empty.') }}</td></tr>
            @endforelse
        </tbody>
        @if (count($items))
            <tfoot><tr class="border-t-2 border-gray-300 font-bold dark:border-white/20">
                <td class="{{ $td }}" colspan="3">{{ __('Total distributors') }}: {{ $totals['distributors'] }}</td>
                <td class="{{ $td }}">{{ __('Total items') }}: {{ $totals['pieces'] > 0 ? $svc::grams($totals['pieces']) : '—' }}</td>
                <td class="{{ $td }}" style="{{ $num }}">{{ $svc::weight($totals['gold'], $totals['silver']) }}</td>
                <td class="{{ $td }}" style="{{ $num }}">{{ $money($totals['amount']) }}</td>
                @if ($remove)
                    <td></td>
                @endif
            </tr></tfoot>
        @endif
    </table>
</div>
