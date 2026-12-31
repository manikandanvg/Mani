<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Heartbeat (board 2026-12-04): proof that the server's cron really calls `schedule:run` every
// minute. Shown on admin → L-BOX → Daily AutoPay; a stale time means the timed jobs are not running.
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever('scheduler:last-run', now()->toIso8601String()))
    ->everyMinute()->name('scheduler-heartbeat');

// Memos (board 2026-12-04): a memo to thousands of phones is sent here, in the background, a
// minute's worth at a time; it carries on from where it stopped.
Schedule::command('memo:send --max-time=50')->everyMinute()->withoutOverlapping();

// Nightly MLM engine (replaces the legacy URL/CLI cron chain; not web-reachable).
Schedule::command('engine:run --only=recompute')->dailyAt('02:00')->withoutOverlapping();
// Monthly cut-off (board 2026-10-31, legacy Ascript parity): the bond's stored GAP level
// amounts + the CBC coupons due, written as PENDING rows under Commissions → Payout Runs for
// the month that just ended (default cut-off = last day of the previous month). HQ reviews and
// approves on that screen — nothing reaches a wallet here. Bond-per-month idempotent, so the
// "Generate cut-off" button or a console re-run can never double-issue. The old
// `engine:run --only=gap|cbc` steps are RETIRED from the schedule (they priced GAP from plan %
// and minted CBC rows, which would clash with the legacy coupon schedule carried over).
Schedule::command('payout:cutoff --quiet-log')->monthlyOn(1, '03:00')->withoutOverlapping();
Schedule::command('engine:run --only=settlement')->dailyAt('04:00')->withoutOverlapping();
// Daily automatic payout (user 2026-12-31): Sales Incentive, Bill Margin, Bill Renewal Margin,
// Gold and Silver margin earned up to yesterday (from 1 Jan 2027) reach the wallets with no
// admin approval. Earlier un-approved entries stay on the Commission Approval page.
Schedule::command('commission:daily-payout')->dailyAt('01:00')->withoutOverlapping();

// Monthly Tasks engine (board 2026-08-29). Order on the 1st matters: LOCK last month's
// scores (02:40) BEFORE gap (03:00) reads them; then ROLL the new month (02:50).
Schedule::command('tasks:run --only=lock')->monthlyOn(1, '02:40')->withoutOverlapping();
Schedule::command('tasks:run --only=roll')->monthlyOn(1, '02:50')->withoutOverlapping();
Schedule::command('tasks:run --only=measure')->dailyAt('02:30')->withoutOverlapping();
// 8 PM: branches that never tapped close are closed; stock vs Opening snapshot for the day.
Schedule::command('tasks:run --only=close')->dailyAt('20:05')->withoutOverlapping();
// NOTE: --only=statements is deliberately NOT scheduled. The payout-statement system is
// retired; the manual admin/commission-approval gate is the only path that releases
// earnings, and the statements job would silently flip pending ledger rows to approved.

// Live foreign-exchange rates (currencies.rate_to_base). Needs the OS scheduler running
// `schedule:run`; until then use the "Fetch FX rates" button on admin → Live Rates.
Schedule::command('rates:fetch')->dailyAt('06:00')->withoutOverlapping();

// Store locator (board 2026-12-02): place branches without a map pin from their pincode.
Schedule::command('branches:geocode --limit=600')->dailyAt('01:20')->withoutOverlapping();

// Attendance closes at 7 PM (board 2026-12-02): open check-ins become improper checkouts.
Schedule::command('attendance:auto-close')->dailyAt('19:01')->withoutOverlapping();

// Digi Market AutoPay (board 2026-12-02): raise the day's UPI debits; the bank debits a day later.
Schedule::command('digi:autopay-raise')->dailyAt('08:00')->withoutOverlapping();

// AutoPay started but not approved in the UPI app (board 2026-12-04): reminded after half an hour
// and once more the next day, never at night.
Schedule::command('digi:autopay-remind')->everyTenMinutes()->withoutOverlapping();

// Birthday greetings and "your next TBP stage is near" (80 % or more done) — board 2026-12-04.
Schedule::command('notify:birthdays')->dailyAt('08:30')->withoutOverlapping();
Schedule::command('notify:tbp-near')->dailyAt('10:00')->withoutOverlapping();
// "EP fall down": 90 % or more of today's earning potential used — looked at through the day.
Schedule::command('notify:ep-near')->everyThirtyMinutes()->between('8:00', '21:00')->withoutOverlapping();

// Maturity + Gold Saving instalment reminders (board 2026-12-02). Each is sent once.
Schedule::command('notify:contract-reminders')->dailyAt('09:30')->withoutOverlapping();

// "Meeting starting soon" pushes — idempotent via meetings.reminder_sent_at.
Schedule::command('notify:meeting-reminders')->everyFifteenMinutes()->withoutOverlapping();
// Verified minutes safety net (2026-08-25): reconcile ended Zoom meetings with
// Zoom's participant report in case the participant webhooks did not arrive.
Schedule::command('zoom:sync-attendance')->everyThirtyMinutes()->withoutOverlapping();

// Play Store reviews → Website → Testimonials (board 2026-10-31 item 14). Google serves
// only the last 7 days of reviews, so a daily pull keeps the set complete. No-op until
// GOOGLE_PLAY_SERVICE_ACCOUNT_JSON is configured.
Schedule::command('testimonials:import-play-reviews')->dailyAt('05:10')->withoutOverlapping();

// QUEUE_CONNECTION=database with no supervisor worker (go-live 2026-11-02): drain whatever a
// package queued (notifications, pushes) every minute from the scheduler itself, so a
// per-minute `schedule:run` cron is the only process the server needs.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();

// Activity Log (board 2026-10-31): keep one year.
Schedule::command('activity:prune --days=365')->monthlyOn(2, '03:50')->withoutOverlapping();
