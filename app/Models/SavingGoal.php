<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A saving goal on the Digi Market purse (board 2026-12-02): a target weight of gold or silver
 * by a date. Progress is the purse itself — nothing is locked or moved by a goal.
 */
class SavingGoal extends Model
{
    public const ACTIVE = 'active';

    public const ACHIEVED = 'achieved';

    public const CLOSED = 'closed';

    protected $guarded = [];

    protected $casts = [
        'target_grams' => 'decimal:4',
        'start_grams' => 'decimal:4',
        'target_date' => 'date',
        'achieved_at' => 'datetime',
    ];

    public function member() { return $this->belongsTo(Member::class); }
}
