<?php

namespace App\Console\Commands;

use App\Models\BranchOrderLine;
use App\Models\BranchOrderRequest;
use App\Models\ForceCloseStock;
use App\Models\RedemptionInvoice;
use App\Models\SalesInvoice;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\BranchOrderService;
use App\Services\SalesCancelService;
use App\Support\Translatable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * User 2026-12-17 (Track Stock of Ponmayil): old-system documents count PIECES, and two routes
 * read that count as grams — one 100 mg coin became 10 pieces, one 2 g coin half a piece.
 *
 *   1. an old-system bill that was cancelled / force closed: pieces put back vs pieces billed;
 *   2. an approved restock order (ORD-): pieces added vs pieces on its redemption invoice;
 *   3. a pending restock order with the wrong weight (it would add the wrong pieces on approval).
 *
 *   php artisan stock:fix-piece-counts                report only
 *   php artisan stock:fix-piece-counts --branch=183   one branch (branch id)
 *   php artisan stock:fix-piece-counts --apply        post the corrections
 *
 * A stock correction is an "adjustment" movement with a note, against the same bill / order. A
 * pending order gets the right weight and value at its own rate. Idempotent: what was corrected is
 * counted in, so a second run finds nothing. An item Head Office adjusted by hand after the wrong
 * entry is only listed. Old-system LEG- orders: legacy:audit-approved-orders.
 */
class StockFixPieceCounts extends Command
{
    protected $signature = 'stock:fix-piece-counts {--apply : write the corrections (default = report only)} {--branch= : one branch only (branch id)}';

    protected $description = 'Find and correct stock entries where an old-system piece count was read as grams';

    /** @var array<string, array{0: float, 1: float}> "branch|product" => [stock now, after the corrections] */
    protected array $running = [];

    /** @var array<int, array> documents a person has to look at; never changed here */
    protected array $manual = [];

    protected array $products = [];

    protected array $branches = [];

