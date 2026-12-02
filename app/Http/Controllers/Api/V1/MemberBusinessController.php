<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Bond;
use App\Models\CbcEntry;
use App\Models\CommissionLedger;
use App\Models\Member;
use App\Models\ResellerCommission;
use App\Support\Translatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "My Business" — the distributor's MLM area (Phase 2): dashboard, downline,
 * earnings (IC / GAP / CBC / reseller margins), and bonds/RD. Member-only — a
 * retail customer token gets 403.
 */
class MemberBusinessController extends Controller
{
    /** GET /member/dashboard — headline numbers for the home dashboard. */
    public function dashboard(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $member->load(['rank', 'wallet']);

        $bonds = Bond::where('member_id', $member->id);
        $activeBonds = (clone $bonds)->where('status', 'active')->count();
        $invested = (clone $bonds)->sum('value');

        return response()->json([
            'member' => [
                'id' => $member->id,
                'member_code' => $member->member_code,
                'name' => $member->name,
                'rank' => Translatable::pick($member->rank?->name),
                'joined_on' => optional($member->joined_on)->toDateString(),
                'status' => $member->status,
            ],
            'wallet' => $this->wallet($member),
            'network' => [
                'bv' => (float) $member->bv,
                'gbv' => (float) $member->gbv,
                'direct_downlines' => Member::where('upline_id', $member->id)->count(),
                'team_size' => (int) $member->downline_count,
            ],
            'earnings' => $this->earningsSummary($member),
            'bonds' => [
                'active' => $activeBonds,
                'total' => (clone $bonds)->count(),
                'invested' => round((float) $invested, 2),
            ],
        ]);
    }

    /** GET /member/downline — direct downlines + counts. */
    public function downline(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $direct = Member::where('upline_id', $member->id)
            ->with('rank')
            ->orderByDesc('joined_on')
            ->get()
            ->map(fn (Member $m) => [
                'id' => $m->id,
                'member_code' => $m->member_code,
                'name' => $m->name,
                'joined_on' => optional($m->joined_on)->toDateString(),
                'rank' => Translatable::pick($m->rank?->name),
                'status' => $m->status,
                'bv' => (float) $m->bv,
                'gbv' => (float) $m->gbv,
                'team_size' => (int) $m->downline_count,
            ]);

        return response()->json([
            'counts' => [
                'direct' => $direct->count(),
                'active' => $direct->where('status', 'active')->count(),
                'team_size' => (int) $member->downline_count,
            ],
            'direct' => $direct->values(),
        ]);
    }

    /** GET /member/earnings/summary — totals per stream. */
    public function earningsSummaryEndpoint(Request $request): JsonResponse
    {
        return response()->json($this->earningsSummary($this->member($request)));
    }

