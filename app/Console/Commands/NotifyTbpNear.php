<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Services\NetworkService;
use App\Services\Push\Notifier;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Board 2026-12-04 — "your next TBP stage is near": a distributor who has completed 80 % or more
 * of what the next stage asks is told how little is left. Same maths as My Status and the
 * promotion engine (NetworkService::nextStage). Once a calendar month per stage (reminder_log),
 * so somebody who stays close is nudged again next month, never daily.
 *
 *   php artisan notify:tbp-near            # send
 *   php artisan notify:tbp-near --dry-run  # count only
 */
class NotifyTbpNear extends Command
{
    protected $signature = 'notify:tbp-near {--dry-run : Count only, send nothing}';

    protected $description = 'Tell distributors who are 80 % or more of the way to their next TBP stage';

    public const NEAR_PCT = 80;

    public function handle(NetworkService $network): int
    {
        $dry = (bool) $this->option('dry-run');
        $sent = 0;

        // only somebody with business of their own or a team can be anywhere near a stage
        Member::where('status', 'active')->whereRaw('(unpure_bv + unpure_gbv) > 0')
            ->chunkById(300, function ($members) use ($network, $dry, &$sent) {
                foreach ($members as $member) {
                    $stage = $network->nextStage($member);
                    if (! $stage || $stage['progress_pct'] < self::NEAR_PCT || $stage['needed_bv'] <= 0) {
                        continue;
                    }
                    $key = 'tbp-near:' . $member->id . ':' . $stage['next_depth'] . ':' . now()->format('Y-m');
                    if ($dry) {
                        $sent += DB::table('reminder_log')->where('key', $key)->exists() ? 0 : 1;

                        continue;
                    }
                    if (DB::table('reminder_log')->insertOrIgnore(['key' => $key, 'member_id' => $member->id, 'sent_at' => now()]) < 1) {
                        continue;
                    }
                    Notifier::to($member, 'news',
                        'You are close to ' . $stage['next'],
                        'You have completed ' . $stage['progress_pct'] . ' % of the way to ' . $stage['next'] . '. Only ₹'
                            . Money::group($stage['needed_bv'], 0) . ' more business to go — open My Status to see what is left.',
                        route: '/business/status');
                    $sent++;
                }
            });
        $this->info(($dry ? 'Would send' : 'Sent') . ' — next TBP stage near: ' . $sent);

        return self::SUCCESS;
    }
}
