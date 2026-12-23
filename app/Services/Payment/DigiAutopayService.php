<?php

namespace App\Services\Payment;

use App\Models\DigiAutopay;
use App\Models\DigiAutopayCharge;
use App\Models\Member;
use App\Services\Push\Notifier;
use App\Services\Wallet\DigiMarketService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Digi Market AutoPay (board 2026-12-02, app only) on Razorpay Recurring Payments for UPI.
 *
 *   1. start()    customer + authorisation order (the mandate: daily, ceiling = the daily
 *                 amount). The app opens Razorpay Checkout with `recurring: 1`; the customer
 *                 approves once in their UPI app. That first payment is the first day's
 *                 investment.
 *   2. confirm()  Checkout came back: signature checked, the mandate token kept. The plan turns
 *                 ACTIVE when Razorpay's `token.confirmed` webhook arrives.
 *   3. raiseDue() every morning: one debit per active plan (order + recurring payment).
 *                 Razorpay sends the customer the bank's notice and debits about a day later.
 *   4. captured() `payment.captured` webhook: the money has arrived — metal is bought at the
 *                 live rate of that moment. `payment.failed` only marks the day as failed.
 *
 * Amount plans ONLY (user 2026-12-02) — there is no plan by weight. Nothing is credited before
 * the gateway says the money was captured.
 */
class DigiAutopayService
{
    public const MIN_AMOUNT = 100;

    /** Above ₹15,000 a UPI debit asks the customer to approve again — the plan stays below it. */
    public const MAX_AMOUNT = 15000;

    public const MANDATE_YEARS = 10;

    /**
     * The day a new plan ends, and the goal that set it (board 2026-12-04): the date of the
     * saver's active goal for that metal; without a goal the mandate runs its full ten years.
     * The UPI mandate ends that day too.
     *
     * @return array{0: Carbon, 1: ?int}
     */
    public function endFor(Member $member, string $metal): array
    {
        $goal = \App\Models\SavingGoal::where('member_id', $member->id)->where('metal', $metal)
            ->where('status', \App\Models\SavingGoal::ACTIVE)->whereDate('target_date', '>', Carbon::today()->toDateString())
            ->latest('id')->first();
        if ($goal) {
            return [$goal->target_date->copy()->min(Carbon::today()->addYears(self::MANDATE_YEARS)), $goal->id];
        }

        return [Carbon::today()->addYears(self::MANDATE_YEARS), null];
    }

    public function __construct(protected RazorpayService $razorpay, protected DigiMarketService $market)
    {
    }