    /**
     * GET /member/earnings?stream=IC|GAP|CBC|RESELLER — paginated ledger.
     * Board 2026-08-11 (6.3.18): the app shows one tab per commission type, so
     * RESELLER accepts &type=BILL_MARGIN|GOLD_MARGIN|SILVER_MARGIN|
     * STOCK_TRANSFER_MARGIN|RD_RENEWAL_MARGIN to filter a single margin stream.
     */
    public function earnings(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $stream = strtoupper((string) $request->query('stream', 'IC'));
        $marginType = array_search(strtoupper((string) $request->query('type', '')), $this->resellerLabels(), true);

        $rows = match ($stream) {
            // GAP (item 5, 2026-08-12): ONE merged line per month — the turnover-based
            // salary is granted monthly; the day-by-day sources live behind the
            // details popup (gapDetails below).
            'GAP' => (function () use ($member) {
                $monthExpr = \Illuminate\Support\Facades\DB::getDriverName() === 'sqlite'
                    ? "strftime('%Y-%m', earned_on)"
                    : "DATE_FORMAT(earned_on, '%Y-%m')";

                $page = $this->ledgerQuery($member, 'GAP')
                    // Roll-out 2026-10-24: the legacy history is ONE line per status, not
                    // a month — it is listed separately below, never merged into a month.
                    ->where(fn ($q) => $q->whereNull('invoice_no')->orWhere('invoice_no', 'not like', 'LEGACY-%'))
                    ->selectRaw("$monthExpr as month")
                    ->selectRaw('SUM(amount) as amount, SUM(net_amount) as net, COUNT(*) as entries')
                    ->selectRaw("SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as paid_entries")
                    ->groupByRaw($monthExpr)
                    ->orderByRaw("$monthExpr desc")
                    ->paginate(12)
                    ->through(fn ($r) => [
                        'stream' => 'GAP',
                        'merged' => true,
                        'month' => $r->month,
                        'date' => $r->month . '-01',
                        'amount' => (float) $r->amount,
                        'net' => (float) $r->net,
                        'entries' => (int) $r->entries,
                        'status' => (int) $r->entries > 0 && (int) $r->paid_entries >= (int) $r->entries ? 'paid' : 'pending',
                    ]);
                if ($page->currentPage() === 1) {
                    $legacy = $this->ledgerQuery($member, 'GAP')->where('invoice_no', 'like', 'LEGACY-%')
                        ->orderByDesc('earned_on')->get()
                        ->map(fn (CommissionLedger $r) => $this->ledgerRow($r));
                    $page->setCollection($legacy->concat($page->getCollection()));
                }

                return $page;
            })(),
            'CBC' => $this->cbcQuery($member)->latest('cbc_date')->paginate(20)
                ->through(fn (CbcEntry $r) => [
                    'stream' => 'CBC',
                    'date' => optional($r->cbc_date)->toDateString(),
                    'amount' => (float) $r->worth,
                    'status' => $r->status,
                    'reference' => $r->code,
                    'paid_on' => optional($r->paid_on)->toDateString(),
                ]),
            // Board phase 2 (2026-08-28): admin-generated contract settlements, credited
            // to the cash wallet on entry — the app's "Contract Settlement" tab.
            'SETTLEMENT' => \App\Models\ContractSettlement::where('member_id', $member->id)
                ->with('contract.plan')->latest('paid_on')->latest('id')->paginate(20)
                ->through(fn (\App\Models\ContractSettlement $r) => [
                    'stream' => 'SETTLEMENT',
                    'date' => optional($r->paid_on)->toDateString(),
                    'amount' => (float) $r->amount,
                    'net' => (float) $r->amount,
                    'status' => 'paid',
                    'reference' => $r->contract?->contract_no,
                    'from' => $r->contract?->plan?->code,
                    'note' => $r->note,
                    'paid_on' => optional($r->paid_on)->toDateString(),
                    // board 2026-11-15: a settlement is a wallet credit or a redeemable gold QR
                    'mode' => $r->mode ?: 'wallet',
                    'qr_id' => $r->redeemable_qr_id,
                ]),
            // Board 2026-12-02: TBP stage awards — credited to the cash wallet, or recorded as
            // already handed over.
            'TBP_AWARD' => \App\Models\TbpAward::where('member_id', $member->id)->with('rank')
                ->latest('given_on')->latest('id')->paginate(20)
                ->through(fn (\App\Models\TbpAward $r) => [
                    'stream' => 'TBP_AWARD',
                    'date' => optional($r->given_on)->toDateString(),
                    'amount' => (float) $r->amount,
                    'net' => (float) $r->amount,
                    'status' => 'paid',
                    'reference' => $r->rank ? \App\Services\TbpAwardService::label($r->rank) : null,
                    'from' => $r->rank ? \App\Services\TbpAwardService::title($r->rank) : null,
                    'note' => $r->note,
                    'paid_on' => optional($r->given_on)->toDateString(),
                    'mode' => $r->already_given ? 'given' : 'wallet',
                ]),
            // Board 2026-12-02: items the distributor returned on a bill. Pending until the
            // branch passes the amount on to the cash wallet.
            'SALES_RETURN' => \App\Models\SalesReturn::where('member_id', $member->id)->whereNotNull('bill_no')
                ->where('status', '<>', \App\Models\SalesReturn::STATUS_CANCELLED)
                ->with(['catalogProduct', 'branch'])->latest('id')->paginate(20)
                ->through(fn (\App\Models\SalesReturn $r) => [
                    'stream' => 'SALES_RETURN',
                    'date' => optional($r->created_at)->toDateString(),
                    'amount' => (float) ($r->disbursed_amount ?? $r->total_value ?? $r->credit_value),
                    'net' => (float) ($r->disbursed_amount ?? $r->total_value ?? $r->credit_value),
                    'status' => $r->disbursed_at ? 'paid' : 'pending',
                    'reference' => $r->return_no,
                    'from' => $r->branch?->name,
                    'note' => rtrim(rtrim(number_format((float) $r->quantity, 4, '.', ''), '0'), '.') . ' × '
                        . ($r->catalogProduct?->code ?? 'item') . ' · bill ' . $r->bill_no,
                    'paid_on' => optional($r->disbursed_at)->toDateString(),
                ]),
            'RESELLER' => $this->resellerQuery($member)
                ->when($marginType !== false, fn ($q) => $q->where('com_type_id', $marginType))
                ->latest('bill_date')->paginate(20)
                ->through(fn (ResellerCommission $r) => [
                    'stream' => $this->resellerLabel($r->com_type_id),
                    'date' => optional($r->bill_date)->toDateString(),
                    'amount' => (float) $r->com_value,
                    'status' => $r->status,
                    'reference' => $r->invoice_no,
                    'net' => (float) $r->net_amount,
                    'paid_on' => optional($r->paid_on)->toDateString(),
                ] + $this->legacyMeta($r->invoice_no)),
            default => $this->ledgerQuery($member, $stream)->latest('earned_on')->with('fromMember')->paginate(20)
                ->through(fn (CommissionLedger $r) => $this->ledgerRow($r)),
        };

        return response()->json($rows);
    }

