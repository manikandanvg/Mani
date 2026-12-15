<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\SavingGoal;
use App\Services\Payment\DigiAutopayService;
use App\Services\Wallet\DigiMarketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Goal-based saving (board 2026-12-02, app): "40 g of gold by the wedding". A goal is a target
 * weight and a date on the Digi Market purse of one metal; the purse itself is the progress.
 * The answer carries what to put aside each day at today's rate, so the app can offer a daily
 * AutoPay of exactly that amount.
 *
 *   GET    /digimarket/goals
 *   POST   /digimarket/goals            {title, metal, target_grams, target_date}
 *   DELETE /digimarket/goals/{goal}     close it (nothing is sold or moved)
 */
class SavingGoalController extends Controller
{
    public function __construct(protected DigiMarketService $market)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $wallet = $member->wallet()->first();

        $goals = SavingGoal::where('member_id', $member->id)->orderByRaw("case status when 'active' then 0 else 1 end")->latest('id')->limit(30)->get();
        // the purse reached the target: mark it once, congratulate once
        foreach ($goals->where('status', SavingGoal::ACTIVE) as $goal) {
            $held = (float) ($wallet?->{$this->market->gramsColumn($goal->metal)} ?? 0);
            if ($held + 0.00005 >= (float) $goal->target_grams) {
                $goal->update(['status' => SavingGoal::ACHIEVED, 'achieved_at' => now()]);
                \App\Services\Push\Notifier::to($member, 'wallet', 'Goal reached — ' . $goal->title,
                    'Your Digi ' . ucfirst($goal->metal) . ' purse now holds ' . number_format($held, 4) . ' g — the '
                        . rtrim(rtrim(number_format((float) $goal->target_grams, 4), '0'), '.') . ' g you set out to save.',
                    route: '/digimarket');
            }
        }

        return response()->json(['data' => $goals->map(fn (SavingGoal $g) => $this->present($g, $wallet))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'metal' => ['required', 'in:gold,silver'],
            'target_grams' => ['required', 'numeric', 'min:0.1', 'max:100000'],
            'target_date' => ['required', 'date', 'after:today'],
        ]);
        abort_if(SavingGoal::where('member_id', $member->id)->where('metal', $data['metal'])->where('status', SavingGoal::ACTIVE)->exists(), 422,
            'You already have a ' . $data['metal'] . ' goal. Close it before setting another.');

        $wallet = $member->wallet()->first();
        $held = (float) ($wallet?->{$this->market->gramsColumn($data['metal'])} ?? 0);
        abort_if($held >= (float) $data['target_grams'], 422, 'Your purse already holds ' . number_format($held, 4) . ' g — set a higher target.');

        $goal = SavingGoal::create($data + ['member_id' => $member->id, 'start_grams' => $held, 'status' => SavingGoal::ACTIVE]);

        return response()->json(['goal' => $this->present($goal, $wallet)], 201);
    }

    public function destroy(Request $request, SavingGoal $goal): JsonResponse
    {
        $member = $this->member($request);
        abort_unless((int) $goal->member_id === (int) $member->id, 404);
        if ($goal->status === SavingGoal::ACTIVE) {
            $goal->update(['status' => SavingGoal::CLOSED]);
        }

        return response()->json(['ok' => true]);
    }

    protected function present(SavingGoal $g, $wallet): array
    {
        $held = (float) ($wallet?->{$this->market->gramsColumn($g->metal)} ?? 0);
        $target = (float) $g->target_grams;
        $left = max(0.0, round($target - $held, 4));
        $days = max(1, (int) Carbon::today()->diffInDays($g->target_date, false));
        $overdue = $g->target_date->lt(Carbon::today());
        try {
            $rate = $this->market->dgRate($g->metal);
        } catch (\RuntimeException) {
            $rate = 0.0;
        }
        // what to put aside each day at today's rate, in whole rupees
        $daily = $rate > 0 && $left > 0 ? (int) ceil($left * $rate / $days) : 0;

        return [
            'id' => $g->id,
            'title' => $g->title,
            'metal' => $g->metal,
            'status' => $g->status,
            'target_grams' => $target,
            'target_date' => $g->target_date->toDateString(),
            'held_grams' => round($held, 4),
            'left_grams' => $left,
            'progress_pct' => $target > 0 ? (int) min(100, floor($held / $target * 100)) : 0,
            'days_left' => $overdue ? 0 : $days,
            'overdue' => $overdue && $g->status === SavingGoal::ACTIVE,
            'rate' => $rate,
            'value_left' => round($left * $rate, 2),
            'daily_amount' => $daily,
            'monthly_amount' => $daily * 30,
            // can a daily AutoPay carry it? (₹100 – ₹15,000 a day)
            'autopay_amount' => $daily > 0 ? max(DigiAutopayService::MIN_AMOUNT, min(DigiAutopayService::MAX_AMOUNT, $daily)) : null,
            'autopay_covers' => $daily > 0 && $daily <= DigiAutopayService::MAX_AMOUNT,
        ];
    }

    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }
}
