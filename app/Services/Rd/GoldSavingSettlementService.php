<?php

namespace App\Services\Rd;

use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\MemberContract;
use App\Models\RdEntry;
use App\Models\RdSettlement;
use App\Models\RedeemableQr;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\Charges\ChargeResolver;
use App\Services\ContractSettlementService;
use App\Services\Qr\RedeemableQrService;
use App\Services\RdCollectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gold Saving (G11 PLUS 1 / 2 / 3) settlement — Lord's board 2026-11-13.
 *
 * Never automatic: once the scheme date has expired Head Office settles it on the Settlements
 * page, because the saver must first hand back the 100 mg coins received during the scheme
 * (PLUS 1: every month's pieces, PLUS 2: the month-2 pieces).
 *
 *   coins back   a QR never redeemed is cancelled and counts as returned; redeemed coins are
 *                handed in at the settling branch and go into ITS stock; every coin not
 *                returned is deducted at the settlement day's 100 mg price.
 *   value        the dues actually paid (they differ month to month in PLUS 1), plus the bonus
 *                months at the FIRST month's due when earned, minus the missing coins.
 *   form         all dues paid → gold QR with bonus · 6 dues or more → gold QR, no bonus ·
 *                fewer than 6 → silver QR, no bonus.
 *
 * The QR is redeemed at the settlement day's price (it carries its own frozen price).
 */
class GoldSavingSettlementService
{
    /** Dues needed for a gold (rather than silver) settlement. */
    public const GOLD_MIN_DUES = 6;

    public static function isGoldSaving(MemberContract $contract): bool
    {
        return GoldSavingRules::variant($contract->plan) !== null;
    }

    public static function canSettle(MemberContract $contract, ?Carbon $today = null): bool
    {
        if (! self::isGoldSaving($contract) || $contract->bond_id === null || in_array($contract->status, ['cancelled', 'force_closed'], true)
            || $contract->bond?->status === 'cancelled') {
            return false;
        }
        // User 2026-11-19: the old system had no settlement at all — a contract it left 'closed'
        // (with or without a date) is still waiting for one. Only a close made HERE ends it.
        $closed = $contract->status === 'closed' || $contract->settled_on !== null;
        if ($closed && $contract->source !== MemberContract::SOURCE_LEGACY) {
            return false;
        }

        // Board 2026-12-09: settled one month after the contract's end date, not before.
        $due = ContractSettlementService::settlementDate($contract);
        if ($due !== null && $due->gt($today ?? Carbon::today())) {
            return false;
        }

        return ContractSettlementService::isExpired($contract, $today)
            && ! RdSettlement::where('bond_id', $contract->bond_id)->exists()
            && ! $contract->settlements()->exists();
    }

    /**
     * What the settlement would be. $coinsReturned = coins physically handed back (null = all
     * the redeemed ones).
     *
     * @return array<string, mixed>
     */
    public function quote(MemberContract $contract, ?int $coinsReturned = null): array
    {
        $plan = $contract->plan;
        $bond = $contract->bond;
        abort_unless($bond && self::isGoldSaving($contract), 422, 'Not a Gold Saving contract.');

        $duesTotal = (int) ($plan->validity_months ?: 11);
        $duesPaid = min($duesTotal, RdCollectionService::duesPaid($bond));
        $first = GoldSavingRules::firstDue($bond);
        // User 2026-12-21: never more than the scheme's dues — the joining payment and the first
        // (dues − 1) renewals. A renewal row beyond them is not part of the settlement.
        $paid = round($first + (float) RdEntry::where('bond_id', $bond->id)->orderBy('paid_on')->orderBy('id')
            ->limit(max(0, $duesTotal - 1))->pluck('value')->sum(), 2);

        $full = $duesPaid >= $duesTotal;
        $metal = $duesPaid >= self::GOLD_MIN_DUES ? 'gold' : 'silver';
        $bonus = $full ? round((int) $plan->settlement_bonus_months * $first, 2) : 0.0;

        // 100 mg pieces handed out during the scheme
        $piece = (float) $plan->rd_qr_grams;
        $count = fn ($qrs) => $piece > 0 ? (int) round((float) $qrs->sum('gram_worth') / $piece) : 0;
        $qrs = RedeemableQr::where('bond_id', $bond->id)->whereIn('status', ['pending', 'redeemed'])->get();
        // User 2026-12-21: coins redeemed in the OLD system count as well. Its redemption invoices
        // were imported without a QR row here; one whose QR is here follows that QR instead.
        $old = $this->oldSystemCoins($bond, $piece, $qrs);
        $qrs = $qrs->whereNotIn('id', $old['qr_ids']);
        $unredeemed = $count($qrs->where('status', 'pending'));
        $redeemed = $count($qrs->where('status', 'redeemed')) + $old['coins'];

        $returned = max(0, min($redeemed, $coinsReturned ?? $redeemed));
        $missing = $redeemed - $returned;
        $coinPrice = $missing > 0 ? GoldSavingRules::unitPrice($plan) : 0.0;
        $deduction = round($missing * $coinPrice, 2);

        return [
            'dues_paid' => $duesPaid, 'dues_total' => $duesTotal, 'first_due' => $first, 'paid_total' => $paid,
            'bonus_months' => $full ? (int) $plan->settlement_bonus_months : 0, 'bonus' => $bonus, 'metal' => $metal,
            'coins_given' => $unredeemed + $redeemed, 'coins_cancelled' => $unredeemed, 'coins_redeemed' => $redeemed,
            'coins_old_system' => $old['coins'],
            'coins_returned' => $returned, 'coins_missing' => $missing, 'coin_price' => $coinPrice, 'deduction' => $deduction,
            'worth' => max(0.0, round($paid + $bonus - $deduction, 2)),
        ];
    }

    /**
     * 100 mg coins of this bond redeemed in the OLD system: the gold on its imported redemption
     * invoices (legacy_restock set), a QR saved more than once there counted once. An invoice
     * whose QR is redeemed here is already counted by that QR; one whose QR is still pending here
     * was redeemed there — that QR is taken out of the "never redeemed" count (qr_ids).
     *
     * @return array{coins: int, qr_ids: array<int, int>}
     */
    protected function oldSystemCoins(\App\Models\Bond $bond, float $piece, $qrs): array
    {
        if ($piece <= 0) {
            return ['coins' => 0, 'qr_ids' => []];
        }
        $redeemedHere = $qrs->where('status', 'redeemed')->pluck('id')->all();
        $pendingHere = $qrs->where('status', 'pending')->pluck('id')->all();
        $grams = 0.0;
        $qrIds = [];
        $seen = [];
        $invoices = \App\Models\RedemptionInvoice::with('lines')->whereNotNull('legacy_restock')->where('bond_id', $bond->id)->orderBy('id')->get();
        foreach ($invoices as $inv) {
            $key = filled($inv->payment_reference) ? (string) $inv->payment_reference : 'inv' . $inv->id;
            if (isset($seen[$key]) || in_array((int) $inv->redeemable_qr_id, $redeemedHere, true)) {
                continue;
            }
            $seen[$key] = true;
            $grams += (float) $inv->lines->where('material', 'gold')->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_weight);
            if (in_array((int) $inv->redeemable_qr_id, $pendingHere, true)) {
                $qrIds[] = (int) $inv->redeemable_qr_id;
            }
        }

        return ['coins' => (int) round($grams / $piece), 'qr_ids' => $qrIds];
    }

    /**
     * Every due paid on the bond, oldest first — the joining bill, then each collection — for
     * the settlement popup (board 2026-11-15: "show the due paid sum amount").
     *
     * @return array<int, array{no: int, date: ?string, amount: float, branch: ?string}>
     */
    public function dues(MemberContract $contract): array
    {
        $bond = $contract->bond;
        if (! $bond) {
            return [];
        }
        $rows = [[
            'no' => 1, 'date' => $bond->bond_date ? Carbon::parse($bond->bond_date)->format('d M Y') : null,
            'amount' => GoldSavingRules::firstDue($bond), 'branch' => $bond->branch?->name,
        ]];
        foreach (RdEntry::with('branch')->where('bond_id', $bond->id)->orderBy('paid_on')->orderBy('id')->get() as $e) {
            $rows[] = ['no' => (int) $e->due_count ?: count($rows) + 1, 'date' => $e->paid_on ? Carbon::parse($e->paid_on)->format('d M Y') : null,
                'amount' => (float) $e->value, 'branch' => $e->branch?->name];
        }

        return $rows;
    }

    /**
     * $approvedWorth (board 2026-11-15): the amount Head Office approves on the form. The QR is
     * issued for it; the rule's own figure is kept beside it (rule_worth). Null = the rule amount.
     *
     * User 2026-11-19: $branchId is the contract's own branch — it takes the coins into its stock
     * and is the only branch (Head Office excepted) that may redeem the settlement QR.
     * $issueQr = false: Head Office paid by hand outside the system — coins and stock are handled
     * the same way, the settlement is recorded (mode 'manual'), no QR is issued.
     */
    public function settle(MemberContract $contract, int $branchId, ?int $coinsReturned = null, ?string $note = null, ?int $userId = null, ?Carbon $today = null, ?float $approvedWorth = null, bool $issueQr = true): RdSettlement
    {
        $today ??= Carbon::today();

        $row = DB::transaction(function () use ($contract, $branchId, $coinsReturned, $note, $userId, $today, $approvedWorth, $issueQr) {
            $contract = MemberContract::with(['plan', 'bond.plan'])->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::canSettle($contract, $today), 422, 'This Gold Saving contract cannot be settled: it is settled one month after its end date, or it is already settled.');

            abort_if(($held = \App\Models\ExpoEntryItem::holdOnBond((int) $contract->bond_id)) !== null, 422, (string) $held);

            $q = $this->quote($contract, $coinsReturned);
            $ruleWorth = $q['worth'];
            if ($approvedWorth !== null) {
                abort_if($approvedWorth <= 0, 422, 'The approved settlement amount must be greater than zero.');
                $q['worth'] = round($approvedWorth, 2);
            }
            abort_if($q['worth'] <= 0, 422, 'Nothing to settle: the coins not returned are worth more than the dues paid.');
            $bond = $contract->bond;
            $plan = $contract->plan;

            // coins back: unredeemed QRs are cancelled; returned coins join the settling branch's stock
            RedeemableQr::where('bond_id', $bond->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            if ($q['coins_returned'] > 0) {
                $this->stockIn($plan, $branchId, $q['coins_returned'], $contract, $today, $userId);
            }

            $qr = null;
            if ($issueQr) {
                $live = LiveRate::where('country', 'IN')->latest('effective_at')->first();
                $rate = (float) ($q['metal'] === 'silver' ? $live?->silver : $live?->gold);
                abort_if($rate <= 0, 422, 'No live ' . $q['metal'] . ' rate set — set it before settling.');
                $grams = $q['metal'] === 'gold'
                    ? app(ChargeResolver::class)->gramsForWorth($q['worth'], $rate)
                    : round($q['worth'] / 1.03 / $rate, 4);
                $qr = app(RedeemableQrService::class)->mintSettlementQr($bond, $q['worth'], $grams, $q['metal'], true, 'settlement', $branchId);
            }

            $row = RdSettlement::create([
                'member_contract_id' => $contract->id, 'bond_id' => $bond->id, 'member_id' => $contract->member_id ?: $bond->member_id,
                'branch_id' => $branchId, 'dues_paid' => $q['dues_paid'], 'dues_total' => $q['dues_total'],
                'first_due' => $q['first_due'], 'paid_total' => $q['paid_total'], 'bonus' => $q['bonus'],
                'coins_given' => $q['coins_given'], 'coins_cancelled' => $q['coins_cancelled'],
                'coins_returned' => $q['coins_returned'], 'coins_missing' => $q['coins_missing'],
                'coin_price' => $q['coin_price'], 'deduction' => $q['deduction'], 'worth' => $q['worth'], 'rule_worth' => $ruleWorth,
                'metal' => $q['metal'], 'mode' => $qr ? 'qr' : 'manual', 'redeemable_qr_id' => $qr?->id, 'settled_on' => $today->toDateString(),
                'note' => $note ? mb_substr($note, 0, 255) : null, 'created_by' => $userId,
            ]);

            $bond->update(['status' => 'closed']);
            $contract->update(['status' => 'closed', 'settled_on' => $today->toDateString()]);

            return $row;
        });

        // WhatsApp the settlement QR after commit — best effort, never undoes the settlement.
        if (! app()->runningUnitTests() && $row->qr) {
            try {
                app(RedeemableQrService::class)->deliver($row->qr, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $row;
    }

    /** Returned 100 mg coins → the settling branch's stock. */
    protected function stockIn($plan, int $branchId, int $coins, MemberContract $contract, Carbon $today, ?int $userId): void
    {
        $product = ($plan->rd_qr_product_id ? CatalogProduct::find($plan->rd_qr_product_id) : null)
            ?? CatalogProduct::where('material', 'gold')->where('default_weight', (float) $plan->rd_qr_grams)->orderBy('id')->first();
        abort_unless($product, 422, 'No catalogue item found for the ' . ((float) $plan->rd_qr_grams * 1000) . ' mg gold coin — returned coins cannot be stocked.');

        $stock = Stock::where('branch_id', $branchId)->where('catalog_product_id', $product->id)
            ->where(fn ($w) => $w->whereNull('order_line_id')->orWhere('order_line_id', 0))   // ordinary stock, not a customised piece
            ->lockForUpdate()->first()
            ?? Stock::create(['branch_id' => $branchId, 'catalog_product_id' => $product->id, 'quantity' => 0]);
        $stock->increment('quantity', $coins);

        StockMovement::create([
            'branch_id' => $branchId, 'catalog_product_id' => $product->id, 'type' => 'sales_return',
            'qty_change' => $coins, 'balance_after' => $stock->fresh()->quantity,
            'ref_type' => 'rd_settlement', 'ref_id' => $contract->id,
            'note' => 'Gold Saving settlement ' . $contract->contract_no . ': coins handed back',
            'moved_on' => $today->toDateString(), 'created_by' => $userId,
        ]);
    }
}