    /** One commission_ledger row as the app's earning line (+ legacy opening meta). */
    protected function ledgerRow(CommissionLedger $r): array
    {
        return [
            'stream' => $r->type,
            'date' => optional($r->earned_on)->toDateString(),
            'amount' => (float) $r->amount,
            'status' => $r->status,
            'from' => $r->fromMember?->name,
            // board 2026-12-02: the IC "view details" popup — source and leg depth
            'from_code' => $r->fromMember?->member_code,
            'level' => $r->level !== null ? (int) $r->level : null,
            'reference' => $r->invoice_no,
            'net' => (float) $r->net_amount,
            'paid_on' => optional($r->paid_on)->toDateString(),
        ] + $this->legacyMeta($r->invoice_no);
    }

    /**
     * Roll-out 2026-10-24: the previous system's history was imported as ONE line per
     * distributor ("LEGACY-IC ×1,234 2024-01→2026-09"). The app shows it as an opening
     * balance with the entry count and period instead of the raw reference.
     */
    protected function legacyMeta(?string $reference): array
    {
        if (! $reference || ! str_starts_with($reference, 'LEGACY-')) {
            return [];
        }
        preg_match('/×([\d,]+)/u', $reference, $n);
        preg_match('/(\d{4}-\d{2})→(\d{4}-\d{2})/u', $reference, $p);

        return [
            'legacy' => true,
            'entries' => isset($n[1]) ? (int) str_replace(',', '', $n[1]) : null,
            'period_from' => $p[1] ?? null,
            'period_to' => $p[2] ?? null,
        ];
    }

    /**
     * GET /member/earnings/gap-details?month=YYYY-MM — the "where from" table
     * behind a merged monthly GAP line (item 5): every day's credit with the
     * source distributor and genealogy level.
     */
    public function gapDetails(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        $start = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $data['month'] . '-01')->startOfMonth();

        $rows = $this->ledgerQuery($member, 'GAP')
            ->whereBetween('earned_on', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->with('fromMember:id,name,member_code')
            ->orderBy('earned_on')
            ->get()
            ->map(fn (CommissionLedger $r) => [
                'date' => optional($r->earned_on)->toDateString(),
                'from' => $r->fromMember?->name,
                'from_code' => $r->fromMember?->member_code,
                'level' => $r->level,
                'amount' => (float) $r->amount,
                'net' => (float) $r->net_amount,
                'status' => $r->status,
            ]);

        return response()->json([
            'month' => $data['month'],
            'total' => round((float) $rows->sum('amount'), 2),
            'net' => round((float) $rows->sum('net'), 2),
            'rows' => $rows,
        ]);
    }