    public function handle(): int
    {
        $this->running = $this->manual = [];
        $this->products = \App\Models\CatalogProduct::withTrashed()->get()->keyBy('id')->all();
        $this->branches = DB::table('branches')->pluck('name', 'id')->all();
        $this->line('Database ' . DB::connection()->getDatabaseName() . ' — ' . now()->format('d M Y H:i'));

        $run = function (): array {
            return [$this->cancelledBills(), $this->approvedOrders(), $this->pendingOrders()];
        };
        // all or nothing
        [$bills, $orders, $pending] = $this->option('apply') ? DB::transaction($run) : $run();

        $head = ['Document', 'Branch', 'Item', 'Due (pcs)', 'Entered', 'Correction', 'Branch stock'];
        $this->section('1. Cancelled / force-closed old-system bills', $head, $bills);
        $this->section('2. Approved restock orders', $head, $orders);
        $this->section('3. Pending restock orders (no stock moved yet)', ['Order', 'Branch', 'Item', 'Due (pcs)', 'Order has', 'Order value'], $pending);
        if ($this->manual) {
            $this->section('To be checked by hand — not changed', ['Document', 'Branch', 'Why'], $this->manual);
        }

        $net = [];
        foreach ($this->running as $key => [$now, $after]) {
            [$branchId, $productId] = array_map('intval', explode('|', $key));
            $net[] = [$this->branch($branchId), $this->item($productId), $this->n($now), $this->n($after),
                $after < -0.0001 ? 'BELOW ZERO — already sold / redeemed' : ''];
        }
        usort($net, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $this->section('Stock per branch and item', ['Branch', 'Item', 'Before', 'After', ''], $net);
        $this->line($this->option('apply') ? '<info>Applied.</info>'
            : '<comment>Report only — nothing written. Re-run with --apply to write it.</comment>');

        return self::SUCCESS;
    }

    protected function cancelledBills(): array
    {
        $rows = [];
        $service = app(SalesCancelService::class);
        $moves = $this->metalMoves(['sale_cancel', ForceCloseStock::MOVEMENT_REF]);
        $invoices = SalesInvoice::with('lines')->whereIn('id', $moves->pluck('ref_id')->unique())->get()
            ->reject(fn (SalesInvoice $i) => SalesInvoice::holdsGrams($i->invoice_no))->keyBy('id');

        foreach ($moves->whereIn('ref_id', $invoices->keys())->groupBy(fn ($m) => $m->ref_type . '|' . $m->ref_id . '|' . $m->branch_id) as $group) {
            $first = $group->first();
            $invoice = $invoices[$first->ref_id];
            $due = $service->soldPieces($invoice);
            foreach ($group->groupBy('catalog_product_id') as $productId => $entries) {
                if (! isset($due[$productId])) {
                    $this->manual[] = ['Bill ' . $invoice->invoice_no, $this->branch($first->branch_id), $this->item($productId) . ' was put back but is not on the bill'];

                    continue;
                }
                $row = $this->correct('Bill ' . $invoice->invoice_no, $first, (int) $productId, (float) $due[$productId], (float) $entries->sum('qty_change'));
                if ($row) {
                    $rows[] = $row;
                    if ($this->option('apply')) {
                        // the Force Close register shows what Head Office received
                        ForceCloseStock::whereIn('stock_movement_id', $entries->pluck('id'))->where('kind', 'bill_stock')
                            ->update(['quantity' => $due[$productId]]);
                    }
                }
            }
        }

        return $rows;
    }

    protected function approvedOrders(): array
    {
        $rows = [];
        $orders = $this->restockOrders('approved');
        $moves = $this->metalMoves(['branch_order', 'branch_order_undo'])->whereIn('ref_id', $orders->keys())->groupBy('ref_id');
        foreach ($orders as $order) {
            $due = $this->dueOf($order);
            $entered = $moves->get($order->id, collect())->where('branch_id', $order->branch_id)->groupBy('catalog_product_id');
            if (! $this->sameItems($order, array_keys($due), $entered->keys()->all())) {
                continue;
            }
            foreach ($entered as $productId => $entries) {
                $row = $this->correct($order->request_no, $entries->firstWhere('ref_type', 'branch_order') ?? $entries->first(),
                    (int) $productId, $due[$productId], (float) $entries->sum('qty_change'));
                if ($row) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    protected function pendingOrders(): array
    {
        $rows = [];
        foreach ($this->restockOrders('pending') as $order) {
            $due = $this->dueOf($order);
            $lines = $order->lines->filter(fn ($l) => $this->isMetal($l->catalog_product_id));
            if (! $this->sameItems($order, array_keys($due), $lines->pluck('catalog_product_id')->all())) {
                continue;
            }
            $byProduct = $lines->groupBy('catalog_product_id');
            $wrong = $byProduct->filter(fn ($g, $id) => abs($this->products[$id]->piecesFromWeight((float) $g->sum('weight')) - $due[$id]) > 0.001);
            if ($wrong->isEmpty()) {
                continue;
            }
            if ($wrong->contains(fn ($g) => $g->count() > 1)) {
                $this->manual[] = [$order->request_no, $this->branch($order->branch_id), 'the same item stands on more than one line'];

                continue;
            }
            $was = (float) $order->grand_total;
            $shown = [];
            foreach ($wrong as $productId => $g) {
                $cp = $this->products[$productId];
                $line = $g->first();
                $shown[] = [$this->item($productId), $this->n($due[$productId]), $this->n($cp->piecesFromWeight((float) $line->weight))];
                $line->weight = $cp->gramsFromPieces($due[$productId]);
                $line->line_total = round(array_sum($this->value($line)), 2);
            }
            $cross = $gst = 0.0;
            foreach ($order->lines as $line) {
                [$c, $g] = $this->value($line);
                $cross += $c;
                $gst += $g;
            }
            foreach ($shown as [$item, $pcs, $had]) {
                $rows[] = [$order->request_no, $this->branch($order->branch_id), $item, $pcs, $had,
                    number_format($was, 2) . ' → ' . number_format($cross + $gst, 2)];
            }
            if ($this->option('apply')) {
                $wrong->each(fn ($g) => $g->first()->save());
                $order->update(['cross_total' => round($cross, 2), 'gst_total' => round($gst, 2), 'grand_total' => round($cross + $gst, 2)]);
            }
        }

        return $rows;
    }

    /** One stock correction: the report row, or null when the entry is right. Writes it with --apply. */
    protected function correct(string $document, StockMovement $entry, int $productId, float $due, float $entered): ?array
    {
        $delta = round($due - $entered, 4);
        if (abs($delta) < 0.001) {
            return null;
        }
        $branchId = (int) $entry->branch_id;
        // Head Office set this item by hand after the wrong entry (AURA, YUTHISHA, SRI MURUGA on
        // live): that count already took the error out, a second correction would double it
        $byHand = StockMovement::where('ref_type', 'hq_adjustment')->where('branch_id', $branchId)
            ->where('catalog_product_id', $productId)->where('id', '>', $entry->id)->orderBy('id')->first();
        if ($byHand) {
            $this->manual[] = [$document, $this->branch($branchId), sprintf('%s: due %s, entered %s — Head Office already adjusted this item on %s (%s%s)',
                $this->item($productId), $this->n($due), $this->n($entered), $byHand->created_at?->format('d M Y'),
                (float) $byHand->qty_change > 0 ? '+' : '', $this->n((float) $byHand->qty_change))];

            return null;
        }
        $key = $branchId . '|' . $productId;
        $this->running[$key] ??= array_fill(0, 2, (float) Stock::where('branch_id', $branchId)
            ->where('catalog_product_id', $productId)->where('order_line_id', 0)->value('quantity'));
        $before = $this->running[$key][1];
        $after = $this->running[$key][1] = round($before + $delta, 4);

        if ($this->option('apply')) {
            $stock = Stock::where('branch_id', $branchId)->where('catalog_product_id', $productId)->where('order_line_id', 0)->lockForUpdate()->first()
                ?? Stock::create(['branch_id' => $branchId, 'catalog_product_id' => $productId, 'order_line_id' => 0, 'quantity' => 0]);
            $stock->increment('quantity', $delta);
            StockMovement::create([
                'branch_id' => $branchId, 'catalog_product_id' => $productId, 'type' => 'adjustment',
                'qty_change' => $delta, 'balance_after' => $stock->fresh()->quantity,
                'ref_type' => $entry->ref_type, 'ref_id' => $entry->ref_id,
                'note' => sprintf('Correction — %s is due %s piece(s), %s were entered', $document, $this->n($due), $this->n($entered)),
                'moved_on' => Carbon::now()->toDateString(),
            ]);
        }

        return [$document, $this->branch($branchId), $this->item($productId), $this->n($due), $this->n($entered),
            ($delta > 0 ? '+' : '') . $this->n($delta), $this->n($before) . ' → ' . $this->n($after) . ($after < -0.0001 ? '  BELOW ZERO' : '')];
    }

    /** @return \Illuminate\Support\Collection<int, BranchOrderRequest> */
    protected function restockOrders(string $status)
    {
        return BranchOrderRequest::with(['lines', 'redemptionInvoice.lines', 'redemptionInvoice.bond', 'redemptionInvoice.qr'])
            ->where('source', BranchOrderService::SOURCE_REDEMPTION)->where('status', $status)->whereNotNull('redemption_invoice_id')
            ->where('stock_given_manually', false)   // closed as given manually: it added nothing, by design
            ->whereNull('digi_credit')               // paid into the branch Digi cash instead of stock (2026-12-27)
            ->when($this->option('branch'), fn ($q, $id) => $q->where('branch_id', (int) $id))->orderBy('id')->get()
            ->filter(fn ($o) => $o->redemptionInvoice !== null)->keyBy('id');
    }

    /** Pieces the redemption handed out: catalog_product_id => pieces (gold and silver). */
    protected function dueOf(BranchOrderRequest $order): array
    {
        /** @var RedemptionInvoice $invoice */
        $invoice = $order->redemptionInvoice;
        $billNo = $invoice->bond?->invoice_no ?? $invoice->qr?->invoice_no;
        // no coin weight on the line = a cart copied from the bill: grams, or pieces of an old bill
        $inPieces = $billNo !== null && ! SalesInvoice::holdsGrams($billNo);
        $due = [];
        foreach ($invoice->lines as $l) {
            $id = (int) $l->catalog_product_id;
            if ($this->isMetal($id)) {
                $due[$id] = ($due[$id] ?? 0) + ((float) $l->unit_weight > 0 || $inPieces
                    ? (float) $l->quantity : $this->products[$id]->piecesFromWeight((float) $l->quantity));
            }
        }

        return $due;
    }

    protected function sameItems(BranchOrderRequest $order, array $due, array $has): bool
    {
        $has = array_unique(array_map('intval', $has));
        if (! array_diff($due, $has) && ! array_diff($has, $due)) {
            return true;
        }
        $names = fn (array $ids) => implode(', ', array_map(fn ($id) => $this->item($id), $ids)) ?: 'nothing';
        $this->manual[] = [$order->request_no, $this->branch($order->branch_id),
            'redeemed: ' . $names($due) . '; on the order: ' . $names($has)];

        return false;
    }

    /** [value before GST, GST] of an order line at its own rate and charges. */
    protected function value(BranchOrderLine $l): array
    {
        $cross = (float) $l->weight * (float) $l->rate * (1 + ((float) $l->making_charge_pct + (float) $l->wastage_charge_pct) / 100) + (float) $l->hallmark_charge;

        return [$cross, $cross * (float) $l->gst_pct / 100];
    }

    protected function metalMoves(array $refs)
    {
        $metal = array_keys(array_filter($this->products, fn ($p) => in_array($p->material, ['gold', 'silver'], true)));

        return StockMovement::whereIn('ref_type', $refs)->whereIn('catalog_product_id', $metal)
            ->when($this->option('branch'), fn ($q, $id) => $q->where('branch_id', (int) $id))->orderBy('id')->get();
    }

    protected function isMetal($productId): bool
    {
        return in_array(($this->products[(int) $productId] ?? null)?->material, ['gold', 'silver'], true);
    }

    protected function section(string $title, array $head, array $rows): void
    {
        $this->newLine();
        $this->line(($rows ? '<comment>' : '<info>') . $title . ': ' . count($rows) . ' line(s)' . ($rows ? '</comment>' : '</info>'));
        if ($rows) {
            $this->table($head, $rows);
        }
    }

    protected function branch($id): string
    {
        return ($this->branches[$id] ?? '?') . ' #' . $id;
    }

    protected function item($id): string
    {
        return isset($this->products[$id]) ? (string) Translatable::pick($this->products[$id]->name) : '#' . $id;
    }

    protected function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
    }
}
