<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One debit of a Digi Market AutoPay plan: raised today, captured (or failed) about a day later. */
class DigiAutopayCharge extends Model
{
    public const STATUS_RAISED = 'raised';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'raised_on' => 'date',
        'is_first' => 'boolean',
    ];

    public function autopay() { return $this->belongsTo(DigiAutopay::class, 'digi_autopay_id'); }

    public function member() { return $this->belongsTo(Member::class); }

    public function purchase() { return $this->belongsTo(DigiGoldPurchase::class, 'digi_gold_purchase_id'); }
}
