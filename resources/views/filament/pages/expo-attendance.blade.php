@php $c = $this->counts(); @endphp
<x-filament-panels::page>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,22rem),1fr));gap:1.5rem">
        <x-filament::section :compact="true">
            <div class="space-y-4">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="expoId">
                        <option value="">{{ __('Pick the expo') }}</option>
                        @foreach ($this->expoOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                @include('filament.expo.scanner', ['method' => 'scan'])
            </div>
        </x-filament::section>
        <x-filament::section :compact="true">
            @if ($result)
                <div style="border-left:8px solid {{ $result['tone'] }};padding:1rem 1.25rem;background:{{ $result['tone'] }}14;border-radius:.5rem">
                    <div style="font-size:1.35rem;font-weight:700;color:{{ $result['tone'] }}">{{ $result['title'] }}</div>
                    @if (! empty($result['name']))
                        <div style="font-size:1.6rem;font-weight:700;margin-top:.5rem">{{ $result['name'] }}</div>
                        <div class="text-sm">{{ implode(' · ', array_filter([$result['code'], $result['phone']])) }}</div>
                        <div class="text-sm text-gray-500">{{ implode(' · ', array_filter([$result['pass'], $result['branch']])) }}</div>
                    @endif
                </div>
            @endif
            <div class="flex gap-6" style="{{ $result ? 'margin-top:1.25rem' : '' }}">
                <div><div class="text-xs text-gray-500">{{ __('Entered today') }}</div><div style="font-size:1.75rem;font-weight:700">{{ $c['today'] }}</div></div>
                <div><div class="text-xs text-gray-500">{{ __('Passes issued') }}</div><div style="font-size:1.75rem;font-weight:700">{{ $c['passes'] }}</div></div>
            </div>
        </x-filament::section>
    </div>
    {{ $this->table }}
</x-filament-panels::page>
