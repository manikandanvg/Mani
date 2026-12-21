<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;

/**
 * Dealership ladder (board 2026-08-26). A dealership plan's `hid` decides the branch
 * level a dealer operates at; buying a higher plan upgrades the branch, never downgrades
 * it (HQ keeps the manual override on the Branch form). Also audits existing branches
 * against the per-level "buys from" allow-list so HQ can re-point broken pairs.
 */
class DealershipService
{
    /** Branch level a plan confers, by its hid — null for non-dealership plans. */
    public function levelForPlan(?Plan $plan): ?string
    {
        return $plan ? Branch::levelForHid($plan->hid) : null;
    }

    /**
     * After a plan is billed: if the member already runs a branch (dealer login mapped by
     * member_code, or members.branch_id) and the plan sits HIGHER on the ladder than the
     * branch's current level, promote the branch. Returns the new level or null.
     */
    public function applyPlanLevel(Member $member, ?Plan $plan): ?string
    {
        $level = $this->levelForPlan($plan);
        if (! $level) {
            return null;
        }
        // User 2026-12-21: only the branch the member RUNS (their dealer login). members.branch_id
        // is where a customer was billed — a customer's bill never changes that branch's level.
        $branch = $this->branchOf($member, false);
        if (! $branch || $branch->level === 'hq') {
            return null;
        }
        if ($branch->level !== null && Branch::levelIndex($level) >= Branch::levelIndex($branch->level)) {
            return null;   // same or lower plan — never auto-downgrade
        }
        $branch->update(['level' => $level]);

        return $level;
    }

    /** Board 2026-12-05: a dealer tops up from this share of the minimum of their current dealer scheme. */
    public const TOP_UP_PCT = 20;

    /**
     * Dealer top-up (board 2026-12-05). An EXISTING dealer may bill their current dealer scheme
     * again from 20 % of its minimum: an ordinary bill with its own contract, which raises the
     * dealer's BV and so the branch's order limit. Any number of times; billed by Head Office or
     * by the dealer. Returns the scheme the member may top up — null when they are not a dealer.
     *
     * "Current dealer scheme" = the dealership plan of the level their branch stands at; when no
     * active plan sits at that level, the dealership plan of their latest contract.
     */
    public function topUpPlan(?Member $member): ?Plan
    {
        if (! $member) {
            return null;
        }
        // a dealer RUNS a branch: only a member with a branch login counts (not members.branch_id,
        // which every member billed at a branch carries)
        $branchId = User::where('member_code', $member->member_code)->whereNotNull('branch_id')
            ->orderByRaw("status = 'active' desc")->value('branch_id');
        $branch = $branchId ? Branch::find($branchId) : null;
        if ($branch && (! $branch->is_active || $branch->level === 'hq')) {
            $branch = null;
        }
        $plans = Plan::where('is_active', true)->whereNotNull('hid')->orderBy('hid')->get();
        // A dealer whose branch is not opened yet (it opens when the QR is redeemed) is known by
        // the dealer contract they hold (user 2026-12-05: BALA-TEST LJW24796).
        $plan = $branch ? $plans->first(fn (Plan $p) => $branch->level !== null && Branch::levelForHid($p->hid) === $branch->level) : null;
        if (! $plan) {
            $latest = \App\Models\Bond::where('member_id', $member->id)->whereIn('plan_id', $plans->pluck('id'))
                ->where('status', 'active')   // a cancelled or closed dealer contract no longer makes a dealer
                ->orderByDesc('bond_date')->orderByDesc('id')->value('plan_id');
            $plan = $latest ? $plans->firstWhere('id', $latest) : null;
        }

        return $plan;
    }

    /** The least a dealer top-up of this scheme may be billed for (INR base). */
    public static function topUpMinimum(Plan $plan): float
    {
        return round((float) $plan->min_value * self::TOP_UP_PCT / 100, 2);
    }

    /**
     * Is this bill a dealer top-up — the dealer's own current scheme, below its minimum but at
     * least 20 % of it? $grandBase = the bill's grand total in INR base.
     */
    public function isTopUp(?Member $member, Plan $plan, float $grandBase): bool
    {
        return $plan->hid !== null && $grandBase + 0.004 < (float) $plan->min_value
            && $grandBase + 0.004 >= self::topUpMinimum($plan)
            && $this->topUpPlan($member)?->id === $plan->id;
    }

    /** The branch a member operates (their dealer login's branch, else members.branch_id). */
    public function branchOf(Member $member, bool $orBilledAt = true): ?Branch
    {
        $userBranch = User::where('member_code', $member->member_code)->whereNotNull('branch_id')->value('branch_id');
        $id = $userBranch ?: ($orBilledAt ? $member->branch_id : null);

        return $id ? Branch::find($id) : null;
    }

    /**
     * Branches whose current source is not in their level's allow-list (legacy pairs such
     * as reseller ← wholesaler, or a Retailer sourced from a District), plus branches or
     * sources with no level set at all. HQ re-points / levels these on the Branch form;
     * nothing is blocked automatically.
     *
     * @return array<int, array{branch:Branch, source:?Branch, allowed:array, reason:string}>
     */
    public function auditSources(): array
    {
        $out = [];
        Branch::with('sourceBranch')->whereNotNull('source_branch_id')->orderBy('name')->get()
            ->each(function (Branch $b) use (&$out) {
                $src = $b->sourceBranch;
                if (! $src) {
                    return;
                }
                $allowed = Branch::allowedSourceLevels($b->level);
                $reason = match (true) {
                    $b->level === null => 'branch has no dealership level',
                    $src->level === null => 'source branch has no dealership level',
                    ! in_array($src->level, $allowed, true) => 'source level not allowed for this level',
                    default => null,
                };
                if ($reason !== null) {
                    $out[] = ['branch' => $b, 'source' => $src, 'allowed' => $allowed, 'reason' => $reason];
                }
            });

        return $out;
    }
}