    /**
     * Begin a plan. Returns the plan and what the app's Razorpay Checkout needs to open.
     *
     * @return array{autopay: DigiAutopay, checkout: array<string, mixed>}
     */
    public function start(Member $member, string $metal, float $amount): array
    {
        $amount = round($amount, 2);
        abort_unless(in_array($metal, DigiMarketService::METALS, true), 422, 'Choose gold or silver.');
        abort_if($amount < self::MIN_AMOUNT, 422, 'The smallest daily amount is ₹' . Money::group(self::MIN_AMOUNT, 0) . '.');
        abort_if($amount > self::MAX_AMOUNT, 422, 'The largest daily amount is ₹' . Money::group(self::MAX_AMOUNT, 0) . '.');
        abort_if(floor($amount) != $amount, 422, 'Enter the daily amount in whole rupees.');
        abort_unless($this->razorpay->configured(), 422, 'Online payment is not enabled yet.');
        abort_if(DigiAutopay::where('member_id', $member->id)->where('metal', $metal)->whereIn('status', DigiAutopay::LIVE)->exists(), 422,
            'You already have a daily ' . $metal . ' AutoPay — cancel it before starting another.');

        $customer = $this->call('post', '/customers', array_filter([
            'name' => $member->name,
            'contact' => preg_replace('/\D+/', '', (string) $member->phone) ?: null,
            'email' => $member->email ?: null,
            'fail_existing' => '0',
        ]));
        abort_unless(! empty($customer['id']), 422, 'Could not start AutoPay — please try again.');

        [$endsOn, $goalId] = $this->endFor($member, $metal);

        $order = $this->call('post', '/orders', [
            'amount' => (int) round($amount * 100),
            'currency' => 'INR',
            'customer_id' => $customer['id'],
            'method' => 'upi',
            'payment_capture' => true,
            'token' => [
                'max_amount' => (int) round($amount * 100),
                'expire_at' => $endsOn->copy()->endOfDay()->timestamp,   // the end date the UPI app shows
                'frequency' => 'daily',
            ],
            'receipt' => 'DGA-' . $member->id . '-' . Carbon::now()->format('ymdHis'),
            'notes' => ['purpose' => 'digi_autopay', 'member_code' => (string) $member->member_code, 'metal' => $metal],
        ]);
        abort_unless(! empty($order['id']), 422, 'Could not start AutoPay — please try again.');

        // an earlier attempt the customer walked away from is replaced
        DigiAutopay::where('member_id', $member->id)->where('metal', $metal)->where('status', DigiAutopay::STATUS_CREATED)->delete();

        $autopay = DigiAutopay::create([
            'member_id' => $member->id,
            'metal' => $metal,
            'amount' => $amount,
            'status' => DigiAutopay::STATUS_CREATED,
            'razorpay_customer_id' => $customer['id'],
            'razorpay_order_id' => $order['id'],
            'ends_on' => $endsOn->toDateString(),
            'saving_goal_id' => $goalId,
        ]);
        // the amount paid while approving the mandate is the first day's investment
        DigiAutopayCharge::create([
            'digi_autopay_id' => $autopay->id,
            'member_id' => $member->id,
            'raised_on' => Carbon::today()->toDateString(),
            'amount' => $amount,
            'razorpay_order_id' => $order['id'],
            'status' => DigiAutopayCharge::STATUS_RAISED,
            'is_first' => true,
        ]);

        return ['autopay' => $autopay, 'checkout' => $this->checkout($autopay, $member)];
    }

    /** What Razorpay Checkout needs to open the mandate approval (never the secret). */
    public function checkout(DigiAutopay $autopay, Member $member): array
    {
        return [
            'key' => $this->razorpay->keyId(),
            'order_id' => $autopay->razorpay_order_id,
            'customer_id' => $autopay->razorpay_customer_id,
            'recurring' => '1',
            'amount' => (int) round((float) $autopay->amount * 100),
            'currency' => 'INR',
            'name' => 'Lord Jeweller',
            'description' => 'Daily Digi ' . ucfirst($autopay->metal) . ' AutoPay',
            'prefill' => array_filter(['name' => $member->name, 'contact' => $member->phone, 'email' => $member->email]),
        ];
    }

    /** Checkout came back to the app with a successful approval. */
    public function confirm(DigiAutopay $autopay, string $paymentId, string $signature): DigiAutopay
    {
        abort_unless($this->razorpay->verifySignature((string) $autopay->razorpay_order_id, $paymentId, $signature), 422,
            'The approval could not be verified.');

        $payment = $this->razorpay->fetchPayment($paymentId) ?? [];
        $set = [];
        if (! empty($payment['token_id']) && blank($autopay->razorpay_token_id)) {
            $set['razorpay_token_id'] = $payment['token_id'];
        }
        if ($autopay->status === DigiAutopay::STATUS_CREATED) {
            $set['status'] = DigiAutopay::STATUS_PENDING;
        }
        if ($set) {
            $autopay->update($set);
        }
        DigiAutopayCharge::where('razorpay_order_id', $autopay->razorpay_order_id)->whereNull('razorpay_payment_id')
            ->update(['razorpay_payment_id' => $paymentId]);
        // the webhook may be late (or its URL down): settle a payment the gateway already shows as captured
        if (($payment['status'] ?? null) === 'captured') {
            $this->captured($payment);
        }
        $this->sync($autopay->fresh());

        return $autopay->fresh();
    }

    /** The customer stops the plan from the app. No further debit is raised from this moment. */
    public function cancel(DigiAutopay $autopay, string $reason = 'Cancelled in the app'): DigiAutopay
    {
        if (in_array($autopay->status, [DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED], true)) {
            return $autopay;
        }
        if ($autopay->razorpay_customer_id && $autopay->razorpay_token_id) {
            $this->call('put', '/customers/' . $autopay->razorpay_customer_id . '/tokens/' . $autopay->razorpay_token_id . '/cancel');
        }
        $autopay->update(['status' => DigiAutopay::STATUS_CANCELLED, 'ended_at' => now(), 'ended_reason' => $reason]);

        return $autopay;
    }

