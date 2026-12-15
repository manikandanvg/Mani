@php $when = fn ($d) => optional($d)->timezone(config('app.timezone'))->format('d M Y, h:i A'); @endphp
<div class="space-y-4 text-sm" x-data="{ tab: 'likes' }">
    <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-2 dark:border-white/10 dark:bg-white/5">
        @if ($post->title)<div class="font-semibold text-gray-900 dark:text-white">{{ $post->title }}</div>@endif
        <div class="text-gray-700 dark:text-gray-200">{{ \Illuminate\Support\Str::limit((string) $post->body, 300) }}</div>
    </div>

    <x-filament::tabs>
        <x-filament::tabs.item alpine-active="tab === 'likes'" x-on:click="tab = 'likes'" icon="heroicon-m-heart">{{ __('Likes') }} ({{ number_format($likesTotal) }})</x-filament::tabs.item>
        <x-filament::tabs.item alpine-active="tab === 'comments'" x-on:click="tab = 'comments'" icon="heroicon-m-chat-bubble-left">{{ __('Comments') }} ({{ number_format($commentsTotal) }})</x-filament::tabs.item>
    </x-filament::tabs>

    <div x-show="tab === 'likes'" class="divide-y divide-gray-100 dark:divide-white/10">
        @forelse ($likes as $like)
            <div class="flex items-center justify-between gap-4 py-2" wire:key="like-{{ $like->id }}">
                <span class="font-medium text-gray-900 dark:text-white">{{ \App\Livewire\SocialPostEngagement::who($like->reactor) }}</span>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $when($like->created_at) }}</span>
            </div>
        @empty
            <div class="py-6 text-center text-gray-500">{{ __('No likes') }}</div>
        @endforelse
        @if ($likesTotal > $likes->count())
            <div class="pt-3 text-center"><x-filament::button size="sm" color="gray" wire:click="more('likes')">{{ __('Show more') }}</x-filament::button></div>
        @endif
    </div>

    <div x-show="tab === 'comments'" x-cloak class="divide-y divide-gray-100 dark:divide-white/10">
        @forelse ($comments as $comment)
            <div class="flex items-start justify-between gap-4 py-2" wire:key="comment-{{ $comment->id }}">
                <div class="min-w-0 {{ $comment->is_hidden ? 'opacity-50' : '' }}">
                    <div><span class="font-medium text-gray-900 dark:text-white">{{ \App\Livewire\SocialPostEngagement::who($comment->author) }}</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $when($comment->created_at) }}{{ $comment->is_hidden ? ' · ' . __('Hidden') : '' }}</span></div>
                    <div class="whitespace-pre-line break-words text-gray-700 dark:text-gray-200">{{ $comment->body }}</div>
                </div>
                <div class="flex shrink-0 gap-2">
                    <x-filament::button size="xs" color="gray" wire:click="toggleComment({{ $comment->id }})">{{ $comment->is_hidden ? __('Unhide') : __('Hide') }}</x-filament::button>
                    <x-filament::button size="xs" color="danger" outlined wire:click="deleteComment({{ $comment->id }})" wire:confirm="{{ __('Delete this comment?') }}">{{ __('Delete') }}</x-filament::button>
                </div>
            </div>
        @empty
            <div class="py-6 text-center text-gray-500">{{ __('No comments') }}</div>
        @endforelse
        @if ($commentsTotal > $comments->count())
            <div class="pt-3 text-center"><x-filament::button size="sm" color="gray" wire:click="more('comments')">{{ __('Show more') }}</x-filament::button></div>
        @endif
    </div>
</div>
