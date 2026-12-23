<?php

namespace Tests\Feature;

use App\Models\DigiAutopay;
use App\Models\DigiAutopayCharge;
use App\Models\DigiGoldPurchase;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\Rank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Board 2026-12-02 — Digi Market AutoPay: a daily AMOUNT through a UPI mandate. The gateway is
 * faked; nothing here reaches Razorpay.
 */
class DigiAutopayTest extends TestCase
{
    use RefreshDatabase;

    protected Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay.key' => 'rzp_test_x', 'services.razorpay.secret' => 'secret', 'services.razorpay.webhook_secret' => 'whsec']);
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'AP1', 'name' => 'Saver', 'phone' => '9000000801',
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        // DG rate = live rate + 3 % GST (board 2026-12-15): this live rate gives a round ₹10,000 a gram
        LiveRate::create(['country' => 'IN', 'gold' => 9708.74, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);

        $n = 0;
        Http::fake([
            'api.razorpay.com/v1/customers' => Http::response(['id' => 'cust_1']),
            'api.razorpay.com/v1/orders' => function () use (&$n) {
                return Http::response(['id' => 'order_' . (++$n), 'amount' => 50000, 'currency' => 'INR']);
            },
            'api.razorpay.com/v1/payments/create/recurring' => Http::response(['razorpay_payment_id' => 'pay_daily']),
            'api.razorpay.com/v1/payments/*' => Http::response(['id' => 'pay_auth', 'order_id' => 'order_1', 'status' => 'authorized', 'token_id' => 'token_1']),
            'api.razorpay.com/v1/customers/*/tokens/*/cancel' => Http::response(['status' => 'cancellation_initiated']),
            // what Razorpay answers when asked directly (the check that does not wait for a webhook)
            'api.razorpay.com/v1/customers/*/tokens' => fn () => Http::response(['items' => $this->tokens]),
            'api.razorpay.com/v1/orders/*/payments' => fn () => Http::response(['items' => $this->orderPayments]),
        ]);
    }

    /** Mandates Razorpay reports for the customer, and payments it reports for an order. */
    protected array $tokens = [];

    protected array $orderPayments = [];

    /** The case seen on live on 2026-12-03: mandate confirmed and ₹ captured at Razorpay, no webhook reached us. */
    public function test_a_plan_whose_webhooks_never_arrived_is_brought_up_to_date_by_asking_razorpay(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        $id = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->json('autopay.id');
        $plan = DigiAutopay::findOrFail($id);
        $this->assertSame(DigiAutopay::STATUS_CREATED, $plan->status);
        $this->assertNull($plan->razorpay_token_id);

        // Razorpay knows the mandate is confirmed and the first payment captured
        $this->tokens = [
            ['id' => 'token_other', 'method' => 'card', 'max_amount' => 50000],
            ['id' => 'token_live', 'method' => 'upi', 'max_amount' => 50000, 'recurring_details' => ['status' => 'confirmed']],
        ];
        $this->orderPayments = [['id' => 'pay_first', 'status' => 'captured', 'amount' => 50000, 'token_id' => 'token_live']];

        $res = app(\App\Services\Payment\DigiAutopayService::class)->sync($plan);
        $this->assertSame('confirmed', $res['mandate']);
        $this->assertSame(1, $res['settled']);

        $plan->refresh();
        $this->assertSame(DigiAutopay::STATUS_ACTIVE, $plan->status);
        $this->assertSame('token_live', $plan->razorpay_token_id);
        $this->assertNotNull($plan->activated_at);
        $this->assertSame(DigiAutopayCharge::STATUS_CAPTURED, $plan->charges()->first()->status);
        $this->assertEquals(0.05, (float) MemberWallet::find($this->member->id)->digi_gold_grams);

        // asking again changes nothing and credits nothing more
        app(\App\Services\Payment\DigiAutopayService::class)->sync($plan);
        $this->assertEquals(0.05, (float) MemberWallet::find($this->member->id)->digi_gold_grams);
        $this->assertSame(1, DigiGoldPurchase::count());

        // the customer cancels in their UPI app and that webhook is missed too: the daily job notices
        $this->tokens = [['id' => 'token_live', 'method' => 'upi', 'max_amount' => 50000, 'recurring_details' => ['status' => 'cancelled']]];
        Carbon::setTestNow(now()->addDay());
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame(DigiAutopay::STATUS_CANCELLED, $plan->fresh()->status);
        $this->assertSame(1, DigiAutopayCharge::count());   // and no debit was raised on a cancelled mandate
        Carbon::setTestNow();
    }

