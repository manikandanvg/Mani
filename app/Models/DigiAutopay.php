<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Digi Market AutoPay plan (board 2026-12-02): a fixed amount invested in gold or silver
 * every day through a UPI AutoPay mandate. Amount plans only — never by weight.
 */
class DigiAutopay extends Model
{
    public const STATUS_CREATED = 'created';     // waiting for the approval in the UPI app

    public const STATUS_PENDING = 'pending';     // approved in the app; the bank has yet to confirm the mandate

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';       // paused by the customer in their UPI app

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REJECTED = 'rejected';

    /** A plan that still holds (or may still get) a mandate — one such plan per metal. */
    public const LIVE = [self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_PAUSED];

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'last_raised_on' => 'date',
        'ends_on' => 'date',
        'approval_reminded_at' => 'datetime',
        'activated_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function member() { return $this->belongsTo(Member::class); }

    public function charges() { return $this->hasMany(DigiAutopayCharge::class)->orderByDesc('id'); }
}
