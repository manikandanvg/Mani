{{-- The expo at a glance (Head Office): applications submitted and not rejected. --}}
@php
    $s = $getState();
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $tiles = [
        __('Branches') => $s['branches'],
        __('Waiting for approval') => ['value' => $s['waiting'], 'color' => $s['waiting'] > 0 ? '#d97706' : null],
        __('Approved') => ['value' => $s['approved'], 'color' => $s['approved'] > 0 ? '#16a34a' : null],
        __('Participants') => $s['people'],
        __('Distributors') => $s['distributors'], __('Net weight') => \App\Services\ExpoService::weight($s['gold'], $s['silver']),
        __('Amount') => $money($s['amount']), __('Participant fees') => $money($s['fees']),
    ];
@endphp
<div wire:key="expo-summary-{{ md5(json_encode($s)) }}">
    <x-filament::section :heading="__('Applications')" :compact="true">
        @include('filament.expo.tiles', ['tiles' => $tiles])
    </x-filament::section>
</div>
