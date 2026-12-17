{{-- The dealer's application for an expo: cart → participants → submit. --}}
@php
    $svc = \App\Services\ExpoService::class;
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $status = $entry?->status ?? 'draft';
    $removeItem = $editable ? fn ($id) => ($this->removeItemAction)(['id' => $id]) : null;
    $removePerson = $editable ? fn ($id) => ($this->removePersonAction)(['id' => $id]) : null;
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
                        <span class="text-gray-500">{{ __('Submitted') }} {{ $entry->submitted_at->format('d M Y H:i') }}</span>
                    @endif
                </div>
                @if ($correctable)
                    {{ $this->correctAction }}
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('Cart')">
        @if ($editable)
            <form wire:submit="add" class="space-y-4" style="margin-bottom:1.5rem">
                {{ $this->cartForm }}
                @if ($problem)
                    <p class="text-sm" style="color:#dc2626;font-weight:600">{{ $problem }}</p>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="text-sm">
                        @if ($preview)
                            {{ collect($preview['lines'])->map(fn ($l) => (empty($l['pieces']) ? '' : $svc::grams((float) $l['pieces']) . ' × ') . $l['name'])->implode(', ') }}
                            — {{ $svc::weight((float) $preview['gold_grams'], (float) $preview['silver_grams']) }} — <b>{{ $money($preview['amount']) }}</b>
                        @endif
                    </div>
                    <x-filament::button type="submit" icon="heroicon-m-plus" wire:target="add" :disabled="! $preview">{{ __('Add to cart') }}</x-filament::button>
                </div>
            </form>
        @endif
        @include('filament.expo.cart-table', ['items' => $items, 'totals' => $totals, 'remove' => $removeItem, 'approved' => $status === 'approved'])
    </x-filament::section>

    <x-filament::section :heading="__('Participants') . ' (' . count($people) . ' / ' . $svc::MAX_PEOPLE . ')'">
        @if ($editable && count($people) < $svc::MAX_PEOPLE)
            <form wire:submit="addPerson" class="flex flex-wrap items-end gap-3" style="margin-bottom:1.5rem">
                <div style="flex:1 1 18rem;max-width:32rem">{{ $this->personForm }}</div>
                <x-filament::button type="submit" icon="heroicon-m-user-plus" wire:target="addPerson">{{ __('Add participant') }}</x-filament::button>
            </form>
        @endif
        @include('filament.expo.people-table', ['people' => $people, 'remove' => $removePerson])
    </x-filament::section>

    @if ($editable)
        <x-filament::section :compact="true">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex flex-wrap gap-6 text-sm">
                    <span>{{ __('Amount') }} <b>{{ $money($totals['amount']) }}</b></span>
                    <span>{{ __('Participant fees to pay') }} <b>{{ $money($feesDue) }}</b></span>
                    @if ($spotDue > 0)
                        <span>{{ __('Spot Booker from cash stock') }} <b>{{ $money($spotDue) }}</b></span>
                    @endif
                    <span>{{ __('Branch cash stock') }} <b style="{{ $feesDue + $spotDue > $cashStock + 0.005 ? 'color:#dc2626' : '' }}">{{ $money($cashStock) }}</b></span>
                </div>
                @if (count($items) && count($people))
                    {{ $this->submitAction }}
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
