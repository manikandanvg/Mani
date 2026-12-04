<?php

namespace App\Console\Commands;

use App\Services\Payment\DigiAutopayService;
use Illuminate\Console\Command;

/**
 * Board 2026-12-04 — remind the savers who started a Daily AutoPay but did not approve it in
 * their UPI app: once after half an hour, once more the next day, never at night. Runs every
 * ten minutes from the scheduler; safe to run by hand.
 */
class DigiAutopayRemind extends Command
{
    protected $signature = 'digi:autopay-remind';

    protected $description = 'Remind savers whose Daily AutoPay approval was not completed';

    public function handle(DigiAutopayService $autopay): int
    {
        $this->info('AutoPay approval reminders sent: ' . $autopay->remindUnapproved());

        return self::SUCCESS;
    }
}
