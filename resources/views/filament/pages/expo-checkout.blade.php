<x-filament-panels::page>
    @if ($tiles = $this->dashboard())
        <x-filament::section :compact="true" :collapsible="true" :heading="__('Checkout so far')">
            @include('filament.expo.tiles', ['tiles' => $tiles])
        </x-filament::section>
    @endif
    <x-filament::section :compact="true">
        @include('filament.expo.scanner', ['method' => 'scan'])
    </x-filament::section>
    {{ $this->form }}
    @if (filled($data['member_id'] ?? null))
        <div class="flex flex-wrap justify-end gap-3">
            @if (! empty($data['item_ids']))
                {{ $this->releaseAction }}
            @endif
            {{ $this->completeAction }}
        </div>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
