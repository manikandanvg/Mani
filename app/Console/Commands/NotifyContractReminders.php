<?php

namespace App\Console\Commands;

use App\Models\Bond;
use App\Models\MemberContract;
use App\Services\Push\Notifier;
use App\Services\RdCollectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Board 2026-12-02 — reminders the system already has the dates for:
 *
 *   · a contract that matures in 7 days / tomorrow;
 *   · a Gold Saving instalment (due on the 10th): 10 days ahead, on the day, 3 days after a miss.
 *
 * Push + inbox to the distributor. Each reminder is sent once (reminder_log).
 *
 *   php artisan notify:contract-reminders            # send
 *   php artisan notify:contract-reminders --dry-run  # count only
 */
class NotifyContractReminders extends Command
{
    protected $signature = 'notify:contract-reminders {--dry-run : Count what would be sent, send nothing}';

    protected $description = 'Remind distributors of contracts about to mature and Gold Saving instalments falling due';

    public const MATURITY_DAYS = [7, 1];

    public function handle(): int
    {
        $today = Carbon::today();
        $dry = (bool) $this->option('dry-run');
        $sent = ['maturity' => 0, 'instalment' => 0];

        foreach (self::MATURITY_DAYS as $days) {
            MemberContract::where('status', 'active')->whereNotNull('member_id')
                ->whereDate('end_date', $today->copy()->addDays($days)->toDateString())
                ->with(['member', 'plan'])
                ->chunkById(500, function ($contracts) use ($days, $dry, &$sent) {
                    foreach ($contracts as $c) {
                        if (! $c->member || ! $this->once("maturity:{$c->id}:{$days}", $c->member_id, $dry)) {
                            continue;
                        }
                        $sent['maturity']++;
                        if (! $dry) {
                            Notifier::to($c->member, 'contract',
                                $days === 1 ? 'Your contract matures tomorrow' : 'Your contract matures in ' . $days . ' days',
                                'Contract ' . $c->contract_no . ' (' . ($c->plan?->code ?? 'scheme') . ') ends on ' . $c->end_date->format('d M Y')
                                    . '. Visit your branch for the settlement.',
                                route: '/business/bonds');
                        }
                    }
                });
        }

        // Gold Saving instalments. The contract chart puts renewals on the 10TH of each month
        // (board 2026-08-11); the next unpaid month = dues covered + 2 (month 1 was the joining
        // payment). Told 10 days ahead, on the day, and 3 days after a missed one. These used to
        // live in cron:run only, so a server on the every-minute scheduler never sent them.
        foreach ([10 => 'ahead', 0 => 'today', -3 => 'missed'] as $days => $kind) {
            $target = $today->copy()->addDays($days);
            if ($target->day !== 10) {
                continue;   // a due date is always a 10th: nothing to look up on other days
            }
            Bond::query()->where('status', 'active')
                ->whereHas('plan', fn ($q) => $q->where('type', 'rd'))
                ->with(['member', 'plan'])
                ->chunkById(300, function ($bonds) use ($days, $kind, $target, $dry, &$sent) {
                    foreach ($bonds as $bond) {
                        if (! $bond->member || ! $bond->plan || ! $bond->bond_date) {
                            continue;
                        }
                        $validity = (int) ($bond->plan->validity_months ?: 11);
                        $next = RdCollectionService::duesCovered($bond) + 2;
                        if ($next > $validity) {
                            continue;   // every instalment is paid
                        }
                        $dueOn = Carbon::parse($bond->bond_date)->addMonthsNoOverflow($next - 1)->startOfMonth()->day(10);
                        if (! $dueOn->isSameDay($target) || ! $this->once("gs-due:{$bond->id}:{$next}:{$kind}", $bond->member_id, $dry)) {
                            continue;
                        }
                        $sent['instalment']++;
                        if ($dry) {
                            continue;
                        }
                        $code = $bond->plan->code ?? 'Gold Saving';
                        [$title, $body] = match ($kind) {
                            'ahead' => ['Gold Saving renewal due on ' . $dueOn->format('d M Y'),
                                'Your ' . $code . ' instalment (due #' . $next . ') is due in 10 days. Pay at your branch to keep your gold growing.'],
                            'today' => ['Gold Saving instalment due today',
                                'Instalment ' . $next . ' of ' . $validity . ' of your ' . $code . ' is due today. Pay it at your branch.'],
                            default => ['Gold Saving instalment missed — due was ' . $dueOn->format('d M Y'),
                                'We haven\'t received due #' . $next . ' of your ' . $code . '. Pay at your branch to keep your benefits on track.'],
                        };
                        Notifier::to($bond->member, 'rd', $title, $body, route: '/business/bonds');
                    }
                });
        }

        $this->info(($dry ? 'Would send' : 'Sent') . " — maturity: {$sent['maturity']} · Gold Saving instalment: {$sent['instalment']}");

        return self::SUCCESS;
    }

    /** True the first time a reminder key is seen; a dry run only looks. */
    protected function once(string $key, int $memberId, bool $dry): bool
    {
        if ($dry) {
            return ! DB::table('reminder_log')->where('key', $key)->exists();
        }

        return DB::table('reminder_log')->insertOrIgnore(['key' => $key, 'member_id' => $memberId, 'sent_at' => now()]) > 0;
    }
}
