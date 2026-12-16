<x-filament-panels::page>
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
