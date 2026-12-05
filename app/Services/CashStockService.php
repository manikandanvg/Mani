<?php

namespace App\Services;

use App\Models\CatalogProduct;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;

/**
 * One place that adds to / takes from a branch's CASH STOCK (₹ held as the `cash` catalog item)
 * and writes the movement. The balance MAY go below zero: the branch then owes Head Office and
 * tops it up through an order request (user 2026-11-22, again 2026-12-05).
 */
class CashStockService
{
    /**
     * @param  float  $amount  signed: + adds, − deducts
     * @return StockMovement|null null when nothing moved (zero amount, or no cash catalog item exists)
     */
    public static function adjust(int $branchId, float $amount, string $refType, int $refId, string $note, ?int $userId = null): ?StockMovement
    {
        $amount = round($amount, 2);
        if ($branchId <= 0 || abs($amount) < 0.005) {
            return null;
        }
        $stock = Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->lockForUpdate()->orderByDesc('quantity')->first();
        if (! $stock) {
            $cp = CatalogProduct::where('material', 'cash')->orderByDesc('is_active')->orderBy('id')->first();
            if (! $cp) {
                return null;
            }
            $stock = Stock::firstOrCreate(['branch_id' => $branchId, 'catalog_product_id' => $cp->id, 'order_line_id' => 0], ['quantity' => 0]);
        }
        $amount > 0 ? $stock->increment('quantity', $amount) : $stock->decrement('quantity', -$amount);

        return StockMovement::create([
            'branch_id' => $branchId,
            'catalog_product_id' => $stock->catalog_product_id,
            'type' => 'adjustment',
            'qty_change' => $amount,
            'balance_after' => $stock->fresh()->quantity,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'note' => mb_substr($note, 0, 200),
            'moved_on' => Carbon::now()->toDateString(),
            'created_by' => $userId ?? auth()->id(),
        ]);
    }
}
