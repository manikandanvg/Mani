{{-- An expo cart: $items (ExpoEntryItem), $totals; $remove = the Livewire method that removes a row (Head Office only). --}}
@php
    $svc = \App\Services\ExpoService::class;
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $remove ??= null;
    $th = 'px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-3 py-3 align-top';
    $num = 'text-align:right;white-space:nowrap';
    $tone = ['bill' => 'info', 'bill_qr' => 'info', 'settlement_qr' => 'warning', 'digi_wallet' => 'success', 'cash_wallet' => 'success', 'spot_booker' => 'primary'];
@endphp
<div class="overflow-x-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10">
    <table class="w-full text-sm">
        <thead><tr class="bg-gray-50 dark:bg-white/5">
            <th class="{{ $th }}">{{ __('Distributor') }}</th>
            <th class="{{ $th }}">{{ __('Type') }}</th>
            <th class="{{ $th }}">{{ __('Jewellery to buy') }}</th>
            <th class="{{ $th }}">{{ __('Items') }}</th>
            <th class="{{ $th }}" style="{{ $num }}">{{ __('Net weight') }}</th>
            <th class="{{ $th }}" style="{{ $num }}">{{ __('Amount') }}</th>
            @if ($remove)
                <th></th>
            @endif
        </tr></thead>
        <tbody>
            @forelse ($items as $i)
                <tr class="border-t border-gray-100 dark:border-white/5" wire:key="expo-item-{{ $i->id }}">
                    <td class="{{ $td }}">
                        <div class="font-semibold text-gray-950 dark:text-white">{{ $i->member?->name }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $i->member?->member_code }}</div>
                    </td>
                    <td class="{{ $td }}">
                        <x-filament::badge :color="$tone[$i->type] ?? 'gray'" style="display:inline-flex">{{ __(\App\Models\ExpoEntryItem::TYPES[$i->type] ?? $i->type) }}</x-filament::badge>
                        @if ($i->reference)
                            <div class="text-xs text-gray-500 dark:text-gray-400" style="margin-top:.25rem">{{ $i->reference }}</div>
                        @endif
                        @if ($i->coins_held !== null)
                            <div class="text-xs text-gray-500 dark:text-gray-400" style="margin-top:.25rem">{{ __('Coins held') }}: {{ $i->coins_held }}</div>
                        @endif
                        @if ($i->expo_sale_id)
                            <div class="text-xs font-semibold" style="margin-top:.25rem;color:#16a34a">{{ __('Used') }} · {{ $i->sale?->sale_no }}</div>
                        @elseif (($approved ?? false) && ! $i->held_at)
                            <div class="text-xs font-semibold" style="margin-top:.25rem;color:#6b7280">{{ __('Released') }}</div>
                        @endif
                    </td>
                    <td class="{{ $td }}" style="min-width:10rem">{{ $i->description ?: '—' }}</td>
                    <td class="{{ $td }}">
                        @foreach ($i->lines ?? [] as $l)
                            <div>{{ (empty($l['pieces']) ? '' : $svc::grams((float) $l['pieces']) . ' × ') . $l['name'] }}</div>
                        @endforeach
                    </td>
                    <td class="{{ $td }}" style="{{ $num }}">{{ $svc::weight((float) $i->gold_grams, (float) $i->silver_grams) }}</td>
                    <td class="{{ $td }} font-semibold text-gray-950 dark:text-white" style="{{ $num }}">{{ $money($i->amount) }}</td>
                    @if ($remove)
                        <td class="{{ $td }}" style="text-align:right;white-space:nowrap">
                            @unless ($i->expo_sale_id)
                                <x-filament::link tag="button" color="danger" icon="heroicon-m-trash" size="sm" wire:click="{{ $remove }}({{ $i->id }})"
                                    wire:confirm="{{ __('Remove this from the cart? What was frozen for it is released.') }}">{{ __('Remove') }}</x-filament::link>
                            @endunless
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="7" class="{{ $td }} text-gray-500 dark:text-gray-400" style="text-align:center;padding:1.5rem">{{ __('The cart is empty.') }}</td></tr>
            @endforelse
        </tbody>
        @if (count($items))
            <tfoot><tr class="border-t-2 border-gray-200 bg-gray-50 font-bold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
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
