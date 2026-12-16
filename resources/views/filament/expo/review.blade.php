{{-- One branch's application, as Head Office reviews it. --}}
@php
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $stock = (float) (\App\Services\RdCollectionService::branchCashStock((int) $entry->branch_id, false)?->quantity ?? 0);
    $kv = [
        __('Branch') => $entry->branch?->pickLabel(),
        __('Status') => __(\App\Models\ExpoEntry::STATUSES[$entry->status] ?? $entry->status),
        __('Submitted') => $entry->submitted_at?->format('d M Y H:i') . ($entry->submittedBy ? ' · ' . $entry->submittedBy->name : ''),
        __('Branch cash stock now') => $money($stock),
    ];
    if ($entry->decided_at) {
        $kv[$entry->status === 'approved' ? __('Approved') : __('Rejected')] = $entry->decided_at->format('d M Y H:i') . ($entry->decidedBy ? ' · ' . $entry->decidedBy->name : '');
    }
    if ($entry->reject_reason) {
        $kv[__('Reason')] = $entry->reject_reason;
    }
@endphp
<div class="space-y-4">
    @include('filament.pages.partials.data-sections', ['sections' => [['kv' => $kv]]])
    <x-filament::section :heading="__('Cart')" :compact="true">
        @include('filament.expo.cart-table', ['items' => $entry->items, 'totals' => \App\Services\ExpoService::totals($entry->items), 'remove' => null, 'approved' => $entry->status === 'approved'])
    </x-filament::section>
    <x-filament::section :heading="__('Participants')" :compact="true">
        @include('filament.expo.people-table', ['people' => $entry->people, 'remove' => null])
    </x-filament::section>
</div>
