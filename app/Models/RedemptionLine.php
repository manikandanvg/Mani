<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RedemptionLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'unit_weight' => 'decimal:4',
        'quantity' => 'decimal:3',
        'rate' => 'decimal:2',
        'making' => 'decimal:2',
        'wastage' => 'decimal:2',
        'gst_pct' => 'decimal:3',
        'amount' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    /**
     * The line as "Wt (g) × Qty pieces at a piece price", whatever way it was stored.
     *
     * A QR of billed stock (RedemptionService::cartFromSale) keeps the GRAMS in `quantity` and no
     * unit_weight: one 10 g silver coin printed as "Wt 0 / Qty 10" (board 2026-12-15). The stored
     * figures stay; the weight of one piece is read from the catalogue item.
     *
     * @return array{weight: float, pieces: float, rate: float}
     */
    public function display(): array
    {
        $weight = (float) $this->unit_weight;
        $qty = (float) $this->quantity;
        if ($weight > 0 || $qty <= 0 || strtolower((string) $this->material) === 'cash') {
            return ['weight' => $weight, 'pieces' => $qty, 'rate' => (float) $this->rate];
        }
        $lot = self::splitGrams($qty, (float) ($this->catalogProduct?->unitWeight() ?? 0));

        return $lot + ['rate' => round((float) $this->amount / $lot['pieces'], 2)];
    }

    /**
     * Grams into pieces of $unit grams; also used by the GST auditor register.
     *
     * @return array{weight: float, pieces: float}
     */
    public static function splitGrams(float $grams, float $unit): array
    {
        $pieces = $unit > 0 ? round($grams / $unit, 3) : 0.0;
        if ($pieces >= 1 && abs($pieces - round($pieces)) < 0.002) {
            return ['weight' => $unit, 'pieces' => round($pieces)];
        }

        // not a whole number of the catalogue piece: one lot of that many grams
        return ['weight' => $grams, 'pieces' => 1.0];
    }

    public function invoice() { return $this->belongsTo(RedemptionInvoice::class, 'redemption_invoice_id'); }
    public function catalogProduct() { return $this->belongsTo(CatalogProduct::class); }
}
