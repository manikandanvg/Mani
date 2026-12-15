<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment (the advance, or a top-up) on an advance payment voucher to a vendor. */
class PurchaseAdvancePayment extends Model
{
    public const MODES = ['bank' => 'Bank transfer', 'upi' => 'UPI', 'cheque' => 'Cheque', 'cash' => 'Cash'];

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_on' => 'date',
    ];

    public function advance() { return $this->belongsTo(PurchaseAdvance::class, 'purchase_advance_id'); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
