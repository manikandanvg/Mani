<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment (the advance, or a top-up) on an advance payment voucher to a vendor. */
class PurchaseAdvancePayment extends Model
{
    /** Paid in material instead of money (user 2026-12-23): material, purity, weight and the bullion price are kept. */
    public const MATERIAL = 'material';

    public const MODES = ['bank' => 'Bank transfer', 'upi' => 'UPI', 'cheque' => 'Cheque', 'cash' => 'Cash', self::MATERIAL => 'Material'];

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_on' => 'date',
        'weight' => 'decimal:4',
        'rate' => 'decimal:2',
    ];

    /** "Gold 24K · 10.5 g × ₹14,000" — a material payment only. */
    public function materialLabel(): ?string
    {
        if ($this->mode !== self::MATERIAL) {
            return null;
        }
        $weight = rtrim(rtrim(number_format((float) $this->weight, 4, '.', ''), '0'), '.');

        return trim((PurchaseAdvance::MATERIALS[$this->material] ?? (string) $this->material) . ' ' . $this->purity) . ' · ' . $weight . ' g × ₹' . \App\Support\Money::group((float) $this->rate);
    }

    public function advance() { return $this->belongsTo(PurchaseAdvance::class, 'purchase_advance_id'); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
