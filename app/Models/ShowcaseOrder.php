<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A dealer's Showcase order. Placed without payment; Head Office adds the transport charge and
 * approves, and the grand total is then taken from the branch's Digi cash or cash stock
 * (ShowcaseService). Status: pending → approved → dispatched → delivered; rejected / cancelled
 * before any payment; refunded when an approved order is called off.
 */
class ShowcaseOrder extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'orders';

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const DISPATCHED = 'dispatched';
    public const DELIVERED = 'delivered';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';

    public const STATUS_LABELS = [
        self::PENDING => 'Waiting for approval',
        self::APPROVED => 'Approved — paid',
        self::DISPATCHED => 'Dispatched',
        self::DELIVERED => 'Delivered',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
        self::REFUNDED => 'Cancelled — refunded',
    ];

    public const STATUS_COLORS = [
        self::PENDING => 'warning', self::APPROVED => 'info', self::DISPATCHED => 'primary', self::DELIVERED => 'success',
        self::REJECTED => 'danger', self::CANCELLED => 'gray', self::REFUNDED => 'gray',
    ];

    public const PAY_DIGI = 'digi_cash';
    public const PAY_CASH_STOCK = 'cash_stock';

    public const PAY_LABELS = [self::PAY_DIGI => 'Branch Digi cash', self::PAY_CASH_STOCK => 'Branch cash stock'];

    protected $guarded = [];

    protected $casts = [
        'items_total' => 'decimal:2',
        'transport_charge' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'decided_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function branch() { return $this->belongsTo(Branch::class); }
    public function items() { return $this->hasMany(ShowcaseOrderItem::class); }
    public function orderer() { return $this->belongsTo(User::class, 'ordered_by'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }

    public static function statusLabel(?string $s): string
    {
        return self::STATUS_LABELS[$s] ?? ucfirst((string) $s);
    }

    public static function payLabel(?string $p): string
    {
        return self::PAY_LABELS[$p] ?? ucfirst(str_replace('_', ' ', (string) $p));
    }

    /** "2 × Diary 2027, 1 × Shop kit" */
    public function itemsLine(): string
    {
        return $this->items->map(fn (ShowcaseOrderItem $i) => $i->qty . ' × ' . $i->name)->implode(', ');
    }
}
