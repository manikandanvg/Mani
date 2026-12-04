<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Single cron entry point for the live server (board 2026-08-11) — attach ONE cron
 * line to this and everything runs: BV/GBV/rank recompute, GAP + CBC issuance
 * (month-idempotent: they only ever install once per calendar month, so a daily —
 * or hourly — cron can never double-pay), contract settlements, and FX rates.
 *
 *   0 3 * * *  cd /path/to/app && php artisan cron:run >> storage/logs/cron.log 2>&1
 *
 * Preferred over `schedule:run` on shared hosting where per-minute crons are not
 * available; on a VPS the standard Laravel scheduler works too and runs the same jobs.
 */
class CronTick extends Command
{
    protected $signature = 'cron:run';

    protected $description = 'Daily cron tick: recompute network, issue GAP/CBC (month-safe), settle contracts, fetch FX rates';

    public function handle(): int
    {
        $this->info('cron:run started ' . now()->toDateTimeString());

        $this->call('engine:run');          // recompute + settlement (GAP/CBC retired from this chain)
        if (now()->day === 1) {
            // Monthly cut-off for the month that just ended → PENDING rows on Payout Runs
            // (bond-per-month idempotent, so the scheduler + this tick cannot double-issue).
            try {
                $this->call('payout:cutoff', ['--quiet-log' => true]);
            } catch (\Throwable $e) {
                $this->warn('payout:cutoff failed: ' . $e->getMessage());
            }
        }

        try {
            $this->call('rates:fetch');     // FX only; metal rates stay manual
        } catch (\Throwable $e) {
            // Never let a rate-provider outage fail the whole tick.
            $this->warn('rates:fetch failed: ' . $e->getMessage());
        }

        // Board 2026-12-02/03: the jobs added to the every-minute scheduler run here too, so a
        // server on this once-a-day cron misses none of them. Each is safe to run again.
        foreach ([
            ['memo:send', []],                                                   // memos waiting to go out
            ['notify:contract-reminders', []],                                   // maturity + Gold Saving instalments
            ['digi:autopay-remind', []],                                         // AutoPay approvals not completed
            ['digi:autopay-raise', []],                                          // today's Daily AutoPay debits
            ['attendance:auto-close', ['--date' => now()->subDay()->toDateString()]],   // yesterday's open check-ins
            ['branches:geocode', ['--limit' => 300]],                            // store-locator pins from pincodes
            ['testimonials:import-play-reviews', []],                            // Play Store reviews
        ] as [$command, $arguments]) {
            try {
                $this->call($command, $arguments);
            } catch (\Throwable $e) {
                $this->warn($command . ' failed: ' . $e->getMessage());
            }
        }
        \Illuminate\Support\Facades\Cache::forever('cron:last-run', now()->toIso8601String());

        $this->birthdayGreetings();
        $this->call('notify:meeting-reminders');   // fallback sweep for hosts with daily-only cron

        if (now()->day === 1) {
            $this->monthlyCutoffNotices();
        }

        // Safety net: drain anything a package queued (QUEUE_CONNECTION=database with
        // no worker) so no notification/job can strand in the jobs table.
        try {
            $this->call('queue:work', ['--stop-when-empty' => true, '--max-time' => 60]);
        } catch (\Throwable $e) {
            $this->warn('queue drain failed: ' . $e->getMessage());
        }

        $this->info('cron:run finished ' . now()->toDateTimeString());

        return self::SUCCESS;
    }

    // Gold Saving instalment reminders moved to notify:contract-reminders (2026-12-04) so both
    // the every-minute scheduler and this daily tick send them, once each.

    /** Birthday greetings — a jeweller never forgets a birthday (board 2026-08-11). */
    protected function birthdayGreetings(): void
    {
        $sent = 0;
        \App\Models\Member::where('status', 'active')
            ->whereNotNull('dob')
            ->whereMonth('dob', now()->month)
            ->whereDay('dob', now()->day)
            ->chunkById(200, function ($members) use (&$sent) {
                foreach ($members as $member) {
                    \App\Services\Push\Notifier::to($member, 'news',
                        'Happy birthday, ' . ($member->name ?: 'from Lord Jeweller') . '! 🎉',
                        'The whole Lord Jeweller family wishes you a golden year ahead. Visit your branch for a special birthday welcome.',
                    );
                    $sent++;
                }
            });
        $this->line("  birthday greetings: {$sent}");
    }

    /** Monthly cutoff notice (board 2026-08-11): tell earners their month has been processed. */
    protected function monthlyCutoffNotices(): void
    {
        $memberIds = \App\Models\CommissionLedger::whereYear('earned_on', now()->year)
            ->whereMonth('earned_on', now()->month)
            ->distinct()->pluck('member_id')
            ->merge(\App\Models\CbcEntry::whereYear('cbc_date', now()->year)
                ->whereMonth('cbc_date', now()->month)->distinct()->pluck('member_id'))
            ->unique();

        $sent = 0;
        foreach (\App\Models\Member::whereIn('id', $memberIds)->get() as $member) {
            \App\Services\Push\Notifier::to($member, 'commission',
                'Monthly cutoff processed',
                'Your ' . now()->format('F Y') . ' commission installments have been generated and are pending approval. Check Earnings for details.',
                route: '/earnings',
            );
            $sent++;
        }
        $this->line("  monthly cutoff notices: {$sent}");
    }
}
