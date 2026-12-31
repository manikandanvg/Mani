<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ShowcaseOrder;
use App\Models\ShowcaseProduct;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dealer Showcase orders (New Year announcement 2027, point 8; user 2027-01-01).
 *
 *   place()     the dealer's order — nothing is paid yet
 *   approve()   Head Office enters the transport charge; items + transport are taken from the
 *               branch's Digi cash or cash stock (the dealer's choice on the order). Neither
 *               balance may go below zero here: an order the branch cannot pay is not approved
 *   reject()    Head Office refuses a pending order — nothing was paid
 *   cancel()    the dealer withdraws a pending order
 *   refund()    Head Office calls off an approved (not yet dispatched) order — the money goes
 *               back where it came from
 *   dispatch() / deliver()   tracking
 */
class ShowcaseService
{
    /**
     * @param  array<int, array{product_id:int|string, qty:int|string}>  $lines
     */
    public function place(Branch $branch, ?User $by, array $lines, string $payFrom, ?string $address = null, ?string $note = null): ShowcaseOrder
    {
        abort_unless(isset(ShowcaseOrder::PAY_LABELS[$payFrom]), 422, 'Choose how the order is paid: branch Digi cash or cash stock.');

        $order = DB::transaction(function () use ($branch, $by, $lines, $payFrom, $address, $note) {
            $items = [];
            $total = 0.0;
            foreach ($lines as $l) {
                $qty = (int) ($l['qty'] ?? 0);
                if ($qty < 1) {
                    continue;
                }
                $p = ShowcaseProduct::active()->find((int) ($l['product_id'] ?? 0));
                abort_unless($p, 422, 'An item in the cart is no longer available — refresh the page.');
                abort_if($qty > 10000, 422, 'Quantity of ' . $p->name . ' is too large.');
                $line = round((float) $p->selling_price * $qty, 2);
                $items[] = [
                    'showcase_product_id' => $p->id, 'name' => $p->name, 'category' => $p->category,
                    'mrp' => $p->mrp, 'price' => $p->selling_price, 'qty' => $qty, 'line_total' => $line,
                ];
                $total += $line;
            }
            abort_if(! $items, 422, 'Add at least one item to the order.');

            $order = ShowcaseOrder::create([
                'order_no' => $this->nextOrderNo(),
                'branch_id' => $branch->id,
                'ordered_by' => $by?->id,
                'status' => ShowcaseOrder::PENDING,
                'pay_from' => $payFrom,
                'items_count' => array_sum(array_column($items, 'qty')),
                'items_total' => round($total, 2),
                'grand_total' => round($total, 2),
                'delivery_address' => filled($address) ? mb_substr(trim($address), 0, 500) : null,
                'note' => filled($note) ? mb_substr(trim($note), 0, 500) : null,
            ]);
            $order->items()->createMany($items);

            return $order;
        });

        ActivityLogger::log('orders', 'showcase_order_placed',
            'Showcase order ' . $order->order_no . ' placed by ' . $branch->name . ' — ₹' . Money::group((float) $order->items_total) . ' + transport',
            ['subject' => $order, 'details' => ['branch_id' => $branch->id, 'items_total' => (float) $order->items_total, 'pay_from' => $payFrom]]);

        return $order->fresh('items');
    }

    /** Head Office: add the transport charge, take the payment, approve. */
    public function approve(ShowcaseOrder $order, float $transport, ?string $adminNote = null, ?int $by = null): ShowcaseOrder
    {
        abort_if($transport < 0, 422, 'The transport charge cannot be negative.');
        $by ??= auth()->id();

        $order = DB::transaction(function () use ($order, $transport, $adminNote, $by) {
            $order = ShowcaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === ShowcaseOrder::PENDING, 422, 'Only an order waiting for approval can be approved.');
            $branch = Branch::whereKey($order->branch_id)->lockForUpdate()->firstOrFail();

            $transport = round($transport, 2);
            $grand = round((float) $order->items_total + $transport, 2);
            $this->take($order, $branch, $grand, $by);

            $order->update([
                'status' => ShowcaseOrder::APPROVED,
                'transport_charge' => $transport,
                'grand_total' => $grand,
                'paid_amount' => $grand,
                'admin_note' => filled($adminNote) ? mb_substr(trim($adminNote), 0, 500) : $order->admin_note,
                'decided_by' => $by,
                'decided_at' => Carbon::now(),
            ]);

            return $order;
        });