    /** GET /member/bonds — the member's bonds/plans with progress. */
    public function bonds(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $bonds = Bond::where('member_id', $member->id)
            ->with('plan')
            ->withCount('rdEntries')
            ->latest('bond_date')
            ->get()
            ->map(fn (Bond $b) => [
                'id' => $b->id,
                'invoice_no' => $b->invoice_no,
                'plan' => [
                    'code' => $b->plan?->code,
                    'name' => Translatable::pick($b->plan?->name) ?: $b->plan?->code,
                    'type' => $b->plan?->type,
                ],
                'value' => (float) $b->value,
                'bond_date' => optional($b->bond_date)->toDateString(),
                'expires_on' => optional($b->expires_on)->toDateString(),
                'status' => $b->status,
                'cbc' => ['issued' => (int) $b->cbc_issued, 'count' => (int) $b->cbc_count],
                'lvlcom' => ['issued' => (int) $b->lvlcom_issued, 'count' => (int) $b->lvlcom_count],
                'rd_paid' => (int) $b->rd_entries_count,
            ]);

        return response()->json(['data' => $bonds]);
    }

    /**
     * GET /member/status — the "My Status" screen (board 2026-08-11): EP status,
     * turnover-based promotion, promotional-incentive card, and the dashboard
     * widget-grid numbers (legacy web-view parity).
     */
    public function status(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $member->load(['rank', 'wallet']);
        $w = $member->wallet;

        // ── EP (Earning Potential) ──
        // the contracts that give EP — same rule as CommissionService::earningPotential
        $activeBonds = Bond::where('member_id', $member->id)->where('status', 'active')->epBearing();
        $activeCount = (int) (clone $activeBonds)->count();
        $activeBv = (float) (clone $activeBonds)->sum('value');

        $today = now()->toDateString();
        $gapToday = (float) $this->ledgerQuery($member, 'GAP')->whereDate('earned_on', $today)->sum('amount');
        $icToday = (float) $this->ledgerQuery($member, 'IC')->whereDate('earned_on', $today)->sum('amount');
        $resellerToday = (float) $this->resellerQuery($member)->whereDate('bill_date', $today)->sum('com_value');
        $earnedToday = $gapToday + $icToday + $resellerToday;

        $ep = app(\App\Services\CommissionService::class)->earningPotential($member);

        // ── TBP (turnover-based promotion) ──
        // Each direct distributor's LEG = their own ranking BV + their team's — the very figure
        // the group total above and the "Leg 1 / Leg 2" coaching below are made of. The list
        // used to show the full-bill GBV of the team only (complaint 2026-11-21, "BV irregular"):
        // it added up to more than the group total, and a direct with a big bill of their own
        // but no team yet showed 0 while counting as a leg.
        $top = Member::where('upline_id', $member->id)
            ->orderByRaw('(unpure_bv + unpure_gbv) desc')->orderBy('id')->limit(5)
            ->get(['member_code', 'name', 'unpure_bv', 'unpure_gbv'])
            ->map(fn (Member $m) => [
                'member_code' => $m->member_code,
                'name' => $m->name,
                // key kept as "gbv" — the released app reads it
                'gbv' => round((float) $m->unpure_bv + (float) $m->unpure_gbv, 2),
            ]);

        // Genealogy depth below this member, capped at the 10-level schedule.
        $level = 0;
        $ids = [$member->id];
        while ($level < 10) {
            $ids = Member::whereIn('upline_id', $ids)->pluck('id')->all();
            if (! $ids) {
                break;
            }
            $level++;
        }

        // ── PI (promotional incentive / IC) ──
        $icTotal = (float) $this->ledgerQuery($member, 'IC')->sum('amount');
        $icPaidCount = (int) (clone $this->ledgerQuery($member, 'IC'))->where('status', 'paid')->count();
        $icCount = (int) $this->ledgerQuery($member, 'IC')->count();
        [$tdsPct, $svcPct] = \App\Services\CommissionApprovalService::chargesFor('IC');

        return response()->json([
            'ep' => [
                'status' => $member->status,
                'active_contracts' => $activeCount,
                'active_contract_bv' => round($activeBv, 2),
                'eligible_up_to' => round($activeBv, 2),
                'earned_today' => [
                    'total' => round($earnedToday, 2),
                    'gap' => round($gapToday, 2),
                    'ic' => round($icToday, 2),
                    'reseller' => round($resellerToday, 2),
                ],
                'ep_estimate' => round($ep, 2),
            ],
            // TBP figures are the UNPURE (allocation-adjusted) volumes — the ones the rank engine
            // qualifies on (NetworkService). Legacy dashboard: "MY TBP Gross BVolume" = unpuregbv,
            // "MY Gross BVolume" = mygbv (user 2026-10-31: the two tiles showed the same number).
            'tbp' => [
                'own_bv' => (float) $member->unpure_bv,
                'gross_bv' => (float) $member->unpure_gbv,
                'direct_downlines' => Member::where('upline_id', $member->id)->count(),
                'top_distributors' => $top,
                'levels_covered' => $level,
                'quality' => Translatable::pick($member->rank?->name),
            ],
            // "Arrange ₹X more to reach District Admin" (item 4) — null at top stage.
            'coaching' => app(\App\Services\NetworkService::class)->nextStage($member),
            'pi' => [
                'total_value' => round($icTotal, 2),
                'installments' => ['paid' => $icPaidCount, 'total' => $icCount],
                'tds_pct' => $tdsPct,
                'service_pct' => $svcPct,
            ],
            // Legacy web-view dashboard widget grid, one call.
            'widgets' => [
                'business' => (float) $member->bv,
                'pi_value' => round($icTotal, 2),
                'distributors' => (int) $member->downline_count,
                'gross_bv' => (float) $member->gbv,
                'earning' => (float) ($w?->earning_total ?? 0),
                'withdraw' => (float) ($w?->withdrawn_total ?? 0),
                'tbp_gross_bv' => (float) $member->unpure_gbv,
                // Board 2026-11-01: the coupon wallet is an HQ-only reference figure — never shown to members.
                'gift' => 0.0,
            ],
        ]);
    }

