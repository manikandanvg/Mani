<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer sales return (board 2026-08-26): coins / metal a distributor takes back
 * from a customer — typically accumulated RD 100 mg gold coins applied as payment on a
 * customised order. Lifecycle: pending (agreed collection date & time) → collected
 * (coins in the branch's stock) → relayed (moved on to the supplier when the linked
 * order is approved); or cancelled.
 */
class SalesReturn extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'stock';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COLLECTED = 'collected';

    public const STATUS_RELAYED = 'relayed';

    public const STATUS_CANCELLED = 'cancelled';

    /** Board 2026-12-05: a pending QR taken back without coins — its value went to the branch cash stock. */
    public const STATUS_CASH_STOCK = 'cash_stock';

    /** A dealer's QR take-back waiting for Head Office: nothing invoiced, nothing moved yet (2026-12-06). */
    public const STATUS_QR_APPROVAL = 'qr_approval';

    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:4',
        'grams' => 'decimal:4',
        'rate' => 'decimal:2',
        'credit_value' => 'decimal:2',
        'convenience_charge' => 'decimal:2',   // the PCR amount: gold only, ₹50 a gram (board 2026-11-27)
        'total_value' => 'decimal:2',
        'cash_stock_credit' => 'decimal:2',    // QR taken back: added to the branch cash stock
        'settled_amount' => 'decimal:2',       // credited to the branch's Digi cash on collection
        'settled_at' => 'datetime',
        'otp_verified_at' => 'datetime',      // the distributor's code was checked when the return was typed
        'disbursed_amount' => 'decimal:2',     // passed on by the branch to the distributor's cash wallet
        'disbursed_at' => 'datetime',
        'collect_on' => 'datetime',
        'collected_at' => 'datetime',
        'relayed_at' => 'datetime',
    ];

    public function branch() { return $this->belongsTo(Branch::class); }

    public function member() { return $this->belongsTo(Member::class); }

    public function catalogProduct() { return $this->belongsTo(CatalogProduct::class); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    /** The customised order this return's value was applied to (if any). */
    public function orderRequest() { return $this->hasOne(BranchOrderRequest::class, 'sales_return_id'); }
}
