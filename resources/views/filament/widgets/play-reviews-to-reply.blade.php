<x-filament-widgets::widget>
    @if ($problem || count($reviews))
        <x-filament::section>
            <x-slot name="heading">
                Play Store reviews waiting for a reply
                @if (count($reviews))
                    <x-filament::badge color="warning" class="ms-2 inline-flex">{{ count($reviews) }}</x-filament::badge>
                @endif
            </x-slot>
            <x-slot name="headerEnd">
                <x-filament::button size="xs" color="gray" icon="heroicon-o-arrow-path" wire:click="load" wire:loading.attr="disabled">
                    Refresh
                </x-filament::button>
            </x-slot>

            @if ($problem)
                <p class="text-sm text-danger-600 dark:text-danger-400">{{ $problem }}</p>
            @endif

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($reviews as $i => $r)
                    <div wire:key="play-review-{{ $r['id'] }}"
                         class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-white/5">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $r['author'] }}</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $r['date'] }}@if ($r['device']) · {{ $r['device'] }}@endif
                                </div>
                            </div>
                            <div class="shrink-0 whitespace-nowrap text-base leading-none"
                                 style="color: {{ $r['rating'] >= 4 ? '#f59e0b' : ($r['rating'] === 3 ? '#9ca3af' : '#dc2626') }}"
                                 title="{{ $r['rating'] }} / 5">
                                {{ str_repeat('★', max(0, min(5, $r['rating']))) }}<span style="opacity:.3">{{ str_repeat('★', 5 - max(0, min(5, $r['rating']))) }}</span>
                            </div>
                        </div>

                        <p class="whitespace-pre-line break-words text-sm text-gray-700 dark:text-gray-200">{{ $r['text'] !== '' ? $r['text'] : '—' }}</p>

                        <div class="mt-auto flex flex-col gap-2" x-data="{ n: 0 }">
                            <textarea rows="3" maxlength="{{ \App\Services\Google\PlayReviews::REPLY_MAX }}" placeholder="Reply"
                                      wire:model="replies.{{ $i }}" x-on:input="n = $event.target.value.length"
                                      class="block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-white"></textarea>
                            <div class="flex items-center justify-between">
                                <span class="text-xs text-gray-400"><span x-text="n"></span> / {{ \App\Services\Google\PlayReviews::REPLY_MAX }}</span>
                                <x-filament::button size="sm" icon="heroicon-o-paper-airplane" wire:click="send({{ $i }})"
                                                    wire:loading.attr="disabled" wire:target="send({{ $i }})">
                                    Send reply
                                </x-filament::button>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
