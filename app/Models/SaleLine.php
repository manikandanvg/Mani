<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleLine extends Model
{
    public $timestamps = false;

    protected $casts = [
        'qty' => 'decimal:4',
        'making' => 'decimal:2',
        'wastage' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    /**
     * Pieces this line sold (cash: rupees). A bill made in this system ("INV-…") keeps the WEIGHT in
     * grams in `qty`; a bill carried over from the old system keeps the number of PIECES. Read as
     * grams, the one 100 mg coin of old bill 23178 went back into the stock as 10 (2026-12-17).
     */
    public function pieces(): float
    {
        $cp = CatalogProduct::withTrashed()->find($this->catalog_product_id);

        return $cp && SalesInvoice::holdsGrams($this->invoice?->invoice_no)
            ? $cp->piecesFromWeight((float) $this->qty)
            : (float) $this->qty;
    }

    public function invoice() { return $this->belongsTo(SalesInvoice::class, 'invoice_id'); }
    public function product() { return $this->belongsTo(Product::class); }
    public function catalogProduct() { return $this->belongsTo(CatalogProduct::class); }
}
