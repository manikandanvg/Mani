<?php

namespace App\Console\Commands;

use App\Models\Bond;
use App\Models\CommissionLedger;
use App\Models\Member;
use App\Models\ResellerCommission;
use App\Services\CommissionService;
use App\Services\Push\Notifier;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Board 2026-12-04 — "EP fall down": a distributor who has used 90 % or more of today's Earning
 * Potential (EP = the value of their active contracts; whatever they earn above it in a day is
 * not credited) is told while there is still a little left. Same rule as
 * CommissionService::earningPotential. Once a day each (reminder_log); only the distributors
 * who earned something today are looked at, so it is cheap to run through the day.
 *
 *   php artisan notify:ep-near            # send
 *   php artisan notify:ep-near --dry-run  # count only
 */
class NotifyEpNear extends Command
{
    protected $signature = 'notify:ep-near {--dry-run : Count only, send nothing}';

    protected $description = 'Tell distributors who have used 90 % or more of today\'s earning potential';

    public const NEAR_PCT = 90;

    public function handle(CommissionService $commission): int
    {
        $dry = (bool) $this->option('dry-run');
        $today = now()->toDateString();
        $sent = 0;

        // who earned anything today (ledger + reseller margins)
        $ids = CommissionLedger::whereDate('earned_on', '>=', $today)->distinct()->pluck('member_id')
            ->merge(ResellerCommission::whereDate('bill_date', '>=', $today)->whereNotNull('reference_member_id')->distinct()->pluck('reference_member_id'))
            ->merge(Member::whereIn('member_code', ResellerCommission::whereDate('bill_date', '>=', $today)->whereNotNull('mapped_uid')->distinct()->pluck('mapped_uid'))->pluck('id'))
            ->filter()->unique()->values();

        foreach ($ids->chunk(300) as $chunk) {
            foreach (Member::whereIn('id', $chunk)->where('status', 'active')->get() as $member) {
                $limit = (float) Bond::where('member_id', $member->id)->where('status', 'active')->epBearing()->sum('value');
                if ($limit <= 0) {
                    continue;   // no contract that gives EP: there is nothing to "use up"
                }
                $left = $commission->earningPotential($member, $today);
                $usedPct = (int) floor(($limit - $left) / $limit * 100);
                if ($usedPct < self::NEAR_PCT) {
                    continue;
                }
                $key = 'ep-near:' . $member->id . ':' . $today;
                if ($dry) {
                    $sent += DB::table('reminder_log')->where('key', $key)->exists() ? 0 : 1;

                    continue;
                }
                if (DB::table('reminder_log')->insertOrIgnore(['key' => $key, 'member_id' => $member->id, 'sent_at' => now()]) < 1) {
                    continue;
                }
                Notifier::to($member, 'commission',
                    $left <= 0 ? 'Your earning potential is used up for today' : 'Your earning potential is almost used up',
                    'You have used ' . min(100, $usedPct) . ' % of today\'s earning potential of ₹' . Money::group($limit, 0) . '. '
                        . ($left <= 0 ? 'Nothing more can be credited today.' : 'Only ₹' . Money::group($left, 0) . ' more can be credited today.')
                        . ' A new contract raises your earning potential.',
                    route: '/business/status');
                $sent++;
            }
        }
        $this->info(($dry ? 'Would send' : 'Sent') . ' — earning potential 90 % used: ' . $sent);

        return self::SUCCESS;
    }
}
