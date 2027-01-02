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
 * Only PENDING extras are deleted: the contract's issued counter steps back and the cut-off
 * run's CBC totals are corrected. A PAID one is only listed — its wallet credit has to be
 * reversed by hand.
 *
 *   php artisan cbc:remove-extra            dry run
 *   php artisan cbc:remove-extra --apply    deletes, one transaction per coupon
 */
class CbcRemoveExtra extends Command
{
    protected $signature = 'cbc:remove-extra {--apply : delete the pending extra coupons (default = dry run)}';

    protected $description = 'Delete the extra joining-month CBC coupon of contracts billed on the 1st before the cut-off';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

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

                if ($pending) {
                    if (! $apply || $done) {
                        $deleted++;
                        $deletedWorth += (float) $coupon->worth;
                    }
                } else {
                    $paid++;
                    $paidWorth += (float) $coupon->worth;
                }

                $table[] = [
                    $bond->member?->member_code, $bond->member?->name, $bond->bond_date->format('d-m-Y'),
                    $coupon->id, $coupon->cbc_date->format('d-m-Y'), Money::group((float) $coupon->worth), $coupon->payout_run_id ?: '—',
                    $pending ? ($apply ? ($done ? 'DELETED' : 'skipped — no longer pending') : 'will be deleted') : strtoupper($coupon->status) . ' — reverse by hand',
                ];
            }
        }

        if (! $table) {
            $this->info('No extra joining-month CBC coupon found.');

            return self::SUCCESS;
        }

        $this->table(['User ID', 'Name', 'Joined', 'Coupon #', 'Coupon date', 'Worth', 'Run', 'Result'], $table);
        $this->line(sprintf('%s: %d pending coupon(s), ₹%s', $apply ? 'Deleted' : 'To delete', $deleted, Money::group($deletedWorth)));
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
