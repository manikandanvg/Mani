<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The settlement of a TBP stage award (board 2026-12-02): one row per distributor per stage,
 * either "already given" (recorded only) or credited to the cash wallet.
 */
class TbpAward extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'wallet';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'already_given' => 'boolean',
        'given_on' => 'date',
    ];

    public function member() { return $this->belongsTo(Member::class); }

    public function rank() { return $this->belongsTo(Rank::class); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
