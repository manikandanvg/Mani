<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DigiAutopay;
use App\Models\DigiAutopayCharge;
use App\Models\Member;
use App\Services\Payment\DigiAutopayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Digi Market AutoPay (board 2026-12-02, app only): a fixed amount invested in gold or silver
 * every day through a UPI AutoPay mandate. Amount plans only.
 *
 *   GET  /digimarket/autopay                  my plans + limits
 *   POST /digimarket/autopay                  {metal, amount} → plan + Razorpay Checkout options
 *   POST /digimarket/autopay/{autopay}/confirm {razorpay_payment_id, razorpay_order_id, razorpay_signature}
 *   POST /digimarket/autopay/{autopay}/cancel
 */
class DigiAutopayController extends Controller
{
    public function __construct(protected DigiAutopayService $autopay)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $member = $this->member($request);

        // A plan still waiting for the bank is checked with Razorpay as the screen opens (board
        // 2026-12-04), so the app shows the real state even when a webhook went missing.
        DigiAutopay::where('member_id', $member->id)
            ->whereIn('status', [DigiAutopay::STATUS_CREATED, DigiAutopay::STATUS_PENDING])
            ->where('created_at', '>', now()->subDays(7))->latest('id')->limit(3)->get()
            ->each(function (DigiAutopay $a) {
                try {
                    $this->autopay->sync($a);
                } catch (\Throwable) {
                    // the list is still shown; the daily job tries again
                }
            });

        return response()->json([
            'limits' => ['min' => DigiAutopayService::MIN_AMOUNT, 'max' => DigiAutopayService::MAX_AMOUNT],
            'data' => DigiAutopay::where('member_id', $member->id)->where('status', '<>', DigiAutopay::STATUS_CREATED)
                ->with(['charges' => fn ($q) => $q->with('purchase')->limit(30)])
                ->latest('id')->limit(20)->get()
                ->map(fn (DigiAutopay $a) => $this->present($a, true)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'metal' => ['required', 'in:gold,silver'],
            'amount' => ['required', 'numeric', 'min:1'],
        ]);
        $res = $this->autopay->start($member, $data['metal'], (float) $data['amount']);

        return response()->json(['autopay' => $this->present($res['autopay']), 'payment' => $res['checkout']], 201);
    }

    public function confirm(Request $request, DigiAutopay $autopay): JsonResponse
    {
        $this->own($request, $autopay);
        $data = $request->validate([
            'razorpay_payment_id' => 'required|string',
            'razorpay_order_id' => 'required|string',
            'razorpay_signature' => 'required|string',
        ]);
        abort_unless($autopay->razorpay_order_id === $data['razorpay_order_id'], 422, 'This approval does not belong to this AutoPay.');

        return response()->json(['autopay' => $this->present($this->autopay->confirm($autopay, $data['razorpay_payment_id'], $data['razorpay_signature']))]);
    }

    public function cancel(Request $request, DigiAutopay $autopay): JsonResponse
    {
        $this->own($request, $autopay);

        return response()->json(['autopay' => $this->present($this->autopay->cancel($autopay))]);
    }

    protected function present(DigiAutopay $a, bool $withCharges = false): array
    {
        return [
            'id' => $a->id,
            'metal' => $a->metal,
            'amount' => (float) $a->amount,
            'status' => $a->status,
            'started_on' => optional($a->activated_at ?? $a->created_at)->toDateString(),
            'ends_on' => optional($a->ends_on)->toDateString(),          // the plan's own end date (goal date, else ten years)
            'ended_on' => optional($a->ended_at)->toDateString(),
            'ended_reason' => $a->ended_reason,
        ] + ($withCharges ? [
            'invested' => round((float) $a->charges->where('status', DigiAutopayCharge::STATUS_CAPTURED)->sum('amount'), 2),
            'grams' => round((float) $a->charges->sum(fn (DigiAutopayCharge $c) => (float) ($c->purchase?->grams ?? 0)), 4),
            'charges' => $a->charges->map(fn (DigiAutopayCharge $c) => [
                'date' => optional($c->raised_on)->toDateString(),
                'amount' => (float) $c->amount,
                'status' => $c->status,                                   // raised | captured | failed
                'grams' => $c->purchase ? (float) $c->purchase->grams : null,
                'rate' => $c->purchase ? (float) $c->purchase->rate : null,
                'failure_reason' => $c->failure_reason,
            ])->values(),
        ] : []);
    }

    protected function own(Request $request, DigiAutopay $autopay): void
    {
        abort_unless((int) $autopay->member_id === (int) $this->member($request)->id, 404);
    }

    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }
}
