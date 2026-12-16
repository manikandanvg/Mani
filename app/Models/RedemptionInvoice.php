<?php

namespace App\Models;

use App\Services\BranchOrderService;
use Illuminate\Database\Eloquent\Model;

/**
 * The tax invoice raised when a stock QR is redeemed — the real sale (legacy
 * tbl_qrsalesinvoice). See [[redeemable-stock-qr]] / RedemptionService.
 */
class RedemptionInvoice extends Model
{
    use \App\Models\Concerns\LogsActivity;
    // soft-deleted = CANCELLED (a redemption made by mistake, undone by Head Office — 2026-11-17);
    // the row and its number stay on record but drop out of every register.
    use \Illuminate\Database\Eloquent\SoftDeletes;

    public const ACTIVITY_CATEGORY = 'redemption';

    protected $guarded = [];

    protected $casts = [
        'invoice_date' => 'date',
        'gold_rate' => 'decimal:2',
        'silver_rate' => 'decimal:2',
        'frozen_gold_rate' => 'decimal:2',
        'frozen_silver_rate' => 'decimal:2',
        'frozen_on' => 'date',
        'taxable_total' => 'decimal:2',
        'cgst' => 'decimal:2',
        'sgst' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'dealer_created' => 'boolean',
    ];

    public function lines() { return $this->hasMany(RedemptionLine::class); }
    public function qr() { return $this->belongsTo(RedeemableQr::class, 'redeemable_qr_id'); }

    /**
     * The branch restock order raised for this redemption (if any) — raised here, or carried over
     * from the old system as a LEG- order (user 2026-11-16). Never more than one.
     */
    /** The sales return that took this invoice's QR back without coins — makes it a RE-SALES INVOICE (user 2026-12-06). */
    public function salesReturn()
    {
        return $this->hasOne(SalesReturn::class, 'redemption_invoice_id');
    }

    /** A QR taken back on Sales Returns, or a cancelled redemption: no coin left the branch, nothing to restock. */
    public const NO_STOCK_GIVEN = 'No restock order for this invoice — it was cancelled or taken back on Sales Returns, so no stock left the branch.';

    /** Raised at an expo checkout (user 2026-12-16): billed by Head Office, no stock moves, nothing to restock. */
    public function expoSale()
    {
        return $this->belongsTo(ExpoSale::class);
    }

    public function isResale(): bool
    {
        return $this->salesReturn !== null;
    }

    public function restockOrder()
    {
        return $this->hasOne(BranchOrderRequest::class, 'redemption_invoice_id');
    }
    public function bond() { return $this->belongsTo(Bond::class); }
    public function member() { return $this->belongsTo(Member::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
}