    /** Board 2026-12-04: a plan for a goal ends on the goal's date; without a goal it runs ten years. */
    public function test_a_plan_for_a_goal_ends_on_the_goal_date_and_others_run_ten_years(): void
    {
        Carbon::setTestNow('2026-12-04 10:00:00');
        Sanctum::actingAs($this->member, ['*']);

        // silver has no goal: the mandate runs its ten years
        $res = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'silver', 'amount' => 200])->assertCreated();
        $this->assertSame('2036-12-04', $res->json('autopay.ends_on'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/orders') && isset($req['token'])
            && $req['token']['expire_at'] === Carbon::parse('2036-12-04')->endOfDay()->timestamp);

        // gold has a goal: the mandate ends on the goal's date
        $goal = \App\Models\SavingGoal::create(['member_id' => $this->member->id, 'title' => 'Wedding', 'metal' => 'gold',
            'target_grams' => 40, 'start_grams' => 0, 'target_date' => '2027-03-14', 'status' => 'active']);
        $gold = DigiAutopay::findOrFail($this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->json('autopay.id'));
        $this->assertSame('2027-03-14', $gold->ends_on->toDateString());
        $this->assertSame($goal->id, (int) $gold->saving_goal_id);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/orders') && isset($req['token'])
            && $req['token']['expire_at'] === Carbon::parse('2027-03-14')->endOfDay()->timestamp);
        $gold->update(['status' => DigiAutopay::STATUS_ACTIVE, 'razorpay_token_id' => 'token_g']);
        $this->tokens = [['id' => 'token_g', 'method' => 'upi', 'max_amount' => 50000, 'recurring_details' => ['status' => 'confirmed']]];

        // the day before the end: still debited
        Carbon::setTestNow('2027-03-13 08:00:00');
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertTrue(DigiAutopayCharge::where('digi_autopay_id', $gold->id)->whereDate('raised_on', '2027-03-13')->exists());

        // the end date: closed, told once, nothing more raised
        Carbon::setTestNow('2027-03-14 08:00:00');
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $gold->refresh();
        $this->assertSame(DigiAutopay::STATUS_CANCELLED, $gold->status);
        $this->assertSame('Plan period completed', $gold->ended_reason);
        $this->assertFalse(DigiAutopayCharge::where('digi_autopay_id', $gold->id)->whereDate('raised_on', '2027-03-14')->exists());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('notifications')->where('data', 'like', '%AutoPay completed%')->count());

        // a plan from before this rule (no end date) runs on
        $old = DigiAutopay::create(['member_id' => $this->member->id, 'metal' => 'gold', 'amount' => 100, 'status' => DigiAutopay::STATUS_ACTIVE,
            'razorpay_customer_id' => 'cust_1', 'razorpay_token_id' => 'token_old']);
        $this->tokens = [['id' => 'token_old', 'method' => 'upi', 'max_amount' => 10000, 'recurring_details' => ['status' => 'confirmed']]];
        Carbon::setTestNow('2027-03-15 08:00:00');
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame(DigiAutopay::STATUS_ACTIVE, $old->fresh()->status);
        $this->assertTrue(DigiAutopayCharge::where('digi_autopay_id', $old->id)->exists());
        Carbon::setTestNow();
    }

    /** Board 2026-12-04: started but never approved → reminded after half an hour and once more, never at night. */
    public function test_an_approval_that_was_not_completed_is_reminded_twice_and_no_more(): void
    {
        $count = fn () => \Illuminate\Support\Facades\DB::table('notifications')->where('data', 'like', '%not active yet%')->count();
        Carbon::setTestNow('2026-12-04 20:58:00');
        Sanctum::actingAs($this->member, ['*']);
        $plan = DigiAutopay::findOrFail($this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->json('autopay.id'));

        // too soon
        Carbon::setTestNow('2026-12-04 21:10:00');
        $this->artisan('digi:autopay-remind')->assertSuccessful();
        $this->assertSame(0, $count());

        // half an hour has passed, but it is night: it waits for the morning
        Carbon::setTestNow('2026-12-04 21:40:00');
        $this->artisan('digi:autopay-remind')->assertSuccessful();
        $this->assertSame(0, $count());

        Carbon::setTestNow('2026-12-05 08:05:00');
        $this->artisan('digi:autopay-remind')->expectsOutputToContain('reminders sent: 1')->assertSuccessful();
        $this->assertSame(1, $count());
        $this->artisan('digi:autopay-remind')->assertSuccessful();   // ten minutes later: not again
        $this->assertSame(1, $count());

        // the next day once more, then never again
        Carbon::setTestNow('2026-12-06 09:00:00');
        $this->artisan('digi:autopay-remind')->assertSuccessful();
        $this->assertSame(2, $count());
        Carbon::setTestNow('2026-12-07 07:30:00');
        $this->artisan('digi:autopay-remind')->assertSuccessful();
        $this->assertSame(2, $count());
        $this->assertSame(2, (int) $plan->fresh()->approval_reminders);

        // a plan Razorpay shows as approved (the webhook was missed) is made active, not reminded
        Carbon::setTestNow('2026-12-08 10:00:00');
        $silver = DigiAutopay::findOrFail($this->postJson('/api/v1/digimarket/autopay', ['metal' => 'silver', 'amount' => 200])->json('autopay.id'));
        $this->tokens = [['id' => 'token_s', 'method' => 'upi', 'max_amount' => 20000, 'recurring_details' => ['status' => 'confirmed']]];
        Carbon::setTestNow('2026-12-08 11:00:00');
        $this->artisan('digi:autopay-remind')->assertSuccessful();
        $this->assertSame(DigiAutopay::STATUS_ACTIVE, $silver->fresh()->status);
        $this->assertSame(2, $count());

        // user 2026-12-23: Head Office sends it once more by hand — past the two reminders and the three days
        Carbon::setTestNow('2026-12-23 22:30:00');
        $this->tokens = [];
        $silver = $silver->fresh();
        $this->actingAs(\App\Models\User::forceCreate(['name' => 'Admin', 'email' => 'hq2@example.test', 'password' => bcrypt('x'), 'status' => 'active']));
        $page = \App\Filament\Resources\DigiAutopayResource\Pages\ListDigiAutopays::class;
        \Livewire\Livewire::test($page)
            ->assertTableActionVisible('remind', $plan)
            ->assertTableActionHidden('remind', $silver)
            ->callTableAction('remind', $plan);
        $this->assertSame(3, $count());
        $this->assertSame(3, (int) $plan->fresh()->approval_reminders);
        // several at once: the active plan is skipped
        \Livewire\Livewire::test($page)->callTableBulkAction('remind', [$plan, $silver]);
        $this->assertSame(4, $count());
        Carbon::setTestNow();
    }

    protected function webhook(array $payload)
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/webhooks/razorpay', [], [], [], [
            'HTTP_X-Razorpay-Signature' => hash_hmac('sha256', $raw, 'whsec'), 'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    protected function payment(string $event, string $orderId, string $paymentId, int $paise = 50000)
    {
        return $this->webhook(['event' => $event, 'payload' => ['payment' => ['entity' => [
            'id' => $paymentId, 'order_id' => $orderId, 'amount' => $paise, 'status' => 'captured', 'error_description' => 'Insufficient balance',
        ]]]]);
    }

    public function test_a_daily_amount_plan_runs_from_mandate_to_gold(): void
    {
        Sanctum::actingAs($this->member, ['*']);

        $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 50])->assertStatus(422);       // below ₹100
        $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 20000])->assertStatus(422);    // above ₹15,000

        $res = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->assertCreated();
        $res->assertJsonPath('payment.recurring', '1')->assertJsonPath('payment.order_id', 'order_1')->assertJsonPath('payment.customer_id', 'cust_1');
        $id = $res->json('autopay.id');
        // the mandate asked of the bank: daily, ceiling = the daily amount, UPI
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/orders') && ($r['token']['frequency'] ?? null) === 'daily'
            && $r['token']['max_amount'] === 50000 && $r['method'] === 'upi');

        // the app comes back from Checkout
        $sig = hash_hmac('sha256', 'order_1|pay_auth', 'secret');
        $this->postJson("/api/v1/digimarket/autopay/{$id}/confirm", ['razorpay_payment_id' => 'pay_auth', 'razorpay_order_id' => 'order_1', 'razorpay_signature' => 'bad'])
            ->assertStatus(422);
        $this->postJson("/api/v1/digimarket/autopay/{$id}/confirm", ['razorpay_payment_id' => 'pay_auth', 'razorpay_order_id' => 'order_1', 'razorpay_signature' => $sig])
            ->assertOk()->assertJsonPath('autopay.status', 'pending');
        $this->assertSame(0, DigiGoldPurchase::count());   // nothing is credited before the money is captured

        // the bank confirms the mandate; the first payment is captured → the first day's gold
        $this->webhook(['event' => 'token.confirmed', 'payload' => ['token' => ['entity' => ['id' => 'token_1', 'customer_id' => 'cust_1']]]])->assertOk();
        $this->assertSame(DigiAutopay::STATUS_ACTIVE, DigiAutopay::find($id)->status);
        $this->payment('payment.captured', 'order_1', 'pay_auth')->assertOk();
        $this->payment('payment.captured', 'order_1', 'pay_auth')->assertOk();   // a retried webhook credits nothing more
        $this->assertEquals(0.05, (float) MemberWallet::find($this->member->id)->digi_gold_grams);   // ₹500 at ₹10,000

        // the same day raises no second debit; the next morning raises exactly one
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame(1, DigiAutopayCharge::count());
        Carbon::setTestNow(now()->addDay());
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame(2, DigiAutopayCharge::count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments/create/recurring') && $r['token'] === 'token_1' && $r['amount'] === 50000);

        // the money arrives a day later, when gold costs ₹12,500 — it buys at THAT rate
        LiveRate::create(['country' => 'IN', 'gold' => 12135.92, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
        \Illuminate\Support\Once::flush();   // the rate is remembered per request; this is a new one
        $this->payment('payment.captured', 'order_2', 'pay_daily')->assertOk();
        $this->assertEquals(0.09, (float) MemberWallet::find($this->member->id)->digi_gold_grams);   // 0.05 + 0.04
        $this->assertSame('autopay', DigiGoldPurchase::latest('id')->first()->funding);

        $this->getJson('/api/v1/digimarket/autopay')->assertOk()
            ->assertJsonPath('data.0.invested', 1000)->assertJsonPath('data.0.charges.0.status', 'captured');
        Carbon::setTestNow();
    }

    public function test_a_failed_debit_credits_nothing_and_a_cancelled_plan_stops(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        $id = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'silver', 'amount' => 200])->json('autopay.id');
        $this->webhook(['event' => 'token.confirmed', 'payload' => ['token' => ['entity' => ['id' => 'token_1', 'customer_id' => 'cust_1']]]]);

        $this->payment('payment.failed', 'order_1', 'pay_auth', 20000)->assertOk();
        $this->assertSame(DigiAutopayCharge::STATUS_FAILED, DigiAutopayCharge::first()->status);
        $this->assertSame(0, DigiGoldPurchase::count());

        // one plan a metal while it is alive
        $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'silver', 'amount' => 300])->assertStatus(422);

        $this->postJson("/api/v1/digimarket/autopay/{$id}/cancel")->assertOk()->assertJsonPath('autopay.status', 'cancelled');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/customers/cust_1/tokens/token_1/cancel'));

        Carbon::setTestNow(now()->addDay());
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame(1, DigiAutopayCharge::count());   // nothing raised for a cancelled plan
        Carbon::setTestNow();
    }

    public function test_a_plan_of_another_distributor_is_not_reachable(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        $id = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->json('autopay.id');

        $other = Member::forceCreate(['member_code' => 'AP2', 'name' => 'Other', 'phone' => '9000000802', 'joined_on' => '2026-01-01',
            'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        Sanctum::actingAs($other, ['*']);
        $this->postJson("/api/v1/digimarket/autopay/{$id}/cancel")->assertNotFound();
    }

    /** Board 2026-12-04: Head Office sees the plans and whether the server's timer runs. */
    public function test_admin_page_lists_plans_and_tells_whether_the_timer_runs(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        $id = $this->postJson('/api/v1/digimarket/autopay', ['metal' => 'gold', 'amount' => 500])->json('autopay.id');
        $this->webhook(['event' => 'token.confirmed', 'payload' => ['token' => ['entity' => ['id' => 'token_1', 'customer_id' => 'cust_1']]]]);

        $page = \App\Filament\Resources\DigiAutopayResource\Pages\ListDigiAutopays::class;
        \Illuminate\Support\Facades\Cache::forget('scheduler:last-run');
        \Illuminate\Support\Facades\Cache::forget('cron:last-run');
        $this->assertFalse($page::timer()['ok']);
        $this->assertStringContainsString('NOT running', $page::timer()['label']);

        // the every-minute scheduler stamps its heartbeat
        \Illuminate\Support\Facades\Cache::forever('scheduler:last-run', now()->toIso8601String());
        $this->assertTrue($page::timer()['ok']);
        // …and a stale one is not mistaken for a running timer
        \Illuminate\Support\Facades\Cache::forever('scheduler:last-run', now()->subHours(3)->toIso8601String());
        $this->assertFalse($page::timer()['ok']);
        // the once-a-day cron counts too
        \Illuminate\Support\Facades\Cache::forever('cron:last-run', now()->subHours(5)->toIso8601String());
        $this->assertTrue($page::timer()['ok']);

        // the job remembers what it did
        Carbon::setTestNow(now()->addDay());
        $before = DigiAutopayCharge::count();
        $this->artisan('digi:autopay-raise')->assertSuccessful();
        $this->assertSame($before + 1, DigiAutopayCharge::count());
        $this->assertSame(1, \Illuminate\Support\Facades\Cache::get('digi-autopay:last-run')['raised']);
        Carbon::setTestNow();

        $this->actingAs(\App\Models\User::forceCreate(['name' => 'Admin', 'email' => 'hq@example.test', 'password' => bcrypt('x'), 'status' => 'active']));
        $plan = DigiAutopay::findOrFail($id);
        \Livewire\Livewire::test($page)->assertOk()
            ->assertCanSeeTableRecords([$plan])
            ->assertTableActionVisible('cancel', $plan)
            ->callTableAction('cancel', $plan);
        $this->assertSame(DigiAutopay::STATUS_CANCELLED, $plan->fresh()->status);
    }
}
