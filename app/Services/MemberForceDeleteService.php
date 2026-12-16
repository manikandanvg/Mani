<?php

namespace App\Services;

use App\Models\Bond;
use App\Models\Branch;
use App\Models\BranchOrderLine;
use App\Models\CatalogProduct;
use App\Models\CbcEntry;
use App\Models\CommissionLedger;
use App\Models\ContractSettlement;
use App\Models\Member;
use App\Models\MemberContract;
use App\Models\MemberWallet;
use App\Models\RdEntry;
use App\Models\RdSettlement;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\ResellerCommission;
use App\Models\SalesInvoice;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WalletWithdrawal;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * FORCE DELETE of a member profile (user 2026-11-22). "Cancel invoice → also delete the member
 * profile" refuses as soon as the member has other bills, paid coupons, a redeemed QR … — this
 * is the super admin's way through, with everything on the table first:
 *
 *   statement()  every value issued against the member, over ALL their bills and contracts —
 *                redeemed QR value, Sales Incentive (IC), Promotional Incentive (CBC), dealer
 *                margins, settlements, Gold Saving instalments, wallet — and what happens to each:
 *                  reverse   not paid out yet: simply removed (as "Cancel invoice" does)
 *                  recover   paid into a wallet: taken back from that wallet …
 *                  charge    … and whatever was already WITHDRAWN (or handed over as goods)
 *                            is deducted from the CASH STOCK of the branch that issued the bill,
 *                            which may go below zero (user's ruling)
 *   delete()     does exactly that, cancels every bill / contract of the member and removes the
 *                profile (soft delete, logins closed). The full statement goes to the activity log.
 *
 * Still refused — nothing a force can settle in money: the member has a team (remove the direct
 * distributors first), runs a dealer branch, or a bill carries customized-order pieces / an Area
 * Distributor branch that cannot close. Withdrawal requests Head Office has not paid are
 * cancelled (the money returns to the wallet and is taken back from there); Digi metal and
 * whatever else is left in the member's own wallet is forfeited — all of it listed first.
 * The recovery is its own entry — a wallet debit or a cash-stock movement (ref_type force_delete).
 * Nothing of the member stays in the live tables (user 2026-11-22): DeletedMemberArchiver copies
 * the member's data to deleted_members / deleted_member_records first and removes the live rows
 * at the end. Bills stay as CANCELLED, and what other people were paid stays theirs.
 *
 * Board 2026-11-25: the statement covers ALL bills and contracts of the member (never only the
 * bill the button was pressed on). Each contract is CLOSED on the day of the force delete and
 * settled:  paid in + bonus due − already given to the member = balance payable to the member.
 * The figures are shown per contract before the admin confirms and are then kept as
 * closure_settlements rows. Nothing is paid by the system itself.
 *
 * User 2026-11-25 (same day, after the board):
 *   - the admin chooses: "delete the member + the rest of the contracts" (delete()) or THIS
 *     contract only (closeContract() — the member stays, only the bill of the row is closed);
 *     the statement shows all contracts or that one accordingly (statement($member, $only));
 *   - the settlement is a SEPARATE step: its amount is not shown in the force-delete popup. The
 *     contract stays on the Settlements page as "Force closed" (member_contracts.status
 *     force_closed, also after the member is gone) and is worked out and settled there.
 */
class MemberForceDeleteService
{
    public const MOVEMENT_REF = 'force_delete';

    /**
     * User 2026-11-25 (after the board's final decision): a force close does NOT deduct the
     * branch's stock — "the branch has ended up on the bill, it's enough". The stock of the bill
     * goes straight to Head Office; what was already withdrawn or handed over as goods stays
     * where it is (it still counts as "already given" in the member's closure settlement).
     * true = the ruling of 2026-11-22 (that value is deducted from the issuing branch's cash stock).
     */
    public const CHARGES_BRANCH = false;

    public function __construct(protected SalesCancelService $cancel)
    {
    }

    /** Reasons no force can get past, each a full sentence. Empty = the profile can be force deleted. */
    public function blockers(Member $member): array
    {
        $out = [];
        $code = $member->member_code;

        $directs = Member::where(fn ($q) => $q->where('upline_id', $member->id)->orWhere('referrer_id', $member->id))
            ->where('id', '!=', $member->id)->count();
        if ($directs > 0) {
            $out[] = $code . ' has ' . $directs . ' direct distributor' . ($directs === 1 ? '' : 's') . ' — remove '
                . ($directs === 1 ? 'that distributor' : 'those ' . $directs) . ' first, then try to delete ' . $code . ' again.';
        }

        $invoiceIds = $this->invoices($member)->pluck('id')->all();
        $opened = $invoiceIds ? Branch::whereIn('opened_invoice_id', $invoiceIds)->pluck('id')->all() : [];
        if (User::where('member_code', $code)->whereNotNull('branch_id')->whereNotIn('branch_id', $opened ?: [0])->exists()) {
            $out[] = $code . ' runs a dealer branch — close or re-assign that branch first.';
        }
        if (\App\Models\EmployeeProfile::withTrashed()->where('member_id', $member->id)->exists()) {
            $out[] = $code . ' is on the payroll — remove the employee record first.';
        }
        $expos = \App\Models\ExpoEntryItem::with('entry.expo')->where('member_id', $member->id)->unused()->get()->pluck('entry.expo.expo_no')->unique();
        if ($expos->isNotEmpty()) {
            $out[] = $code . ' has bills, QRs or wallet money frozen for expo ' . $expos->implode(', ') . ' — reject that application or cancel the expo first.';
        }
        foreach ($this->invoices($member) as $invoice) {
            if (BranchOrderLine::where('sales_invoice_id', $invoice->id)->exists()) {
                $out[] = 'Bill ' . $invoice->invoice_no . ' carries customized-order pieces — cancel the order flow first.';
            } elseif ($why = app(AreaDistributorService::class)->cancelBlocker($invoice)) {
                $out[] = 'Bill ' . $invoice->invoice_no . ': ' . $why;
            }
        }

        return $out;
    }

    /** Why this ONE bill cannot be force closed (the member stays, so a team does not matter). */
    public function billBlockers(SalesInvoice $invoice): array
    {
        $why = $this->cancel->blocker($invoice, true);

        return $why ? ['Bill ' . $invoice->invoice_no . ': ' . $why] : [];
    }

    /** The member's standing (not cancelled) bills, oldest first. */
    protected function invoices(Member $member)
    {
        return SalesInvoice::where('customer_member_id', $member->id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->orderBy('date')->orderBy('id')->get();
    }

    /** The member's cash-wallet withdrawals Head Office has not paid yet (pending / requested). */
    protected function unpaidWithdrawals(Member $member)
    {
        return WalletWithdrawal::where('member_id', $member->id)->where('wallet', '!=', 'branch_digi')
            ->whereIn('status', ['pending', 'requested'])->orderBy('id')->get();
    }

    /** The member's standing contracts (bonds), oldest first. */
    protected function bonds(Member $member)
    {
        return Bond::with('plan')->where('member_id', $member->id)->where('status', '!=', 'cancelled')->orderBy('bond_date')->orderBy('id')->get();
    }

    /**
     * Everything issued against the member and what a force delete does with it.
     *
     * @return array{
     *   member: Member, blockers: string[],
     *   bills: array<int, array{invoice_no:string, date:?string, branch:string, amount:float, plan:?string}>,
     *   rows: array<int, array{bill:string, branch_id:?int, branch:string, kind:string, detail:string, amount:float, action:string, recover:float, charge:float, wallet_member_id:?int, wallet_member:?string}>,
     *   totals: array{issued:float, reverse:float, recover:float, charge:float, forfeit:float},
     *   charges: array<int, array{branch_id:int, branch:string, amount:float, cash_stock:float, after:float}>,
     *   wallet_debits: array<int, array{member_id:int, member:string, amount:float}>,
     *   forfeit: array{cash:float, coupon:float, epin:float, gold_g:float, silver_g:float},
     *   settlements: array<int, array<string, mixed>>,
     *   settlement_totals: array{contributed:float, bonus:float, given:float, payable:float}
     * }
     */
    public function statement(Member $member, ?SalesInvoice $only = null): array
    {
        $rows = [];
        $bills = [];
        // $only = this bill / contract alone; the member and their other contracts are not touched
        $bonds = $only
            ? $this->bonds($member)->filter(fn ($b) => $b->invoice_no && $b->invoice_no === $only->invoice_no)->values()
            : $this->bonds($member);
        $invoices = ($only ? $this->invoices($member)->where('id', $only->id) : $this->invoices($member))->keyBy('invoice_no');
        $branchNames = [];
        $branchName = function (?int $id) use (&$branchNames) {
            if (! $id) {
                return '—';
            }

            return $branchNames[$id] ??= (string) (Branch::withTrashed()->find($id)?->name ?? 'Branch #' . $id);
        };
        // running cash still in each wallet while the rows are walked — one wallet may owe several rows
        $available = [];
        $walletCash = function (int $memberId) use (&$available): float {
            return $available[$memberId] ??= max(0.0, (float) (MemberWallet::find($memberId)?->cash_balance ?? 0));
        };
        $names = [];
        $memberName = function (?int $id) use (&$names) {
            if (! $id) {
                return null;
            }

            return $names[$id] ??= (($m = Member::withTrashed()->find($id)) ? $m->member_code . ' ' . $m->name : 'Member #' . $id);
        };
        // $own = the value reached the MEMBER (goods, a settlement, their own coupon) — it counts
        // as "already given" in the closure settlement of that contract (board 2026-11-25)
        $stockRows = [];
        $add = function (string $bill, ?int $branchId, string $kind, string $detail, float $amount, string $action, ?int $walletMemberId = null, bool $own = false)
            use (&$rows, &$available, $walletCash, $branchName, $memberName) {
            $amount = round($amount, 2);
            $recover = 0.0;
            $charge = 0.0;
            if ($action === 'recover') {
                // first from the wallet the money went to; what was withdrawn falls on the branch
                if ($walletMemberId) {
                    $recover = round(min($amount, $walletCash($walletMemberId)), 2);
                    $available[$walletMemberId] = round($available[$walletMemberId] - $recover, 2);
                }
                $charge = round($amount - $recover, 2);
            } elseif ($action === 'charge') {
                $charge = $amount;
            }
            $rows[] = [
                'bill' => $bill, 'branch_id' => $branchId, 'branch' => $branchName($branchId), 'kind' => $kind, 'detail' => $detail,
                'amount' => $amount, 'action' => $action, 'recover' => $recover, 'charge' => $charge,
                'wallet_member_id' => $walletMemberId, 'wallet_member' => $memberName($walletMemberId), 'own' => $own,
            ];
        };

        foreach ($invoices as $invoice) {
            $bills[] = [
                'invoice_no' => $invoice->invoice_no, 'date' => $invoice->date ? Carbon::parse($invoice->date)->format('d M Y') : null,
                'branch' => $branchName((int) $invoice->branch_id), 'amount' => (float) $invoice->grand_total,
                'plan' => $bonds->firstWhere('invoice_no', $invoice->invoice_no)?->plan?->code,
            ];
        }

        // ── the member's own wallet withdrawals still on the way ──
        // not yet paid by Head Office → the request is cancelled, the money is back in the wallet
        // (and so can be taken back below); already paid to the branch → it counts as withdrawn
        $unpaid = $only ? collect() : $this->unpaidWithdrawals($member);
        if ($unpaid->isNotEmpty()) {
            $back = round((float) $unpaid->sum('amount'), 2);
            $available[$member->id] = round($walletCash($member->id) + $back, 2);
            $add('Wallet', null, 'Wallet withdrawal — not paid yet', $unpaid->count() . ' request' . ($unpaid->count() === 1 ? '' : 's')
                . ' cancelled; the money returns to the wallet first', $back, 'info');
        }
        foreach ($only ? [] : WalletWithdrawal::where('member_id', $member->id)->where('wallet', '!=', 'branch_digi')->where('status', 'admin_paid')->get() as $w) {
            $add('Wallet', (int) $w->branch_id ?: null, 'Wallet withdrawal — paid to the branch', 'Head Office already paid ' . $branchName((int) $w->branch_id)
                . ' for the hand-over (' . $w->created_at?->format('d M Y') . ') — counts as withdrawn', (float) $w->amount, 'info');
        }

        // ── contracts: incentive, coupons, settlements, instalments ──
        $bondIds = [];
        $closures = [];
        foreach ($bonds as $bond) {
            $bondIds[] = $bond->id;
            $invoice = $bond->invoice_no ? $invoices->get($bond->invoice_no) : null;
            $bill = $bond->invoice_no ?: 'Contract #' . $bond->id;
            $branchId = (int) ($invoice?->branch_id ?: $bond->branch_id) ?: null;
            $closures[$bill] = $this->closureBase($bond, $invoice, $bill, $branchId, $branchName($branchId));
            if (! $invoice) {
                $bills[] = ['invoice_no' => $bill . ' (contract, no bill here)', 'date' => $bond->bond_date ? Carbon::parse($bond->bond_date)->format('d M Y') : null,
                    'branch' => $branchName($branchId), 'amount' => (float) ($bond->epin_value ?: $bond->value), 'plan' => $bond->plan?->code];
            }

            // Sales Incentive / salary lines the bill produced for the people above
            foreach (CommissionLedger::where('bond_id', $bond->id)->orderBy('id')->get() as $row) {
                $label = CommissionApprovalService::label($row->type);
                $who = $memberName((int) $row->member_id);
                if ($row->status === 'paid') {
                    $gross = round((float) $row->amount / (float) ($row->fx_rate ?: 1), 2);
                    $net = (float) $row->net_amount > 0 ? (float) $row->net_amount : $this->netOf($gross, (string) $row->type);
                    $add($bill, $branchId, $label . ' — PAID', $who . ' · level ' . (int) $row->level . ' · gross ₹' . Money::group($gross)
                        . ($row->paid_on ? ' · paid ' . $row->paid_on->format('d M Y') : ''), $net, 'recover', (int) $row->member_id);
                } else {
                    $add($bill, $branchId, $label . ' — not paid', $who . ' · level ' . (int) $row->level . ' · ' . $row->status, (float) $row->amount, 'reverse');
                }
            }

            // Promotional Incentive coupons of the contract (the member's own)
            $pending = CbcEntry::where('bond_id', $bond->id)->where('status', 'pending');
            if (($n = (clone $pending)->count()) > 0) {
                $add($bill, $branchId, 'Promotional Incentive (CBC) — not paid', $n . ' coupon' . ($n === 1 ? '' : 's') . ' not yet paid', (float) (clone $pending)->sum('worth'), 'reverse');
            }
            foreach (CbcEntry::where('bond_id', $bond->id)->where('status', '!=', 'pending')->orderBy('cbc_date')->get() as $row) {
                $worth = round((float) $row->worth / (float) ($row->fx_rate ?: 1), 2);
                $cash = (float) $row->cash_amount > 0 ? (float) $row->cash_amount
                    : CommissionApprovalService::cbcSplit($worth, (bool) ($bond->plan?->cbc_dealer_rule ?? false))['cash'];
                $add($bill, $branchId, 'Promotional Incentive (CBC) — PAID', 'coupon ' . ($row->cbc_date?->format('M Y') ?? '') . ' · worth ₹' . Money::group($worth)
                    . ($row->paid_on ? ' · paid ' . $row->paid_on->format('d M Y') : ''), $cash, 'recover', (int) $row->member_id,
                    (int) $row->member_id === (int) $member->id);
            }

            // Contract settlements paid without a QR (a settlement QR is counted with the QRs below)
            foreach (ContractSettlement::where('bond_id', $bond->id)->whereNull('redeemable_qr_id')->whereNotNull('paid_on')->get() as $s) {
                $toWallet = ! in_array((string) $s->mode, ['manual', 'cash', 'hand'], true);
                $add($bill, $branchId, 'Contract settlement — PAID', ucfirst((string) $s->mode) . ' · ' . Carbon::parse($s->paid_on)->format('d M Y'),
                    (float) $s->amount, $toWallet ? 'recover' : 'charge', $toWallet ? $member->id : null, true);
            }
            foreach (RdSettlement::where('bond_id', $bond->id)->whereNull('redeemable_qr_id')->get() as $s) {
                $add($bill, (int) ($s->branch_id ?: $branchId) ?: null, 'Gold Saving settlement — handed over', ucfirst((string) $s->mode) . ' · ' . ucfirst((string) $s->metal)
                    . ($s->settled_on ? ' · ' . Carbon::parse($s->settled_on)->format('d M Y') : ''), (float) $s->worth, 'charge', null, true);
            }

            // Gold Saving instalments are money the member PAID IN — shown, never moved by the system
            $rd = RdEntry::where('bond_id', $bond->id);
            if (($n = (clone $rd)->count()) > 0) {
                $add($bill, $branchId, 'Gold Saving instalments collected', $n . ' instalment' . ($n === 1 ? '' : 's')
                    . ' received from the member — the cash stock these renewals took goes to Head Office', (float) (clone $rd)->sum('value'), 'info');
            }
            foreach ($this->renewalStock($bond) as $r) {
                $stockRows[] = ['bill' => $bill, 'kind' => 'Gold Saving renewals (' . $r['count'] . ')', 'branch_id' => $r['branch_id'],
                    'branch' => $branchName($r['branch_id']), 'item' => $r['item'], 'material' => 'cash', 'quantity' => $r['amount']];
            }
        }

        // ── the stock the bills took (board 2026-11-25): it goes to Head Office, not back to the branch ──
        foreach ($invoices as $invoice) {
            foreach ($this->cancel->soldPieces($invoice) as $productId => $pieces) {
                $cp = CatalogProduct::withTrashed()->find($productId);
                $stockRows[] = ['bill' => $invoice->invoice_no, 'kind' => 'Stock sold on the bill', 'branch_id' => (int) $invoice->branch_id,
                    'branch' => $branchName((int) $invoice->branch_id), 'item' => (string) \App\Support\Translatable::pick($cp?->name),
                    'material' => (string) $cp?->material, 'quantity' => round((float) $pieces, 4)];
            }
        }

        // ── stock QRs of the member (billing, Gold Saving, renewal, settlement) ──
        $qrs = RedeemableQr::where(fn ($q) => $q->when(! $only, fn ($w) => $w->where('member_id', $member->id), fn ($w) => $w->whereRaw('1 = 0'))
            ->when($bondIds, fn ($w) => $w->orWhereIn('bond_id', $bondIds))
            ->when($invoices->isNotEmpty(), fn ($w) => $w->orWhereIn('invoice_no', $invoices->keys()->all())))
            ->whereIn('status', ['pending', 'redeemed'])->orderBy('id')->get();
        foreach ($qrs as $qr) {
            $bond = $qr->bond_id ? $bonds->firstWhere('id', $qr->bond_id) : null;
            $invoiceNo = $qr->invoice_no ?: $bond?->invoice_no;
            $invoice = $invoiceNo ? $invoices->get($invoiceNo) : null;
            $bill = $invoiceNo ?: ($bond ? 'Contract #' . $bond->id : 'QR ' . $qr->qr_code);
            $branchId = (int) ($invoice?->branch_id ?: $qr->branch_id ?: $bond?->branch_id) ?: null;
            $kind = ucfirst((string) ($qr->kind ?: 'stock')) . ' QR';
            if ($qr->status === 'redeemed') {
                $redemption = RedemptionInvoice::where('redeemable_qr_id', $qr->id)->orderByDesc('id')->first();
                $value = (float) ($redemption?->grand_total ?: 0);
                if ($value <= 0) {
                    $value = (float) $qr->cash_worth > 0 ? (float) $qr->cash_worth : (float) $qr->gram_worth * (float) $qr->frozen_rate;
                }
                $add($bill, $branchId, $kind . ' — REDEEMED', ($redemption ? 'redemption ' . $redemption->invoice_no : 'QR ' . $qr->qr_code)
                    . ' at ' . $branchName((int) ($qr->redeem_branch_id ?: $redemption?->branch_id))
                    . ($qr->redeemed_at ? ' · ' . Carbon::parse($qr->redeemed_at)->format('d M Y') : '') . ' — the goods were handed over', $value, 'charge', null, true);
            } else {
                $value = (float) $qr->cash_worth > 0 ? (float) $qr->cash_worth : (float) $qr->gram_worth * (float) $qr->frozen_rate;
                $add($bill, $branchId, $kind . ' — not redeemed', 'QR ' . $qr->qr_code . ' is cancelled', $value, 'reverse');
            }
        }

        // ── dealer margins paid on the bills ──
        foreach ($invoices as $invoice) {
            foreach (ResellerCommission::where('invoice_no', $invoice->invoice_no)->orderBy('id')->get() as $rc) {
                $label = CommissionApprovalService::label(CommissionApprovalService::resellerTypeKey($rc) ?: 'RESELLER');
                $gross = round((float) $rc->com_value / (float) ($rc->fx_rate ?: 1), 2);
                if ($rc->status === 'paid') {
                    $net = (float) $rc->net_amount > 0 ? (float) $rc->net_amount : $this->netOf($gross, CommissionApprovalService::resellerTypeKey($rc));
                    $payee = $rc->payeeMember();
                    $add($invoice->invoice_no, (int) ($rc->branch_id ?: $invoice->branch_id), $label . ' — PAID', $branchName((int) $rc->branch_id) . ' · gross ₹' . Money::group($gross)
                        . ($rc->paid_on ? ' · paid ' . $rc->paid_on->format('d M Y') : ''), $net, 'recover', $payee?->id);
                } else {
                    $add($invoice->invoice_no, (int) ($rc->branch_id ?: $invoice->branch_id), $label . ' — not paid', $branchName((int) $rc->branch_id) . ' · removed from the branch balance', $gross, 'reverse');
                }
            }
        }

        // ── what is left in the member's own wallet after the recoveries above is forfeited ──
        // (one contract only: the member stays, nothing of the wallet is forfeited)
        $wallet = $only ? null : $member->wallet;
        $forfeit = $only ? ['cash' => 0.0, 'coupon' => 0.0, 'epin' => 0.0, 'gold_g' => 0.0, 'silver_g' => 0.0] : [
            'cash' => round(max(0.0, isset($available[$member->id]) ? $available[$member->id] : (float) ($wallet?->cash_balance ?? 0)), 2),
            'coupon' => round(max(0.0, (float) ($wallet?->coupon_balance ?? 0)), 2),
            'epin' => round(max(0.0, (float) ($wallet?->epin_balance ?? 0)), 2),
            'gold_g' => round(max(0.0, (float) ($wallet?->digi_gold_grams ?? 0)), 4),
            'silver_g' => round(max(0.0, (float) ($wallet?->digi_silver_grams ?? 0)), 4),
        ];

        $charges = [];
        $debits = [];
        foreach ($rows as $r) {
            if (self::CHARGES_BRANCH && $r['charge'] > 0) {
                $id = (int) $r['branch_id'];
                $charges[$id] ??= ['branch_id' => $id, 'branch' => $r['branch'], 'amount' => 0.0];
                $charges[$id]['amount'] = round($charges[$id]['amount'] + $r['charge'], 2);
            }
            if ($r['recover'] > 0) {
                $id = (int) $r['wallet_member_id'];
                $debits[$id] ??= ['member_id' => $id, 'member' => (string) $r['wallet_member'], 'amount' => 0.0];
                $debits[$id]['amount'] = round($debits[$id]['amount'] + $r['recover'], 2);
            }
        }
        foreach ($charges as $id => &$c) {
            $c['cash_stock'] = $id ? round(BranchOrderService::cashStockBalance($id), 2) : 0.0;
            $c['after'] = round($c['cash_stock'] - $c['amount'], 2);
        }
        unset($c);

        $blockers = $only ? $this->billBlockers($only) : $this->blockers($member);
        if (isset($charges[0])) {
            $blockers[] = 'A value of ₹' . Money::group($charges[0]['amount']) . ' has no issuing branch on record — it cannot be charged anywhere.';
        }
        if ($charges && ! CatalogProduct::where('material', 'cash')->exists()) {
            $blockers[] = 'There is no cash-stock item in the catalogue to charge the branch with.';
        }

        $sum = fn (string $action) => round(array_sum(array_map(fn ($r) => $r['action'] === $action ? $r['amount'] : 0.0, $rows)), 2);

        // ── closure settlement of each contract (board 2026-11-25) ──
        // paid in + bonus due − already given to the member = balance payable to the member.
        // "Already given" = what the member keeps: goods of a redeemed QR, a settlement handed
        // over, and the part of their own coupons they had withdrawn (what is still in the wallet
        // is taken back above, so it is not held against them twice). What OTHER people were paid
        // on the bill is recovered from them / the branch — never from the member's balance.
        //
        // User 2026-11-25 (the branch is no longer charged): a paid incentive / margin is taken
        // back from the wallet it went to where possible; the part that CANNOT be recovered
        // (already withdrawn) is summed and counted into the settlement of that contract too.
        foreach ($rows as $r) {
            if (($r['own'] || ! self::CHARGES_BRANCH) && $r['charge'] > 0 && isset($closures[$r['bill']])) {
                $closures[$r['bill']]['given'] = round($closures[$r['bill']]['given'] + $r['charge'], 2);
                $closures[$r['bill']]['lines'][] = ['side' => 'given', 'label' => $r['kind'] . ($r['own'] ? '' : ' — not recoverable'),
                    'detail' => $r['detail'], 'amount' => $r['charge']];
            }
        }
        foreach ($closures as &$c) {
            $c['balance'] = round($c['contributed'] + $c['bonus'] - $c['given'], 2);
            $c['payable'] = max(0.0, $c['balance']);
        }
        unset($c);
        $closures = array_values($closures);
        $col = fn (string $k) => round(array_sum(array_column($closures, $k)), 2);

        return [
            'member' => $member,
            'only' => $only?->invoice_no,
            'blockers' => $blockers,
            'bills' => $bills,
            'rows' => $rows,
            'totals' => [
                'issued' => round($sum('recover') + $sum('charge'), 2),
                'reverse' => $sum('reverse'),
                'recover' => round(array_sum(array_column($rows, 'recover')), 2),
                // deducted from branch cash stock — nothing since the branch is no longer charged
                'charge' => self::CHARGES_BRANCH ? round(array_sum(array_column($rows, 'charge')), 2) : 0.0,
                // paid out / handed over and not taken back from anybody
                'kept' => self::CHARGES_BRANCH ? 0.0 : round(array_sum(array_column($rows, 'charge')), 2),
                'forfeit' => round($forfeit['cash'] + $forfeit['coupon'] + $forfeit['epin'], 2),
            ],
            'charges' => array_values($charges),
            // board 2026-11-25: the stock that goes to Head Office (never back to the branch)
            'stock' => $stockRows,
            'wallet_debits' => array_values($debits),
            'forfeit' => $forfeit,
            'settlements' => $closures,
            'settlement_totals' => ['contributed' => $col('contributed'), 'bonus' => $col('bonus'), 'given' => $col('given'),
                'payable' => $col('payable')],
        ];
    }

    /**
     * What the member paid in on one contract and the bonus due on it, as it stands on the day
     * of the closure. Gold Saving: the joining due + every instalment collected, and the scheme
     * bonus (bonus months × first due) once every due is paid — the same figures the normal Gold
     * Saving settlement uses. Every other contract: the bill (tax included); no bonus is defined.
     *
     * @return array{bill:string, bond_id:int, contract_no:?string, invoice_no:?string, plan_code:?string, plan_name:?string,
     *   branch_id:?int, branch:string, contract_date:?string, contributed:float, bonus:float, given:float, balance:float,
     *   payable:float, lines:array<int, array{side:string, label:string, detail:string, amount:float}>}
     */
    protected function closureBase(Bond $bond, ?SalesInvoice $invoice, string $bill, ?int $branchId, string $branch): array
    {
        $plan = $bond->plan;
        $lines = [];
        $bonus = 0.0;
        if (\App\Services\Rd\GoldSavingRules::variant($plan) !== null) {
            $first = round((float) \App\Services\Rd\GoldSavingRules::firstDue($bond), 2);
            $entries = RdEntry::where('bond_id', $bond->id);
            $collected = round((float) (clone $entries)->sum('value'), 2);
            $contributed = round($first + $collected, 2);
            $lines[] = ['side' => 'contributed', 'label' => 'Joining due', 'detail' => 'paid with the bill', 'amount' => $first];
            if (($n = (clone $entries)->count()) > 0) {
                $lines[] = ['side' => 'contributed', 'label' => 'Gold Saving instalments', 'detail' => $n . ' collected', 'amount' => $collected];
            }
            $duesTotal = (int) ($plan->validity_months ?: 11);
            $duesPaid = min($duesTotal, RdCollectionService::duesPaid($bond));
            $months = (int) $plan->settlement_bonus_months;
            if ($duesPaid >= $duesTotal && $months > 0) {
                $bonus = round($months * $first, 2);
                $lines[] = ['side' => 'bonus', 'label' => 'Scheme bonus', 'detail' => $months . ' × first due ₹' . Money::group($first)
                    . ' — all ' . $duesTotal . ' dues paid', 'amount' => $bonus];
            } else {
                $lines[] = ['side' => 'bonus', 'label' => 'Scheme bonus', 'detail' => 'none — ' . ($months > 0
                    ? $duesPaid . ' of ' . $duesTotal . ' dues paid' : 'the scheme has no bonus'), 'amount' => 0.0];
            }
        } else {
            $contributed = round((float) ($invoice?->grand_total ?: ($bond->epin_value ?: $bond->value)), 2);
            $lines[] = ['side' => 'contributed', 'label' => $invoice ? 'Bill amount' : 'Contract value', 'detail' => $bill, 'amount' => $contributed];
        }

        return [
            'bill' => $bill, 'bond_id' => (int) $bond->id,
            'member_contract_id' => ($mc = MemberContract::where('bond_id', $bond->id)->orderBy('id')->first())?->id,
            'contract_no' => $mc?->contract_no,
            'invoice_no' => $bond->invoice_no ?: null,
            'plan_code' => $plan?->code, 'plan_name' => \App\Support\Translatable::pick($plan?->name),
            'branch_id' => $branchId, 'branch' => $branch,
            'contract_date' => $bond->bond_date ? Carbon::parse($bond->bond_date)->toDateString() : null,
            'contributed' => $contributed, 'bonus' => $bonus, 'given' => 0.0, 'balance' => 0.0, 'payable' => 0.0, 'lines' => $lines,
        ];
    }

    /** Net a gross commission reached the wallet with, when the row itself does not say. */
    protected function netOf(float $gross, ?string $type): float
    {
        [$tds, $svc] = CommissionApprovalService::chargesFor($type, $gross);

        return round($gross - round($gross * $tds / 100, 2) - round($gross * $svc / 100, 2), 2);
    }

    /**
     * Force delete: settle the statement, cancel every bill and contract, remove the profile.
     *
     * @return array the statement that was settled
     */
    public function delete(Member $member, ?int $userId, string $reason): array
    {
        $reason = mb_substr(trim($reason), 0, 255);
        abort_if($reason === '', 422, 'Give the reason for the force delete.');

        return DB::transaction(function () use ($member, $userId, $reason) {
            $member = Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
            abort_if(($why = $this->blockers($member)) !== [], 422, implode(' ', $why));
            abort_unless(\Illuminate\Support\Facades\Schema::hasTable('closure_settlements'), 422,
                'The closure-settlement store is not set up on this server yet (run the database migration) — the member was NOT deleted.');
            // the member's data exactly as it stands goes to the deleted-member store first
            $before = $this->statement($member);
            abort_if($before['blockers'] !== [], 422, implode(' ', $before['blockers']));
            $archive = app(DeletedMemberArchiver::class)->snapshot($member, ['mode' => 'force', 'reason' => $reason, 'by' => $userId, 'statement' => $before]);
            // withdrawal requests Head Office has not paid are withdrawn — the money is back in
            // the wallet before the statement is drawn, so it is taken back from there
            foreach ($this->unpaidWithdrawals($member) as $w) {
                app(\App\Services\Lbox\WalletWithdrawalService::class)->cancel($w, $userId, 'Force delete of ' . $member->member_code);
            }
            $statement = $this->statement($member);
            abort_if($statement['blockers'] !== [], 422, implode(' ', $statement['blockers']));
            $tag = 'Force delete of ' . $member->member_code;

            // 1. take back what is still in the wallets it was paid into
            foreach ($statement['wallet_debits'] as $d) {
                $wallet = MemberWallet::whereKey($d['member_id'])->lockForUpdate()->first();
                $take = round(min($d['amount'], max(0.0, (float) ($wallet?->cash_balance ?? 0))), 2);
                // the wallet moved since the statement was drawn → the difference falls on the branch
                abort_if($take + 0.004 < $d['amount'], 422, 'The wallet of ' . $d['member'] . ' changed while this was being processed — open the statement again.');
                $wallet->decrement('cash_balance', $take);
                if ($d['member_id'] !== $member->id) {
                    \App\Services\Push\Notifier::to(Member::find($d['member_id']), 'commission', 'Incentive reversed — ₹' . Money::group($take),
                        '₹' . Money::group($take) . ' paid to you on the bills of ' . $member->member_code . ' (' . $member->name
                        . ') was taken back from your cash wallet: those bills were cancelled by Head Office.', route: '/wallet');
                }
            }

            // 2. what was withdrawn / handed over is charged to the issuing branch's cash stock
            $perBill = [];
            foreach ($statement['rows'] as $r) {
                if (self::CHARGES_BRANCH && $r['charge'] > 0) {
                    $key = $r['branch_id'] . '|' . $r['bill'];
                    $perBill[$key] ??= ['branch_id' => (int) $r['branch_id'], 'bill' => $r['bill'], 'amount' => 0.0, 'kinds' => []];
                    $perBill[$key]['amount'] = round($perBill[$key]['amount'] + $r['charge'], 2);
                    $perBill[$key]['kinds'][$r['kind']] = true;
                }
            }
            foreach ($perBill as $c) {
                $this->chargeCashStock($c['branch_id'], $c['amount'], $member, $userId,
                    $tag . ' — bill ' . $c['bill'] . ': ' . implode(', ', array_keys($c['kinds'])), $c['bill']);
            }

            // 3. every bill is cancelled (pending lines removed, volumes rolled back); the stock it
            //    sold and the cash stock of the renewals go to HEAD OFFICE, not back to the branch
            foreach ($this->bonds($member) as $bond) {
                $this->renewalStockToHq($bond, $member, $userId);
            }
            foreach ($this->invoices($member) as $invoice) {
                $this->cancel->cancel($invoice, $userId, $tag . ': ' . $reason, false,
                    ['force' => true, 'silent' => true, 'team_leaves' => false, 'stock_to' => SalesService::HQ_BRANCH_ID]);
            }
            // … and so is every contract that has no bill in this system
            foreach ($this->bonds($member) as $bond) {
                $this->cancel->cancelBond($bond, $member, null, true);
            }
            RedeemableQr::where('member_id', $member->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            MemberContract::where('member_id', $member->id)->where('status', '!=', 'cancelled')->update(['status' => 'cancelled']);

            // 4. the rest of the member's own wallet is forfeited
            if ($wallet = MemberWallet::whereKey($member->id)->lockForUpdate()->first()) {
                $wallet->update(['cash_balance' => 0, 'coupon_balance' => 0, 'epin_balance' => 0, 'digi_gold_grams' => 0, 'digi_silver_grams' => 0]);
            }

            // 5. the member leaves every ancestor's team count, then the profile goes
            $seen = [$member->id => true];
            $ancestor = $member->upline;
            while ($ancestor && ! isset($seen[$ancestor->id])) {
                $seen[$ancestor->id] = true;
                $ancestor->update(['downline_count' => max(0, (int) $ancestor->downline_count - 1)]);
                $ancestor = $ancestor->upline;
            }
            $settled = $statement;
            unset($settled['member']);
            $archive->update([
                'statement' => $settled, 'bills_count' => count($statement['bills']),
                'issued_total' => $statement['totals']['issued'], 'recovered_total' => $statement['totals']['recover'],
                'charged_total' => $statement['totals']['charge'],
            ]);
            // 6. each contract is CLOSED today and its settlement goes on the settlement screen
            //    (board 2026-11-25): paid in + bonus − already given = balance payable to the member
            //    The contract row itself stays on the Settlements page as "Force closed" — it only
            //    loses its link to the member and the bond, which leave the live tables below.
            $this->recordClosures($statement, $member, $userId, $reason, $archive->id, true);
            $this->cancel->removeMember($member, $archive);

            \App\Services\Activity\ActivityLogger::log('member', 'force_deleted',
                'Member ' . $member->member_code . ' (' . $member->name . ') FORCE DELETED — ' . count($statement['bills']) . ' bill(s) / contract(s) cancelled; ₹'
                    . Money::group($statement['totals']['recover']) . ' taken back from wallets, ₹' . Money::group($statement['totals']['kept'])
                    . ' already paid out / handed over (branch not charged), stock to Head Office; closure settlement payable to the member ₹'
                    . Money::group($statement['settlement_totals']['payable']) . '. Reason: ' . $reason, [
                    'member' => $member->id,
                    'details' => [
                        'reason' => $reason, 'bills' => $statement['bills'], 'rows' => $statement['rows'], 'totals' => $statement['totals'],
                        'charges' => $statement['charges'], 'stock_to_head_office' => $statement['stock'],
                        'wallet_debits' => $statement['wallet_debits'], 'forfeit' => $statement['forfeit'],
                        'settlements' => $statement['settlements'], 'settlement_totals' => $statement['settlement_totals'],
                    ],
                ]);

            // each charged dealer is told why the cash stock fell
            foreach ($statement['charges'] as $c) {
                \App\Services\Push\Notifier::to(Branch::find($c['branch_id'])?->distributorUser?->memberAccount, 'stock',
                    'Cash stock charged — ₹' . Money::group($c['amount']),
                    'Head Office deleted the member ' . $member->member_code . ' (' . $member->name . '). ₹' . Money::group($c['amount'])
                    . ' already paid out or redeemed on the bills your branch issued was deducted from your cash stock.', route: '/stock');
            }

            unset($statement['member']);

            return $statement;
        });
    }

    /**
     * Force close ONE contract (user 2026-11-25): the bill of the row and its contract only. The
     * member, their wallet, their team and their other contracts are not touched. What was paid
     * out on this bill is taken back from the wallets / charged to the issuing branch exactly as
     * in a force delete; the contract goes to the Settlements page as "Force closed".
     *
     * @return array the statement that was settled
     */
    public function closeContract(SalesInvoice $invoice, ?int $userId, string $reason): array
    {
        $reason = mb_substr(trim($reason), 0, 255);
        abort_if($reason === '', 422, 'Give the reason for the force delete.');

        return DB::transaction(function () use ($invoice, $userId, $reason) {
            $invoice = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $member = Member::whereKey($invoice->customer_member_id)->lockForUpdate()->first();
            abort_unless($member, 422, 'This bill has no member profile.');
            abort_unless(\Illuminate\Support\Facades\Schema::hasTable('closure_settlements')
                && \Illuminate\Support\Facades\Schema::hasColumn('member_contracts', 'force_closed_on'), 422,
                'The closure-settlement store is not set up on this server yet (run the database migration) — nothing was changed.');
            $statement = $this->statement($member, $invoice);
            abort_if($statement['blockers'] !== [], 422, implode(' ', $statement['blockers']));
            $tag = 'Force close of bill ' . $invoice->invoice_no . ' (' . $member->member_code . ')';

            $this->settleMoney($statement, $member, $userId, $tag, 'the bill ' . $invoice->invoice_no . ' of ' . $member->member_code . ' (' . $member->name . ') was');
            foreach (Bond::where('invoice_no', $invoice->invoice_no)->get() as $bond) {
                $this->renewalStockToHq($bond, $member, $userId);
            }
            $this->cancel->cancel($invoice, $userId, 'Force closed: ' . $reason, false,
                ['force' => true, 'team_leaves' => false, 'stock_to' => SalesService::HQ_BRANCH_ID]);
            $this->recordClosures($statement, $member, $userId, $reason, null, false);

            \App\Services\Activity\ActivityLogger::log('contract', 'force_closed',
                'Bill ' . $invoice->invoice_no . ' of ' . $member->member_code . ' (' . $member->name . ') FORCE CLOSED — ₹'
                    . Money::group($statement['totals']['recover']) . ' taken back from wallets, ₹' . Money::group($statement['totals']['kept'])
                    . ' already paid out / handed over (branch not charged), stock to Head Office. The member stays. Reason: ' . $reason, [
                    'subject' => $invoice, 'member' => $member->id,
                    'details' => ['reason' => $reason, 'rows' => $statement['rows'], 'totals' => $statement['totals'],
                        'charges' => $statement['charges'], 'stock_to_head_office' => $statement['stock'],
                        'wallet_debits' => $statement['wallet_debits'], 'settlements' => $statement['settlements']],
                ]);
            foreach ($statement['charges'] as $c) {
                \App\Services\Push\Notifier::to(Branch::find($c['branch_id'])?->distributorUser?->memberAccount, 'stock',
                    'Cash stock charged — ₹' . Money::group($c['amount']),
                    'Head Office force closed the bill ' . $invoice->invoice_no . ' of ' . $member->member_code . ' (' . $member->name . '). ₹'
                    . Money::group($c['amount']) . ' already paid out or redeemed on it was deducted from your cash stock.', route: '/stock');
            }
            unset($statement['member']);

            return $statement;
        });
    }

    /** Steps 1 + 2 of a force close: wallets first, the withdrawn rest on the issuing branch's cash stock. */
    protected function settleMoney(array $statement, Member $member, ?int $userId, string $tag, string $what): void
    {
        foreach ($statement['wallet_debits'] as $d) {
            $wallet = MemberWallet::whereKey($d['member_id'])->lockForUpdate()->first();
            $take = round(min($d['amount'], max(0.0, (float) ($wallet?->cash_balance ?? 0))), 2);
            abort_if($take + 0.004 < $d['amount'], 422, 'The wallet of ' . $d['member'] . ' changed while this was being processed — open the statement again.');
            $wallet->decrement('cash_balance', $take);
            \App\Services\Push\Notifier::to(Member::find($d['member_id']), 'commission', 'Incentive reversed — ₹' . Money::group($take),
                '₹' . Money::group($take) . ' paid to you was taken back from your cash wallet: ' . $what . ' cancelled by Head Office.', route: '/wallet');
        }
        $perBill = [];
        foreach ($statement['rows'] as $r) {
            if (self::CHARGES_BRANCH && $r['charge'] > 0) {
                $key = $r['branch_id'] . '|' . $r['bill'];
                $perBill[$key] ??= ['branch_id' => (int) $r['branch_id'], 'bill' => $r['bill'], 'amount' => 0.0, 'kinds' => []];
                $perBill[$key]['amount'] = round($perBill[$key]['amount'] + $r['charge'], 2);
                $perBill[$key]['kinds'][$r['kind']] = true;
            }
        }
        foreach ($perBill as $c) {
            $this->chargeCashStock($c['branch_id'], $c['amount'], $member, $userId,
                $tag . ' — bill ' . $c['bill'] . ': ' . implode(', ', array_keys($c['kinds'])), $c['bill']);
        }
    }

    /**
     * The cash stock the Gold Saving renewals of a contract took, per branch that collected them
     * (board 2026-11-25). A renewal saved in this system carries its stock movement (ref rd_entry);
     * one carried over from the old system has none — its collected value is what the branch's
     * cash stock fell by there.
     *
     * @return array<int, array{branch_id:int, product_id:int, item:string, amount:float, count:int}>
     */
    public function renewalStock(Bond $bond): array
    {
        $entries = RdEntry::where('bond_id', $bond->id)->get(['id', 'branch_id', 'value', 'payment_mode', 'wallet_paid', 'fx_rate']);
        if ($entries->isEmpty()) {
            return [];
        }
        $cash = CatalogProduct::where('material', 'cash')->orderByDesc('is_active')->orderBy('id')->first();
        if (! $cash) {
            return [];
        }
        $moved = [];
        foreach (StockMovement::where('ref_type', 'rd_entry')->whereIn('ref_id', $entries->pluck('id'))->get() as $m) {
            $moved[$m->ref_id][] = $m;
        }
        $out = [];
        foreach ($entries as $e) {
            $parts = isset($moved[$e->id])
                ? array_map(fn ($m) => [(int) $m->branch_id, (int) $m->catalog_product_id, abs((float) $m->qty_change)], $moved[$e->id])
                : [[(int) ($e->branch_id ?: $bond->branch_id), (int) $cash->id, RdEntry::branchCashPart($e)]];
            foreach ($parts as $i => [$branchId, $productId, $amount]) {
                if ($amount <= 0) {
                    continue;
                }
                $key = $branchId . '|' . $productId;
                $out[$key] ??= ['branch_id' => $branchId, 'product_id' => $productId, 'item' => '', 'amount' => 0.0, 'count' => 0];
                $out[$key]['amount'] = round($out[$key]['amount'] + $amount, 2);
                $out[$key]['count'] += $i === 0 ? 1 : 0;
            }
        }
        foreach ($out as &$r) {
            $r['item'] = (string) \App\Support\Translatable::pick(CatalogProduct::withTrashed()->find($r['product_id'])?->name);
        }
        unset($r);

        return array_values($out);
    }

    /** That cash stock is added to Head Office (never back to the branch) and entered in the register. */
    protected function renewalStockToHq(Bond $bond, Member $member, ?int $userId): void
    {
        $bill = $bond->invoice_no ?: 'Contract #' . $bond->id;
        foreach ($this->renewalStock($bond) as $r) {
            $stock = Stock::where('branch_id', SalesService::HQ_BRANCH_ID)->where('catalog_product_id', $r['product_id'])
                ->where('order_line_id', 0)->lockForUpdate()->first()
                ?? Stock::create(['branch_id' => SalesService::HQ_BRANCH_ID, 'catalog_product_id' => $r['product_id'], 'order_line_id' => 0, 'quantity' => 0]);
            $stock->increment('quantity', $r['amount']);
            $movement = StockMovement::create([
                'branch_id' => SalesService::HQ_BRANCH_ID,
                'catalog_product_id' => $r['product_id'],
                'type' => 'adjustment',
                'qty_change' => $r['amount'],
                'balance_after' => $stock->fresh()->quantity,
                'ref_type' => \App\Models\ForceCloseStock::MOVEMENT_REF,
                'ref_id' => $bond->id,
                'note' => mb_substr('Force Close — cash stock of ' . $r['count'] . ' Gold Saving renewal(s) of ' . $bill . ' (branch #' . $r['branch_id'] . ') taken to Head Office', 0, 250),
                'moved_on' => Carbon::now()->toDateString(),
                'created_by' => $userId,
            ]);
            \App\Models\ForceCloseStock::record('renewal', $r['branch_id'] ?: null, SalesService::HQ_BRANCH_ID, $r['product_id'], $r['amount'],
                $bill, $member, $movement->id, $userId, $r['count'] . ' Gold Saving renewal(s)');
        }
    }

    /**
     * The contracts of the statement go to the Settlements page as "Force closed", each with the
     * figures of its closure (paid in, bonus due, already given) for the settlement made there.
     * $memberLeaves: the member and the bond are about to leave the live tables — the contract
     * row is unhooked from both so it stays.
     */
    protected function recordClosures(array $statement, Member $member, ?int $userId, string $reason, ?int $archiveId, bool $memberLeaves): void
    {
        $today = Carbon::today()->toDateString();
        foreach ($statement['settlements'] as $c) {
            if (! $c['member_contract_id']) {
                continue;   // a bill without a contract has nothing to settle
            }
            \App\Models\ClosureSettlement::create([
                'deleted_member_id' => $archiveId, 'member_contract_id' => $c['member_contract_id'],
                'member_id' => $member->id, 'member_code' => $member->member_code,
                'member_name' => $member->name, 'member_phone' => $member->phone,
                'bond_id' => $c['bond_id'], 'contract_no' => $c['contract_no'], 'invoice_no' => $c['invoice_no'],
                'plan_code' => $c['plan_code'], 'plan_name' => $c['plan_name'] ? mb_substr((string) $c['plan_name'], 0, 200) : null,
                'branch_id' => $c['branch_id'], 'contract_date' => $c['contract_date'], 'closed_on' => $today,
                'contributed' => $c['contributed'], 'bonus' => $c['bonus'], 'given' => $c['given'],
                'balance' => $c['balance'], 'payable' => $c['payable'], 'detail' => $c['lines'],
                'status' => 'payable', 'reason' => $reason, 'created_by' => $userId,
            ]);
            MemberContract::whereKey($c['member_contract_id'])->update(array_merge(
                ['status' => 'force_closed', 'force_closed_on' => $today],
                $memberLeaves ? ['member_id' => null, 'bond_id' => null] : []));
        }
    }

    /**
     * Deduct ₹ from a branch's cash stock — it MAY go below zero (user 2026-11-22): the branch
     * owes Head Office what was paid out on the bill it issued.
     */
    protected function chargeCashStock(int $branchId, float $amount, Member $member, ?int $userId, string $note, ?string $bill = null): void
    {
        $memberId = (int) $member->id;
        if ($amount <= 0) {
            return;
        }
        $stock = Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->lockForUpdate()->orderByDesc('quantity')->first();
        if (! $stock) {
            $cp = CatalogProduct::where('material', 'cash')->orderByDesc('is_active')->orderBy('id')->firstOrFail();
            $stock = Stock::firstOrCreate(['branch_id' => $branchId, 'catalog_product_id' => $cp->id, 'order_line_id' => 0], ['quantity' => 0]);
        }
        $stock->decrement('quantity', $amount);
        $movement = StockMovement::create([
            'branch_id' => $branchId,
            'catalog_product_id' => $stock->catalog_product_id,
            'type' => 'adjustment',
            'qty_change' => -$amount,
            'balance_after' => $stock->fresh()->quantity,
            'ref_type' => self::MOVEMENT_REF,
            'ref_id' => $memberId,
            'note' => mb_substr($note, 0, 250),
            'moved_on' => Carbon::now()->toDateString(),
            'created_by' => $userId,
        ]);
        \App\Models\ForceCloseStock::record('charge', $branchId, null, (int) $stock->catalog_product_id, $amount,
            $bill, $member, $movement->id, $userId, mb_substr($note, 0, 250));
    }
}
