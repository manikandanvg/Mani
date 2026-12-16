<?php

namespace App\Filament\Pages\Track;

use App\Models\ActivityLog;
use App\Models\CbcEntry;
use App\Models\ClosureSettlement;
use App\Models\CommissionLedger;
use App\Models\ContractSettlement;
use App\Models\DigiGoldPurchase;
use App\Models\DigiGoldTxn;
use App\Models\DigiOrder;
use App\Models\DigiWithdrawal;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\MemberContract;
use App\Models\MobileDevice;
use App\Models\Rank;
use App\Models\RankChange;
use App\Models\RdEntry;
use App\Models\RdSettlement;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\ResellerCommission;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\SupportTicket;
use App\Models\TbpAward;
use App\Models\WalletWithdrawal;
use App\Services\ContractSettlementService;
use App\Support\Mask;
use App\Support\Money;
use App\Support\Translatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One distributor's story for the support desk (2026-12-10), shared by Track Distributor and
 * Track Earning: the search, the "Support check" (what is blocked, what is waiting and where),
 * withdrawals with the stage each one is at, settlements, Digi Market and the activity feed.
 *
 * Every line of the Support check states a fact read from the records — the same rules the
 * Settlements page, Redeem QR and the withdrawal flow apply — never a guess.
 */
class MemberTrail
{
    protected static array $contracts = [];

    public static function m($v): string
    {
        return Money::group((float) $v);
    }

    public static function dmy($d): string
    {
        return $d ? Carbon::parse($d)->format('d M Y') : '—';
    }

    public static function dt($d): string
    {
        return $d ? Carbon::parse($d)->format('d M Y H:i') : '—';
    }

    public static function grams($v): string
    {
        return number_format((float) $v, 4);
    }

