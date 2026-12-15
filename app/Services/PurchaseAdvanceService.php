<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchaseAdvance;
use App\Models\PurchaseAdvancePayment;
use App\Models\Vendor;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Advance payment vouchers to vendors (board 2026-12-15). Nothing here moves stock: the goods
 * are entered on Purchases when they arrive, and the voucher is linked to that purchase.
 */
class PurchaseAdvanceService
{
    /**
     * @param array $data vendor_id, voucher_date?, item_type, material, job_title, catalog_product_id?, purity?,
     *                    rate, quantity, unit?, net_total?, expected_on?, attachments?, notes?, created_by?,
     *                    and the first payment: amount, mode, reference_no?, paid_on?, attachment?
     */
    public function create(array $data): PurchaseAdvance
    {
        abort_unless(Vendor::whereKey((int) ($data['vendor_id'] ?? 0))->exists(), 422, 'Pick the vendor.');
        abort_unless(isset(PurchaseAdvance::MATERIALS[$data['material'] ?? '']), 422, 'Pick the material.');
        abort_if(blank($data['job_title'] ?? null), 422, 'Enter the job work title.');
        $rate = round((float) ($data['rate'] ?? 0), 2);
        $quantity = round((float) ($data['quantity'] ?? 0), 4);
        abort_if($rate <= 0 || $quantity <= 0, 422, 'Enter the rate and the quantity.');
        // the net total is rate × quantity unless the vendor's own figure (making, tax …) is typed
        $net = round((float) ($data['net_total'] ?? 0), 2) ?: round($rate * $quantity, 2);
        abort_if($net <= 0, 422, 'Enter the net total.');

        return DB::transaction(function () use ($data, $rate, $quantity, $net) {
            $advance = PurchaseAdvance::create([
                'voucher_no' => 'PADV-' . str_pad((string) ((int) PurchaseAdvance::lockForUpdate()->max('id') + 1), 6, '0', STR_PAD_LEFT),
                'voucher_date' => Carbon::parse($data['voucher_date'] ?? now())->toDateString(),
                'vendor_id' => (int) $data['vendor_id'],
                'item_type' => isset(PurchaseAdvance::ITEM_TYPES[$data['item_type'] ?? '']) ? $data['item_type'] : 'jewelry',
                'material' => $data['material'],
                'job_title' => mb_substr(trim((string) $data['job_title']), 0, 200),
                'catalog_product_id' => ($data['catalog_product_id'] ?? null) ?: null,
                'purity' => filled($data['purity'] ?? null) ? mb_substr(trim((string) $data['purity']), 0, 20) : null,
                'rate' => $rate,
                'quantity' => $quantity,
                'unit' => ($data['unit'] ?? 'g') === 'pcs' ? 'pcs' : 'g',
                'net_total' => $net,
                'expected_on' => ($data['expected_on'] ?? null) ? Carbon::parse($data['expected_on'])->toDateString() : null,
                'attachments' => array_values(array_filter((array) ($data['attachments'] ?? []))) ?: null,
                'notes' => ($data['notes'] ?? null) ?: null,
                'status' => PurchaseAdvance::STATUS_OPEN,
                'created_by' => $data['created_by'] ?? auth()->id(),
            ]);
            $this->pay($advance, $data);

            return $advance->fresh();
        });
    }

    /** The advance itself or a top-up — also after the goods came, until the net total is paid. */
    public function pay(PurchaseAdvance $advance, array $data): PurchaseAdvancePayment
    {
        $amount = round((float) ($data['amount'] ?? 0), 2);
        abort_if($amount <= 0, 422, 'Enter the amount paid.');
        $mode = (string) ($data['mode'] ?? 'bank');
        abort_unless(isset(PurchaseAdvancePayment::MODES[$mode]), 422, 'Pick how the vendor was paid.');
        $reference = BranchOrderService::normalizeUrn($data['reference_no'] ?? null);
        abort_if($mode !== 'cash' && $reference === null, 422, 'Enter the UTR / cheque number of the payment.');

        return DB::transaction(function () use ($advance, $data, $amount, $mode, $reference) {
            $advance = PurchaseAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            abort_if($advance->status === PurchaseAdvance::STATUS_CANCELLED, 422, 'This voucher is cancelled.');
            abort_if($amount > $advance->balance() + 0.004, 422,
                'Only ₹' . Money::group($advance->balance()) . ' is left to pay on ' . $advance->voucher_no . '.');
            abort_if($reference !== null && $advance->payments()->where('reference_no', $reference)->exists(), 422,
                'Reference ' . $reference . ' is already entered on this voucher.');

            $payment = PurchaseAdvancePayment::create([
                'purchase_advance_id' => $advance->id,
                'amount' => $amount,
                'mode' => $mode,
                'reference_no' => $reference,
                'paid_on' => Carbon::parse($data['paid_on'] ?? now())->toDateString(),
                'attachment' => ($data['attachment'] ?? null) ?: null,
                'note' => filled($data['note'] ?? null) ? mb_substr((string) $data['note'], 0, 255) : null,
                'created_by' => $data['created_by'] ?? auth()->id(),
            ]);
            $advance->increment('paid_amount', $amount);

            return $payment;
        });
    }

