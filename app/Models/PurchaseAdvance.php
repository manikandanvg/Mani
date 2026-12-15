<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Advance payment voucher for a purchase (board 2026-12-15): Head Office pays a vendor in
 * advance to book a jewelry item or bullion, and tops it up until the goods arrive. The stock
 * itself is entered on Trade → Purchases; the voucher is then linked to that purchase.
 */
class PurchaseAdvance extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'stock';

    public const STATUS_OPEN = 'open';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = ['open' => 'Open', 'received' => 'Goods received', 'cancelled' => 'Cancelled'];

    public const ITEM_TYPES = ['jewelry' => 'Jewelry item', 'bullion' => 'Bullion (bar)'];

    public const MATERIALS = ['gold' => 'Gold', 'silver' => 'Silver', 'diamond' => 'Diamond', 'platinum' => 'Platinum', 'vessel' => 'Vessel', 'other' => 'Other'];

    public const UNITS = ['g' => 'Grams', 'pcs' => 'Pieces'];

    protected $guarded = [];

    protected $casts = [
        'voucher_date' => 'date',
        'expected_on' => 'date',
        'closed_at' => 'datetime',
        'attachments' => 'array',
        'rate' => 'decimal:2',
        'quantity' => 'decimal:4',
        'net_total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
    ];

    public function vendor() { return $this->belongsTo(Vendor::class)->withTrashed(); }

    public function catalogProduct() { return $this->belongsTo(CatalogProduct::class)->withTrashed(); }

    public function purchase() { return $this->belongsTo(Purchase::class); }

    public function payments() { return $this->hasMany(PurchaseAdvancePayment::class)->orderBy('paid_on')->orderBy('id'); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    public function closer() { return $this->belongsTo(User::class, 'closed_by'); }

    /** Still to be paid to the vendor. */
    public function balance(): float
    {
        return $this->status === self::STATUS_CANCELLED ? 0.0 : max(0.0, round((float) $this->net_total - (float) $this->paid_amount, 2));
    }

    public function quantityLabel(): string
    {
        return rtrim(rtrim(number_format((float) $this->quantity, 4, '.', ''), '0'), '.') . ($this->unit === 'pcs' ? ' pcs' : ' g');
    }

    public function productLabel(): ?string
    {
        return $this->catalogProduct
            ? trim($this->catalogProduct->code . ' — ' . \App\Support\Translatable::pick($this->catalogProduct->name), ' —')
            : null;
    }
}
