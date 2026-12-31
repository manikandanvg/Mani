<?php

namespace App\Console\Commands;

use App\Services\CommissionApprovalService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Daily automatic payout (user 2026-12-31, New Year announcement 2027, point 6).
 *
 * Every night at 01:00 the five daily incomes — Sales Incentive, Bill Margin, Bill Renewal
 * Margin, Gold Sales and Silver Sales margin — earned up to the end of the day before are
 * settled exactly as the admin's Approve button settles them (CommissionApprovalService:
 * wallet credit net of TDS + service charge, row marked paid, one push per beneficiary).
 *
 * Only entries earned from 1 Jan 2027 (config features.ny2027_from) are taken — whatever was
 * left un-approved before that date stays on the Commission Approval page for the admin. Every
 * other income (Turnover salary, Promotional Incentive, Stock Transfer margin) is untouched.
 * A missed night is caught by the next run; a row is never paid twice (row lock in approve()).
 *
 *   php artisan commission:daily-payout --dry-run
 *   php artisan commission:daily-payout --date=2027-01-05      settle up to that day
 */
class CommissionDailyPayout extends Command
{
    /** The five incomes of the announcement, in the order they are settled. */
    public const STREAMS = ['IC', 'BILL_MARGIN', 'RD_RENEWAL_MARGIN', 'GOLD_MARGIN', 'SILVER_MARGIN'];

    protected $signature = 'commission:daily-payout {--date= : settle entries earned up to this day (Y-m-d); default yesterday}
        {--dry-run : only count what would be settled}';

    protected $description = 'Settle the five daily incomes earned up to yesterday into the wallets and mark them paid (no admin approval)';

    public function handle(CommissionApprovalService $svc): int
    {
        $from = (string) config('features.ny2027_from', '2027-01-01');
        $to = $this->option('date')
            ? Carbon::parse((string) $this->option('date'))->toDateString()
            : Carbon::yesterday()->toDateString();

        if ($to < $from) {
            $this->line("Nothing to settle: the daily payout starts with entries earned on {$from}.");

            return self::SUCCESS;
        }
        if ($to >= Carbon::today()->toDateString()) {
            $this->error('The day must be over: --date cannot be today or later.');

            return self::INVALID;
        }

        $dry = (bool) $this->option('dry-run');
        foreach (self::STREAMS as $type) {
            $label = CommissionApprovalService::label($type);
            if ($dry) {
                $query = $svc->query($type, $from, $to);
                $amount = $type === 'IC' ? 'amount' : 'com_value';
                $this->line(sprintf('%s %s → %s: %d un-paid rows, gross ₹%s', $label, $from, $to, (int) $query->count(), number_format((float) $query->sum($amount), 2)));

                continue;
            }
            try {
                $res = $svc->approveBatch($type, $from, $to);
                $this->line(sprintf('%s %s → %s: %d rows settled (gross ₹%s) for %d beneficiaries', $label, $from, $to, $res['rows'], number_format($res['gross'], 2), $res['beneficiaries']));
            } catch (\Throwable $e) {
                // one stream failing must not hold back the others; the next night retries it
                report($e);
                $this->error($label . ': ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