    /** The goods arrived: the voucher closes, linked to the purchase entry when there is one. */
    public function receive(PurchaseAdvance $advance, ?int $purchaseId = null, ?string $note = null): PurchaseAdvance
    {
        return DB::transaction(function () use ($advance, $purchaseId, $note) {
            $advance = $this->lockOpen($advance);
            if ($purchaseId) {
                abort_unless(Purchase::whereKey($purchaseId)->where('vendor_id', $advance->vendor_id)->exists(), 422,
                    'That purchase is of another vendor.');
            }
            $advance->update(['status' => PurchaseAdvance::STATUS_RECEIVED, 'purchase_id' => $purchaseId ?: null] + $this->closing($note));

            return $advance;
        });
    }

    /** The booking is called off; $refunded = what the vendor gave back. */
    public function cancel(PurchaseAdvance $advance, string $reason, float $refunded = 0.0): PurchaseAdvance
    {
        abort_if(blank($reason), 422, 'Give the reason for the cancellation.');

        return DB::transaction(function () use ($advance, $reason, $refunded) {
            $advance = $this->lockOpen($advance);
            $refunded = round($refunded, 2);
            abort_if($refunded < 0 || $refunded > (float) $advance->paid_amount + 0.004, 422,
                'The vendor was paid ₹' . Money::group((float) $advance->paid_amount) . ' — the refund cannot be more.');
            $advance->update(['status' => PurchaseAdvance::STATUS_CANCELLED, 'refunded_amount' => $refunded] + $this->closing($reason));

            return $advance;
        });
    }

    /** The voucher on paper: what was booked, with whom, and every payment. */
    public function pdf(PurchaseAdvance $advance): \Barryvdh\DomPDF\PDF
    {
        $money = fn ($v) => '₹' . Money::group((float) $v);
        $sections = [
            ['heading' => 'Voucher ' . $advance->voucher_no, 'kv' => array_filter([
                'Date' => $advance->voucher_date?->format('d M Y'),
                'Status' => PurchaseAdvance::STATUSES[$advance->status] ?? $advance->status,
                'Vendor' => $advance->vendor?->name,
                'Vendor phone' => $advance->vendor?->phone,
                'Vendor GSTIN' => $advance->vendor?->gst_no,
                'Booking' => PurchaseAdvance::ITEM_TYPES[$advance->item_type] ?? $advance->item_type,
                'Job work title' => $advance->job_title,
                'Product' => $advance->productLabel(),
                'Material' => PurchaseAdvance::MATERIALS[$advance->material] ?? $advance->material,
                'Purity' => $advance->purity,
                'Rate' => $money($advance->rate),
                'Quantity' => $advance->quantityLabel(),
                'Net total' => $money($advance->net_total),
                'Paid' => $money($advance->paid_amount),
                'Balance' => $money($advance->balance()),
                'Returned by the vendor' => $advance->refunded_amount !== null ? $money($advance->refunded_amount) : null,
                'Expected delivery' => $advance->expected_on?->format('d M Y'),
                'Purchase #' => $advance->purchase?->ref_no,
                'Notes' => $advance->notes,
            ], fn ($v) => filled($v))],
            ['heading' => 'Payments', 'columns' => ['#', 'Paid on', 'Paid by', 'UTR / cheque number', 'Amount'],
                'rows' => $advance->payments->values()->map(fn ($p, $i) => [(string) ($i + 1), $p->paid_on?->format('d M Y'),
                    PurchaseAdvancePayment::MODES[$p->mode] ?? $p->mode, $p->reference_no, $money($p->amount)])->all()],
        ];

        return \Barryvdh\DomPDF\Facade\Pdf::setOptions(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans'], true)
            ->loadView('pdf.sections', ['title' => 'Advance Payment Voucher', 'sections' => $sections, 'generatedAt' => now()->toDayDateTimeString()])
            ->setPaper('a4');
    }

    protected function lockOpen(PurchaseAdvance $advance): PurchaseAdvance
    {
        $advance = PurchaseAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
        abort_unless($advance->status === PurchaseAdvance::STATUS_OPEN, 422, 'This voucher is already closed.');

        return $advance;
    }

    protected function closing(?string $note): array
    {
        return ['closing_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null, 'closed_by' => auth()->id(), 'closed_at' => Carbon::now()];
    }
}