    /**
     * Raise today's debit for every active plan. Idempotent: one debit a plan a day.
     *
     * @return array{raised: int, failed: int}
     */
    public function raiseDue(?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $raised = $failed = 0;
        $this->syncOpen();
        $this->finishEnded($today);

        DigiAutopay::where('status', DigiAutopay::STATUS_ACTIVE)->whereNotNull('razorpay_token_id')
            // a debit raised today is taken by the bank tomorrow: none on the end date itself
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>', $today->toDateString()))
            ->where(fn ($q) => $q->whereNull('last_raised_on')->orWhereDate('last_raised_on', '<', $today->toDateString()))
            ->with('member')->orderBy('id')
            ->each(function (DigiAutopay $autopay) use ($today, &$raised, &$failed) {
                // the day the mandate was approved already carries its own (first) payment
                if (! $autopay->member || DigiAutopayCharge::where('digi_autopay_id', $autopay->id)->whereDate('raised_on', $today->toDateString())->exists()) {
                    return;
                }
                $this->raise($autopay, $today) ? $raised++ : $failed++;
            });

        return ['raised' => $raised, 'failed' => $failed];
    }

    /** Reminders for an approval that was not completed: after this many minutes, then once more. */
    public const REMIND_AFTER_MINUTES = 30;

    public const REMIND_AGAIN_HOURS = 20;

    public const REMIND_MAX = 2;

    /** Reminders go out only between these hours (nobody is woken for one). */
    public const REMIND_HOURS = [8, 21];