        ActivityLogger::log('orders', 'showcase_order_approved',
            'Showcase order ' . $order->order_no . ' approved — ₹' . Money::group((float) $order->grand_total) . ' (transport ₹' . Money::group((float) $order->transport_charge)
            . ') taken from ' . ShowcaseOrder::payLabel($order->pay_from) . ' of ' . ($order->branch?->name ?? 'branch'),
            ['subject' => $order, 'details' => ['branch_id' => $order->branch_id, 'grand_total' => (float) $order->grand_total, 'transport' => (float) $order->transport_charge, 'pay_from' => $order->pay_from, 'by' => $by]]);
        $this->tell($order, 'Showcase order approved',
            $order->order_no . ': ₹' . Money::group((float) $order->grand_total) . ' (incl. transport ₹' . Money::group((float) $order->transport_charge)
            . ') was taken from your ' . strtolower(ShowcaseOrder::payLabel($order->pay_from)) . '.');

        return $order;
    }

    public function reject(ShowcaseOrder $order, ?string $reason = null, ?int $by = null): ShowcaseOrder
    {
        $order = $this->close($order, ShowcaseOrder::REJECTED, $reason, $by ?? auth()->id());
        $this->tell($order, 'Showcase order rejected', $order->order_no . ' was not approved' . (filled($reason) ? ': ' . $reason : '.') . ' Nothing was deducted.');

        return $order;
    }

    /** The dealer withdraws its own order while it still waits for approval. */
    public function cancel(ShowcaseOrder $order, ?int $by = null): ShowcaseOrder
    {
        return $this->close($order, ShowcaseOrder::CANCELLED, null, $by ?? auth()->id());
    }

    /** Head Office calls off an approved order that has not left yet: the payment goes back. */
    public function refund(ShowcaseOrder $order, ?string $reason = null, ?int $by = null): ShowcaseOrder
    {
        $by ??= auth()->id();
        $order = DB::transaction(function () use ($order, $reason, $by) {
            $order = ShowcaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === ShowcaseOrder::APPROVED, 422, 'Only an approved order that is not dispatched yet can be refunded.');
            $branch = Branch::whereKey($order->branch_id)->lockForUpdate()->firstOrFail();
            $paid = round((float) $order->paid_amount, 2);
            if ($paid > 0) {
                if ($order->pay_from === ShowcaseOrder::PAY_DIGI) {
                    $branch->increment('digi_cash_balance', $paid);
                } else {
                    CashStockService::adjust((int) $branch->id, $paid, 'showcase_order', (int) $order->id, 'Refund — Showcase order ' . $order->order_no . ' cancelled', $by);
                }
            }
            $order->update([
                'status' => ShowcaseOrder::REFUNDED, 'paid_amount' => 0,
                'admin_note' => filled($reason) ? mb_substr(trim($reason), 0, 500) : $order->admin_note,
                'decided_by' => $by, 'decided_at' => Carbon::now(),
            ]);

            return [$order, $paid];
        });
        [$order, $paid] = $order;

        ActivityLogger::log('orders', 'showcase_order_refunded',
            'Showcase order ' . $order->order_no . ' cancelled after approval — ₹' . Money::group($paid) . ' returned to ' . ShowcaseOrder::payLabel($order->pay_from) . ' of ' . ($order->branch?->name ?? 'branch'),
            ['subject' => $order, 'details' => ['branch_id' => $order->branch_id, 'refunded' => $paid, 'pay_from' => $order->pay_from, 'reason' => $reason, 'by' => $by]]);
        $this->tell($order, 'Showcase order cancelled', $order->order_no . ': ₹' . Money::group($paid) . ' was returned to your ' . strtolower(ShowcaseOrder::payLabel($order->pay_from)) . '.');

        return $order;
    }

    public function dispatch(ShowcaseOrder $order, ?string $courier = null, ?string $trackingNo = null): ShowcaseOrder
    {
        $order = DB::transaction(function () use ($order, $courier, $trackingNo) {
            $order = ShowcaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === ShowcaseOrder::APPROVED, 422, 'Only an approved order can be dispatched.');
            $order->update([
                'status' => ShowcaseOrder::DISPATCHED, 'dispatched_at' => Carbon::now(),
                'courier' => filled($courier) ? mb_substr(trim($courier), 0, 120) : null,
                'tracking_no' => filled($trackingNo) ? mb_substr(trim($trackingNo), 0, 120) : null,
            ]);

            return $order;
        });
        $this->tell($order, 'Showcase order dispatched', $order->order_no . ' is on its way'
            . (filled($order->courier) ? ' by ' . $order->courier : '') . (filled($order->tracking_no) ? ' (tracking ' . $order->tracking_no . ')' : '') . '.');

        return $order;
    }

    public function deliver(ShowcaseOrder $order): ShowcaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = ShowcaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === ShowcaseOrder::DISPATCHED, 422, 'Only a dispatched order can be marked delivered.');
            $order->update(['status' => ShowcaseOrder::DELIVERED, 'delivered_at' => Carbon::now()]);

            return $order;
        });
    }

    /** What the branch holds in each purse — shown beside the payment choice. */
    public static function balances(?int $branchId): array
    {
        if (! $branchId) {
            return [ShowcaseOrder::PAY_DIGI => 0.0, ShowcaseOrder::PAY_CASH_STOCK => 0.0];
        }

        return [
            ShowcaseOrder::PAY_DIGI => round((float) (Branch::whereKey($branchId)->value('digi_cash_balance') ?? 0), 2),
            ShowcaseOrder::PAY_CASH_STOCK => round(BranchOrderService::cashStockBalance($branchId), 2),
        ];
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** Take the order total from the purse the dealer chose; refuse when it does not hold enough. */
    protected function take(ShowcaseOrder $order, Branch $branch, float $amount, ?int $by): void
    {
        if ($amount <= 0) {
            return;
        }
        if ($order->pay_from === ShowcaseOrder::PAY_DIGI) {
            $held = round((float) $branch->digi_cash_balance, 2);
            abort_if($held + 0.005 < $amount, 422, 'Not enough Digi cash: ' . $branch->name . ' holds ₹' . Money::group($held) . ', the order with transport is ₹' . Money::group($amount) . '.');
            $branch->decrement('digi_cash_balance', $amount);

            return;
        }
        $held = round(BranchOrderService::cashStockBalance((int) $branch->id), 2);
        abort_if($held + 0.005 < $amount, 422, 'Not enough cash stock: ' . $branch->name . ' holds ₹' . Money::group($held) . ', the order with transport is ₹' . Money::group($amount) . '.');
        $moved = CashStockService::adjust((int) $branch->id, -$amount, 'showcase_order', (int) $order->id, 'Showcase order ' . $order->order_no, $by);
        abort_if($moved === null, 422, 'The cash stock could not be debited — no cash item exists in the catalogue.');
    }

    protected function close(ShowcaseOrder $order, string $status, ?string $reason, ?int $by): ShowcaseOrder
    {
        $order = DB::transaction(function () use ($order, $status, $reason, $by) {
            $order = ShowcaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === ShowcaseOrder::PENDING, 422, 'This order is no longer waiting for approval.');
            $order->update([
                'status' => $status,
                'admin_note' => filled($reason) ? mb_substr(trim($reason), 0, 500) : $order->admin_note,
                'decided_by' => $by, 'decided_at' => Carbon::now(),
            ]);

            return $order;
        });
        ActivityLogger::log('orders', 'showcase_order_' . $status, 'Showcase order ' . $order->order_no . ' ' . $status . (filled($reason) ? ' — ' . $reason : ''),
            ['subject' => $order, 'details' => ['branch_id' => $order->branch_id, 'reason' => $reason, 'by' => $by]]);

        return $order;
    }

    /** Push + inbox to the dealer who runs the branch. */
    protected function tell(ShowcaseOrder $order, string $title, string $body): void
    {
        try {
            \App\Services\Push\Notifier::to($order->branch?->distributorUser?->memberAccount, 'order', $title, $body);
        } catch (\Throwable $e) {
            report($e);   // a failed notification never undoes the order
        }
    }

    protected function nextOrderNo(): string
    {
        $n = (int) ShowcaseOrder::max('id') + 1;
        do {
            $no = 'SHW-' . str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (ShowcaseOrder::where('order_no', $no)->exists());

        return $no;
    }
}
