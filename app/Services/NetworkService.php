<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Rank;
use App\Services\Payroll\EmployeeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes the MLM network aggregates on tbl members:
 *   bv         personal Business Volume (Σ active bond value)
 *   gbv        group BV (Σ bv over the whole downline subtree)
 *   unpure_bv  allocation-adjusted "real/withdrawable" BV
 *   unpure_gbv group unpure BV
 *   downline_count + rank
 *
 * DB-agnostic: the tree maths run in PHP over an in-memory map, so it behaves
 * identically on MySQL (prod) and SQLite (tests). Ordered so ranking — which
 * reads unpure values — runs last.
 */
class NetworkService
{
    protected ?array $rankCfg = null;

    /** Run the full chain in the legacy order (bonds → bv → gbv → unpure bv → unpure gbv → ranks). */
    public function recomputeAll(?Carbon $asOf = null): void
    {
        $was = $this->trigger;
        $this->trigger = 'recompute';
        try {
            $this->deactivateExpiredBonds($asOf);   // legacy bondallocation
            // ONE transaction, and every pass writes only the rows whose figure really changed
            // (2026-11-17). The passes used to blank the column for all members and refill it
            // one member at a time, so a run that was cut short (server time limit) left the
            // distributors it had not reached yet at ZERO BV / GBV / TBP BV, and everyone saw
            // zeros while it ran. Now a reader sees the old figures until the new ones are all
            // in place, and an interrupted run changes nothing.
            DB::transaction(function () {
                $this->recomputePersonalBv();
                $this->recomputeGroupBv();              // gbv + downline_count
                $this->recomputeUnpureBv();
                $this->recomputeUnpureGbv();
                $this->recomputeRanks();
            });
        } finally {
            $this->trigger = $was;
        }
    }

    /** What caused the rank evaluation now running — stamped on every rank_changes row (user 2026-11-04). */
    public string $trigger = 'billing';

