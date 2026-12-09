<?php

namespace App\Console\Commands;

use App\Models\MemberContract;
use App\Services\ContractSettlementService;
use Illuminate\Console\Command;

/**
 * Board 2026-12-09 — G12 Forward (P202): the old software had no settlement, so an ended contract
 * was "renewed" by opening a NEW contract carrying the old amount plus a small top-up. Each such
 * ended contract is marked as carried over into its follow-on (closed without a settlement), so the
 * amount is settled once — with the new contract. The same thing the "Carried over" button of the
 * Settlements page does, for every ended contract whose follow-on was taken around its end date.
 *
 *   php artisan contracts:carry-over                 dry run — the pairs it would link
 *   php artisan contracts:carry-over --csv=pairs.csv the same list as a file
 *   php artisan contracts:carry-over --apply         link them
 *
 * A contract with no follow-on in the window, or already settled, is left alone.
 */
class ContractsCarryOver extends Command
{
    protected $signature = 'contracts:carry-over {--plan=P202 : scheme code} {--before=31 : follow-on taken up to this many days BEFORE the end date}
        {--after=90 : … or up to this many days AFTER it} {--csv= : write the pairs to this file} {--apply : mark them}';

    protected $description = 'Mark ended G12 Forward contracts as carried over into the follow-on contract taken around their end date';

    public function handle(ContractSettlementService $svc): int
    {
        $code = (string) $this->option('plan');
        if (! in_array($code, ContractSettlementService::CARRY_OVER_PLAN_CODES, true)) {
            $this->error('Carry-over applies to ' . implode(', ', ContractSettlementService::CARRY_OVER_PLAN_CODES) . ' only.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $rows = [];
        $value = 0.0;

        MemberContract::with(['plan', 'bond', 'member'])->whereHas('plan', fn ($q) => $q->where('code', $code))
            ->whereNull('carried_into_id')->whereNotIn('status', ['cancelled', 'force_closed'])
            ->whereDate('end_date', '<', now()->toDateString())
            ->orderBy('end_date')->orderBy('id')
            ->chunkById(200, function ($contracts) use ($svc, $apply, &$rows, &$value) {
                foreach ($contracts as $contract) {
                    if (! ContractSettlementService::canCarryOver($contract)) {
                        continue;
                    }
                    $from = $contract->end_date->copy()->subDays((int) $this->option('before'));
                    $to = $contract->end_date->copy()->addDays((int) $this->option('after'));
                    $into = ContractSettlementService::carryTargets($contract)
                        ->first(fn (MemberContract $c) => $c->start_date && $c->start_date->betweenIncluded($from, $to));
                    if (! $into) {
                        continue;
                    }
                    $bill = (float) ($contract->bond?->epin_value ?: $contract->amount);
                    $rows[] = [$contract->member?->member_code, $contract->member?->name, $contract->contract_no, $contract->end_date->toDateString(),
                        number_format($bill, 2, '.', ''), $into->contract_no, $into->start_date->toDateString(),
                        number_format((float) ($into->bond?->epin_value ?: $into->amount), 2, '.', '')];
                    $value += $bill;
                    if ($apply) {
                        $svc->carryOver($contract, $into->id, 'contracts:carry-over');
                    }
                }
            });

        $head = ['User ID', 'Name', 'Ended contract', 'End date', 'Bill value', 'Carried into', 'Start date', 'Bill value (new)'];
        if ($csv = $this->option('csv')) {
            $f = fopen($csv, 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $head);
            foreach ($rows as $row) {
                fputcsv($f, $row);
            }
            fclose($f);
            $this->info('Written to ' . $csv);
        } else {
            $this->table($head, array_slice($rows, 0, 50));
        }
        $this->info(count($rows) . ' contract(s), Rs ' . number_format($value, 2) . ($apply ? ' — marked as carried over.' : ' — dry run, nothing written. Add --apply to mark them.'));

        return self::SUCCESS;
    }
}
