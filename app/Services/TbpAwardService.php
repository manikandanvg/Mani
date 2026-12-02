<?php

namespace App\Services;

use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\Rank;
use App\Models\TbpAward;
use App\Services\Push\Notifier;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Give Award" on Ranked Distributor (board 2026-12-02). Head Office settles the award of each
 * TBP stage a distributor has reached: ticked "already given" it is only recorded; otherwise
 * the amount goes to the distributor's cash wallet, with a push + inbox line.
 */
class TbpAwardService
{
    /** The stages this distributor has reached (lowest first), each with its award row if settled. */
    public static function stages(Member $member): Collection
    {
        $depth = (int) ($member->rank?->depth ?? 0);
        if ($depth < 1) {
            return collect();
        }
        $given = $member->tbpAwards->keyBy('rank_id');
        if (app()->runningUnitTests()) {
            self::$ranks = null;   // each test seeds its own ranks
        }
        self::$ranks ??= Rank::where('depth', '>=', 1)->orderBy('depth')->get();

        return self::$ranks->where('depth', '<=', $depth)->values()
            ->map(fn (Rank $r) => ['rank' => $r, 'award' => $given[$r->id] ?? null]);
    }

    protected static ?Collection $ranks = null;

    /** Stages still waiting for their award. */
    public static function pending(Member $member): Collection
    {
        return self::stages($member)->filter(fn ($s) => $s['award'] === null)->values();
    }

    /**
     * @param  array<int, array{amount?: mixed, already_given?: mixed}>  $rows  rank id => what the admin entered
     * @return array{credited: float, recorded: int}
     */
    public function give(Member $member, array $rows, ?string $note, ?int $userId, ?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $pending = self::pending($member)->keyBy(fn ($s) => $s['rank']->id);
        $credited = 0.0;
        $recorded = 0;
        $paid = [];

        DB::transaction(function () use ($member, $rows, $note, $userId, $today, $pending, &$credited, &$recorded, &$paid) {
            foreach ($rows as $rankId => $row) {
                $stage = $pending[(int) $rankId] ?? null;
                if (! $stage) {
                    continue;
                }
                $already = (bool) ($row['already_given'] ?? false);
                $amount = round((float) ($row['amount'] ?? 0), 2);
                abort_if($amount < 0, 422, 'The award amount cannot be negative.');
                abort_if(! $already && $amount <= 0, 422, 'Enter the award amount for ' . self::label($stage['rank']) . ', or tick "Already given".');
                abort_if(TbpAward::where('member_id', $member->id)->where('rank_id', $rankId)->lockForUpdate()->exists(), 422,
                    'The award for ' . self::label($stage['rank']) . ' was already settled.');

                TbpAward::create([
                    'member_id' => $member->id,
                    'rank_id' => (int) $rankId,
                    'amount' => $amount,
                    'already_given' => $already,
                    'given_on' => $today->toDateString(),
                    'note' => $note ?: null,
                    'created_by' => $userId,
                ]);
                $recorded++;

                if (! $already) {
                    $wallet = MemberWallet::firstOrCreate(['member_id' => $member->id]);
                    $wallet->increment('cash_balance', $amount);
                    $wallet->increment('earning_total', $amount);
                    $credited += $amount;
                    $paid[] = [$stage['rank'], $amount];
                }
            }
        });

        foreach ($paid as [$rank, $amount]) {
            Notifier::to(
                $member,
                'wallet',
                'TBP award — ₹' . Money::group($amount) . ' credited',
                'Your ' . self::label($rank) . ' award of ₹' . Money::group($amount) . ' was added to your cash wallet. See My Incentives → TBP Award.',
                route: '/business/earnings',
            );
        }

        return ['credited' => round($credited, 2), 'recorded' => $recorded];
    }

    public static function label(Rank $rank): string
    {
        return \App\Filament\Resources\RankChangeResource::rankLabel($rank);
    }

    public static function title(Rank $rank): ?string
    {
        return \App\Support\Translatable::pick($rank->reward_title);
    }
}
