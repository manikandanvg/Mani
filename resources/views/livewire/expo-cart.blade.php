{{-- The dealer's application for an expo: cart → participants → submit. After the approval rows and people are still added, never removed. --}}
@php
    $svc = \App\Services\ExpoService::class;
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $status = $entry?->status ?? 'draft';
    $removeItem = $editable ? fn ($id) => ($this->removeItemAction)(['id' => $id]) : null;
    $removePerson = $editable ? fn ($id) => ($this->removePersonAction)(['id' => $id]) : null;
    // on an approved application an addition is final at once
    $final = $status === 'approved' ? __('This is added to the approved application at once and cannot be removed. Continue?') : null;
    $box = 'rounded-xl bg-gray-50 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10';
@endphp
<div class="space-y-6">
    @if ($status !== 'draft' || ! $editable)
        <x-filament::section :compact="true">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <x-filament::badge size="lg" :color="\App\Models\ExpoEntry::COLORS[$status] ?? 'gray'">
                        {{ $status === 'draft' ? __('Bookings closed') : __(\App\Models\ExpoEntry::STATUSES[$status] ?? $status) }}
                    </x-filament::badge>
                    @if ($status === 'rejected' && $entry->reject_reason)
                        <span class="font-medium">{{ $entry->reject_reason }}</span>
                    @endif
                    @if ($entry?->submitted_at)
                        <span class="text-gray-500 dark:text-gray-400">{{ __('Submitted') }} {{ $entry->submitted_at->format('d M Y H:i') }}</span>
                    @endif
                </div>
                @if ($correctable)
                    {{ $this->correctAction }}
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('Cart')" icon="heroicon-o-shopping-cart">
        @if ($addable)
            <form wire:submit="add" @if ($final) wire:confirm="{{ $final }}" @endif class="{{ $box }}" style="margin-bottom:1.25rem;padding:1rem 1.25rem">
                {{ $this->cartForm }}
                @if ($problem)
                    <p class="text-sm" style="margin-top:.75rem;color:#dc2626;font-weight:600">{{ $problem }}</p>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-3" style="margin-top:1rem">
                    <div class="text-sm text-gray-700 dark:text-gray-200">
                        @if ($preview)
                            {{ collect($preview['lines'])->map(fn ($l) => (empty($l['pieces']) ? '' : $svc::grams((float) $l['pieces']) . ' × ') . $l['name'])->implode(', ') }}
                            — {{ $svc::weight((float) $preview['gold_grams'], (float) $preview['silver_grams']) }} — <b style="font-size:1.05rem">{{ $money($preview['amount']) }}</b>
                        @endif
                    </div>
                    <x-filament::button type="submit" icon="heroicon-m-plus" wire:target="add" :disabled="! $preview">{{ __('Add to cart') }}</x-filament::button>
                </div>
            </form>
        @endif
        @include('filament.expo.cart-table', ['items' => $items, 'totals' => $totals, 'remove' => $removeItem, 'approved' => $status === 'approved'])
    </x-filament::section>

    <x-filament::section :heading="__('Participants') . ' (' . count($people) . ' / ' . $svc::MAX_PEOPLE . ')'" icon="heroicon-o-user-group">
        @if ($addable && count($people) < $svc::MAX_PEOPLE)
            <form wire:submit="addPerson" @if ($final) wire:confirm="{{ $final }}" @endif class="flex flex-wrap items-end gap-3 {{ $box }}" style="margin-bottom:1.25rem;padding:1rem 1.25rem">
                <div style="flex:1 1 18rem;max-width:32rem">{{ $this->personForm }}</div>
                <x-filament::button type="submit" icon="heroicon-m-user-plus" wire:target="addPerson">{{ __('Add participant') }}</x-filament::button>
            </form>
        @endif
        @include('filament.expo.people-table', ['people' => $people, 'remove' => $removePerson])
    </x-filament::section>

    @if ($editable)
        <x-filament::section :compact="true">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div style="flex:1 1 24rem">
                    @include('filament.expo.tiles', ['tiles' => array_filter([
                        __('Amount') => $money($totals['amount']),
                        __('Participant fees to pay') => $money($feesDue),
                        __('Spot Booker from cash stock') => $spotDue > 0 ? $money($spotDue) : null,
                        __('Branch cash stock') => ['value' => $money($cashStock), 'color' => $feesDue + $spotDue > $cashStock + 0.005 ? '#dc2626' : null],
                    ], fn ($t) => $t !== null)])
                </div>
                @if (count($items) && count($people))
                    {{ $this->submitAction }}
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
