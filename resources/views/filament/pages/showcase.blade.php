<x-filament-panels::page>
    <?php
        $products = $this->products();
        $cart = $this->cart();
        $bal = $this->balances();
        $inr = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
        $input = 'width:100%;border:1px solid rgba(128,128,128,.4);border-radius:.5rem;padding:.45rem .6rem;background:transparent;color:inherit;font-size:14px';
    ?>

    <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center">
        @if ($this->isHq())
            <select wire:model.live="branchId" style="{{ $input }};max-width:24rem">
                <option value="">{{ __('Branch this order is for') }}</option>
                @foreach ($this->branchOptions() as $id => $label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select>
        @endif
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Search') }}" style="{{ $input }};max-width:16rem">
        <select wire:model.live="category" style="{{ $input }};max-width:14rem">
            <option value="">{{ __('All categories') }}</option>
            @foreach ($this->categories() as $cat)
                <option value="{{ $cat }}">{{ $cat }}</option>
            @endforeach
        </select>
        <a href="{{ $this->ordersUrl() }}" style="margin-left:auto;font-size:14px;font-weight:600;color:#ab222f;text-decoration:underline">{{ __('My Showcase orders') }}</a>
    </div>

    @if ($products->isEmpty())
        <x-filament::section>
            <div style="color:#6b7280">{{ __('No products to show.') }}</div>
        </x-filament::section>
    @else
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(15rem,1fr));gap:1rem">
            @foreach ($products as $p)
                <?php $q = (int) ($qty[$p->id] ?? 0); $offer = $p->offerLabel(); ?>
                <div wire:key="sp-{{ $p->id }}" style="display:flex;flex-direction:column;border:1px solid rgba(128,128,128,.3);border-radius:.75rem;overflow:hidden">
                    <div style="position:relative;aspect-ratio:4/3;background:rgba(128,128,128,.12);display:flex;align-items:center;justify-content:center">
                        @if ($p->imageUrl())
                            <img src="{{ $p->imageUrl() }}" alt="{{ $p->name }}" loading="lazy" style="width:100%;height:100%;object-fit:cover">
                        @else
                            <x-filament::icon icon="heroicon-o-gift" style="width:3rem;height:3rem;color:#9ca3af" />
                        @endif
                        @if ($offer)
                            <span style="position:absolute;top:.5rem;left:.5rem;padding:.15rem .55rem;border-radius:999px;background:#ab222f;color:#fff;font-size:11px;font-weight:700">{{ $offer }}</span>
                        @endif
                    </div>
                    <div style="display:flex;flex-direction:column;gap:.35rem;padding:.75rem;flex:1">
                        @if ($p->category)
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#6b7280">{{ $p->category }}</div>
                        @endif
                        <div style="font-weight:600;line-height:1.3">{{ $p->name }}</div>
                        @if ($p->description)
                            <div style="font-size:12px;color:#6b7280;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden" title="{{ $p->description }}">{{ $p->description }}</div>
                        @endif
                        <div style="margin-top:auto;display:flex;align-items:baseline;gap:.5rem;padding-top:.35rem">
                            <span style="font-size:1.1rem;font-weight:700">{{ $inr($p->selling_price) }}</span>
                            @if ((float) $p->mrp > (float) $p->selling_price)
                                <span style="font-size:12px;color:#6b7280;text-decoration:line-through">{{ $inr($p->mrp) }}</span>
                            @endif
                        </div>
                        @if ($q > 0)
                            <div style="display:flex;align-items:center;gap:.5rem">
                                <x-filament::button size="sm" color="gray" wire:click="add({{ $p->id }}, -1)">−</x-filament::button>
                                <input type="number" min="0" max="10000" step="1" wire:model.live.debounce.500ms="qty.{{ $p->id }}" style="{{ $input }};text-align:center;padding:.3rem">
                                <x-filament::button size="sm" color="gray" wire:click="add({{ $p->id }}, 1)">+</x-filament::button>
                            </div>
                        @else
                            <x-filament::button size="sm" color="primary" icon="heroicon-m-plus" wire:click="add({{ $p->id }}, 1)">{{ __('Add') }}</x-filament::button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <x-filament::section>
        <x-slot name="heading">{{ __('Order') }} @if ($cart['count'] > 0) ({{ $cart['count'] }}) @endif</x-slot>

        @if (! $cart['lines'])
            <div style="color:#6b7280">{{ __('No items added yet.') }}</div>
        @else
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:14px;border-collapse:collapse">
                    <thead>
                        <tr style="text-align:left;color:#6b7280">
                            <th style="padding:.35rem .75rem .35rem 0">{{ __('Product') }}</th>
                            <th style="padding:.35rem .75rem;text-align:right">{{ __('Qty') }}</th>
                            <th style="padding:.35rem .75rem;text-align:right">{{ __('Price') }}</th>
                            <th style="padding:.35rem 0 .35rem .75rem;text-align:right">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cart['lines'] as $l)
                            <tr style="border-top:1px solid rgba(128,128,128,.25)">
                                <td style="padding:.4rem .75rem .4rem 0">{{ $l['product']->name }}</td>
                                <td style="padding:.4rem .75rem;text-align:right">{{ $l['qty'] }}</td>
                                <td style="padding:.4rem .75rem;text-align:right">{{ $inr($l['product']->selling_price) }}</td>
                                <td style="padding:.4rem 0 .4rem .75rem;text-align:right">{{ $inr($l['total']) }}</td>
                            </tr>
                        @endforeach
                        <tr style="border-top:1px solid rgba(128,128,128,.25);font-weight:700">
                            <td colspan="3" style="padding:.5rem .75rem .5rem 0">{{ __('Items total') }}</td>
                            <td style="padding:.5rem 0 .5rem .75rem;text-align:right">{{ $inr($cart['total']) }}</td>
                        </tr>
                        <tr style="color:#6b7280">
                            <td colspan="3" style="padding:0 .75rem .4rem 0">{{ __('Transport charge') }}</td>
                            <td style="padding:0 0 .4rem .75rem;text-align:right">{{ __('added by Head Office') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));gap:1rem;margin-top:1rem">
                <div>
                    <div style="font-size:13px;font-weight:600;margin-bottom:.35rem">{{ __('Pay from') }}</div>
                    @foreach (\App\Models\ShowcaseOrder::PAY_LABELS as $key => $label)
                        <label style="display:flex;align-items:center;gap:.5rem;padding:.25rem 0;font-size:14px;cursor:pointer">
                            <input type="radio" wire:model.live="payFrom" value="{{ $key }}">
                            <span>{{ __($label) }} — <b>{{ $inr($bal[$key] ?? 0) }}</b></span>
                        </label>
                    @endforeach
                </div>
                <div>
                    <div style="font-size:13px;font-weight:600;margin-bottom:.35rem">{{ __('Deliver to') }}</div>
                    <textarea wire:model.blur="address" rows="2" maxlength="500" style="{{ $input }}"></textarea>
                </div>
                <div>
                    <div style="font-size:13px;font-weight:600;margin-bottom:.35rem">{{ __('Note (optional)') }}</div>
                    <textarea wire:model.blur="note" rows="2" maxlength="500" style="{{ $input }}"></textarea>
                </div>
            </div>

            <div style="display:flex;justify-content:flex-end;margin-top:1rem">
                {{-- Disabled during ANY round-trip so a double-click can never double-order --}}
                <x-filament::button size="lg" color="primary" icon="heroicon-m-paper-airplane" wire:click="placeOrder" wire:loading.attr="disabled">
                    {{ __('Place order') }}
                </x-filament::button>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