    /**
     * GET /member/genealogy — the distributor's downline TREE (admin-end parity,
     * board 2026-08-11 6.3.17). Depth capped at the 10-level IC schedule and 50
     * children per node so huge networks stay renderable on a phone.
     */
    public function genealogy(Request $request): JsonResponse
    {
        $member = $this->member($request)->load('rank');

        return response()->json([
            'root' => $this->genealogyNode($member, 10),
            // Admin-parity web page for the app's WebView (item 12) — signed, 3h.
            // Board 2026-10-24: the default is the FOLDER view ("Distributor Place");
            // the org chart stays available on its own signed URL.
            'web_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'app.genealogy', now()->addHours(3), ['member' => $member->id, 'view' => 'folder'],
            ),
            'web_chart_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'app.genealogy', now()->addHours(3), ['member' => $member->id, 'view' => 'chart'],
            ),
        ]);
    }

    protected function genealogyNode(Member $m, int $depth): array
    {
        $children = $depth > 0
            ? Member::with('rank')->where('upline_id', $m->id)
                ->orderByDesc('gbv')->limit(50)->get()
                ->map(fn (Member $c) => $this->genealogyNode($c, $depth - 1))
                ->all()
            : [];

        return [
            'id' => $m->id,
            'member_code' => $m->member_code,
            'name' => $m->name,
            'rank' => Translatable::pick($m->rank?->name),
            'status' => $m->status,
            'bv' => (float) $m->bv,
            'gbv' => (float) $m->gbv,
            'team_size' => (int) $m->downline_count,
            'children' => $children,
        ];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Resolve the authenticated member, or 403 for a non-member (customer) token. */
    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }

    protected function wallet(Member $member): array
    {
        $w = $member->wallet;

        return [
            'currency_code' => $w?->currency_code ?: 'INR',
            'cash_balance' => (float) ($w?->cash_balance ?? 0),
            // Board 2026-11-01: no EPIN wallet in the new system; the coupon wallet is HQ-only.
            // Keys kept at 0 so older app builds keep parsing the payload.
            'epin_balance' => 0.0,
            'coupon_balance' => 0.0,
            'earning_total' => (float) ($w?->earning_total ?? 0),
        ];
    }

    protected function earningsSummary(Member $member): array
    {
        $byType = fn (string $type) => [
            'total' => round((float) $this->ledgerQuery($member, $type)->sum('amount'), 2),
            'paid' => round((float) (clone $this->ledgerQuery($member, $type))->where('status', 'paid')->sum('amount'), 2),
            'pending' => round((float) (clone $this->ledgerQuery($member, $type))->where('status', '!=', 'paid')->sum('amount'), 2),
        ];

        return [
            'ic' => $byType('IC'),
            'gap' => $byType('GAP'),
            'cbc' => [
                'total' => round((float) $this->cbcQuery($member)->sum('worth'), 2),
                'paid' => round((float) (clone $this->cbcQuery($member))->where('status', 'paid')->sum('worth'), 2),
                'pending' => round((float) (clone $this->cbcQuery($member))->where('status', '!=', 'paid')->sum('worth'), 2),
            ],
            'reseller' => [
                'total' => round((float) $this->resellerQuery($member)->sum('com_value'), 2),
                'paid' => round((float) (clone $this->resellerQuery($member))->where('status', 'paid')->sum('com_value'), 2),
            ],
            // Settlements are paid the moment they are entered, so total = paid; the
            // app pairs this with wallet.cash_balance ("accumulated wallet").
            'settlement' => (function () use ($member) {
                $sum = round((float) \App\Models\ContractSettlement::where('member_id', $member->id)->where('mode', 'wallet')->sum('amount'), 2);

                return ['total' => $sum, 'paid' => $sum, 'pending' => 0.0,
                    'count' => (int) \App\Models\ContractSettlement::where('member_id', $member->id)->count()];
            })(),
            'tbp_award' => (function () use ($member) {
                $sum = round((float) \App\Models\TbpAward::where('member_id', $member->id)->where('already_given', false)->sum('amount'), 2);

                return ['total' => $sum, 'paid' => $sum, 'pending' => 0.0];
            })(),
            'sales_return' => (function () use ($member) {
                $q = fn () => \App\Models\SalesReturn::where('member_id', $member->id)->whereNotNull('bill_no')
                    ->where('status', '<>', \App\Models\SalesReturn::STATUS_CANCELLED);
                $paid = round((float) $q()->whereNotNull('disbursed_at')->sum('disbursed_amount'), 2);
                $pending = round((float) $q()->whereNull('disbursed_at')->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(total_value, credit_value)')), 2);

                return ['total' => round($paid + $pending, 2), 'paid' => $paid, 'pending' => $pending];
            })(),
        ];
    }

    protected function ledgerQuery(Member $member, string $type)
    {
        return CommissionLedger::where('member_id', $member->id)->where('type', $type);
    }

    protected function cbcQuery(Member $member)
    {
        return CbcEntry::where('member_id', $member->id);
    }

    protected function resellerQuery(Member $member)
    {
        // the EARNING dealer's rows — reference_member_id is the buyer (complaint 2026-11-13)
        return ResellerCommission::earnedBy($member);
    }

    protected function resellerLabel(int $comTypeId): string
    {
        return $this->resellerLabels()[$comTypeId] ?? 'MARGIN';
    }

    /** @return array<int, string> com_type_id → stream label */
    protected function resellerLabels(): array
    {
        return [1 => 'BILL_MARGIN', 2 => 'GOLD_MARGIN', 3 => 'SILVER_MARGIN', 4 => 'STOCK_TRANSFER_MARGIN', 5 => 'RD_RENEWAL_MARGIN'];
    }
}
