<?php

namespace App\Jobs;

use App\Services\CommissionApprovalService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Approve a stream's un-paid rows in the background (user 2026-11-03: the 1 Nov CBC
 * approval — 11,624 coupons for 8,843 members — was killed by the web-server timeout after
 * 88 rows). The database queue is drained once a minute for 50 s (routes/console.php), so
 * each run works for WORK_SECONDS and re-dispatches itself until every row is paid; the
 * Commission Approval list empties as the rows go through.
 *
 * User 2027-01-01: the 1 Jan CBC approval (16,043 coupons) stopped with 4,556 pending — the
 * job timed out inside the FCM pushes that followed each round's rows, three times, and
 * failed before it could queue the next round. A round now only pays: the acknowledgements
 * travel with the chain ($acks, one merged line per beneficiary) and SendCommissionAcksJob
 * sends them once everything is paid, so nothing slow stands between two rounds.
 */
class ApproveCommissionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Work per run — under the worker's 60 s job timeout and its 50 s max-time (tests shrink it). */
    public static float $workSeconds = 40;

    public int $timeout = 58;

    public int $tries = 3;

    /**
     * @param  int[]|null  $beneficiaryIds  member ids (IC/GAP/CBC) or branch ids (margins); null = everyone listed
     * @param  int[]|null  $planIds  CBC only: just the coupons of these schemes (the page's Scheme filter)
     * @param  array<int, array{n:int, sum:float, cash:float}>  $acks  acknowledgements owed for the rounds already paid
     */
    public function __construct(
        public string $type,
        public ?string $from,
        public ?string $to,
        public ?array $beneficiaryIds = null,
        public ?int $by = null,
        public int $round = 1,
        public ?array $planIds = null,
        public array $acks = [],
    ) {}

    public function handle(CommissionApprovalService $svc): void
    {
        $res = $svc->approveBatch($this->type, $this->from, $this->to, $this->beneficiaryIds, self::$workSeconds, $this->by, $this->planIds, notify: false);
        $acks = self::merge($this->acks, $res['acks']);

        if (! $res['done']) {
            self::dispatch($this->type, $this->from, $this->to, $this->beneficiaryIds, $this->by, $this->round + 1, $this->planIds, $acks);

            return;
        }
        if ($acks) {
            SendCommissionAcksJob::dispatch($this->type, $acks);
        }
    }

    /**
     * The chain broke for good (three failed attempts): the members paid in the earlier rounds
     * are still told. Rows left pending stay on Commission Approval — approving them again pays
     * only those (CommissionApprovalService::claim).
     */
    public function failed(?\Throwable $e): void
    {
        if ($this->acks) {
            SendCommissionAcksJob::dispatch($this->type, $this->acks);
        }
    }

    /** One line per beneficiary over all rounds: coupons / entries, gross and cash added up. */
    public static function merge(array $carried, array $round): array
    {
        foreach ($round as $id => $t) {
            $carried[$id] = [
                'n' => ($carried[$id]['n'] ?? 0) + $t['n'],
                'sum' => ($carried[$id]['sum'] ?? 0) + $t['sum'],
                'cash' => ($carried[$id]['cash'] ?? 0) + ($t['cash'] ?? 0),
            ];
        }

        return $carried;
    }
}