    /**
     * A plan that was started but never approved in the UPI app (board 2026-12-04): the saver is
     * reminded after half an hour and once more the next day — then left alone. Razorpay is asked
     * first, so a plan that was in fact approved turns active instead of being reminded.
     */
    public function remindUnapproved(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        if ($now->hour < self::REMIND_HOURS[0] || $now->hour >= self::REMIND_HOURS[1]) {
            return 0;
        }
        $sent = 0;
        DigiAutopay::where('status', DigiAutopay::STATUS_CREATED)
            ->where('created_at', '<=', $now->copy()->subMinutes(self::REMIND_AFTER_MINUTES))
            ->where('created_at', '>', $now->copy()->subDays(3))
            ->where('approval_reminders', '<', self::REMIND_MAX)
            ->where(fn ($q) => $q->whereNull('approval_reminded_at')
                ->orWhere('approval_reminded_at', '<=', $now->copy()->subHours(self::REMIND_AGAIN_HOURS)))
            ->with('member')->orderBy('id')->limit(500)->get()
            ->each(function (DigiAutopay $autopay) use (&$sent, $now) {
                if ($this->remind($autopay, $now)) {
                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * One reminder for one plan that was never approved. Also what Head Office's "Send approval
     * reminder" does (user 2026-12-23) — that one is not held back by the two-reminder limit, the
     * three days or the hours. False when nothing was sent: the plan was approved after all, the
     * saver already runs a plan for that metal, or the distributor is gone.
     */
    public function remind(DigiAutopay $autopay, ?Carbon $now = null): bool
    {
        $now ??= Carbon::now();
        if ($autopay->status !== DigiAutopay::STATUS_CREATED || ! $autopay->member) {
            return false;
        }
        try {
            $this->sync($autopay);
        } catch (\Throwable $e) {
            Log::warning('AutoPay sync failed for plan ' . $autopay->id . ': ' . $e->getMessage());
        }
        $autopay->refresh();
        // approved after all, or a plan for this metal is already running
        if ($autopay->status !== DigiAutopay::STATUS_CREATED
            || DigiAutopay::where('member_id', $autopay->member_id)->where('metal', $autopay->metal)->whereIn('status', DigiAutopay::LIVE)->exists()) {
            return false;
        }
        Notifier::to($autopay->member, 'wallet', 'Your Daily AutoPay is not active yet',
            'You started a daily Digi ' . ucfirst($autopay->metal) . ' AutoPay of ₹' . Money::group((float) $autopay->amount)
                . ' but the approval in your UPI app was not completed. Tap to start it again — you can cancel any time.',
            route: '/digimarket/autopay');
        $autopay->update(['approval_reminders' => (int) $autopay->approval_reminders + 1, 'approval_reminded_at' => $now]);

        return true;
    }

    /** Plans whose end date has come: closed, and the saver is told (board 2026-12-04). */
    public function finishEnded(?Carbon $today = null): int
    {
        $today ??= Carbon::today();
        $n = 0;
        DigiAutopay::whereIn('status', DigiAutopay::LIVE)->whereNotNull('ends_on')->whereDate('ends_on', '<=', $today->toDateString())
            ->with('member')->orderBy('id')
            ->each(function (DigiAutopay $autopay) use (&$n) {
                $autopay->update(['status' => DigiAutopay::STATUS_CANCELLED, 'ended_at' => now(), 'ended_reason' => 'Plan period completed']);
                if ($autopay->member) {
                    Notifier::to($autopay->member, 'wallet', 'AutoPay completed',
                        'Your daily Digi ' . ucfirst($autopay->metal) . ' AutoPay of ₹' . Money::group((float) $autopay->amount)
                            . ' has reached its end date. Start a new one from Digi Market to keep saving.', route: '/digimarket');
                }
                $n++;
            });

        return $n;
    }

    protected function raise(DigiAutopay $autopay, Carbon $today): bool
    {
        $member = $autopay->member;
        $paise = (int) round((float) $autopay->amount * 100);
        $notes = ['purpose' => 'digi_autopay', 'autopay_id' => (string) $autopay->id, 'member_code' => (string) $member->member_code];

        $order = $this->call('post', '/orders', [
            'amount' => $paise, 'currency' => 'INR', 'payment_capture' => true,
            'receipt' => 'DGA-' . $autopay->id . '-' . $today->format('ymd'), 'notes' => $notes,
        ]);
        if (empty($order['id'])) {
            return false;
        }
        $charge = DigiAutopayCharge::create([
            'digi_autopay_id' => $autopay->id,
            'member_id' => $member->id,
            'raised_on' => $today->toDateString(),
            'amount' => $autopay->amount,
            'razorpay_order_id' => $order['id'],
            'status' => DigiAutopayCharge::STATUS_RAISED,
        ]);
        $autopay->update(['last_raised_on' => $today->toDateString()]);

        $payment = $this->call('post', '/payments/create/recurring', [
            'email' => $member->email ?: 'autopay+' . $member->id . '@lordicl.com',
            'contact' => preg_replace('/\D+/', '', (string) $member->phone),
            'amount' => $paise,
            'currency' => 'INR',
            'order_id' => $order['id'],
            'customer_id' => $autopay->razorpay_customer_id,
            'token' => $autopay->razorpay_token_id,
            'recurring' => true,
            'method' => 'upi',
            'description' => 'Daily Digi ' . ucfirst($autopay->metal) . ' AutoPay',
            'notes' => $notes,
        ], $error);
        if (empty($payment['razorpay_payment_id'])) {
            $charge->update(['status' => DigiAutopayCharge::STATUS_FAILED, 'failure_reason' => mb_substr((string) ($error ?: 'The debit could not be raised.'), 0, 255)]);

            return false;
        }
        $charge->update(['razorpay_payment_id' => $payment['razorpay_payment_id']]);

        return true;
    }

    /**
     * Ask Razorpay for the truth (board 2026-12-04). The webhooks are the fast path, but a plan
     * must never hang on one that did not arrive: this reads the mandate's state and the state
     * of every debit still "on the way", and applies them exactly as the webhooks would.
     * Safe to call any number of times.
     *
     * @return array{mandate: ?string, settled: int}
     */
    public function sync(DigiAutopay $autopay): array
    {
        $mandate = null;
        $settled = 0;

        if ($autopay->razorpay_customer_id && ! in_array($autopay->status, [DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED], true)) {
            $tokens = (array) ($this->call('get', '/customers/' . $autopay->razorpay_customer_id . '/tokens')['items'] ?? []);
            // the plan's own mandate; before the app told us its id, the customer's UPI mandate of that ceiling
            $token = collect($tokens)->first(fn ($t) => $autopay->razorpay_token_id
                ? ($t['id'] ?? null) === $autopay->razorpay_token_id
                : ($t['method'] ?? null) === 'upi' && (int) ($t['max_amount'] ?? 0) === (int) round((float) $autopay->amount * 100));
            if ($token) {
                $mandate = (string) ($token['recurring_details']['status'] ?? $token['status'] ?? '');
                $event = match ($mandate) {
                    'confirmed' => in_array($autopay->status, [DigiAutopay::STATUS_ACTIVE], true) ? null : 'token.confirmed',
                    'paused' => $autopay->status === DigiAutopay::STATUS_PAUSED ? null : 'token.paused',
                    'rejected' => 'token.rejected',
                    'cancelled' => 'token.cancelled',
                    default => null,   // initiated / cancellation_initiated: nothing final yet
                };
                if ($event) {
                    if (blank($autopay->razorpay_token_id)) {
                        $autopay->update(['razorpay_token_id' => $token['id']]);
                    }
                    $this->tokenEvent($event, ['id' => $token['id'], 'customer_id' => $autopay->razorpay_customer_id]);
                }
            }
        }

        foreach (DigiAutopayCharge::where('digi_autopay_id', $autopay->id)->where('status', DigiAutopayCharge::STATUS_RAISED)->get() as $charge) {
            $payment = $charge->razorpay_payment_id
                ? $this->call('get', '/payments/' . $charge->razorpay_payment_id)
                : collect((array) ($this->call('get', '/orders/' . $charge->razorpay_order_id . '/payments')['items'] ?? []))
                    ->sortByDesc(fn ($p) => ($p['status'] ?? '') === 'captured' ? 1 : 0)->first();
            if (! is_array($payment) || empty($payment['id'])) {
                continue;
            }
            $payment['order_id'] = $payment['order_id'] ?? $charge->razorpay_order_id;
            if (($payment['status'] ?? null) === 'captured') {
                $this->captured($payment);
                $settled++;
            } elseif (($payment['status'] ?? null) === 'failed') {
                $this->failed($payment);
                $settled++;
            }
        }

        return ['mandate' => $mandate, 'settled' => $settled];
    }

    /** Bring every plan that is not finished up to date (the daily job; also "Check with Razorpay"). */
    public function syncOpen(int $limit = 500): int
    {
        $n = 0;
        DigiAutopay::whereNotIn('status', [DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED])
            ->where(fn ($q) => $q->where('status', '<>', DigiAutopay::STATUS_CREATED)->orWhere('created_at', '>', now()->subDays(2)))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (DigiAutopay $a) use (&$n) {
                try {
                    $this->sync($a);
                    $n++;
                } catch (\Throwable $e) {
                    Log::warning('AutoPay sync failed for plan ' . $a->id . ': ' . $e->getMessage());
                }
            });

        return $n;
    }

    /** Is this gateway order one of ours? (webhook routing) */
    public function owns(?string $orderId): bool
    {
        return $orderId !== null && DigiAutopayCharge::where('razorpay_order_id', $orderId)->exists();
    }

    /** `payment.captured` — the money has arrived: buy the metal at the rate of this moment. */
    public function captured(array $payment): void
    {
        $orderId = $payment['order_id'] ?? null;
        $paymentId = $payment['id'] ?? null;
        if (! $orderId || ! $paymentId) {
            return;
        }
        DB::transaction(function () use ($orderId, $paymentId, $payment) {
            $charge = DigiAutopayCharge::where('razorpay_order_id', $orderId)->lockForUpdate()->first();
            if (! $charge || $charge->status === DigiAutopayCharge::STATUS_CAPTURED) {
                return;   // not ours, or already credited (webhooks are retried)
            }
            $autopay = $charge->autopay;
            $member = $charge->member;
            if (! $autopay || ! $member) {
                return;
            }
            // what was actually paid, never more than the plan's amount
            $paid = isset($payment['amount']) ? min((float) $charge->amount, round(((int) $payment['amount']) / 100, 2)) : (float) $charge->amount;
            $purchase = $this->market->creditAutopay($member, $autopay->metal, $paid, $paymentId);
            $charge->update(['status' => DigiAutopayCharge::STATUS_CAPTURED, 'razorpay_payment_id' => $paymentId,
                'digi_gold_purchase_id' => $purchase->id, 'failure_reason' => null]);
            if (! empty($payment['token_id']) && blank($autopay->razorpay_token_id)) {
                $autopay->update(['razorpay_token_id' => $payment['token_id']]);
            }
        });
    }

    /** `payment.failed` — that day's debit did not go through; the plan itself runs on. */
    public function failed(array $payment): void
    {
        $orderId = $payment['order_id'] ?? null;
        $charge = $orderId ? DigiAutopayCharge::where('razorpay_order_id', $orderId)->first() : null;
        if (! $charge || $charge->status !== DigiAutopayCharge::STATUS_RAISED) {
            return;
        }
        $charge->update(['status' => DigiAutopayCharge::STATUS_FAILED, 'razorpay_payment_id' => $payment['id'] ?? $charge->razorpay_payment_id,
            'failure_reason' => mb_substr((string) ($payment['error_description'] ?? 'The bank declined the debit.'), 0, 255)]);
        Notifier::to($charge->member, 'wallet', 'AutoPay debit failed',
            'Your daily Digi ' . ucfirst((string) $charge->autopay?->metal) . ' AutoPay of ₹' . Money::group((float) $charge->amount)
                . ' could not be debited. Nothing was bought for that day; the next day is tried as usual.',
            route: '/digimarket');
    }

    /** `token.*` webhooks — the life of the mandate itself. */
    public function tokenEvent(string $event, array $token): void
    {
        $tokenId = $token['id'] ?? null;
        if (! $tokenId) {
            return;
        }
        $autopay = DigiAutopay::where('razorpay_token_id', $tokenId)->first()
            // the token id may reach us here before the app reports back
            ?? (! empty($token['customer_id'])
                ? DigiAutopay::where('razorpay_customer_id', $token['customer_id'])->whereNull('razorpay_token_id')
                    ->whereIn('status', [DigiAutopay::STATUS_CREATED, DigiAutopay::STATUS_PENDING])->latest('id')->first()
                : null);
        if (! $autopay || in_array($autopay->status, [DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED], true)) {
            return;
        }
        $metal = ucfirst($autopay->metal);
        $amount = '₹' . Money::group((float) $autopay->amount);

        match ($event) {
            'token.confirmed' => (function () use ($autopay, $tokenId, $metal, $amount) {
                $resumed = $autopay->status === DigiAutopay::STATUS_PAUSED;
                $autopay->update(['status' => DigiAutopay::STATUS_ACTIVE, 'razorpay_token_id' => $tokenId, 'activated_at' => $autopay->activated_at ?? now()]);
                Notifier::to($autopay->member, 'wallet', $resumed ? 'AutoPay resumed' : 'AutoPay is active',
                    $amount . ' will be invested in Digi ' . $metal . ' every day. You can cancel any time from Digi Market or your UPI app.',
                    route: '/digimarket');
            })(),
            'token.paused' => $autopay->update(['status' => DigiAutopay::STATUS_PAUSED]),
            'token.rejected' => $autopay->update(['status' => DigiAutopay::STATUS_REJECTED, 'ended_at' => now(), 'ended_reason' => 'Mandate rejected in the UPI app']),
            'token.cancelled' => (function () use ($autopay, $metal) {
                $autopay->update(['status' => DigiAutopay::STATUS_CANCELLED, 'ended_at' => now(), 'ended_reason' => 'Mandate cancelled']);
                Notifier::to($autopay->member, 'wallet', 'AutoPay cancelled',
                    'Your daily Digi ' . $metal . ' AutoPay has been cancelled. No further amount will be debited.', route: '/digimarket');
            })(),
            default => null,
        };
    }

    /** One Razorpay call; null (and a log line) on failure. */
    protected function call(string $method, string $path, array $body = [], ?string &$error = null): ?array
    {
        try {
            $res = Http::withOptions(['verify' => app_ca()])
                ->withBasicAuth((string) config('services.razorpay.key'), (string) config('services.razorpay.secret'))
                ->timeout(25)
                ->{$method}('https://api.razorpay.com/v1' . $path, $body);
            if ($res->failed()) {
                $error = (string) ($res->json('error.description') ?: 'HTTP ' . $res->status());
                Log::warning("Razorpay {$method} {$path} failed: {$error}");

                return null;
            }

            return (array) $res->json();
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            Log::warning("Razorpay {$method} {$path} failed: {$error}");

            return null;
        }
    }
}
