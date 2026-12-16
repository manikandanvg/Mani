<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jewellery bought at an expo: paid with what was frozen for it, the balance collected on the spot. */
class ExpoSale extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    public const MODES = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank' => 'Bank transfer'];

    protected $guarded = [];

    protected $casts = ['total' => 'decimal:2', 'credit_used' => 'decimal:2', 'collected' => 'decimal:2', 'cash_returned' => 'decimal:2', 'payments' => 'array', 'paid_with' => 'array',
        'otp_verified_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::created(fn (self $s) => $s->forceFill(['sale_no' => 'EXS-' . str_pad((string) $s->id, 4, '0', STR_PAD_LEFT)])->saveQuietly());
    }

    public function expo()
    {
        return $this->belongsTo(Expo::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function lines()
    {
        return $this->hasMany(ExpoSaleLine::class);
    }

    /** The Head Office tax invoice of this checkout — cancelled together with it. */
    public function invoice()
    {
        return $this->hasOne(RedemptionInvoice::class)->withTrashed();
    }

    /** The frozen bills / QRs / wallets it was paid with. */
    public function items()
    {
        return $this->hasMany(ExpoEntryItem::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
