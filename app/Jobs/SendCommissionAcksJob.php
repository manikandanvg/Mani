<?php

namespace App\Jobs;

use App\Services\CommissionApprovalService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The "commission credited" push + inbox messages of a background approval, one per
 * beneficiary, sent AFTER every row is paid (user 2027-01-01: the 1 Jan CBC approval job
 * timed out inside the FCM calls, so the approval stopped with 4,556 coupons pending).
 * Works for WORK_SECONDS, then re-dispatches itself with the ones not sent yet.
 */
class SendCommissionAcksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Work per run — under the worker's 60 s job timeout (tests shrink it). */
    public static float $workSeconds = 30;

    public int $timeout = 58;

    /** Never retried: a second attempt would push the same message again to those already told. */
    public int $tries = 1;

    /**
     * @param  array<int, array{n:int, sum:float, cash:float}>  $acks  by member id (IC/GAP/CBC) or branch id (margins)
     */
    public function __construct(public string $type, public array $acks) {}

    public function handle(CommissionApprovalService $svc): void
    {
        $left = $svc->acknowledge($this->type, $this->acks, self::$workSeconds);

        if ($left) {
            self::dispatch($this->type, $left);
        }
    }
}
