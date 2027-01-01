<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\DailyPayoutRun;
use App\Models\Member;
use App\Models\ResellerCommission;
use App\Services\CommissionApprovalService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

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
 * User 2027-01-02: every run leaves a record — a `daily_payout_runs` row with the totals per
 * income, the settled entries stamped with the run (`daily_payout_run_id`), and a text log
 * (storage/app/payouts/daily/…) with every entry per beneficiary: Commissions → Daily Payouts.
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

    /** @var resource|null */
    protected $logHandle = null;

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

        if ($this->option('dry-run')) {
            foreach (self::STREAMS as $type) {
                $query = $svc->query($type, $from, $to);
                $amount = $type === 'IC' ? 'amount' : 'com_value';
                $this->line(sprintf('%s %s → %s: %d un-paid rows, gross ₹%s', CommissionApprovalService::label($type), $from, $to, (int) $query->count(), number_format((float) $query->sum($amount), 2)));
            }

            return self::SUCCESS;
        }

        $started = Carbon::now();
        $logPath = 'payouts/daily/daily-payout_' . $to . '_' . $started->format('Ymd_His') . '.log';
        Storage::disk('local')->put($logPath, '');
        $this->logHandle = fopen(Storage::disk('local')->path($logPath), 'a');
        $run = DailyPayoutRun::create([
            'from_date' => $from, 'settled_upto' => $to, 'status' => 'running',
            'log_path' => $logPath, 'started_at' => $started,
        ]);
        $this->say("DAILY PAYOUT  run #{$run->id}  started {$started->toDateTimeString()}");
        $this->say("entries earned {$from} → {$to}, un-paid");

        $streams = [];
        $failed = 0;
        foreach (self::STREAMS as $type) {
            $label = CommissionApprovalService::label($type);
            $t0 = microtime(true);
            $this->say('');
            $this->say('== ' . $label . ' ==');
            try {
                $res = $svc->approveBatch($type, $from, $to);
                $model = $type === 'IC' ? CommissionLedger::class : ResellerCommission::class;
                foreach (array_chunk($res['ids'], 1000) as $chunk) {
                    $model::query()->whereIn('id', $chunk)->update(['daily_payout_run_id' => $run->id]);
                }
                $streams[$type] = $this->report($run, $type, $res['ids']) + ['label' => $label, 'seconds' => (int) round(microtime(true) - $t0), 'error' => null];
            } catch (\Throwable $e) {
                // one stream failing must not hold back the others; the next night retries it
                report($e);
                $failed++;
                $streams[$type] = ['label' => $label, 'rows' => 0, 'beneficiaries' => 0, 'gross' => 0.0, 'tds' => 0.0, 'service' => 0.0, 'net' => 0.0, 'no_wallet' => 0.0,
                    'seconds' => (int) round(microtime(true) - $t0), 'error' => $e->getMessage()];
                $this->say('FAILED: ' . $e->getMessage());
                $this->error($label . ': ' . $e->getMessage());

                continue;
            }
            $s = $streams[$type];
            $this->say(sprintf('TOTAL %s : %d entries, %d beneficiaries, gross %s  TDS %s  SC %s  net %s  (%d s)',
                $label, $s['rows'], $s['beneficiaries'], self::n($s['gross']), self::n($s['tds']), self::n($s['service']), self::n($s['net']), $s['seconds']));
            $this->line(sprintf('%s %s → %s: %d rows settled (gross ₹%s) for %d beneficiaries', $label, $from, $to, $s['rows'], number_format($s['gross'], 2), $s['beneficiaries']));
        }

        $sum = fn (string $k) => round(array_sum(array_column($streams, $k)), 2);
        $run->update([
            'status' => $failed === 0 ? 'done' : ($failed === count(self::STREAMS) ? 'failed' : 'partial'),
            'entries' => (int) $sum('rows'), 'beneficiaries' => (int) $sum('beneficiaries'),
            'gross' => $sum('gross'), 'tds' => $sum('tds'), 'service_charge' => $sum('service'), 'net' => $sum('net'), 'no_wallet' => $sum('no_wallet'),
            'streams' => $streams, 'finished_at' => Carbon::now(),
        ]);
        $this->say('');
        $this->say(sprintf('RUN TOTAL : %d entries, gross %s  TDS %s  SC %s  net %s%s', $run->entries, self::n((float) $run->gross), self::n((float) $run->tds),
            self::n((float) $run->service_charge), self::n((float) $run->net), (float) $run->no_wallet > 0 ? '  (of which ' . self::n((float) $run->no_wallet) . ' marked paid with no member wallet)' : ''));
        $this->say('STATUS : ' . $run->status . '   TIME : ' . $started->diffInSeconds(Carbon::now()) . ' sec');
        fclose($this->logHandle);
        $this->logHandle = null;

        return self::SUCCESS;
    }

    /**
     * Write the entries one stream settled to the log, grouped by beneficiary, and return the
     * stream's totals as they now stand on the rows.
     *
     * @param  int[]  $ids  the rows approveBatch() paid
     * @return array{rows:int, beneficiaries:int, gross:float, tds:float, service:float, net:float, no_wallet:float}
     */
    protected function report(DailyPayoutRun $run, string $type, array $ids): array
    {
        $t = ['rows' => 0, 'beneficiaries' => 0, 'gross' => 0.0, 'tds' => 0.0, 'service' => 0.0, 'net' => 0.0, 'no_wallet' => 0.0];
        if (! $ids) {
            $this->say('nothing to settle');

            return $t;
        }
        $ic = $type === 'IC';
        $key = $ic ? 'member_id' : 'branch_id';
        $query = $ic
            ? CommissionLedger::query()->where('daily_payout_run_id', $run->id)->where('type', 'IC')
            : ResellerCommission::query()->where('daily_payout_run_id', $run->id)->where('com_type_id', $this->comType($type));

        $current = null;
        $sub = null;
        $payee = null;
        $close = function () use (&$sub) {
            if ($sub) {
                $this->say(sprintf('      %d entr%s  gross %s  TDS %s  SC %s  net %s', $sub['n'], $sub['n'] === 1 ? 'y' : 'ies', self::n($sub['gross']), self::n($sub['tds']), self::n($sub['service']), self::n($sub['net'])));
            }
        };
        foreach ($query->orderBy($key)->orderBy('id')->cursor() as $row) {
            $who = (int) $row->{$key};
            if ($who !== $current) {
                $close();
                $current = $who;
                $sub = ['n' => 0, 'gross' => 0.0, 'tds' => 0.0, 'service' => 0.0, 'net' => 0.0];
                $t['beneficiaries']++;
                if ($ic) {
                    $payee = Member::find($who);
                    $this->say(($payee?->member_code ?? "member #{$who}") . '  ' . ($payee?->name ?? ''));
                } else {
                    $payee = $row->payeeMember();
                    $this->say('Branch #' . $who . ' ' . (Branch::find($who)?->name ?? '') . '  →  '
                        . ($payee ? $payee->member_code . ' ' . $payee->name : 'NO distributor member: marked paid, no wallet credited (the branch balance holds it)'));
                }
            }
            $gross = round((float) ($ic ? $row->amount : $row->com_value) / (float) ($row->fx_rate ?: 1), 2);
            $line = ['gross' => $gross, 'tds' => (float) $row->tds, 'service' => (float) $row->service_charge, 'net' => (float) $row->net_amount];
            foreach ($line as $k => $v) {
                $sub[$k] += $v;
                $t[$k] += $v;
            }
            $sub['n']++;
            $t['rows']++;
            if (! $payee) {
                $t['no_wallet'] += $line['net'];
            }
            $this->say(sprintf('   #%d  %s  bill %s%s  gross %s  TDS %s  SC %s  net %s',
                $row->id, ($ic ? $row->earned_on : $row->bill_date)?->toDateString() ?? '—', $row->invoice_no ?: '—',
                $ic ? '  level ' . ($row->level ?? '—') . '  contract ' . ($row->bond_id ?? '—') : '',
                self::n($line['gross']), self::n($line['tds']), self::n($line['service']), self::n($line['net'])));
        }
        $close();

        foreach (['gross', 'tds', 'service', 'net', 'no_wallet'] as $k) {
            $t[$k] = round($t[$k], 2);
        }

        return $t;
    }

    protected function comType(string $type): int
    {
        return match ($type) {
            'BILL_MARGIN' => ResellerCommission::COM_BILL_MARGIN,
            'GOLD_MARGIN' => ResellerCommission::COM_GOLD_MARGIN,
            'SILVER_MARGIN' => ResellerCommission::COM_SILVER_MARGIN,
            'RD_RENEWAL_MARGIN' => ResellerCommission::COM_RD_RENEWAL_MARGIN,
            default => ResellerCommission::COM_STOCK_TRANSFER_MARGIN,
        };
    }

    protected static function n(float $v): string
    {
        return number_format($v, 2, '.', '');
    }

    protected function say(string $line): void
    {
        if ($this->logHandle) {
            fwrite($this->logHandle, $line . "\n");
        }
    }
}