    /**
     * Register a TBP-stage shift with the date (user 2026-11-04): one rank_changes row per
     * member whose rank id actually changed, up or down, with the ranking BV at that moment.
     *
     * @param  array<int, array{from: ?int, to: int, bv: float, gbv: float}>  $changes  member id => change
     */
    protected function logRankChanges(array $changes): void
    {
        if ($changes === []) {
            return;
        }
        $depth = Rank::pluck('depth', 'id')->all();
        $now = Carbon::now();
        $rows = [];
        foreach ($changes as $memberId => $c) {
            $fromDepth = (int) ($depth[$c['from']] ?? 0);
            $toDepth = (int) ($depth[$c['to']] ?? 0);
            $rows[] = [
                'member_id' => $memberId, 'from_rank_id' => $c['from'], 'to_rank_id' => $c['to'],
                'from_depth' => $fromDepth, 'to_depth' => $toDepth,
                'direction' => $toDepth >= $fromDepth ? 'up' : 'down',
                'unpure_bv' => round($c['bv'], 2), 'unpure_gbv' => round($c['gbv'], 2),
                'source' => $this->trigger, 'changed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('rank_changes')->insert($chunk);
        }
    }

    /**
     * Legacy bondallocation: a bond stays 'active' until it reaches its plan's validity
     * (level_com_duration, else validity_months) in whole months from bond_date; past that
     * it becomes 'closed' and stops counting toward BV. 'cancelled' bonds are left untouched.
     */
    public function deactivateExpiredBonds(?Carbon $asOf = null): void
    {
        $asOf = $asOf ?: Carbon::now();
        $plans = Plan::get()->keyBy('id');

        DB::table('bonds')
            ->whereIn('status', ['active', 'closed'])
            ->select('id', 'plan_id', 'bond_date', 'status')
            ->orderBy('id')
            ->chunk(2000, function ($bonds) use ($plans, $asOf) {
                $close = [];
                $open = [];
                foreach ($bonds as $b) {
                    $plan = $plans->get($b->plan_id);
                    $validity = (int) (($plan->level_com_duration ?? 0) ?: ($plan->validity_months ?? 0));
                    $age = $b->bond_date ? Carbon::parse($b->bond_date)->diffInMonths($asOf) : 0;
                    $expired = $validity > 0 && $age >= $validity;

                    if ($expired && $b->status !== 'closed') {
                        $close[] = $b->id;
                    } elseif (! $expired && $b->status !== 'active') {
                        $open[] = $b->id;
                    }
                }
                if ($close) {
                    DB::table('bonds')->whereIn('id', $close)->update(['status' => 'closed']);

                    // Bond-expiry notice (board 2026-08-11): tell each member their
                    // scheme's commission window has ended.
                    foreach (\App\Models\Bond::with('member', 'plan')->whereIn('id', $close)->get() as $bond) {
                        \App\Services\Push\Notifier::to($bond->member, 'contract',
                            'Scheme period completed — ' . ($bond->plan?->code ?? 'bond #' . $bond->id),
                            'Your scheme (invoice ' . $bond->invoice_no . ') has completed its term. Visit your branch to discuss settlement or a new plan.',
                            route: '/contracts/' . $bond->id,
                        );
                    }
                }
                if ($open) {
                    DB::table('bonds')->whereIn('id', $open)->update(['status' => 'active']);
                }
            });
    }

    /**
     * bv = Σ FULL bill of the member's ACTIVE bonds (legacy mybv / mygbv = Σ tbl_bond.epinvalue,
     * the grand total as billed) — NOT the bond share (bonds.value = bill × plan.allocation).
     * Same figure the instant billing path credits, so a recompute never drifts from it.
     */
    public function recomputePersonalBv(): void
    {
        $plans = Plan::get()->keyBy('id');

        $rows = DB::table('bonds')
            ->select('member_id', 'plan_id', 'value', 'epin_value')
            ->where('status', 'active')
            ->get();

        $totals = [];
        foreach ($rows as $r) {
            $plan = $plans->get($r->plan_id);
            $bill = $plan ? $plan->billValueFromBond((float) $r->value, (float) $r->epin_value) : (float) ($r->epin_value ?: $r->value);
            $totals[$r->member_id] = ($totals[$r->member_id] ?? 0) + $bill;
        }

        $this->writeMemberColumn('bv', $totals);
    }

    /**
     * Set members.$column to $fresh[id] (0 for a member not listed), touching ONLY the rows
     * whose stored figure differs - never a blanket reset. Returns how many rows changed.
     *
     * @param  array<int, float>  $fresh  member id => new figure
     */
    protected function writeMemberColumn(string $column, array $fresh): int
    {
        $changed = 0;
        foreach (DB::table('members')->pluck($column, 'id') as $id => $stored) {
            $new = round((float) ($fresh[$id] ?? 0), 2);
            if (abs($new - (float) $stored) >= 0.005) {
                DB::table('members')->where('id', $id)->update([$column => $new]);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * unpure_bv = Σ ranking BV of active bonds = FULL bill × rank_factor % (legacy R/A BV cron:
     * epinvalue × (100 − allocation) %, Area 10 %, 100 %-plans ×1, G10 Gold / PLUS1 excluded)
     * — same maths as the instant billing path.
     */
    public function recomputeUnpureBv(): void
    {
        $plans = Plan::get()->keyBy('id');

        $rows = DB::table('bonds')
            ->select('member_id', 'plan_id', 'value', 'epin_value', 'bond_date', 'created_at')
            ->where('status', 'active')
            ->get();

        $totals = [];
        foreach ($rows as $r) {
            $unpure = $plans->get($r->plan_id)?->unpureFromBondValue((float) $r->value, (float) $r->epin_value, $r->bond_date ?: $r->created_at) ?? 0.0;
            if ($unpure <= 0) {
                continue;
            }
            $totals[$r->member_id] = ($totals[$r->member_id] ?? 0) + $unpure;
        }

        $this->writeMemberColumn('unpure_bv', $totals);
    }

    public function recomputeGroupBv(): void
    {
        $this->rollUpSubtree('bv', 'gbv', withCount: true);
    }

    public function recomputeUnpureGbv(): void
    {
        $this->rollUpSubtree('unpure_bv', 'unpure_gbv');
    }

    /**
     * For every member, set $targetCol = Σ $sourceCol over its entire downline
     * subtree (excluding self). Optionally also set downline_count.
     */
    protected function rollUpSubtree(string $sourceCol, string $targetCol, bool $withCount = false): void
    {
        $members = DB::table('members')->select('id', 'upline_id', $sourceCol, $targetCol, 'downline_count')->get();

        $children = [];          // upline id => [child ids]
        $value = [];             // id => source value
        $stored = [];            // id => [target, downline_count] as they stand
        foreach ($members as $m) {
            if ($m->upline_id) {
                $children[(int) $m->upline_id][] = (int) $m->id;
            }
            $value[(int) $m->id] = (float) $m->{$sourceCol};
            $stored[(int) $m->id] = [(float) $m->{$targetCol}, (int) $m->downline_count];
        }

        // children before parents, without recursion (a long chain cannot exhaust the stack,
        // and an accidental upline loop cannot spin for ever)
        $order = [];
        $seen = [];
        foreach ($value as $id => $_) {
            if (isset($seen[$id])) {
                continue;
            }
            $stack = [[$id, false]];
            while ($stack) {
                [$node, $expanded] = array_pop($stack);
                if ($expanded) {
                    $order[] = $node;

                    continue;
                }
                if (isset($seen[$node])) {
                    continue;
                }
                $seen[$node] = true;
                $stack[] = [$node, true];
                foreach ($children[$node] ?? [] as $child) {
                    if (! isset($seen[$child])) {
                        $stack[] = [$child, false];
                    }
                }
            }
        }

        $sum = [];
        $count = [];
        foreach ($order as $id) {
            $s = 0.0;
            $c = 0;
            foreach ($children[$id] ?? [] as $child) {
                $s += ($value[$child] ?? 0.0) + ($sum[$child] ?? 0.0);
                $c += 1 + ($count[$child] ?? 0);
            }
            $sum[$id] = $s;
            $count[$id] = $c;
        }

        // write only what changed
        foreach ($stored as $id => [$wasSum, $wasCount]) {
            $update = [];
            $new = round($sum[$id] ?? 0.0, 2);
            if (abs($new - $wasSum) >= 0.005) {
                $update[$targetCol] = $new;
            }
            if ($withCount && ($count[$id] ?? 0) !== $wasCount) {
                $update['downline_count'] = $count[$id] ?? 0;
            }
            if ($update) {
                DB::table('members')->where('id', $id)->update($update);
            }
        }
    }

    /**
     * Legacy furnishlegrw ranking. Two gates:
     *  1) Entry (→ depth 1, Taluk): own unpure_bv ≥ entry AND ≥1 DIRECT downline with unpure_bv ≥ entry.
     *  2) Balanced legs: take the top-5 legs by (unpure_bv + unpure_gbv) and, for each higher tier,
     *     greedily match its tier_template thresholds to DISTINCT legs. Highest qualifying depth wins.
     * All thresholds live in the ranks table (entry = Taluk.target_bv; legs = tier_template).
     */
    public function recomputeRanks(): void
    {
        $ranks = Rank::where('is_active', true)->orderBy('depth')->get();
        $byDepth = $ranks->keyBy('depth');
        $memberRankId = $byDepth->get(0)?->id ?? $ranks->first()?->id;
        $entry = (float) ($byDepth->get(1)?->target_bv ?? 50000);
        $tiers = $ranks->filter(fn ($r) => $r->depth >= 2 && ! empty($r->tier_template))
            ->sortBy('depth')->values();

        // ranks BEFORE this run — so every shift (up or down) can be registered with the date
        $before = DB::table('members')->pluck('rank_id', 'id')->all();

        $all = DB::table('members')->select('id', 'upline_id', 'unpure_bv', 'unpure_gbv')->get();

        $legsByParent = [];      // parent id => [leg business values]
        $directQualified = [];   // parent id => count of direct downlines with unpure_bv >= entry
        $selfBv = [];
        foreach ($all as $m) {
            $selfBv[$m->id] = (float) $m->unpure_bv;
            if ($m->upline_id) {
                $legsByParent[$m->upline_id][] = (float) $m->unpure_bv + (float) $m->unpure_gbv;
                if ((float) $m->unpure_bv >= $entry) {
                    $directQualified[$m->upline_id] = ($directQualified[$m->upline_id] ?? 0) + 1;
                }
            }
        }

        $assign = [];   // rank_id => [member ids]
        foreach ($all as $m) {
            $depth = $this->computeDepth(
                $selfBv[$m->id],
                $legsByParent[$m->id] ?? [],
                $directQualified[$m->id] ?? 0
            );
            if ($depth > 0) {
                $rankId = $byDepth->get($depth)?->id ?? $memberRankId;
                if ($rankId !== $memberRankId) {
                    $assign[$rankId][] = $m->id;
                }
            }
        }

        $after = [];   // member id => new rank id (everyone not assigned holds the member rank)
        foreach ($assign as $rankId => $ids) {
            foreach ($ids as $id) {
                $after[$id] = (int) $rankId;
            }
        }

        // move ONLY the members whose stage changed - nobody is dropped to the entry stage
        // and re-raised while the run is in progress (2026-11-17)
        $move = [];   // new rank id => [member ids]
        foreach ($all as $m) {
            $to = $after[$m->id] ?? (int) $memberRankId;
            if (! isset($before[$m->id]) || (int) $before[$m->id] !== $to) {
                $move[$to][] = $m->id;
            }
        }
        foreach ($move as $rankId => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('members')->whereIn('id', $chunk)->update(['rank_id' => $rankId]);
            }
        }

        // register every shift with the date (user 2026-11-04)
        $changes = [];
        foreach ($all as $m) {
            $from = isset($before[$m->id]) ? (int) $before[$m->id] : null;
            $to = $after[$m->id] ?? (int) $memberRankId;
            if ($from !== $to) {
                $changes[$m->id] = ['from' => $from, 'to' => $to, 'bv' => (float) $m->unpure_bv, 'gbv' => (float) $m->unpure_gbv];
            }
        }
        $this->logRankChanges($changes);

        // Payroll mandate: anyone now holding a TBP stage becomes an employee.
        app(EmployeeService::class)->syncFromRanks();
    }

    /**
     * Re-evaluate ONE member's rank from current unpure values — the incremental path used
     * at billing. Same maths as the batch recomputeRanks, so the two never diverge.
     */
    public function evaluateRank(int $memberId): void
    {
        $cfg = $this->rankConfig();
        $m = DB::table('members')->select('id', 'unpure_bv')->find($memberId);
        if (! $m) {
            return;
        }

        $children = DB::table('members')->select('unpure_bv', 'unpure_gbv')
            ->where('upline_id', $memberId)->get();

        $directQualified = 0;
        $legs = [];
        foreach ($children as $c) {
            if ((float) $c->unpure_bv >= $cfg['entry']) {
                $directQualified++;
            }
            $legs[] = (float) $c->unpure_bv + (float) $c->unpure_gbv;
        }

        $depth = $this->computeDepth((float) $m->unpure_bv, $legs, $directQualified);
        $rankId = $cfg['byDepth']->get($depth)?->id ?? $cfg['memberRankId'];

        $oldRankId = (int) DB::table('members')->where('id', $memberId)->value('rank_id');
        $oldDepth = (int) (DB::table('ranks')->where('id', $oldRankId)->value('depth') ?? 0);

        DB::table('members')->where('id', $memberId)->update(['rank_id' => $rankId]);

        // register the shift with the date (user 2026-11-04) — up or down, billing or cancel
        if ((int) $rankId !== $oldRankId) {
            $gbv = (float) (DB::table('members')->where('id', $memberId)->value('unpure_gbv') ?? 0);
            $this->logRankChanges([$memberId => ['from' => $oldRankId ?: null, 'to' => (int) $rankId, 'bv' => (float) $m->unpure_bv, 'gbv' => $gbv]]);
        }

        // Payroll mandate: promotion onto a TBP stage auto-enrols the member as an employee.
        if ($depth >= 1) {
            app(EmployeeService::class)->autoEnroll($memberId);
        }

        // Promotion congratulation (board 2026-08-11) — only on the incremental
        // billing-time path so the nightly bulk recompute never mass-notifies.
        if ($depth > $oldDepth) {
            $rank = \App\Models\Rank::find($rankId);
            \App\Services\Push\Notifier::to(
                \App\Models\Member::find($memberId),
                'network',
                'Congratulations — you reached ' . (\App\Support\Translatable::pick($rank?->name) ?: 'a new TBP stage') . '!',
                'Your network qualified you for the next TBP stage. New earning levels'
                    . ($depth >= 1 ? ' and payroll enrolment' : '') . ' now apply.',
                route: '/profile',
            );
        }
    }

    /**
     * Pure rank depth: entry gate (self ≥ entry AND ≥1 direct downline ≥ entry → depth 1),
     * then the highest tier whose tier_template is satisfied by distinct top-5 legs.
     */
    public function computeDepth(float $selfUnpureBv, array $legValues, int $directQualified): int
    {
        $cfg = $this->rankConfig();
        if ($selfUnpureBv < $cfg['entry'] || $directQualified < 1) {
            return 0;
        }
        $depth = 1;
        rsort($legValues);
        $legs = array_slice($legValues, 0, 5);
        foreach ($cfg['tiers'] as $tier) {
            if ($this->qualifiesLegs($legs, $tier->tier_template)) {
                $depth = max($depth, (int) $tier->depth);
            }
        }

        return $depth;
    }

    /** Rank thresholds, memoised per instance (entry gate + leg tiers + depth→id map). */
    protected function rankConfig(): array
    {
        if ($this->rankCfg !== null) {
            return $this->rankCfg;
        }
        $ranks = Rank::where('is_active', true)->orderBy('depth')->get();
        $byDepth = $ranks->keyBy('depth');

        return $this->rankCfg = [
            'byDepth' => $byDepth,
            'memberRankId' => $byDepth->get(0)?->id ?? $ranks->first()?->id,
            'entry' => (float) ($byDepth->get(1)?->target_bv ?? 50000),
            'tiers' => $ranks->filter(fn ($r) => $r->depth >= 2 && ! empty($r->tier_template))->sortBy('depth')->values(),
        ];
    }

    /**
     * "My Status" coaching line (board 2026-08-12 app item 4, legacy parity):
     * where the member stands, the NEXT TBP stage, and how much more business —
     * "arrange ₹X more to reach District Admin". Uses the exact same maths as
     * the promotion engine so the coaching never disagrees with the promotion.
     *
     * `required_bv` / `progress_pct` (board 2026-12-04): how much the next stage asks in all and
     * how far the member is — the "next stage is near" reminder reads them.
     *
     * @return ?array{current: string, next: string, next_depth: int, needed_bv: float, required_bv: float, progress_pct: int, requirements: string[]}
     */
    public function nextStage(Member $member): ?array
    {
        $cfg = $this->rankConfig();

        $self = (float) (DB::table('members')->where('id', $member->id)->value('unpure_bv') ?? 0);
        $children = DB::table('members')->select('unpure_bv', 'unpure_gbv')
            ->where('upline_id', $member->id)->get();

        $legs = [];
        $directQualified = 0;
        $bestDirectBv = 0.0;
        foreach ($children as $c) {
            $bv = (float) $c->unpure_bv;
            if ($bv >= $cfg['entry']) {
                $directQualified++;
            }
            $bestDirectBv = max($bestDirectBv, $bv);
            $legs[] = $bv + (float) $c->unpure_gbv;
        }

        $depth = $this->computeDepth($self, $legs, $directQualified);
        $current = $cfg['byDepth']->get($depth);
        $next = $cfg['byDepth']->get($depth + 1);
        if (! $next) {
            return null;   // already at the top stage
        }

        $requirements = [];
        $neededBv = 0.0;
        $requiredBv = 0.0;

        if ($depth === 0) {
            $requiredBv = 2 * $cfg['entry'];   // own business + one direct at the entry BV
            // Entry gate: own ₹entry BV + one direct who also holds ₹entry BV.
            $ownGap = max(0.0, $cfg['entry'] - $self);
            if ($ownGap > 0) {
                $requirements[] = 'Own business: ₹' . \App\Support\Money::group($ownGap, 0) . ' more (of ₹' . \App\Support\Money::group($cfg['entry'], 0) . ')';
            }
            if ($directQualified < 1) {
                $directGap = max(0.0, $cfg['entry'] - $bestDirectBv);
                $requirements[] = 'One direct distributor at ₹' . \App\Support\Money::group($cfg['entry'], 0)
                    . ' BV — closest needs ₹' . \App\Support\Money::group($directGap, 0) . ' more';
                $neededBv += $directGap;
            }
            $neededBv += $ownGap;
        } else {
            // Balanced legs: greedy-match the next template to the top-5 legs (both
            // sorted desc); the shortfall is the sum of every unmet remainder.
            rsort($legs);
            $legs = array_slice($legs, 0, 5);
            $template = collect($next->tier_template ?? [])
                ->map(fn ($t) => (float) $t)->filter(fn ($t) => $t > 0)
                ->sortDesc()->values();

            foreach ($template as $i => $req) {
                $requiredBv += $req;
                $legVal = $legs[$i] ?? 0.0;
                if ($legVal < $req) {
                    $gap = $req - $legVal;
                    $neededBv += $gap;
                    $requirements[] = 'Leg ' . ($i + 1) . ': ₹' . \App\Support\Money::group($gap, 0)
                        . ' more (needs ₹' . \App\Support\Money::group($req, 0) . ')';
                }
            }
        }

        return [
            'current' => \App\Support\Translatable::pick($current?->name) ?: 'Distributor',
            'next' => \App\Support\Translatable::pick($next->name) ?: ('Stage ' . ($depth + 1)),
            'next_depth' => $depth + 1,
            'needed_bv' => round($neededBv, 2),
            'required_bv' => round($requiredBv, 2),
            'progress_pct' => $requiredBv > 0 ? (int) max(0, min(100, floor(($requiredBv - $neededBv) / $requiredBv * 100))) : 0,
            'requirements' => $requirements,
        ];
    }

    /**
     * Greedy balanced-leg test: each positive threshold in the template must be met by a
     * DISTINCT leg (one big leg cannot satisfy two requirements). Legs are pre-sorted desc.
     */
    protected function qualifiesLegs(array $legs, ?array $template): bool
    {
        if (empty($template)) {
            return false;
        }
        $used = [];
        foreach ($template as $req) {
            $req = (float) $req;
            if ($req <= 0) {
                continue;
            }
            $found = false;
            foreach ($legs as $i => $val) {
                if (! in_array($i, $used, true) && $val >= $req) {
                    $used[] = $i;
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }
}
