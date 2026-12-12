@php
    use App\Models\SupportTicket;

    $when = fn ($d) => optional($d)->timezone(config('app.timezone'))->format('d M Y, h:i A');
    // which side wrote it: the desk (Head Office / support) or the dealer
    $fromDesk = fn ($user) => $user !== null && ! $user->isDistributor();
    $who = fn ($user) => $user === null ? '—' : ($fromDesk($user) ? 'HQ · ' . $user->name : $user->name);
    $bubble = fn (bool $mine) => $mine ? 'background:#ab222f;color:#fff' : 'background:rgba(0,0,0,0.06)';
    $isImage = fn ($path) => in_array(strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    $merged = $tickets->count() > 1;   // Head Office: the branch's tickets as one conversation
    $kind = fn ($path) => $isImage($path) ? 'image'
        : (in_array(strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)), ['pdf', 'txt'], true) ? 'frame'
        : (in_array(strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)), ['mp4', 'webm'], true) ? 'video'
        : (in_array(strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)), ['mp3', 'wav', 'ogg', 'm4a', 'aac'], true) ? 'audio' : 'other')));
@endphp

<div class="space-y-3" x-data="{ preview: null }"
     @keydown.escape.window.capture="if (preview) { $event.stopImmediatePropagation(); preview = null }">
    {{-- What / who --}}
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <div class="flex flex-wrap items-center gap-2">
            <span class="font-semibold text-gray-900 dark:text-white">{{ $ticket->ticket_no }}</span>
            <x-filament::badge color="gray">{{ SupportTicket::CATEGORIES[$ticket->category] ?? $ticket->category }}</x-filament::badge>
            <x-filament::badge :color="match ($ticket->priority) { 'urgent' => 'danger', 'high' => 'warning', 'low' => 'gray', default => 'info' }">
                {{ SupportTicket::PRIORITIES[$ticket->priority] ?? $ticket->priority }}
            </x-filament::badge>
            <x-filament::badge :color="$ticket->status === 'open' ? 'warning' : 'success'">
                {{ $ticket->status === 'open' ? __('Open') : __('Closed') }}
            </x-filament::badge>
        </div>
        <div class="text-gray-500 dark:text-gray-400">
            @if ($ticket->assignee) {{ __('Assigned') }}: {{ $ticket->assignee->name }} · @endif
            @if ($ticket->status === 'closed' && $ticket->closed_at) {{ __('Closed') }} {{ $when($ticket->closed_at) }}@if ($ticket->closer) · {{ $ticket->closer->name }}@endif @endif
        </div>
    </div>

    <div class="grid grid-cols-1 gap-x-6 gap-y-1 rounded-xl border border-gray-200 bg-gray-50 px-4 py-2 text-sm sm:grid-cols-2 dark:border-white/10 dark:bg-white/5">
        <div>
            <span class="text-gray-500 dark:text-gray-400">{{ __('Distributor') }}</span>
            <span class="font-medium text-gray-900 dark:text-white">
                {{ $ticket->member ? $ticket->member->member_code . ' — ' . $ticket->member->name : '—' }}
                @if ($ticket->member?->phone) · {{ $ticket->member->phone }} @endif
            </span>
        </div>
        <div>
            <span class="text-gray-500 dark:text-gray-400">{{ __('Branch') }}</span>
            <span class="font-medium text-gray-900 dark:text-white">{{ $ticket->branch?->pickLabel() ?? '—' }}</span>
        </div>
    </div>

    {{-- Attachments — a click previews the file here, over the popup. --}}
    {{-- (the files sit inside each ticket's first bubble, below) --}}
        <template x-teleport="body">
            <div x-show="preview" x-cloak @click.self="preview = null"
                 style="position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.82);display:flex;flex-direction:column;align-items:center;justify-content:center;padding:1rem;gap:.6rem">
                <div style="display:flex;align-items:center;gap:1rem;color:#fff;font-size:.85rem">
                    <span x-text="preview?.name"></span>
                    <a :href="preview?.url" target="_blank" rel="noopener" style="text-decoration:underline">{{ __('Open in new tab') }}</a>
                    <button type="button" @click="preview = null"
                            style="padding:.25rem .8rem;border-radius:.5rem;background:#ab222f;color:#fff;font-weight:600">{{ __('Close') }}</button>
                </div>
                <template x-if="preview?.type === 'image'">
                    <img :src="preview.url" alt="" style="max-width:94vw;max-height:84vh;object-fit:contain;border-radius:.5rem;background:#fff">
                </template>
                <template x-if="preview?.type === 'frame'">
                    <iframe :src="preview.url" style="width:min(1100px,94vw);height:84vh;border:0;border-radius:.5rem;background:#fff"></iframe>
                </template>
                <template x-if="preview?.type === 'video'">
                    <video :src="preview.url" controls autoplay style="max-width:94vw;max-height:84vh;border-radius:.5rem;background:#000"></video>
                </template>
                <template x-if="preview?.type === 'audio'">
                    <audio :src="preview.url" controls autoplay></audio>
                </template>
                <template x-if="preview?.type === 'other'">
                    <div style="color:#fff">{{ __('This file type has no preview — use "Open in new tab".') }}</div>
                </template>
            </div>
        </template>

    {{-- Numbers of the tickets folded into this one by "Merge branch tickets". --}}
    @if (! empty($ticket->merged_ticket_nos))
        <div class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('Past ticket numbers') }}: <span class="font-medium text-gray-700 dark:text-gray-200">{{ implode(', ', $ticket->merged_ticket_nos) }}</span>
        </div>
    @endif

    {{-- Merged by branch (2026-12-12): the branch's ticket numbers — a click picks the ticket the reply / close goes to. --}}
    @if ($merged)
        <div class="flex flex-wrap items-center gap-2 text-xs">
            <span class="text-gray-500 dark:text-gray-400">{{ __('Branch tickets') }}</span>
            @if ($earlier > 0)
                <span class="text-gray-400">+{{ $earlier }} {{ __('earlier') }}</span>
            @endif
            @foreach ($tickets as $t)
                @php $on = $t->id === $ticket->id; @endphp
                <button type="button" wire:click="pick({{ $t->id }})" wire:loading.attr="disabled"
                        title="{{ $t->subject }}"
                        style="padding:.2rem .65rem;border-radius:999px;font-weight:600;border:1px solid {{ $on ? '#ab222f' : ($t->status === 'open' ? '#d97706' : 'rgba(128,128,128,.45)') }};{{ $on ? 'background:#ab222f;color:#fff' : 'background:transparent' . ($t->status === 'open' ? ';color:#d97706' : '') }}">
                    {{ $t->ticket_no }} · {{ $t->status === 'open' ? __('Open') : __('Closed') }}
                </button>
            @endforeach
        </div>
    @endif

    {{-- Case card: the distributor's own figures, for the desk only — never sent to anyone. --}}
    @if (! empty($facts))
        <details class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-2 text-sm dark:border-white/10 dark:bg-white/5">
            <summary class="cursor-pointer font-semibold text-gray-700 dark:text-gray-200">{{ __('Case facts (visible to the desk only)') }}</summary>
            <div class="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 sm:grid-cols-2">
                @foreach ($facts as $label => $value)
                    <div class="flex justify-between gap-3">
                        <span class="text-gray-500 dark:text-gray-400">{{ __($label) }}</span>
                        <span class="font-medium text-gray-900 dark:text-white">{{ $value }}</span>
                    </div>
                @endforeach
            </div>
        </details>
    @endif

    {{-- Conversation — the ticket itself first, then every reply in full. --}}
    <div
        wire:poll.10s
        x-data
        x-init="$el.scrollTop = $el.scrollHeight"
        @ticket-updated.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
        class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
        style="max-height: 46vh; min-height: 200px; overflow-y: auto;"
    >
        @foreach ($tickets as $t)
            @php
                $openerMine = $fromDesk($t->opener) === $isDesk;
                $files = collect($t->attachments ?? []);
            @endphp

            {{-- where one ticket ends and the next begins: its number, what it asks, open / closed --}}
            @if ($merged)
                <div wire:key="ticket-mark-{{ $t->id }}" class="my-3 flex items-center gap-2 text-[11px] text-gray-500 dark:text-gray-400">
                    <span style="flex:1;height:1px;background:rgba(128,128,128,.3)"></span>
                    <span style="padding:.1rem .6rem;border-radius:999px;border:1px solid rgba(128,128,128,.35);{{ $t->id === $ticket->id ? 'color:#ab222f;border-color:#ab222f;font-weight:700' : '' }}">
                        {{ $t->ticket_no }} · {{ SupportTicket::CATEGORIES[$t->category] ?? $t->category }}
                        · {{ $t->status === 'open' ? __('Open') : __('Closed') . ($t->closed_at ? ' ' . $when($t->closed_at) : '') }}
                    </span>
                    <span style="flex:1;height:1px;background:rgba(128,128,128,.3)"></span>
                </div>
            @endif

            <div class="mb-2 flex {{ $openerMine ? 'justify-end' : 'justify-start' }}">
                <div class="icl-chat-bubble max-w-[80%] rounded-2xl px-4 py-2 text-sm leading-snug" style="{{ $bubble($openerMine) }}">
                    <div class="mb-0.5 text-[11px] opacity-70">
                        {{ $who($t->opener) }} · {{ $when($t->created_at) }}
                        @if ($merged && $t->member) · {{ $t->member->member_code }} @endif
                    </div>
                    <div class="font-semibold" style="white-space: pre-wrap; overflow-wrap: anywhere;">{{ $t->subject }}</div>

                    {{-- the ticket's files — a click previews the file here, over the popup --}}
                    @if ($files->isNotEmpty())
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($files as $i => $path)
                                @php
                                    $url = route('ticket.attachment', [$t->id, $i]);
                                    $type = $kind($path);
                                    $label = __('File') . ' ' . ($i + 1) . ' · ' . strtoupper(pathinfo((string) $path, PATHINFO_EXTENSION));
                                @endphp
                                <button type="button" title="{{ $label }}"
                                        @click="preview = { url: @js($url), type: @js($type), name: @js($t->ticket_no . ' · ' . $label) }"
                                        style="display:flex;flex-direction:column;align-items:center;gap:.2rem;padding:.3rem;border-radius:.6rem;border:1px solid rgba(128,128,128,.35);background:rgba(255,255,255,.85);color:#374151;cursor:zoom-in">
                                    @if ($type === 'image')
                                        <img src="{{ $url }}" alt="" loading="lazy" onerror="this.style.display='none'"
                                             style="height:64px;max-width:110px;object-fit:cover;border-radius:.4rem">
                                    @else
                                        <x-filament::icon icon="heroicon-o-document-text" class="h-8 w-8 text-gray-400" />
                                    @endif
                                    <span style="font-size:.7rem">{{ $label }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            @foreach ($t->replies as $r)
                @php $mine = $fromDesk($r->user) === $isDesk; @endphp
                <div class="mb-2 flex {{ $mine ? 'justify-end' : 'justify-start' }}">
                    <div class="icl-chat-bubble max-w-[80%] rounded-2xl px-4 py-2 text-sm leading-snug" style="{{ $bubble($mine) }};overflow-wrap:anywhere">
                        <div class="mb-0.5 text-[11px] opacity-70">{{ $who($r->user) }} · {{ $when($r->created_at) }}</div>
                        {!! \App\Livewire\SupportTicketPanel::bodyHtml($r) !!}
                    </div>
                </div>
            @endforeach
        @endforeach
    </div>

    {{-- Rich-text reply --}}
    <form wire:submit="send" class="space-y-2">
        {{ $this->form }}

        <div class="flex flex-wrap items-center justify-end gap-2">
            @if ($isDesk)
                <x-filament::button color="gray" tag="a" outlined icon="heroicon-o-pencil-square"
                                    :href="\App\Filament\Resources\SupportTicketResource::getUrl('edit', ['record' => $ticket])">
                    {{ __('Edit details') }}
                </x-filament::button>
                <x-filament::button color="gray" type="button" wire:click="toggleStatus" wire:loading.attr="disabled">
                    {{ ($ticket->status === 'open' ? __('Close ticket') : __('Reopen')) . ($merged ? ' ' . $ticket->ticket_no : '') }}
                </x-filament::button>
                @php $openCount = $tickets->where('status', 'open')->count(); @endphp
                @if ($merged && $openCount > 1)
                    <x-filament::button color="danger" outlined type="button" icon="heroicon-o-check-badge"
                                        wire:click="closeAll" wire:loading.attr="disabled"
                                        wire:confirm="{{ __('Close all open tickets of this branch?') }}">
                        {{ __('Close all tickets') }} ({{ $openCount }})
                    </x-filament::button>
                @endif
                @if ($ticket->status === 'open')
                    <x-filament::button color="success" type="button" icon="heroicon-o-check-circle" wire:click="send(true)" wire:loading.attr="disabled">
                        {{ __('Send & close') }}
                    </x-filament::button>
                @endif
            @endif
            <x-filament::button type="submit" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled">
                {{ __('Send reply') . ($merged ? ' · ' . $ticket->ticket_no : '') }}
            </x-filament::button>
        </div>
    </form>

    <x-filament-actions::modals />
</div>
