<?php

namespace App\Console\Commands;

use App\Models\BranchOrderRequest;
use App\Models\RedemptionInvoice;
use App\Services\BranchOrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Board 2026-12-21 ("the restock gave double, sometimes triple"): the old system saved some
 * redemptions two to six times — the same bill and the same QR code — and each copy came over
 * as its own invoice with its own "Raise restock order". The EARLIEST invoice is the redemption;
 * the restock of every later copy is stock given again for coins that left once.
 *
 *   php artisan restock:fix-duplicates                    report only
 *   php artisan restock:fix-duplicates --branch=91        one branch (branch id)
 *   php artisan restock:fix-duplicates --apply            pending copies cancelled, approved copies undone
 *   php artisan restock:fix-duplicates --apply --allow-negative
 *        also where the branch already used the extra stock (its stock goes below zero —
 *        it owes those pieces and tops them up through an order)
 *
 * An approved copy is undone by BranchOrderService::undoRestock — every stock entry reversed, a
 * note on each, the order closed as cancelled. Idempotent: a second run finds nothing to do.
 */
class RestockFixDuplicates extends Command
{
    protected $signature = 'restock:fix-duplicates {--apply : write (default = report only)}
        {--allow-negative : undo even where the branch stock goes below zero}
        {--branch= : one branch only (branch id)}';

    protected $description = 'Restock orders of a redemption the old system saved more than once: cancel the pending ones, take back the approved ones';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $service = app(BranchOrderService::class);
        $branches = DB::table('branches')->pluck('name', 'id');

        $groups = DB::table('redemption_invoices')->whereNull('deleted_at')->whereNotNull('legacy_restock')->whereNotNull('bond_id')
            ->where('payment_reference', '<>', '')
            ->selectRaw('bond_id, payment_reference, MIN(id) AS original, COUNT(*) AS copies')
            ->groupBy('bond_id', 'payment_reference')->havingRaw('COUNT(*) > 1')->get();

        $rows = [];
        $done = ['cancelled' => 0, 'undone' => 0, 'left' => 0, 'open' => 0];
        foreach ($groups as $g) {
            $invoices = RedemptionInvoice::with('restockOrder')->whereNotNull('legacy_restock')->where('bond_id', $g->bond_id)
                ->where('payment_reference', $g->payment_reference)->orderBy('id')->get();
            $original = $invoices->first();
            foreach ($invoices->slice(1) as $copy) {
                if ($this->option('branch') && (int) $copy->branch_id !== (int) $this->option('branch')) {
                    continue;
                }
                /** @var BranchOrderRequest|null $order */
                $order = $copy->restockOrder;
                $reason = 'Invoice ' . $copy->invoice_no . ' is a copy of ' . $original->invoice_no . ' — the same QR saved ' . $g->copies . ' times in the old system';
                $result = '—';
                if (! $order) {
                    $result = 'no order — "Raise restock order" is closed for it';
                    $done['open']++;
                } elseif ($order->status === 'pending') {
                    $result = $apply ? 'CANCELLED' : 'would be cancelled';
                    $done['cancelled']++;
                    if ($apply) {
                        $order->update(['status' => 'cancelled', 'cancelled_at' => now(), 'decision_note' => mb_substr($reason, 0, 500)]);
                        \App\Services\Activity\ActivityLogger::log('orders', 'cancelled', 'Order ' . $order->request_no . ' cancelled — ' . $reason,
                            ['subject' => $order, 'details' => ['order' => $order->request_no, 'branch_id' => $order->branch_id]]);
                    }
                } elseif ($order->status === 'approved') {
                    DB::beginTransaction();
                    try {
                        $changes = $service->undoRestock($order, null, $reason, (bool) $this->option('allow-negative'), false, false);
                        $pieces = -1 * array_sum(array_map(fn ($c) => (int) $c['branch_id'] === (int) $order->branch_id ? $c['change'] : 0, $changes));
                        $below = collect($changes)->contains(fn ($c) => $c['balance'] < -0.0001);
                        $result = ($apply ? 'UNDONE' : 'would be undone') . ' — ' . rtrim(rtrim(number_format($pieces, 4, '.', ''), '0'), '.') . ' piece(s) taken back'
                            . ($below ? ', stock BELOW ZERO' : '');
                        $done['undone']++;
                        $apply ? DB::commit() : DB::rollBack();
                    } catch (\Throwable $e) {
                        DB::rollBack();
                        $result = 'LEFT: ' . $e->getMessage();
                        $done['left']++;
                    }
                } else {
                    continue;   // rejected / cancelled already
                }
                $rows[] = [($branches[$copy->branch_id] ?? '?') . ' #' . $copy->branch_id, $copy->invoice_no, $original->invoice_no
                    . ((int) $original->branch_id !== (int) $copy->branch_id ? ' (branch #' . $original->branch_id . ')' : ''),
                    $order ? $order->request_no . ' ' . $order->status : '—', $result];
            }
        }

        $this->line('Database ' . DB::connection()->getDatabaseName() . ' — ' . now()->format('d M Y H:i') . ' — '
            . $groups->count() . ' redemption(s) saved more than once in the old system');
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $this->table(['Branch', 'Copy invoice', 'Original', 'Restock order', 'Result'], $rows);
        $this->line(sprintf('%d pending order(s) %s, %d approved order(s) %s, %d left (see the reason), %d copies without an order.',
            $done['cancelled'], $apply ? 'cancelled' : 'to cancel', $done['undone'], $apply ? 'undone' : 'to undo', $done['left'], $done['open']));
        $this->line($apply ? '<info>Applied.</info>' : '<comment>Report only — nothing written. Re-run with --apply to write it.</comment>');

        return self::SUCCESS;
    }
}
