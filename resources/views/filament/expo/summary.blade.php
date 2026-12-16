{{-- The expo at a glance (Head Office): applications submitted and not rejected. --}}
@php
    $s = $getState();
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $kv = [
        __('Branches') => $s['branches'], __('Waiting for approval') => $s['waiting'], __('Approved') => $s['approved'], __('Participants') => $s['people'],
        __('Distributors') => $s['distributors'], __('Net weight') => \App\Services\ExpoService::weight($s['gold'], $s['silver']),
        __('Amount') => $money($s['amount']), __('Participant fees') => $money($s['fees']),
    ];
@endphp
<div wire:key="expo-summary-{{ md5(json_encode($s)) }}">
    <x-filament::section :heading="__('Applications')" :compact="true">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(8rem,1fr));gap:1rem 1.5rem">
            @foreach ($kv as $label => $value)
                <div>
                    <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="text-gray-900 dark:text-white" style="font-size:1.15rem;font-weight:700">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>
</div>
