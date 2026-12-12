<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A support conversation between an app identity (Member/Customer) and HQ.
 * See migration 2026_06_14_140000.
 */
class SupportThread extends Model
{
    protected $guarded = [];

    protected $casts = [
        'last_message_at' => 'datetime',
        'owner_last_read_at' => 'datetime',
        'support_last_read_at' => 'datetime',
        'needs_staff' => 'boolean',
    ];

    protected static function booted(): void
    {
        // the owner's number goes on the chat — the desk's list is one line per number
        static::creating(function (self $thread) {
            if (static::hasPhoneColumn() && blank($thread->phone)) {
                $thread->phone = static::phoneKey($thread->owner?->phone);
            }
        });
    }

    /** A phone number as the chats are grouped on it: digits only, the last ten. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return $digits === '' ? null : substr($digits, -10);
    }

    /** False until migration 2026_12_12_000100 has run — the chat then works as before it. */
    public static function hasPhoneColumn(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('support_threads', 'phone');
    }

    /** Every chat on this chat's phone number (user 2026-12-12) — this chat alone when it has none. */
    public function samePhone(): \Illuminate\Database\Eloquent\Builder
    {
        return static::hasPhoneColumn() && filled($this->phone)
            ? static::query()->where('phone', $this->phone)
            : static::query()->whereKey($this->getKey());
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function messages()
    {
        return $this->hasMany(SupportMessage::class, 'thread_id');
    }

    /** Unread support replies for the app owner (messages after their read cursor). */
    public function ownerUnreadCount(): int
    {
        return $this->messages()
            ->where('sender', 'support')
            ->when($this->owner_last_read_at, fn ($q) => $q->where('created_at', '>', $this->owner_last_read_at))
            ->count();
    }
}
