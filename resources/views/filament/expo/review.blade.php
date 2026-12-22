{{-- One branch's application, as Head Office reviews it. --}}
@php
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $branch = $entry->branch;
    $stock = (float) (\App\Services\RdCollectionService::branchCashStock((int) $entry->branch_id, false)?->quantity ?? 0);
    $totals = \App\Services\ExpoService::totals($entry->items);
    $kv = [
        __('Branch') => $branch?->name,
        __('Branch Incharge') => $branch?->incharge ?: $branch?->distributorUser?->name,
        __('Phone') => $branch?->staffPhone(),
        __('City') => $branch?->city,
        __('Status') => __(\App\Models\ExpoEntry::STATUSES[$entry->status] ?? $entry->status),
        __('Submitted') => $entry->submitted_at?->format('d M Y H:i') . ($entry->submittedBy ? ' · ' . $entry->submittedBy->name : ''),
    ];
    if ($entry->decided_at) {
        $kv[$entry->status === 'approved' ? __('Approved') : __('Rejected')] = $entry->decided_at->format('d M Y H:i') . ($entry->decidedBy ? ' · ' . $entry->decidedBy->name : '');
    }
    if ($entry->reject_reason) {
        $kv[__('Reason')] = $entry->reject_reason;
    }
    $tiles = [
        __('Amount') => $money($totals['amount']),
        __('Net weight') => \App\Services\ExpoService::weight($totals['gold'], $totals['silver']),
        __('Distributors') => $totals['distributors'],
        __('Participants') => count($entry->people),
        __('Participant fees') => $money($entry->people->sum('fee')),
        __('Branch cash stock now') => $money($stock),
    ];
@endphp
<div class="space-y-4">
    @include('filament.pages.partials.data-sections', ['sections' => [['kv' => $kv]]])
    @include('filament.expo.tiles', ['tiles' => $tiles])
    <x-filament::section :heading="__('Cart')" :compact="true">
        @include('filament.expo.cart-table', ['items' => $entry->items, 'totals' => $totals, 'remove' => $entry->status === 'cancelled' ? null : 'removeCartItem', 'approved' => $entry->status === 'approved'])
    </x-filament::section>
    <x-filament::section :heading="__('Participants')" :compact="true">
        @include('filament.expo.people-table', ['people' => $entry->people, 'remove' => null])
    </x-filament::section>
</div>