    protected static function range($query, string $column, ?string $from, ?string $to)
    {
        return $query
            ->when($from, fn ($q, $v) => $q->whereDate($column, '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate($column, '<=', $v));
    }

    protected static function masks(): bool
    {
        return (bool) auth()->user()?->isDistributor();
    }

    public static function phone(?Member $m): ?string
    {
        if (! $m) {
            return null;
        }
        $p = static::masks() ? Mask::phone($m->phone) : $m->phone;

        return trim(($m->phone_country_code ?? '') . ' ' . $p);
    }

    /** The phones the app runs on: a device is registered per phone, whichever of its IDs logged in first. */
    public static function devices(Member $member): Collection
    {
        return MobileDevice::where(fn ($w) => $w->where('member_id', $member->id)
            ->when(filled($member->phone), fn ($q) => $q->orWhere('phone', $member->phone)))
            ->orderByDesc('last_seen_at')->limit(10)->get();
    }

    // ───────────────────────────── search ─────────────────────────────

    /**
     * Distributor code or phone (exact) first; otherwise part of a code, a name or a phone.
     * One phone often carries several IDs — every one of them is returned.
     */
    public static function search(string $q, ?int $branchId): Collection
    {
        $q = trim($q);
        if ($q === '') {
            return collect();
        }
        $base = fn () => Member::query()
            ->when($branchId, fn ($qq, $b) => $qq->where('branch_id', $b))
            ->with(['rank', 'branch']);
        $digits = preg_replace('/\D+/', '', $q);
        $phone = strlen($digits) >= 10 ? substr($digits, -10) : null;

        $exact = $base()->where(function ($w) use ($q, $phone) {
            $w->where('member_code', $q)->orWhere('phone', $q);
            if ($phone) {
                $w->orWhere('phone', $phone);
            }
        })->orderBy('id')->limit(50)->get();
        if ($exact->isNotEmpty()) {
            return $exact;
        }

        $like = '%' . str_replace(['%', '_'], ['', ''], $q) . '%';

        return $base()->where(function ($w) use ($like, $digits) {
            $w->where('member_code', 'like', $like)->orWhere('name', 'like', $like);
            if (strlen($digits) >= 4) {
                $w->orWhere('phone', 'like', '%' . $digits . '%');
            }
        })->orderBy('member_code')->limit(50)->get();
    }

    /** Several distributors matched: a list to pick from. */
    public static function matchesSection(Collection $members): array
    {
        return [
            'heading' => __(':n distributors match — pick one', ['n' => $members->count()]),
            'columns' => [__('Member code'), __('Name'), __('Phone'), __('Branch'), __('Stage'), __('Status'), __('Joined on')],
            'rows' => $members->map(fn (Member $m) => [
                $m->member_code, $m->name, static::phone($m), $m->branch?->name,
                Translatable::pick($m->rank?->name), ucfirst((string) $m->status), static::dmy($m->joined_on),
            ])->all(),
            'pick' => $members->pluck('member_code')->all(),
            'no_totals' => true,
        ];
    }

    /** Nothing matched: was the ID removed (force delete)? Head Office and support only. */
    public static function removedSection(string $q): ?array
    {
        if (static::masks() || trim($q) === '') {
            return null;
        }
        $row = DB::table('deleted_members')->where('member_code', trim($q))->orWhere('phone', trim($q))->orderByDesc('id')->first();
        if (! $row) {
            return null;
        }

        return ['heading' => __('Support check'), 'findings' => [[
            'level' => 'bad',
            'title' => __('This distributor was removed from the system'),
            'note' => trim($row->member_code . ' — ' . $row->name . ' · ' . __('removed on') . ' ' . static::dmy($row->removed_at)
                . ($row->deleted_by_name ? ' · ' . __('by') . ' ' . $row->deleted_by_name : '')
                . ($row->reason ? ' · ' . $row->reason : '')),
        ]]];
    }

    // ───────────────────────────── contracts & settlements ─────────────────────────────

    /** The distributor's contracts (latest 80) with everything the settlement position needs. */
    public static function contracts(Member $member): Collection
    {
        return static::$contracts[$member->id] ??= MemberContract::with([
            'plan', 'branch', 'bond', 'closure', 'carriedInto', 'settlements.qr.redeemBranch', 'rdSettlement.qr.redeemBranch',
        ])->where('member_id', $member->id)->latest('start_date')->latest('id')->limit(80)->get();
    }

    public static function settlementMode(?string $mode): string
    {
        return match ($mode) {
            'gold_qr', 'qr' => __('Gold QR'),
            'manual' => __('Paid by hand (recorded only)'),
            default => __('Cash wallet'),
        };
    }

    /**
     * Where a contract stands on settlement — by the rules of the Settlements page.
     *
     * @return array{0: string, 1: string, 2: bool} text, level, "Head Office can settle it today"
     */
    public static function settlementPosition(MemberContract $c): array
    {
        $today = Carbon::today();
        if ($c->status === 'cancelled') {
            return [__('Cancelled'), 'info', false];
        }
        if ($c->carried_into_id) {
            return [__('Carried into') . ' ' . ($c->carriedInto?->contract_no ?? '#' . $c->carried_into_id) . ' — ' . __('settled there'), 'info', false];
        }
        if ($c->status === 'force_closed') {
            $cl = $c->closure;
            if ($cl && $cl->status === 'paid') {
                return [__('Force closed — paid') . ' ' . static::m($cl->paid_amount) . ' · ' . static::dmy($cl->paid_on), 'ok', false];
            }

            return [__('Force closed') . ($cl ? ' — ' . static::m($cl->payable) . ' ' . __('payable, not paid yet') : ''), 'warn', (bool) $cl];
        }
        if ($rd = $c->rdSettlement) {
            return [__('Settled') . ' ' . static::dmy($rd->settled_on) . ' — '
                . ($rd->mode === 'manual' ? __('paid by hand') : ucfirst((string) $rd->metal) . ' QR') . ' ' . static::m($rd->worth), 'ok', false];
        }
        $final = $c->settlements->first(fn ($s) => $s->stage === 'final' || $s->stage === null);
        if ($final) {
            return [__('Settled') . ' ' . static::dmy($final->paid_on) . ' — ' . static::settlementMode($final->mode) . ' ' . static::m($final->amount), 'ok', false];
        }
        $interim = $c->settlements->firstWhere('stage', 'interim');
        $pre = $interim ? __('Interim settled') . ' ' . static::dmy($interim->paid_on) . ' (' . static::m($interim->amount) . ') · ' : '';

        if (ContractSettlementService::settleableNow($c, $today)) {
            return [$pre . __('Can be settled now'), 'warn', true];
        }
        $next = collect(ContractSettlementService::milestones($c))->first(fn (Carbon $d) => $d->gt($today));
        if ($next) {
            return [$pre . __('Next settlement date') . ' ' . $next->format('d M Y'), 'info', false];
        }

        return [$pre . ($c->status === 'closed' ? __('Closed') : '—'), 'info', false];
    }

    public static function contractsSection(Member $member): array
    {
        return ['heading' => __('Contracts and their settlement position'),
            'columns' => [__('Contract #'), __('Scheme'), __('Amount'), __('Start'), __('End'), __('Settlement date'), __('Status'), __('Settlement position'), __('Branch')],
            'rows' => static::contracts($member)->map(fn (MemberContract $c) => [
                $c->contract_no, trim($c->plan?->code . ' — ' . (Translatable::pick($c->plan?->name) ?? '')), static::m($c->amount),
                static::dmy($c->start_date), static::dmy($c->end_date), static::dmy($c->settlementDate()),
                ucfirst(str_replace('_', ' ', (string) $c->status)), static::settlementPosition($c)[0], $c->branch?->name,
            ])->all()];
    }

    /** What a QR is doing right now, in a few words. */
    public static function qrState(?RedeemableQr $qr): string
    {
        if (! $qr) {
            return '—';
        }
        if ($qr->status === 'redeemed') {
            return __('Redeemed') . ($qr->redeemed_at ? ' ' . $qr->redeemed_at->format('d M Y') : '') . ($qr->redeemBranch ? ' · ' . $qr->redeemBranch->name : '');
        }
        if ($qr->status === 'cancelled') {
            return __('Cancelled');
        }
        $waiting = SalesReturn::where('redeemable_qr_id', $qr->id)->where('status', SalesReturn::STATUS_QR_APPROVAL)->value('return_no');

        return $waiting ? __('On sales return :no — awaiting Head Office', ['no' => $waiting]) : __('Not redeemed yet');
    }

    /** Every settlement made for the distributor: contract, Gold Saving and force close. */
    public static function settlementsSection(Member $member): array
    {
        $rows = collect();
        foreach (ContractSettlement::with(['contract.plan', 'qr.redeemBranch'])->where('member_id', $member->id)->get() as $s) {
            $rows->push(['sort' => (string) $s->paid_on?->toDateString(), 'row' => [
                static::dmy($s->paid_on), $s->contract?->contract_no, $s->contract?->plan?->code,
                __('Contract settlement') . ($s->stage ? ' — ' . ucfirst((string) $s->stage) : ''), static::settlementMode($s->mode),
                $s->rule_amount !== null ? static::m($s->rule_amount) : '—', static::m($s->amount),
                $s->qr?->qr_code, static::qrState($s->qr), $s->note,
            ]]);
        }
        foreach (RdSettlement::with(['contract.plan', 'qr.redeemBranch'])->where('member_id', $member->id)->get() as $s) {
            $rows->push(['sort' => (string) $s->settled_on?->toDateString(), 'row' => [
                static::dmy($s->settled_on), $s->contract?->contract_no, $s->contract?->plan?->code,
                __('Gold Saving settlement'), $s->mode === 'manual' ? static::settlementMode('manual') : ucfirst((string) $s->metal) . ' QR',
                $s->rule_worth !== null ? static::m($s->rule_worth) : '—', static::m($s->worth),
                $s->qr?->qr_code, static::qrState($s->qr),
                trim(__('dues') . ' ' . $s->dues_paid . '/' . $s->dues_total . ' · ' . __('coins returned') . ' ' . (int) $s->coins_returned
                    . ((float) $s->deduction > 0 ? ' · ' . __('deduction') . ' ' . static::m($s->deduction) : '') . ($s->note ? ' · ' . $s->note : '')),
            ]]);
        }
        foreach (ClosureSettlement::where('member_id', $member->id)->get() as $s) {
            $rows->push(['sort' => (string) Carbon::parse($s->closed_on ?? $s->created_at)->toDateString(), 'row' => [
                static::dmy($s->closed_on), $s->contract_no, $s->plan_code, __('Force close'),
                $s->status === 'paid' ? __('Paid') . ' ' . static::dmy($s->paid_on) : __('Payable — not paid yet'),
                static::m($s->payable), $s->status === 'paid' ? static::m($s->paid_amount) : '—', null, '—',
                trim(($s->reason ?? '') . ($s->paid_note ? ' · ' . $s->paid_note : ''), ' ·'),
            ]]);
        }

        return ['heading' => __('Settlements made'),
            'columns' => [__('Date'), __('Contract #'), __('Scheme'), __('Settlement'), __('Paid as'), __('Rule amount'), __('Settled amount'), __('QR code'), __('QR status'), __('Note')],
            'rows' => $rows->sortByDesc('sort')->pluck('row')->values()->all()];
    }

    // ───────────────────────────── withdrawals ─────────────────────────────

    /** Where one withdrawal stands, as the desk would say it. */
    public static function withdrawalStage(WalletWithdrawal $w): string
    {
        $branch = $w->branch?->name ?? __('the branch');
        $req = $w->payoutRequest;

        return match ($w->status) {
            'pending' => __('At :b — the branch has not yet asked Head Office for the money', ['b' => $branch]),
            'requested' => __(':b asked Head Office on :d — waiting for Head Office payment', ['b' => $branch, 'd' => static::dmy($req?->created_at)]),
            'admin_paid' => __('Head Office paid :b on :d — to be collected at the branch counter', ['b' => $branch, 'd' => static::dmy($req?->paid_at)]),
            'disbursed' => __('Handed over on :d', ['d' => static::dt($w->disbursed_at)]) . ($w->disbursal_mode ? ' (' . $w->disbursal_mode . ')' : ''),
            'cancelled' => __('Cancelled by Head Office — refunded to the wallet'),
            default => ucfirst((string) $w->status),
        };
    }

    /** @return array<int, array> a totals block and the withdrawals, each with the stage it is at */
    public static function withdrawalSections(Member $member, ?string $from = null, ?string $to = null, int $limit = 300): array
    {
        $by = static::range(WalletWithdrawal::where('member_id', $member->id), 'created_at', $from, $to)
            ->selectRaw('status, COUNT(*) n, COALESCE(SUM(amount),0) total')->groupBy('status')->get()->keyBy('status');
        $line = fn (string $s) => isset($by[$s]) ? static::m($by[$s]->total) . ' (' . $by[$s]->n . ')' : '0.00';
        $all = $by->where('status', '<>', 'cancelled');

        $sections = [['heading' => __('Withdrawals — position'), 'kv' => [
            __('Asked (recorded in this system)') => static::m($all->sum('total')) . ' (' . $all->sum('n') . ')',
            __('Handed over') => $line('disbursed'),
            __('At the branch, not yet sent to Head Office') => $line('pending'),
            __('Waiting for Head Office payment') => $line('requested'),
            __('Head Office paid — collect at the branch') => $line('admin_paid'),
            __('Cancelled (refunded)') => $line('cancelled'),
        ]]];

        $rows = static::range(WalletWithdrawal::with(['branch', 'payoutRequest'])->where('member_id', $member->id), 'created_at', $from, $to)
            ->latest('id')->limit($limit)->get();
        $sections[] = ['heading' => __('Withdrawals'),
            'columns' => [__('Asked on'), __('Amount'), __('From'), __('Through'), __('Branch'), __('Status'), __('Where it stands'),
                __('Head Office reference'), __('Head Office paid on'), __('Handed over on'), __('Note')],
            'rows' => $rows->map(fn (WalletWithdrawal $w) => [
                static::dt($w->created_at), static::m($w->amount),
                $w->wallet === 'branch_digi' ? __('Branch Digi cash') : __('Cash wallet'),
                $w->device_id !== null ? __('L-BOX scan') : __('Dealer panel'),
                $w->branch?->name, WalletWithdrawal::STATUSES[$w->status] ?? ucfirst((string) $w->status), static::withdrawalStage($w),
                $w->payoutRequest?->payment_ref, static::dmy($w->payoutRequest?->paid_at),
                $w->disbursed_at ? static::dt($w->disbursed_at) : '—', $w->note,
            ])->all()];

        return $sections;
    }

    // ───────────────────────────── Digi Market ─────────────────────────────

    public const DIGI_SOURCES = [
        'buy_wallet' => 'Bought from cash wallet',
        'buy' => 'Bought online',
        'withdraw' => 'Sold to cash wallet',
        'legacy_opening' => 'Old-system opening balance',
        'legacy_cash_qr' => 'Old-system cash QR sent to the Digi-gold purse',
    ];

    /**
     * Digi Market (the two-metal purse): what was invested, what was taken out to the cash
     * wallet, every movement with its running balance, the payments, and the old-system requests.
     *
     * @return array<int, array>
     */
    public static function digiSections(Member $member, ?string $from = null, ?string $to = null): array
    {
        $w = $member->wallet;
        $rate = LiveRate::latestFor('IN');
        $gold = (float) ($w->digi_gold_grams ?? 0);
        $silver = (float) ($w->digi_silver_grams ?? 0);

        $paid = static::range(DigiGoldPurchase::where('member_id', $member->id)->where('status', 'paid'), 'created_at', $from, $to)
            ->selectRaw('funding, metal, COUNT(*) n, COALESCE(SUM(amount),0) amount, COALESCE(SUM(grams),0) grams')->groupBy('funding', 'metal')->get();
        $open = static::range(DigiGoldPurchase::where('member_id', $member->id)->where('status', '<>', 'paid'), 'created_at', $from, $to)
            ->selectRaw('COUNT(*) n, COALESCE(SUM(amount),0) amount')->first();
        $sold = static::range(DigiGoldTxn::where('member_id', $member->id)->where('source', 'withdraw'), 'created_at', $from, $to)
            ->selectRaw('metal, COUNT(*) n, COALESCE(SUM(grams),0) grams, COALESCE(SUM(value),0) value, COALESCE(SUM(fee),0) fee')->groupBy('metal')->get()->keyBy('metal');
        $legacy = DigiGoldTxn::where('member_id', $member->id)->whereIn('source', ['legacy_opening', 'legacy_cash_qr'])
            ->selectRaw('metal, COALESCE(SUM(grams),0) grams')->groupBy('metal')->pluck('grams', 'metal');
        $autopay = DB::table('digi_autopays')->where('member_id', $member->id)->orderByDesc('id')->first();
        $goals = DB::table('saving_goals')->where('member_id', $member->id)->where('status', 'active')->get();
        $pendingOpening = DigiOrder::where('member_id', $member->id)->where('status', DigiOrder::STATUS_PENDING)
            ->selectRaw('COUNT(*) n, COALESCE(SUM(gold_wt),0) g, COALESCE(SUM(value),0) v')->first();

        $fund = fn (string $f) => static::m($paid->where('funding', $f)->sum('amount')) . ' (' . $paid->where('funding', $f)->sum('n') . ')';
        $metal = fn (string $mt) => static::m($paid->where('metal', $mt)->sum('amount')) . ' · ' . static::grams($paid->where('metal', $mt)->sum('grams')) . ' g';
        $out = fn (string $mt) => isset($sold[$mt])
            ? static::grams($sold[$mt]->grams) . ' g · ' . static::m($sold[$mt]->value) . ' (' . $sold[$mt]->n . ')' : '—';
        $fee = (float) $sold->sum('fee');
        $soldValue = (float) $sold->sum('value');

        $sections = [['heading' => __('Digi Market — position'), 'kv' => array_filter([
            __('Digi gold held (g)') => static::grams($gold),
            __('Digi silver held (g)') => static::grams($silver),
            __('Worth at today\'s rate') => $rate ? static::m($gold * (float) $rate->gold + $silver * (float) $rate->silver) : null,
            __('Worth at today\'s DG rate (incl. 3% GST)') => $rate && (float) $rate->gold > 0 && (float) $rate->silver > 0
                ? static::m($gold * app(\App\Services\Wallet\DigiMarketService::class)->dgRate('gold') + $silver * app(\App\Services\Wallet\DigiMarketService::class)->dgRate('silver')) : null,
            __('Invested in all') => static::m($paid->sum('amount')) . ' (' . $paid->sum('n') . ')',
            __('Invested in gold') => $metal('gold'),
            __('Invested in silver') => $metal('silver'),
            __('Paid from cash wallet') => $fund('wallet'),
            __('Paid online') => $fund('online'),
            __('Paid by autopay') => $fund('autopay'),
            __('Gold sold to cash wallet') => $out('gold'),
            __('Silver sold to cash wallet') => $out('silver'),
            __('Platform fee on sales') => static::m($fee),
            __('Reached the cash wallet') => static::m($soldValue - $fee),
            __('Brought from the old system (g)') => $legacy->isNotEmpty()
                ? $legacy->map(fn ($g, $mt) => ucfirst((string) $mt) . ' ' . static::grams($g))->implode(' · ') : null,
            __('Old-system opening awaiting credit') => (float) $pendingOpening->v > 0
                ? static::grams($pendingOpening->g) . ' g · ' . static::m($pendingOpening->v) : null,
            __('Payments not completed') => (int) $open->n > 0 ? static::m($open->amount) . ' (' . $open->n . ')' : null,
            __('Autopay') => $autopay ? ucfirst((string) $autopay->status) . ' · ' . ucfirst((string) $autopay->metal) . ' ' . static::m($autopay->amount)
                . ($autopay->ended_reason ? ' · ' . $autopay->ended_reason : '') : null,
            __('Saving goal') => $goals->isNotEmpty()
                ? $goals->map(fn ($g) => $g->title . ' — ' . static::grams($g->target_grams) . ' g ' . ucfirst((string) $g->metal)
                    . ($g->target_date ? ' ' . __('by') . ' ' . static::dmy($g->target_date) : ''))->implode(' · ') : null,
        ], fn ($v) => $v !== null)]];

        $txns = static::range(DigiGoldTxn::where('member_id', $member->id), 'created_at', $from, $to)->latest('id')->limit(300)->get();
        $sections[] = ['heading' => __('Digi Market — every movement'), 'no_totals' => true,
            'columns' => [__('Date'), __('Movement'), __('Metal'), __('In / out'), __('Grams'), __('Rate / g'), __('Value'), __('Fee'), __('To cash wallet'), __('Balance after (g)'), __('Reference')],
            'rows' => $txns->map(fn ($t) => [
                static::dt($t->created_at), __(self::DIGI_SOURCES[$t->source] ?? ucfirst(str_replace('_', ' ', (string) $t->source))),
                ucfirst((string) $t->metal), $t->type === 'debit' ? __('Out') : __('In'), static::grams($t->grams), static::m($t->rate),
                static::m($t->value), (float) $t->fee > 0 ? static::m($t->fee) : '—',
                $t->source === 'withdraw' ? static::m((float) $t->value - (float) $t->fee) : '—',
                static::grams($t->balance_after), $t->reference,
            ])->all()];

        $purchases = static::range(DigiGoldPurchase::where('member_id', $member->id), 'created_at', $from, $to)->latest('id')->limit(200)->get();
        if ($purchases->isNotEmpty()) {
            $state = ['paid' => __('Paid — metal credited'), 'created' => __('Not completed — nothing credited'), 'failed' => __('Failed — nothing credited')];
            $sections[] = ['heading' => __('Digi Market — purchases and payments'), 'no_totals' => true,
                'columns' => [__('Started on'), __('Ref'), __('Metal'), __('Paid by'), __('Amount'), __('Rate / g'), __('Grams'), __('Status'), __('Paid at'), __('Gateway payment')],
                'rows' => $purchases->map(fn ($p) => [
                    static::dt($p->created_at), 'DG-' . $p->id, ucfirst((string) $p->metal),
                    ['wallet' => __('Cash wallet'), 'online' => __('Online'), 'autopay' => __('Autopay')][$p->funding] ?? ucfirst((string) $p->funding),
                    static::m($p->amount), static::m($p->rate), static::grams($p->grams),
                    $state[$p->status] ?? ucfirst((string) $p->status), $p->paid_at ? static::dt($p->paid_at) : '—', $p->razorpay_payment_id,
                ])->all()];
        }

        $old = DigiWithdrawal::with('decidedBy')->where('member_id', $member->id)->latest('id')->limit(100)->get();
        if ($old->isNotEmpty()) {
            $sections[] = ['heading' => __('Old-system Digi withdrawal requests'), 'no_totals' => true,
                'columns' => [__('Asked on'), __('Gold (g)'), __('Worth'), __('Rate / g'), __('Status'), __('Decision'), __('Decided on'), __('Decided by'), __('QR code'), __('Remarks')],
                'rows' => $old->map(fn (DigiWithdrawal $d) => [
                    static::dmy($d->created_at), static::grams($d->gold_wt), static::m($d->worth), static::m($d->rate),
                    $d->status === 'pending' ? __('Pending — awaiting Head Office') : ucfirst((string) $d->status),
                    match ($d->decision) {
                        DigiWithdrawal::DECISION_DIGI => __('Sent to the Digi-gold purse'), DigiWithdrawal::DECISION_CASH => __('Sent to the cash wallet'), default => '—',
                    },
                    $d->decided_at ? static::dt($d->decided_at) : '—', $d->decidedBy?->name, $d->qr_code, $d->remarks,
                ])->all()];
        }

        return $sections;
    }

    // ───────────────────────────── earnings by month ─────────────────────────────

    /** Booked commission per month and type — "what did I earn in October?" */
    public static function monthlySection(Member $member, ?string $from = null, ?string $to = null): array
    {
        $today = now()->toDateString();
        $months = [];
        $put = function (string $ym, string $k, float $booked, float $paid, float $net) use (&$months) {
            $months[$ym] ??= ['IC' => 0.0, 'GAP' => 0.0, 'CBC' => 0.0, 'MARGIN' => 0.0, 'paid' => 0.0, 'net' => 0.0];
            $months[$ym][$k] += $booked;
            $months[$ym]['paid'] += $paid;
            $months[$ym]['net'] += $net;
        };

        foreach (static::range(CommissionLedger::where('member_id', $member->id), 'earned_on', $from, $to)
            ->selectRaw("DATE_FORMAT(earned_on, '%Y-%m') ym, type, COALESCE(SUM(amount),0) booked,"
                . " COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END),0) paid, COALESCE(SUM(COALESCE(net_amount,0)),0) net")
            ->groupBy('ym', 'type')->get() as $r) {
            $put((string) $r->ym, $r->type === 'GAP' ? 'GAP' : 'IC', (float) $r->booked, (float) $r->paid, (float) $r->net);
        }
        foreach (static::range(CbcEntry::where('member_id', $member->id), 'cbc_date', $from, $to)
            ->where(fn ($q) => $q->whereDate('cbc_date', '<=', $today)->orWhere('status', 'paid'))
            ->selectRaw("DATE_FORMAT(cbc_date, '%Y-%m') ym, COALESCE(SUM(worth),0) booked,"
                . " COALESCE(SUM(CASE WHEN status = 'paid' THEN worth ELSE 0 END),0) paid, COALESCE(SUM(COALESCE(cash_amount,0)),0) net")
            ->groupBy('ym')->get() as $r) {
            $put((string) $r->ym, 'CBC', (float) $r->booked, (float) $r->paid, (float) $r->net);
        }
        foreach (static::range(ResellerCommission::earnedBy($member), 'bill_date', $from, $to)
            ->selectRaw("DATE_FORMAT(bill_date, '%Y-%m') ym, COALESCE(SUM(com_value),0) booked,"
                . " COALESCE(SUM(CASE WHEN status = 'paid' THEN com_value ELSE 0 END),0) paid, COALESCE(SUM(COALESCE(net_amount,0)),0) net")
            ->groupBy('ym')->get() as $r) {
            $put((string) $r->ym, 'MARGIN', (float) $r->booked, (float) $r->paid, (float) $r->net);
        }
        unset($months['']);
        krsort($months);
        $months = array_slice($months, 0, 36, true);

        return ['heading' => __('Commission by month'),
            'columns' => [__('Month'), __('IC'), __('Level income'), __('CBC'), __('Margins'), __('Booked'), __('Paid'), __('Pending'), __('Net credited')],
            'rows' => array_map(function (string $ym, array $r) {
                $booked = $r['IC'] + $r['GAP'] + $r['CBC'] + $r['MARGIN'];

                return [Carbon::parse($ym . '-01')->format('M Y'), static::m($r['IC']), static::m($r['GAP']), static::m($r['CBC']), static::m($r['MARGIN']),
                    static::m($booked), static::m($r['paid']), static::m($booked - $r['paid']), static::m($r['net'])];
            }, array_keys($months), $months)];
    }

    /** Money that entered or left the cash wallet other than by commission approval or a withdrawal. */
    public static function otherWalletSection(Member $member, ?string $from = null, ?string $to = null): ?array
    {
        $rows = collect();
        $push = fn ($date, string $dir, string $kind, ?string $ref, $amount) => $rows->push([
            'sort' => (string) Carbon::parse($date)->toDateTimeString(),
            'row' => [static::dmy($date), $dir, $kind, $ref, static::m($amount)],
        ]);
        $in = __('In');
        $out = __('Out');

        foreach (static::range(ContractSettlement::with('contract')->where('member_id', $member->id), 'paid_on', $from, $to)
            ->where(fn ($q) => $q->whereNull('mode')->orWhereNotIn('mode', ['gold_qr', 'manual']))->get() as $s) {
            $push($s->paid_on, $in, __('Contract settlement'), $s->contract?->contract_no, $s->amount);
        }
        foreach (static::range(DigiGoldTxn::where('member_id', $member->id)->where('source', 'withdraw'), 'created_at', $from, $to)->get() as $t) {
            $push($t->created_at, $in, __('Digi :m sold to cash wallet', ['m' => $t->metal]), static::grams($t->grams) . ' g', (float) $t->value - (float) $t->fee);
        }
        foreach (static::range(DigiGoldPurchase::where('member_id', $member->id)->where('status', 'paid')->where('funding', 'wallet'), 'created_at', $from, $to)->get() as $p) {
            $push($p->paid_at ?? $p->created_at, $out, __('Digi :m bought', ['m' => $p->metal]), 'DG-' . $p->id, $p->amount);
        }
        foreach (static::range(SalesInvoice::where('wallet_member_id', $member->id)->where('wallet_paid', '>', 0), 'date', $from, $to)->get() as $s) {
            $push($s->date, $out, __('Bill paid from the wallet'), $s->invoice_no, $s->wallet_paid);
        }
        foreach (static::range(RdEntry::with('bond')->where('wallet_member_id', $member->id)->where('wallet_paid', '>', 0), 'paid_on', $from, $to)->get() as $r) {
            $push($r->paid_on, $out, __('Gold Saving renewal paid from the wallet'), ($r->bond?->invoice_no ?: 'Contract #' . $r->bond_id) . ' · Due #' . $r->due_count, $r->wallet_paid);
        }
        foreach (static::range(SalesReturn::where('member_id', $member->id)->whereNotNull('disbursed_at'), 'disbursed_at', $from, $to)->get() as $s) {
            $push($s->disbursed_at, $in, __('Sales return paid by the branch'), $s->return_no, $s->disbursed_amount);
        }
        foreach (static::range(\App\Models\ExpoEntryItem::with('entry.expo')->where('member_id', $member->id)
            ->where('type', \App\Models\ExpoEntryItem::CASH_WALLET)->whereNotNull('held_at'), 'held_at', $from, $to)->get() as $x) {
            $push($x->held_at, $out, __('Set aside for an expo'), $x->entry?->expo?->expo_no, $x->amount);
        }
        foreach (static::range(\App\Models\ExpoSale::where('member_id', $member->id)->where('cash_returned', '>', 0), 'created_at', $from, $to)->get() as $x) {
            $push($x->created_at, $in, __('Not needed at the expo checkout'), $x->sale_no, $x->cash_returned);
        }
        foreach (static::range(\App\Models\ExpoSale::where('member_id', $member->id)->where('cash_returned', '>', 0)->whereNotNull('cancelled_at'), 'cancelled_at', $from, $to)->get() as $x) {
            $push($x->cancelled_at, $out, __('Expo checkout undone'), $x->sale_no, $x->cash_returned);
        }
        foreach (static::range(DigiWithdrawal::where('member_id', $member->id)->where('decision', DigiWithdrawal::DECISION_CASH), 'decided_at', $from, $to)->get() as $d) {
            $push($d->decided_at, $in, __('Old-system Digi withdrawal sent to the cash wallet'), $d->qr_code, $d->worth);
        }
        if (! static::masks()) {
            foreach (static::range(TbpAward::with('rank')->where('member_id', $member->id), 'given_on', $from, $to)->where('already_given', false)->get() as $a) {
                $push($a->given_on ?? $a->created_at, $in, __('Stage award'), Translatable::pick($a->rank?->name), $a->amount);
            }
        }
        if ($rows->isEmpty()) {
            return null;
        }

        return ['heading' => __('Other cash-wallet movements'), 'no_totals' => true,
            'columns' => [__('Date'), __('In / out'), __('What'), __('Reference'), __('Amount')],
            'rows' => $rows->sortByDesc('sort')->pluck('row')->values()->all()];
    }

    // ───────────────────────────── Support check ─────────────────────────────

    /**
     * The desk's answer sheet for one distributor. $earningOnly keeps to money questions
     * (Track Earning); the full sheet adds the profile, app, contracts, QRs and tickets.
     */
    public static function findings(Member $member, bool $earningOnly = false): array
    {
        $f = [];
        $add = function (string $level, string $title, ?string $note = null) use (&$f) {
            $f[] = ['level' => $level, 'title' => $title, 'note' => $note];
        };
        $w = $member->wallet;

        if (! $earningOnly) {
            if ($member->status !== 'active') {
                $add('bad', __('This ID is :s', ['s' => ucfirst((string) $member->status)]), __('Status on the profile is not Active.'));
            }
            if (! $member->kyc_verified) {
                $add('warn', __('KYC is not complete'),
                    'PAN: ' . ($member->pan_verified ? __('verified') : (filled($member->pan) ? __('entered, not verified') : __('not entered')))
                    . ' · Aadhaar: ' . ($member->aadhaar_verified ? __('verified') : (filled($member->aadhaar) ? __('entered, not verified') : __('not entered'))));
            }
            if (blank($member->bank_acno)) {
                $add('info', __('No bank account on the profile'));
            }
            $device = static::devices($member)->first();
            $token = DB::table('personal_access_tokens')->where('tokenable_type', Member::class)->where('tokenable_id', $member->id)->max('last_used_at');
            $seen = collect([$device?->last_seen_at, $token])->filter()->max();
            $add('info', $seen ? __('App last used :d', ['d' => static::dt($seen)]) : __('No app login recorded for this ID'),
                $device ? trim(($device->device_name ?? '') . ' · ' . ucfirst((string) $device->platform) . ' · v' . ($device->app_version ?? '?'), ' ·') : null);
        }

        // Cash wallet
        $add((float) ($w->cash_balance ?? 0) > 0 ? 'ok' : 'info',
            __('Cash wallet now: :a', ['a' => '₹' . static::m($w->cash_balance ?? 0)]),
            __('Earned so far') . ' ₹' . static::m($w->earning_total ?? 0) . ' · ' . __('withdrawn so far') . ' ₹' . static::m($w->withdrawn_total ?? 0));

        // Withdrawals on the way
        $open = WalletWithdrawal::with(['branch', 'payoutRequest'])->where('member_id', $member->id)
            ->whereIn('status', WalletWithdrawal::OPEN)->latest('id')->get();
        foreach ($open->take(5) as $wd) {
            $add($wd->status === 'admin_paid' ? 'ok' : 'warn',
                __('Withdrawal of :a asked on :d', ['a' => '₹' . static::m($wd->amount), 'd' => static::dmy($wd->created_at)]),
                static::withdrawalStage($wd) . ($wd->payoutRequest?->payment_ref ? ' · ' . __('ref') . ' ' . $wd->payoutRequest->payment_ref : ''));
        }
        if ($open->count() > 5) {
            $rest = $open->slice(5);
            $add('warn', __(':n more withdrawals on the way — :a', ['n' => $rest->count(), 'a' => '₹' . static::m($rest->sum('amount'))]),
                __('See the Withdrawals table below.'));
        }
        if ($open->isEmpty()) {
            $last = WalletWithdrawal::where('member_id', $member->id)->where('status', 'disbursed')->latest('disbursed_at')->first();
            $add('info', __('No withdrawal is on the way'),
                $last ? __('Last one handed over') . ': ₹' . static::m($last->amount) . ' · ' . static::dmy($last->disbursed_at ?? $last->updated_at) : __('No withdrawal has ever been made.'));
        }

        // Commission waiting for approval / scheduled
        $summary = CommissionTrail::summary($member);
        $pending = array_filter($summary, fn ($r) => $r['pending'] > 0.004);
        if ($pending) {
            $add('warn', __('Commission booked but not yet in the wallet: :a', ['a' => '₹' . static::m(array_sum(array_column($pending, 'pending')))]),
                __('It reaches the cash wallet only when Head Office approves it (Commission Approval).') . ' '
                . implode(' · ', array_map(fn ($r) => __($r['type']) . ' ₹' . static::m($r['pending']), $pending)));
        } else {
            $add('ok', __('No commission is waiting for approval'));
        }
        $scheduled = array_sum(array_column($summary, 'scheduled'));
        if ($scheduled > 0) {
            $next = CbcEntry::where('member_id', $member->id)->where('status', '<>', 'paid')->whereDate('cbc_date', '>', now()->toDateString())->orderBy('cbc_date')->first();
            $add('info', __('CBC of future months: :a', ['a' => '₹' . static::m($scheduled)]),
                $next ? __('Not due yet. Next coupon') . ' ₹' . static::m($next->worth) . ' · ' . static::dmy($next->cbc_date) : null);
        }
        if ($earningOnly) {
            $tds = array_sum(array_column($summary, 'tds'));
            $svc = array_sum(array_column($summary, 'service'));
            if ($tds + $svc > 0) {
                $add('info', __('Deducted from paid commission so far'),
                    'TDS ₹' . static::m($tds) . ' · ' . __('service charge') . ' ₹' . static::m($svc) . ' · ' . __('net credited') . ' ₹' . static::m(array_sum(array_column($summary, 'net'))));
            }
        }

        if (! $earningOnly) {
            // Settlements
            $contracts = static::contracts($member);
            $positions = $contracts->map(fn (MemberContract $c) => ['c' => $c, 'p' => static::settlementPosition($c)]);
            $can = $positions->filter(fn ($r) => $r['p'][2]);
            foreach ($can->take(5) as $r) {
                $add('warn', __('Contract :no can be settled now', ['no' => $r['c']->contract_no]),
                    trim(($r['c']->plan?->code ?? '') . ' · ₹' . static::m($r['c']->amount) . ' · ' . __('settlement date') . ' ' . static::dmy($r['c']->settlementDate())
                        . ' · ' . $r['p'][0] . ' · ' . __('Head Office settles it on the Settlements page.'), ' ·'));
            }
            if ($can->count() > 5) {
                $add('warn', __(':n more contracts can be settled now', ['n' => $can->count() - 5]), __('See the Contracts table below.'));
            }
            if ($can->isEmpty() && $contracts->isNotEmpty()) {
                $today = Carbon::today();
                $next = $contracts->filter(fn ($c) => ! in_array($c->status, ['cancelled', 'force_closed'], true) && ! $c->carried_into_id
                        && ! $c->rdSettlement && ! $c->settlements->contains(fn ($s) => $s->stage !== 'interim'))
                    ->flatMap(fn ($c) => collect(ContractSettlementService::milestones($c))->filter(fn (Carbon $d) => $d->gt($today))
                        ->map(fn (Carbon $d) => ['on' => $d, 'c' => $c]))
                    ->sortBy('on')->first();
                $add('info', __('No settlement is due today'),
                    $next ? __('Next settlement date') . ' ' . $next['on']->format('d M Y') . ' — ' . $next['c']->contract_no . ($next['c']->plan?->code ? ' (' . $next['c']->plan->code . ')' : '')
                        : __('Every contract is settled, closed or carried over.'));
            }
            if ($contracts->isEmpty()) {
                $add('info', __('No contract on this ID'));
            }

            // QRs
            $qrs = RedeemableQr::where('member_id', $member->id)->where('status', 'pending')->get();
            if ($qrs->isNotEmpty()) {
                $add('info', __(':n QR(s) not redeemed yet — worth :a', ['n' => $qrs->count(), 'a' => '₹' . static::m($qrs->sum('cash_worth'))]),
                    $qrs->take(6)->pluck('qr_code')->implode(', ') . ($qrs->count() > 6 ? ' …' : ''));
                $unsent = $qrs->where('source', RedeemableQr::SOURCE_SYSTEM)->filter(fn ($q) => ! $q->qr_sent);
                if ($unsent->isNotEmpty()) {
                    $add('warn', __(':n QR(s) were never sent on WhatsApp', ['n' => $unsent->count()]), $unsent->take(6)->pluck('qr_code')->implode(', '));
                }
                $held = SalesReturn::whereIn('redeemable_qr_id', $qrs->pluck('id'))->where('status', SalesReturn::STATUS_QR_APPROVAL)->get();
                foreach ($held as $sr) {
                    $add('warn', __('QR :c is on sales return :no — awaiting Head Office approval', ['c' => $qrs->firstWhere('id', $sr->redeemable_qr_id)?->qr_code, 'no' => $sr->return_no]),
                        __('It cannot be redeemed until Head Office approves or rejects that return.'));
                }
            }

            // Digi Market
            $oldDigi = DigiWithdrawal::where('member_id', $member->id)->where('status', 'pending')->selectRaw('COUNT(*) n, COALESCE(SUM(worth),0) v, COALESCE(SUM(gold_wt),0) g')->first();
            if ((int) $oldDigi->n > 0) {
                $add('warn', __(':n old-system Digi withdrawal request(s) awaiting Head Office — :a', ['n' => $oldDigi->n, 'a' => '₹' . static::m($oldDigi->v)]),
                    static::grams($oldDigi->g) . ' g · ' . __('Nothing has moved yet. Head Office sends each to the cash wallet or to the Digi-gold purse.'));
            }
            $stuck = DigiGoldPurchase::where('member_id', $member->id)->where('status', '<>', 'paid')->latest('id')->get();
            if ($stuck->isNotEmpty()) {
                $add('info', __(':n Digi Market payment(s) were not completed — nothing was credited for them', ['n' => $stuck->count()]),
                    __('Latest') . ': ₹' . static::m($stuck->first()->amount) . ' · ' . static::dt($stuck->first()->created_at) . ' · ' . ucfirst((string) $stuck->first()->status));
            }

            // Tickets
            $tickets = SupportTicket::where('member_id', $member->id)->where('status', 'open')->latest('id')->get();
            if ($tickets->isNotEmpty()) {
                $add('warn', __(':n open ticket(s)', ['n' => $tickets->count()]),
                    $tickets->take(4)->map(fn ($t) => $t->ticket_no . ' — ' . $t->subject . ' (' . static::dmy($t->created_at) . ')')->implode(' · '));
            }
        }

        return ['heading' => __('Support check'), 'findings' => $f];
    }

    // ───────────────────────────── activity ─────────────────────────────

    /** Everything the distributor did or that happened on the ID, newest first. */
    public static function activitySection(Member $member, int $per = 40, int $limit = 250): array
    {
        $rows = collect();
        $push = function ($when, string $what, ?string $detail, ?string $branch = null, $amount = null, bool $time = true) use (&$rows) {
            if (! $when) {
                return;
            }
            $at = Carbon::parse($when);
            $rows->push(['sort' => $at->toDateTimeString(), 'row' => [
                $at->format($time ? 'd M Y H:i' : 'd M Y'), $what, $detail, $branch, $amount === null ? '—' : static::m($amount),
            ]]);
        };
        $id = $member->id;

        foreach (SalesInvoice::with('branch')->where('customer_member_id', $id)->latest('date')->limit($per)->get() as $s) {
            $push($s->date, $s->status === 'cancelled' ? __('Bill (cancelled)') : __('Bill'), $s->invoice_no . ' · ' . strtoupper((string) $s->payment_type), $s->branch?->name, $s->grand_total, false);
        }
        foreach (static::contracts($member)->take($per) as $c) {
            $push($c->start_date, __('Contract started'), $c->contract_no . ' · ' . ($c->plan?->code ?? ''), $c->branch?->name, $c->amount, false);
        }
        foreach (RdEntry::with('branch')->where('member_id', $id)->latest('paid_on')->limit($per)->get() as $r) {
            $push($r->paid_on, __('Gold Saving collection'), __('Instalment') . ' ' . $r->due_count . ' · ' . __('bond') . ' #' . $r->bond_id, $r->branch?->name, $r->value, false);
        }
        foreach (RedeemableQr::with('branch')->where('member_id', $id)->latest('id')->limit($per)->get() as $q) {
            $push($q->created_at, TrackQr::kindLabel($q) . ' ' . __('generated'),
                $q->qr_code . ' · ' . strtoupper((string) $q->qr_mode) . ' ' . static::grams($q->gram_worth) . ' g' . ($q->status === 'cancelled' ? ' · ' . __('CANCELLED') : ''),
                $q->branch?->name, $q->cash_worth);
        }
        foreach (RedemptionInvoice::with('branch')->where('member_id', $id)->latest('invoice_date')->limit($per)->get() as $i) {
            $push($i->invoice_date, __('QR redeemed'), $i->invoice_no, $i->branch?->name, $i->grand_total, false);
        }
        foreach (WalletWithdrawal::with('branch')->where('member_id', $id)->latest('id')->limit($per)->get() as $w) {
            $push($w->created_at, __('Withdrawal asked'), WalletWithdrawal::STATUSES[$w->status] ?? $w->status, $w->branch?->name, $w->amount);
            if ($w->disbursed_at) {
                $push($w->disbursed_at, __('Withdrawal handed over'), $w->disbursal_mode, $w->branch?->name, $w->amount);
            }
        }
        foreach (ContractSettlement::with('contract')->where('member_id', $id)->get() as $s) {
            $push($s->paid_on, __('Contract settlement'), ($s->contract?->contract_no ?? '') . ' · ' . static::settlementMode($s->mode) . ($s->stage ? ' · ' . ucfirst((string) $s->stage) : ''), null, $s->amount, false);
        }
        foreach (RdSettlement::with(['contract', 'branch'])->where('member_id', $id)->get() as $s) {
            $push($s->settled_on, __('Gold Saving settlement'), $s->contract?->contract_no, $s->branch?->name, $s->worth, false);
        }
        foreach (DigiGoldTxn::where('member_id', $id)->latest('id')->limit($per)->get() as $t) {
            $push($t->created_at, 'Digi Market — ' . __(self::DIGI_SOURCES[$t->source] ?? ucfirst(str_replace('_', ' ', (string) $t->source))),
                ucfirst((string) $t->metal) . ' ' . static::grams($t->grams) . ' g @ ' . static::m($t->rate), null, $t->value);
        }
        foreach (SalesReturn::with('branch')->where('member_id', $id)->latest('id')->limit($per)->get() as $s) {
            $push($s->created_at, __('Sales return'), $s->return_no . ' · ' . ucfirst(str_replace('_', ' ', (string) $s->status)), $s->branch?->name, $s->total_value);
        }
        foreach (SupportTicket::where('member_id', $id)->latest('id')->limit($per)->get() as $t) {
            $push($t->created_at, __('Ticket opened'), $t->ticket_no . ' — ' . $t->subject);
            if ($t->closed_at) {
                $push($t->closed_at, __('Ticket closed'), $t->ticket_no . ' — ' . $t->subject);
            }
        }
        $ranks = Rank::all()->keyBy('id');
        foreach (RankChange::where('member_id', $id)->latest('changed_at')->limit($per)->get() as $r) {
            $push($r->changed_at, $r->direction === 'down' ? __('Stage down') : __('Stage up'),
                (Translatable::pick($ranks[$r->from_rank_id]->name ?? null) ?? '—') . ' → ' . (Translatable::pick($ranks[$r->to_rank_id]->name ?? null) ?? '—'));
        }
        foreach (MemberChange::where('member_id', $id)->latest('id')->limit($per)->get() as $c) {
            $push($c->created_at, $c->kind === 'bank' ? ($c->is_first ? __('Bank details added') : __('Bank details changed')) : __('Profile picture changed'),
                trim(($c->source === 'app' ? __('from the app') : __('by') . ' ' . ($c->changed_by_name ?? __('admin')))));
        }
        if (! static::masks()) {
            foreach (ActivityLog::where('member_id', $id)->whereIn('category', ['auth', 'otp', 'app', 'communication', 'network', 'lbox', 'meetings', 'tasks'])
                ->latest('occurred_at')->limit($per)->get() as $a) {
                $push($a->occurred_at, ActivityLog::categoryLabel($a->category), $a->summary);
            }
        }
        foreach (static::devices($member) as $d) {
            $push($d->created_at, __('App installed on a device'), trim(($d->device_name ?? '') . ' · ' . ucfirst((string) $d->platform) . ' · v' . ($d->app_version ?? '?'), ' ·'));
        }
        $push($member->joined_on, __('Joined'), $member->member_code, $member->branch?->name, null, false);

        return ['heading' => __('Activity — newest first'), 'no_totals' => true,
            'columns' => [__('When'), __('Activity'), __('Detail'), __('Branch'), __('Amount')],
            'rows' => $rows->sortByDesc('sort')->take($limit)->pluck('row')->values()->all()];
    }
}
