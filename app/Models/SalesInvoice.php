<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesInvoice extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    /** Do the lines of this bill hold grams (made here, "INV-…") or pieces (old-system number)? */
    public static function holdsGrams(?string $billNo): bool
    {
        return str_starts_with(strtoupper(trim((string) $billNo)), 'INV-');
    }

    protected $casts = [
        'date' => 'date',
        'cross_total' => 'decimal:2',
        'discount' => 'decimal:2',
        'net_total' => 'decimal:2',
        'sgst' => 'decimal:2',
        'cgst' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'received' => 'decimal:2',
        'gold_rate' => 'decimal:2',
        'silver_rate' => 'decimal:2',
        'diamond_rate' => 'decimal:2',
        'cancelled_at' => 'datetime',
    ];

    public function customer() { return $this->belongsTo(Member::class, 'customer_member_id'); }
    /** The distributor whose cash wallet paid the bill (or a part of it). */
    public function walletMember() { return $this->belongsTo(Member::class, 'wallet_member_id'); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function plan() { return $this->belongsTo(Plan::class); }
    public function lines() { return $this->hasMany(SaleLine::class, 'invoice_id'); }

    /** The bond (contract) this bill opened — they share the invoice number. */
    public function bond() { return $this->hasOne(Bond::class, 'invoice_no', 'invoice_no'); }

    /**
     * Tax invoices raised when this bill's gold QR was redeemed (sale → bond → redemption).
     * A bill redeemed in parts has several.
     */
    public function redemptionInvoices()
    {
        return $this->hasManyThrough(RedemptionInvoice::class, Bond::class, 'invoice_no', 'bond_id', 'invoice_no', 'id');
    }

    /**
     * The ONE redeemed invoice that belongs to this bill (user 2026-11-17: "show the matched
     * one, hide the others"). A Gold Saving contract collects a redeemed invoice for every
     * monthly QR, all booked against the joining bill; the bill's own is the one raised for
     * the QR minted at billing, and where the old system kept no QR link, the first one raised.
     */
    public function matchedRedemption(): ?RedemptionInvoice
    {
        $all = $this->redemptionInvoices->sortBy([['invoice_date', 'asc'], ['id', 'asc']])->values();

        return $all->first(fn (RedemptionInvoice $r) => $r->qr && $r->qr->kind !== 'renewal' && $r->qr->invoice_no === $this->invoice_no)
            ?? $all->first();
    }
}
