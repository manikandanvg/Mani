<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One nightly `commission:daily-payout` run (user 2027-01-02): what the five daily incomes
 * settled, per income and in all, with the log file and the entries themselves.
 */
class DailyPayoutRun extends Model
{
    protected $guarded = [];

    protected $casts = [
        'from_date' => 'date',
        'settled_upto' => 'date',
        'gross' => 'decimal:2',
        'tds' => 'decimal:2',
        'service_charge' => 'decimal:2',
        'net' => 'decimal:2',
        'no_wallet' => 'decimal:2',
        'streams' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** Sales Incentive entries this run settled. */
    public function ledgerRows() { return $this->hasMany(CommissionLedger::class, 'daily_payout_run_id'); }

    /** Billing / renewal / gold / silver margin entries this run settled. */
    public function marginRows() { return $this->hasMany(ResellerCommission::class, 'daily_payout_run_id'); }

    public function label(): string
    {
        return $this->started_at?->format('d M Y') ?? ('#' . $this->id);
    }
}
