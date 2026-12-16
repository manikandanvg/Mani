<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Expo Mela (board 2026-12-16): an exhibition with partner jewellery stores, created by Head Office and seen by every branch. */
class Expo extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    public const STATUSES = ['open' => 'Open', 'closed' => 'Bookings closed', 'cancelled' => 'Cancelled'];

    protected $guarded = [];

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'booking_closes_at' => 'datetime',
        'stores' => 'array',
        'expected_participants' => 'integer',
        'participant_fee' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::created(fn (self $e) => $e->forceFill(['expo_no' => 'EXPO-' . str_pad((string) $e->id, 4, '0', STR_PAD_LEFT)])->saveQuietly());
    }

    public function entries()
    {
        return $this->hasMany(ExpoEntry::class);
    }

    /** May a branch still file its application? */
    public function isOpen(): bool
    {
        return $this->status === 'open' && now()->lte($this->booking_closes_at ?? $this->ends_at);
    }
}
