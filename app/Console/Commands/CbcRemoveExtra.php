<?php

namespace App\Console\Commands;

use App\Models\Bond;
use App\Models\CbcEntry;
use App\Services\Activity\ActivityLogger;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Remove the extra CBC coupon the monthly cut-off gave to contracts billed on the 1st, before
 * its 03:00 run (user 2027-01-02, LJW27010120102): the 24 coupons were scheduled from the next
 * month at billing, and the cut-off added a 25th dated in the joining month itself.
 *
 * A coupon is taken as extra when its contract holds MORE coupons than its count and the coupon
 * is dated within the contract's joining month (the first real one is the 1st after it).
 *
 * PENDING extras are deleted: the contract's issued counter steps back and the cut-off run's
 * CBC totals are corrected. A PAID one is only listed, unless --reverse-paid is given: then the
 * cash the approval credited (the coupon's cash_amount) is taken back from the member's cash
 * wallet, the earning total drops by the coupon's worth, and the coupon is deleted the same
 * way. A wallet that no longer holds the cash is left alone unless --allow-negative.
 *
 *   php artisan cbc:remove-extra                            dry run
 *   php artisan cbc:remove-extra --apply                    deletes the pending ones
 *   php artisan cbc:remove-extra --reverse-paid             dry run incl. the paid ones
 *   php artisan cbc:remove-extra --reverse-paid --apply     reverses + deletes the paid ones too
 */
class CbcRemoveExtra extends Command
{
    protected $signature = 'cbc:remove-extra {--apply : delete the extra coupons (default = dry run)} {--reverse-paid : also take a PAID extra coupon back from the cash wallet and delete it} {--allow-negative : reverse even when the cash wallet no longer holds the amount}';

    protected $description = 'Delete the extra joining-month CBC coupon of contracts billed on the 1st before the cut-off';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $reversePaid = (bool) $this->option('reverse-paid');
        $allowNegative = (bool) $this->option('allow-negative');
        $reversed = 0;
        $reversedCash = 0.0;

        $bonds = Bond::with('member')
            ->where('cbc_count', '>', 0)
            ->whereRaw("(select count(*) from cbc_entries c where c.bond_id = bonds.id and c.status <> 'cancelled') > bonds.cbc_count")
            ->orderBy('id')
            ->get();

        $table = [];
        $deleted = 0;
        $deletedWorth = 0.0;
        $paid = 0;
        $paidWorth = 0.0;

        foreach ($bonds as $bond) {
            if (! $bond->bond_date) {
                continue;
            }
            $monthEnd = $bond->bond_date->copy()->endOfMonth()->toDateString();
            $live = CbcEntry::where('bond_id', $bond->id)->where('status', '<>', 'cancelled')->orderBy('cbc_date')->orderBy('id')->get();
            $surplus = $live->count() - (int) $bond->cbc_count;
            $extras = $live->filter(fn (CbcEntry $c) => $c->cbc_date && $c->cbc_date->toDateString() <= $monthEnd)->take($surplus);

            foreach ($extras as $coupon) {
                $pending = $coupon->status === 'pending';
                $done = false;

                if ($pending && $apply) {
                    $done = DB::transaction(function () use ($coupon, $bond) {
                        // only while still pending — an approval in between keeps it
                        if (! DB::table('cbc_entries')->where('id', $coupon->id)->where('status', 'pending')->delete()) {
                            return false;
                        }
                        DB::table('bonds')->where('id', $bond->id)->where('cbc_issued', '>', 0)->decrement('cbc_issued');
                        if ($coupon->payout_run_id) {
                            DB::table('payout_runs')->where('id', $coupon->payout_run_id)->where('cbc_rows', '>', 0)->update([
                                'cbc_rows' => DB::raw('cbc_rows - 1'),
                                'cbc_worth' => DB::raw('cbc_worth - ' . number_format((float) $coupon->worth, 2, '.', '')),
                            ]);
                        }

                        return true;
                    });
                }

                // ---- a PAID extra: take the credited cash back, then delete it like a pending one
                $result = null;
                if (! $pending && $reversePaid && $coupon->status === 'paid') {
                    $cash = round((float) $coupon->cash_amount, 2);
                    $earning = round((float) $coupon->worth / (float) ($coupon->fx_rate ?: 1), 2);
                    $balance = round((float) DB::table('member_wallets')->where('member_id', $coupon->member_id)->value('cash_balance'), 2);
                    $short = $balance < $cash;

                    if ($short && ! $allowNegative) {
                        $result = 'PAID — wallet holds ₹' . Money::group($balance) . ', needs ₹' . Money::group($cash) . ' (--allow-negative)';
                    } elseif (! $apply) {
                        $result = 'will take ₹' . Money::group($cash) . ' back from the wallet (₹' . Money::group($balance) . ') and delete';
                        $reversed++;
                        $reversedCash += $cash;
                    } else {
                        $ok = DB::transaction(function () use ($coupon, $bond, $cash, $earning, $allowNegative) {
                            $wallet = DB::table('member_wallets')->where('member_id', $coupon->member_id)->lockForUpdate()->first();
                            if (! $wallet || (! $allowNegative && round((float) $wallet->cash_balance, 2) < $cash)) {
                                return false;
                            }
                            // only while still paid with the same cash stamp — a second run finds nothing
                            if (! DB::table('cbc_entries')->where('id', $coupon->id)->where('status', 'paid')->delete()) {
                                return false;
                            }
                            DB::table('member_wallets')->where('member_id', $coupon->member_id)->update([
                                'cash_balance' => DB::raw('cash_balance - ' . number_format($cash, 2, '.', '')),
                                'earning_total' => DB::raw('earning_total - ' . number_format($earning, 2, '.', '')),
                                'updated_at' => now(),
                            ]);
                            DB::table('bonds')->where('id', $bond->id)->where('cbc_issued', '>', 0)->decrement('cbc_issued');
                            if ($coupon->payout_run_id) {
                                DB::table('payout_runs')->where('id', $coupon->payout_run_id)->where('cbc_rows', '>', 0)->update([
                                    'cbc_rows' => DB::raw('cbc_rows - 1'),
                                    'cbc_worth' => DB::raw('cbc_worth - ' . number_format((float) $coupon->worth, 2, '.', '')),
                                ]);
                            }

                            return true;
                        });
                        if ($ok) {
                            $result = 'REVERSED — ₹' . Money::group($cash) . ' taken back, coupon deleted';
                            $reversed++;
                            $reversedCash += $cash;
                            ActivityLogger::log('commission', 'cbc_extra_reversed',
                                'Extra CBC coupon #' . $coupon->id . ' of ' . $bond->member?->member_code . ' reversed: ₹' . Money::group($cash) . ' taken back from the cash wallet',
                                ['details' => ['coupon' => $coupon->id, 'bond' => $bond->id, 'member_id' => $coupon->member_id, 'worth' => (float) $coupon->worth,
                                    'cash' => $cash, 'tds' => (float) $coupon->tds, 'service' => (float) $coupon->service_charge, 'wallet_before' => $balance]]);
                        } else {
                            $result = 'skipped — wallet or coupon changed meanwhile';
                        }
                    }
                }

                if ($pending) {
                    if (! $apply || $done) {
                        $deleted++;
                        $deletedWorth += (float) $coupon->worth;
                    }
                } elseif ($result === null || str_starts_with($result, 'PAID') || str_starts_with($result, 'skipped')) {
                    $paid++;
                    $paidWorth += (float) $coupon->worth;
                }

                $table[] = [
                    $bond->member?->member_code, $bond->member?->name, $bond->bond_date->format('d-m-Y'),
                    $coupon->id, $coupon->cbc_date->format('d-m-Y'), Money::group((float) $coupon->worth), $coupon->payout_run_id ?: '—',
                    $pending ? ($apply ? ($done ? 'DELETED' : 'skipped — no longer pending') : 'will be deleted') : ($result ?? strtoupper($coupon->status) . ' — add --reverse-paid'),
                ];
            }
        }

        if (! $table) {
            $this->info('No extra joining-month CBC coupon found.');

            return self::SUCCESS;
        }

        $this->table(['User ID', 'Name', 'Joined', 'Coupon #', 'Coupon date', 'Worth', 'Run', 'Result'], $table);
        $this->line(sprintf('%s: %d pending coupon(s), ₹%s', $apply ? 'Deleted' : 'To delete', $deleted, Money::group($deletedWorth)));
        if ($reversed) {
            $this->line(sprintf('%s: %d paid coupon(s), ₹%s back from the cash wallets', $apply ? 'Reversed' : 'To reverse', $reversed, Money::group($reversedCash)));
        }
        if ($paid) {
            $this->warn(sprintf('Already paid, NOT touched: %d coupon(s), ₹%s', $paid, Money::group($paidWorth)));
        }

        if ($apply && $deleted) {
            ActivityLogger::log('commission', 'cbc_extra_removed',
                "Extra joining-month CBC coupons deleted: {$deleted}, ₹" . Money::group($deletedWorth),
                ['details' => ['coupons' => $deleted, 'worth' => round($deletedWorth, 2), 'paid_left' => $paid]]);
        } elseif (! $apply) {
            $this->comment('Dry run — nothing changed. Add --apply to delete.');
        }

        return self::SUCCESS;
    }
}
