<?php

namespace App\Console\Commands;

use App\Models\Bond;
use App\Models\MemberContract;
use App\Services\Push\Notifier;
use App\Services\Rd\GoldSavingRules;
use App\Services\RdCollectionService;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Board 2026-12-02 — reminders the system already has the dates for:
 *
 *   · a contract that matures in 7 days / tomorrow;
 *   · a Gold Saving instalment that falls due in 3 days / today.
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

    public const DUE_DAYS = [3, 0];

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

        // Gold Saving: instalment n falls n − 1 months after the bond date.
        foreach (self::DUE_DAYS as $days) {
            $target = $today->copy()->addDays($days);
            Bond::query()->where('status', 'active')
                ->whereHas('plan', fn ($q) => $q->where('validity_months', '>', 0))
                ->where(fn ($q) => $target->isSameDay($target->copy()->endOfMonth())
                    ? $q->whereDay('bond_date', '>=', $target->day)      // 31st-of-the-month bonds fall on a shorter month's last day
                    : $q->whereDay('bond_date', $target->day))
                ->whereDate('bond_date', '<', $target->toDateString())
                ->with(['member', 'plan'])
                ->chunkById(300, function ($bonds) use ($days, $target, $dry, &$sent) {
                    foreach ($bonds as $bond) {
                        if (! $bond->member || ! $bond->plan || GoldSavingRules::variant($bond->plan) === null) {
                            continue;
                        }
                        $next = RdCollectionService::nextDueNumber($bond);
                        if ($next > (int) $bond->plan->validity_months) {
                            continue;   // every instalment is paid
                        }
                        $dueOn = Carbon::parse($bond->bond_date)->addMonthsNoOverflow($next - 1);
                        if (! $dueOn->isSameDay($target) || ! $this->once("gs-due:{$bond->id}:{$next}:{$days}", $bond->member_id, $dry)) {
                            continue;
                        }
                        $sent['instalment']++;
                        if (! $dry) {
                            $amount = (float) $bond->value;
                            Notifier::to($bond->member, 'rd',
                                $days === 0 ? 'Gold Saving instalment due today' : 'Gold Saving instalment due in ' . $days . ' days',
                                'Instalment ' . $next . ' of ' . (int) $bond->plan->validity_months . ' on ' . ($bond->invoice_no ?: 'your Gold Saving')
                                    . ($amount > 0 ? ' (₹' . Money::group($amount) . ')' : '') . ' is due on ' . $dueOn->format('d M Y')
                                    . '. Pay it at your branch.',
                                route: '/business/bonds');
                        }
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
