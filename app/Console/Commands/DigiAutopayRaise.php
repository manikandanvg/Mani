<?php

namespace App\Console\Commands;

use App\Services\Payment\DigiAutopayService;
use Illuminate\Console\Command;

/**
 * Digi Market AutoPay (board 2026-12-02): raise today's UPI debit for every active daily plan.
 * Razorpay tells the customer and debits about a day later; the metal is credited when the
 * money arrives (webhook). Safe to run again — one debit a plan a day.
 */
class DigiAutopayRaise extends Command
{
    protected $signature = 'digi:autopay-raise';

    protected $description = 'Raise today\'s Digi Market AutoPay debits (UPI mandates)';

    public function handle(DigiAutopayService $autopay): int
    {
        $r = $autopay->raiseDue();
        \Illuminate\Support\Facades\Cache::forever('digi-autopay:last-run', ['at' => now()->toIso8601String()] + $r);
        $this->info("AutoPay debits raised: {$r['raised']} · could not be raised: {$r['failed']}");

        return self::SUCCESS;
    }
}
