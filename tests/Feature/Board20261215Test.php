<?php

namespace Tests\Feature;

use App\Filament\Pages\RdCollection;
use App\Filament\Pages\Reports\BranchScorecard;
use App\Filament\Pages\Sales;
use App\Filament\Pages\Track\TrackStock;
use App\Filament\Resources\AdvanceBookingResource\Pages\ManageAdvanceBookings;
use App\Filament\Resources\PurchaseAdvanceResource\Pages\ManagePurchaseAdvances;
use App\Filament\Resources\RdEntryResource\Pages\ListRdEntries;
use App\Filament\Resources\SalesInvoiceResource\Pages\ListSalesInvoices;
use App\Filament\Resources\SocialPostResource\Pages\ListSocialPosts;
use App\Filament\Resources\SupportTicketResource\Pages\ListSupportTickets;
use App\Livewire\SocialPostEngagement;
use App\Livewire\SupportTicketPanel;
use App\Models\AdvanceBooking;
use App\Models\Bond;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\Plan;
use App\Models\PurchaseAdvance;
use App\Models\Rank;
use App\Models\RdEntry;
use App\Models\RedemptionInvoice;
use App\Models\RedemptionLine;
use App\Models\SalesInvoice;
use App\Models\SocialPost;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Vendor;
use App\Services\MemberForceDeleteService;
use App\Services\PurchaseAdvanceService;
use App\Services\RdCollectionService;
use App\Services\SalesCancelService;
use App\Services\SalesService;
use App\Support\AdminTodo;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Board 2026-12-15. */
class Board20261215Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private Member $member;

    private CatalogProduct $cash;

    private CatalogProduct $coin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', 'admin@lordicl.com')->firstOrFail();
        $this->actingAs($this->admin);
        $this->branch = Branch::create(['name' => 'Erode', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()->addMinute()]);
        $this->member = Member::forceCreate(['member_code' => 'LJT01', 'name' => 'Buyer', 'phone' => '9000000001', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::orderBy('depth')->value('id')]);
        $this->cash = CatalogProduct::where('material', 'cash')->first()
            ?? CatalogProduct::create(['code' => 'CASHX', 'name' => ['en' => 'Cash'], 'material' => 'cash', 'gst_pct' => 0, 'is_active' => true]);
        $this->coin = CatalogProduct::create(['code' => 'G1X', 'name' => ['en' => '1 g Gold'], 'material' => 'gold', 'default_weight' => 1,
            'making_charge_pct' => 5, 'wastage_charge_pct' => 5, 'gst_pct' => 3, 'is_active' => true]);
        $this->stock($this->cash, 100000);
        $this->stock($this->coin, 50);
        MemberWallet::create(['member_id' => $this->member->id, 'cash_balance' => 8000]);
    }

    private function stock(CatalogProduct $p, ?float $set = null): float
    {
        $row = Stock::firstOrCreate(['branch_id' => $this->branch->id, 'catalog_product_id' => $p->id, 'order_line_id' => 0], ['quantity' => 0]);
        if ($set !== null) {
            $row->update(['quantity' => $set]);
        }

        return (float) $row->fresh()->quantity;
    }

    private function wallet(): float
    {
        return (float) MemberWallet::find($this->member->id)->cash_balance;
    }

    private function digi(): float
    {
        return (float) $this->branch->fresh()->digi_cash_balance;
    }

    private function plan(array $extra = []): Plan
    {
        return Plan::create($extra + ['code' => 'PPARTX', 'name' => ['en' => 'Partial plan'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0,
            'allocation_bv' => 100, 'allocation' => 75, 'validity_months' => 24, 'cbc_value' => 0, 'cbc_count' => 0,
            'ic_schedule' => [], 'level_schedule' => [], 'level_depth' => 0, 'level_com_duration' => 24, 'billing_margin' => 0, 'is_active' => true]);
    }

    private function code(float $amount, string $purpose = ''): void
    {
        Cache::put('wallet-pay-code:' . $this->branch->id . ':' . $this->member->id . $purpose,
            ['hash' => Hash::make('654321'), 'amount' => $amount, 'attempts' => 0], now()->addMinutes(10));
    }

    private function refused(callable $do, string $why): void
    {
        try {
            $do();
        } catch (HttpException $e) {
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }
        $this->fail('not refused: ' . $why);
    }

    private function cashLine(float $amount): array
    {
        return ['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => $amount, 'rate' => 1, 'net_total' => $amount, 'grand_total' => $amount];
    }

    private function partial(array $cart, float $wallet): SalesInvoice
    {
        return app(SalesService::class)->generateInvoice(['branch_id' => $this->branch->id, 'plan_id' => Plan::where('code', 'PPARTX')->value('id'),
            'customer' => ['member_id' => $this->member->id], 'payment_type' => 'partial', 'wallet_amount' => $wallet, 'wallet_code' => '654321', 'cart' => $cart]);
    }

    public function test_a_bill_is_paid_partly_from_the_wallet_and_partly_in_branch_cash(): void
    {
        $this->plan();
        $this->code(8000);
        $this->refused(fn () => $this->partial([$this->cashLine(10000)], 0), 'Enter the amount taken from the cash wallet');
        $this->refused(fn () => $this->partial([$this->cashLine(8000)], 8000), 'covers the whole');
        $this->assertSame([8000.0, 100000.0, 0], [$this->wallet(), $this->stock($this->cash), SalesInvoice::count()]);

        $invoice = $this->partial([$this->cashLine(10000)], 8000)->fresh();
        $this->assertSame('partial', $invoice->payment_type);
        $this->assertEquals([8000.0, 10000.0, 10000.0], [(float) $invoice->wallet_paid, (float) $invoice->grand_total, (float) $invoice->received]);
        // 8,000 left the wallet, the branch cash covers only the 2,000 it was handed
        $this->assertSame([0.0, 98000.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->digi()]);

        Livewire::test(ListSalesInvoices::class)->loadTable()->filterTable('branch_id', $this->branch->id)
            ->assertSee('Wallet ₹8,000.00 (LJT01) + branch cash ₹2,000.00')
            ->filterTable('payment_type', ['partial'])->assertCanSeeTableRecords([$invoice])
            ->filterTable('payment_type', ['wallet'])->assertCanNotSeeTableRecords([$invoice]);

        app(SalesCancelService::class)->cancel($invoice, $this->admin->id, 'test');
        $this->assertSame([8000.0, 100000.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->digi()]);
    }

    public function test_a_partial_bill_of_cash_and_gold_credits_the_branch_only_for_the_gold_the_wallet_paid(): void
    {
        $this->plan();
        $gold = ['catalog_product_id' => $this->coin->id, 'material' => 'gold', 'qty' => 1, 'weight' => 1, 'rate' => 10000, 'making' => 500, 'wastage' => 500,
            'making_charge_pct' => 5, 'wastage_charge_pct' => 5, 'gst_pct' => 3, 'net_total' => 11000, 'grand_total' => 11330];

        // wallet 8,000 over 5,000 of cash + 11,330 of gold: the cash line first, 3,000 for the gold
        $this->code(8000);
        $invoice = $this->partial([$this->cashLine(5000), $gold], 8000)->fresh();
        $this->assertSame([0.0, 100000.0, 49.0, 3000.0], [$this->wallet(), $this->stock($this->cash), $this->stock($this->coin), $this->digi()]);

        app(SalesCancelService::class)->cancel($invoice, $this->admin->id, 'test');
        $this->assertSame([8000.0, 100000.0, 50.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->stock($this->coin), $this->digi()]);

        // the wallet pays less than the cash line: the rest of it comes out of the branch cash stock
        $this->code(2000);
        $second = $this->partial([$this->cashLine(5000), $gold], 2000)->fresh();
        $this->assertSame([6000.0, 97000.0, 49.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->stock($this->coin), $this->digi()]);
        app(SalesCancelService::class)->cancel($second, $this->admin->id, 'test');
        $this->assertSame([8000.0, 100000.0, 50.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->stock($this->coin), $this->digi()]);

        // a branch without the balance in cash stock cannot make the bill
        $this->stock($this->cash, 1000);
        $this->code(8000);
        $this->refused(fn () => $this->partial([$this->cashLine(10000)], 8000), 'Not enough stock');
        $this->assertSame(8000.0, $this->wallet());
    }

    public function test_the_sales_page_offers_what_the_wallet_holds(): void
    {
        $page = Livewire::test(Sales::class)
            ->set('data.mode', 'existing')->set('data.branch_id', $this->branch->id)->set('data.customer.member_id', $this->member->id)
            ->set('data.cart', ['a' => $this->cashLine(10000)])
            ->set('data.payment_type', 'partial');
        $this->assertSame('LJT01', $page->get('data.wallet_member_code'));
        $this->assertEquals(8000, $page->get('data.wallet_amount'));
        $page->assertSee('Branch cash to collect')->assertSee('2,000.00');
    }

    private function saving(float $value = 5000): Bond
    {
        $plan = $this->plan(['code' => 'GSX', 'type' => 'rd', 'validity_months' => 11, 'renewal_margin' => 0]);

        return Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id,
            'bond_date' => now()->toDateString(), 'value' => $value, 'invoice_no' => 'INV-GSX', 'status' => 'active']);
    }

    public function test_a_gold_saving_renewal_is_paid_from_the_wallet_in_full_or_in_part(): void
    {
        $bond = $this->saving();
        $collect = fn (array $pay) => app(RdCollectionService::class)->collect($pay + ['bond_id' => $bond->id, 'branch_id' => $this->branch->id, 'amount' => 5000]);

        $cash = $collect([]);
        $this->assertSame(['cash', 95000.0], [$cash->fresh()->payment_mode, $this->stock($this->cash)]);

        // a bill's code does not pay a renewal
        $this->code(5000);
        $this->refused(fn () => $collect(['payment_mode' => 'wallet', 'wallet_code' => '654321']), 'send the code first');
        $this->assertSame(1, RdEntry::count());

        $purpose = ':' . RdCollectionService::walletPurpose($bond->id);
        $this->code(5000, $purpose);
        $wallet = $collect(['payment_mode' => 'wallet', 'wallet_code' => '654321'])->fresh();
        $this->assertSame([3000.0, 95000.0, 0.0], [$this->wallet(), $this->stock($this->cash), $this->digi()]);
        $this->assertSame([$this->member->id, 5000.0], [(int) $wallet->wallet_member_id, (float) $wallet->wallet_paid]);

        $this->code(3000, $purpose);
        $partial = $collect(['payment_mode' => 'partial', 'wallet_amount' => 3000, 'wallet_code' => '654321'])->fresh();
        $this->assertSame([0.0, 93000.0], [$this->wallet(), $this->stock($this->cash)]);
        $this->assertEquals(5000.0, (float) $partial->value);

        // nothing is "missing" from the cash stock, and a force close moves only the branch cash
        $this->assertCount(0, RdCollectionService::undeductedEntries(now()->subDay()->toDateString()));
        $this->assertEquals(7000.0, array_sum(array_column(app(MemberForceDeleteService::class)->renewalStock($bond), 'amount')));

        $list = Livewire::test(ListRdEntries::class)->loadTable()->filterTable('branch_id', $this->branch->id)->assertSee('Wallet ₹3,000.00 (LJT01) + branch cash ₹2,000.00');
        $list->filterTable('payment_mode', ['cash'])->assertCanSeeTableRecords([$cash])->assertCanNotSeeTableRecords([$wallet, $partial]);
        $list->filterTable('payment_mode', ['wallet'])->assertCanSeeTableRecords([$wallet])->assertCanNotSeeTableRecords([$cash, $partial]);
        $list->filterTable('payment_mode', ['partial'])->assertCanSeeTableRecords([$partial])->assertCanNotSeeTableRecords([$cash, $wallet]);
    }

    public function test_the_renewal_page_collects_a_partial_payment(): void
    {
        MemberWallet::find($this->member->id)->update(['cash_balance' => 3000]);
        $bond = $this->saving();
        $page = Livewire::test(RdCollection::class)
            ->set('data.branch_id', $this->branch->id)->set('data.cash_stock_id', RdCollectionService::branchCashStock($this->branch->id)->id)
            ->set('data.bond_id', $bond->id)->set('data.payment_mode', 'partial');
        $this->assertSame('LJT01', $page->get('data.wallet_member_code'));
        $this->assertEquals(3000, $page->get('data.wallet_amount'));
        $page->assertSee('Branch cash to collect');

        $page->callFormComponentAction('wallet_code', 'sendWalletCode');
        $this->assertNotNull(Cache::get('wallet-pay-code:' . $this->branch->id . ':' . $this->member->id . ':' . RdCollectionService::walletPurpose($bond->id)));
        $this->code(3000, ':' . RdCollectionService::walletPurpose($bond->id));
        $page->set('data.wallet_code', '654321')->call('save')->assertHasNoFormErrors();
        $this->assertSame(['partial', 3000.0], [RdEntry::first()->payment_mode, (float) RdEntry::first()->wallet_paid]);
        $this->assertSame([0.0, 98000.0], [$this->wallet(), $this->stock($this->cash)]);
    }

    /** Board 2026-12-16: several renewals from one screen, never below zero, and the balance shown is the one left. */
    public function test_renewals_from_one_screen_stop_when_the_cash_stock_is_used_up(): void
    {
        $this->stock($this->cash, 12000);
        $bond = $this->saving();
        $page = Livewire::test(RdCollection::class)->set('data.branch_id', $this->branch->id)
            ->set('data.cash_stock_id', RdCollectionService::branchCashStock($this->branch->id)->id);
        foreach ([7000.0, 2000.0] as $left) {
            $page->set('data.bond_id', $bond->id)->call('save')->assertHasNoFormErrors()->assertNotified('Renewal saved');
            $this->assertSame($left, $this->stock($this->cash));
            $page->assertSee('balance ₹' . \App\Support\Money::group($left));
        }
        $page->set('data.bond_id', $bond->id)->assertSee('Not enough cash stock at this branch')
            ->call('save')->assertNotified('Renewal not saved');
        $this->assertSame([2, 2000.0], [RdEntry::count(), $this->stock($this->cash)]);

        // a partial payment short of branch cash is refused before the wallet code is used
        $purpose = ':' . RdCollectionService::walletPurpose($bond->id);
        $this->code(1000, $purpose);
        $this->refused(fn () => app(RdCollectionService::class)->collect(['bond_id' => $bond->id, 'branch_id' => $this->branch->id, 'amount' => 5000,
            'payment_mode' => 'partial', 'wallet_amount' => 1000, 'wallet_code' => '654321']), 'Not enough cash stock');
        $this->assertNotNull(Cache::get('wallet-pay-code:' . $this->branch->id . ':' . $this->member->id . $purpose));
        $this->assertSame(8000.0, $this->wallet());
    }

    public function test_track_stock_shows_the_movement_that_went_below_zero(): void
    {
        $bond = $this->saving();
        $entry = RdEntry::create(['bond_id' => $bond->id, 'member_id' => $this->member->id, 'paid_on' => '2026-11-10', 'value' => 1500, 'due_count' => 2, 'branch_id' => $this->branch->id]);
        $move = fn (float $change, float $after, string $on, ?int $ref = null) => StockMovement::create(['branch_id' => $this->branch->id,
            'catalog_product_id' => $this->cash->id, 'type' => 'sale', 'qty_change' => $change, 'balance_after' => $after, 'ref_type' => 'rd_entry',
            'ref_id' => $ref, 'moved_on' => $on, 'created_by' => $this->admin->id]);
        $move(-500, 1000, '2026-11-15');
        $move(-1500, -500, '2026-11-10', $entry->id);   // recorded last, with an older bill date
        $this->stock($this->cash, -500);

        $sections = collect(Livewire::test(TrackStock::class)->set('data.branch_id', $this->branch->id)->call('lookup')
            ->assertSee('Went below zero')->get('sections'))->keyBy('heading');
        $crossed = $sections['Where the stock went below zero']['rows'];
        $this->assertCount(1, $crossed);
        $this->assertSame(['Gold Saving renewal', 'INV-GSX · Buyer (LJT01) · Due #2', '', '₹1,500.00', '₹1,000.00', '-₹500.00', $this->admin->name, 'Went below zero'],
            array_slice($crossed[0], 3));
        $this->assertSame($crossed[0], $sections['Recent movements']['rows'][0]);   // the order recorded, not the bill date
        $this->assertSame([0 => true], $sections['Recent movements']['marks']);

        // a coin is counted in pieces, and says so
        StockMovement::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'type' => 'sale', 'qty_change' => -1,
            'balance_after' => 49, 'ref_type' => 'redemption', 'moved_on' => '2026-11-15']);
        $row = collect(Livewire::test(TrackStock::class)->set('data.branch_id', $this->branch->id)->call('lookup')->get('sections'))->last()['rows'][0];
        $this->assertSame(['', '1 pc', '50 pcs', '49 pcs'], array_slice($row, 5, 4));
    }

    public function test_track_stock_opens_on_the_dealers_own_branch(): void
    {
        $dealer = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $dealer->assignRole('distributor');
        $this->actingAs($dealer);
        Livewire::test(TrackStock::class)->assertSet('data.branch_id', $this->branch->id)->call('lookup')->assertHasNoFormErrors()->assertSee('Current stock');
    }

    /** User 2026-12-16: the branch merge is undone — every ticket has its own line, popup and close. */
    public function test_every_ticket_stands_on_its_own(): void
    {
        $make = fn (string $category, string $subject) => SupportTicket::create(['subject' => $subject, 'category' => $category, 'priority' => 'medium',
            'status' => 'open', 'branch_id' => $this->branch->id]);
        $a = $make('billing', 'Bill one');
        $settle = $make('settlement', 'Settle me');
        $cancel = $make('cancel', 'Cancel it');
        $settle2 = $make('settlement', 'Settle me too');
        $b = $make('stock', 'Stock two');

        Livewire::test(ListSupportTickets::class)->assertCanSeeTableRecords([$a, $settle, $cancel, $settle2, $b])->assertDontSee('Merge branch tickets')
            ->mountTableAction('chat', $a)->assertHasNoTableActionErrors();

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $b->id])->assertSee('Stock two')->assertDontSee('Bill one')->assertDontSee('Close all tickets')
            ->set('data.reply', '<p>Sent today</p>')->call('send', true);
        $this->assertSame(['open', 'closed'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertSame([0, 1], [$a->replies()->count(), $b->replies()->count()]);
        $b->fresh()->update(['status' => 'open']);

        $todo = collect(AdminTodo::items())->keyBy('label');
        $this->assertSame([2, 1, 2], [$todo['Settlements']['count'], $todo['Cancel Invoice/Contract']['count'], $todo['Distributor Tickets']['count']]);
        // board 2026-12-16: the count only, never the tickets themselves
        $this->view('filament.admin-todo')->assertSee('Settlements')->assertDontSee($settle2->ticket_no)->assertDontSee('Cancel it');
    }

    /** User 2026-12-16: tickets joined on live on 12 Dec come back as they were raised. */
    public function test_joined_tickets_are_split_back(): void
    {
        \App\Services\Activity\ActivityLogger::$enabled = true;
        $at = now()->subDays(4)->startOfSecond();
        $make = function (string $subject, int $minutes, array $extra = []) use ($at) {
            $this->travelTo($at->copy()->addMinutes($minutes));
            $file = 'ticket-attachments/' . \Illuminate\Support\Str::ulid(now()) . '.jpg';

            return SupportTicket::create($extra + ['subject' => $subject, 'category' => 'settlement', 'priority' => 'medium', 'status' => 'open',
                'branch_id' => $this->branch->id, 'attachments' => [$file]]);
        };
        $keep = $make('Settle one', 0);
        $two = $make('Settle two', 3, ['priority' => 'urgent', 'member_id' => $this->member->id]);
        $three = $make('Bill three', 8, ['category' => 'billing']);
        $old = $make('Old four', 11);
        \App\Models\ActivityLog::where('subject_label', $old->ticket_no)->delete();   // raised before the log existed
        $reply = $two->replies()->create(['user_id' => $this->admin->id, 'body' => 'On two']);
        $before = collect([$keep, $two, $three, $old])->mapWithKeys(fn ($t) => [$t->ticket_no => $t->fresh()->only(['id', 'subject', 'category', 'priority', 'status',
            'member_id', 'branch_id', 'opened_by', 'attachments']) + ['at' => (string) $t->created_at]]);

        // as the merge of 12 Dec wrote it
        $this->travelTo($at->copy()->addHour());
        foreach ([$two, $three, $old] as $t) {
            DB::table('support_ticket_replies')->insert(['ticket_id' => $keep->id, 'user_id' => $t->opened_by, 'body' => "[{$t->ticket_no}] {$t->subject}",
                'created_at' => $t->created_at, 'updated_at' => $t->created_at]);
            DB::table('support_ticket_replies')->where('ticket_id', $t->id)->update(['ticket_id' => $keep->id]);
        }
        $keep->forceFill(['merged_ticket_nos' => [$two->ticket_no, $three->ticket_no, $old->ticket_no], 'priority' => 'urgent', 'member_id' => $this->member->id,
            'attachments' => collect([$keep, $two, $three, $old])->flatMap->attachments->all()])->save();
        SupportTicket::whereIn('id', [$two->id, $three->id, $old->id])->delete();
        $later = $keep->replies()->create(['user_id' => $this->admin->id, 'body' => 'After the merge']);
        $this->travelBack();

        $this->artisan('support:split-tickets')->expectsOutputToContain('3 ticket(s) to bring back')->assertSuccessful();
        $this->assertSame(1, SupportTicket::count());
        $this->artisan('support:split-tickets', ['--apply' => true])->assertSuccessful();

        foreach ($before as $no => $was) {
            $t = SupportTicket::where('ticket_no', $no)->firstOrFail();
            $now = $t->only(array_keys(\Illuminate\Support\Arr::except($was, 'at'))) + ['at' => (string) $t->created_at];
            if ($no === $old->ticket_no) {   // no log: new id, the kept ticket's priority and distributor
                foreach (['id', 'priority', 'member_id'] as $k) {
                    unset($was[$k], $now[$k]);
                }
            }
            $this->assertEquals($was, $now, $no);
        }
        $this->assertNull($keep->fresh()->merged_ticket_nos);
        $this->assertSame($two->id, $reply->fresh()->ticket_id);
        $this->assertSame([$later->id], $keep->replies()->pluck('id')->all());
        $this->artisan('support:split-tickets', ['--apply' => true])->expectsOutputToContain('0 ticket(s) to bring back')->assertSuccessful();
    }

    public function test_the_scorecard_activity_filter_works(): void
    {
        $idle = Branch::create(['name' => 'Idle', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        DB::table('sales_invoices')->insert(['invoice_no' => 'S-1', 'date' => now()->toDateString(), 'customer_name' => 'X', 'branch_id' => $this->branch->id,
            'grand_total' => 500, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        $page = Livewire::test(BranchScorecard::class)->filterTable('billed', true)->assertCanSeeTableRecords([$this->branch])->assertCanNotSeeTableRecords([$idle]);
        $page->filterTable('billed', false)->assertCanSeeTableRecords([$idle])->assertCanNotSeeTableRecords([$this->branch]);
        // it follows the month picked
        $page->filterTable('month', ['month' => now()->startOfMonth()->subMonths(2)->format('Y-m')])->assertCanSeeTableRecords([$idle, $this->branch]);
    }

    public function test_a_redemption_line_kept_in_grams_prints_as_weight_and_pieces(): void
    {
        $silver = CatalogProduct::create(['code' => 'S10X', 'name' => ['en' => '10 g Silver'], 'material' => 'silver', 'default_weight' => 10, 'gst_pct' => 3, 'is_active' => true]);
        $line = fn (array $a) => (new RedemptionLine(['catalog_product_id' => $silver->id, 'material' => 'silver'] + $a))->display();
        $this->assertEquals(['weight' => 10, 'pieces' => 2, 'rate' => 1000], $line(['unit_weight' => 0, 'quantity' => 20, 'rate' => 100, 'amount' => 2000]));
        $this->assertEquals(['weight' => 10, 'pieces' => 3, 'rate' => 1000], $line(['unit_weight' => 10, 'quantity' => 3, 'rate' => 1000, 'amount' => 3000]));
        $this->assertEquals(['weight' => 12.5, 'pieces' => 1, 'rate' => 1250], $line(['unit_weight' => 0, 'quantity' => 12.5, 'rate' => 100, 'amount' => 1250]));
    }

    public function test_the_booker_area_is_saved_and_listed(): void
    {
        $booking = AdvanceBooking::create(['booking_no' => 'ADV-9', 'branch_id' => $this->branch->id, 'kind' => 'cash', 'catalog_product_id' => $this->cash->id,
            'booker_name' => 'Ravi', 'booker_phone' => '9000000009', 'booker_area' => 'Perundurai', 'target_amount' => 100, 'status' => 'open']);
        Livewire::test(ManageAdvanceBookings::class)->assertCanSeeTableRecords([$booking])->assertSee('Perundurai')
            ->mountTableAction('view', $booking)->assertSee('Perundurai');

        $plan = $this->plan(['min_value' => 1000]);
        $made = app(\App\Services\AdvanceBookingService::class)->create(['branch_id' => $this->branch->id, 'kind' => 'cash', 'plan_id' => $plan->id, 'target_amount' => 1000,
            'amount' => 100, 'urn_no' => 'U1', 'booker_name' => 'R', 'booker_phone' => '9000000009', 'booker_area' => ' Bhavani ']);
        $this->assertSame('Bhavani', $made->booker_area);
    }

    public function test_the_dg_rate_is_the_live_rate_plus_gst(): void
    {
        LiveRate::query()->update(['gold' => 12730, 'silver' => 195.5]);
        $market = app(\App\Services\Wallet\DigiMarketService::class);
        $this->assertSame([13112.0, 201.37], [$market->dgRate('gold'), $market->dgRate('silver')]);
        $this->assertEquals(13112, $market->quote('gold', null, 1)['amount']);
        $this->assertEquals(12730, $market->withdrawQuote('gold', null, 1)['amount']);   // as in the old app
    }

    public function test_likes_and_comments_of_a_post_open_in_a_popup(): void
    {
        $post = SocialPost::create(['author_id' => $this->admin->id, 'title' => 'Hello', 'body' => 'World', 'visibility' => 'members']);
        $post->reactions()->create(['reactor_type' => $this->member->getMorphClass(), 'reactor_id' => $this->member->id, 'type' => 'like']);
        $comment = $post->appComments()->create(['author_type' => $this->member->getMorphClass(), 'author_id' => $this->member->id, 'body' => 'Very nice']);

        Livewire::test(ListSocialPosts::class)->mountTableAction('engagement', $post)->assertHasNoTableActionErrors();
        $panel = Livewire::test(SocialPostEngagement::class, ['postId' => $post->id])->assertSee('LJT01 — Buyer')->assertSee('Very nice');
        $panel->call('toggleComment', $comment->id);
        $this->assertTrue((bool) $comment->fresh()->is_hidden);
        $panel->call('deleteComment', $comment->id)->assertDontSee('Very nice');
        $this->assertNull($comment->fresh());

        $dealer = User::create(['name' => 'D', 'email' => 'd@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $this->branch->id]);
        $dealer->assignRole('distributor');
        $this->actingAs($dealer);
        Livewire::test(SocialPostEngagement::class, ['postId' => $post->id])->assertForbidden();
    }

    public function test_an_advance_payment_voucher_is_topped_up_received_and_cancelled(): void
    {
        $vendor = Vendor::create(['code' => 'V1', 'name' => 'Bullion House', 'country' => 'IN', 'is_active' => true]);
        $form = ['vendor_id' => $vendor->id, 'voucher_date' => now()->toDateString(), 'item_type' => 'bullion', 'catalog_product_id' => $this->coin->id, 'material' => 'gold',
            'job_title' => '100 g bar', 'purity' => '999', 'rate' => 10000, 'quantity' => 100, 'unit' => 'g', 'net_total' => 1000000,
            'amount' => 200000, 'mode' => 'bank', 'reference_no' => 'utr 1', 'paid_on' => now()->toDateString()];
        $page = Livewire::test(ManagePurchaseAdvances::class)->callAction('voucher', $form)->assertHasNoActionErrors();
        $advance = PurchaseAdvance::firstOrFail();
        $this->assertSame(['PADV-000001', 200000.0, 800000.0], [$advance->voucher_no, (float) $advance->paid_amount, $advance->balance()]);
        $this->assertSame('UTR 1', $advance->payments[0]->reference_no);
        $this->assertSame(50.0, $this->stock($this->coin));   // a voucher moves no stock

        $svc = app(PurchaseAdvanceService::class);
        $this->refused(fn () => $svc->pay($advance, ['amount' => 1, 'mode' => 'bank', 'reference_no' => 'UTR 1']), 'already entered');
        $this->refused(fn () => $svc->pay($advance, ['amount' => 800001, 'mode' => 'cash']), 'left to pay');
        $this->refused(fn () => $svc->pay($advance, ['amount' => 5, 'mode' => 'upi']), 'Enter the UTR');
        $page->callTableAction('top_up', $advance, ['amount' => 300000, 'mode' => 'cash', 'paid_on' => now()->toDateString()])->assertHasNoTableActionErrors();
        $this->assertSame(500000.0, $advance->fresh()->balance());

        // user 2026-12-23: material given instead of money — worth its weight at the bullion price typed
        $this->refused(fn () => $svc->pay($advance, ['mode' => 'material', 'paid_material' => 'gold', 'paid_weight' => 10]), 'weight and the price');
        $page->callTableAction('top_up', $advance, ['mode' => 'material', 'paid_material' => 'gold', 'paid_purity' => '24K', 'paid_weight' => 10.5, 'paid_rate' => 14000,
            'amount' => 1, 'paid_on' => now()->toDateString()])->assertHasNoTableActionErrors();
        $given = $advance->fresh()->payments->firstWhere('mode', 'material');
        $this->assertSame([147000.0, 'gold', '24K', 10.5, 14000.0, null], [(float) $given->amount, $given->material, $given->purity, (float) $given->weight, (float) $given->rate, $given->reference_no]);
        $this->assertSame('Gold 24K · 10.5 g × ₹14,000.00', $given->materialLabel());
        $this->assertSame(353000.0, $advance->fresh()->balance());
        $this->assertSame(50.0, $this->stock($this->coin));   // nor does a material payment
        $this->assertStringContainsString('Material (Gold 24K · 10.5 g', view('pdf.issue-voucher', ['v' => $advance->fresh(), 'from' => Branch::find(1)])->render());

        $page->mountTableAction('view', $advance)->assertSee('Bullion House')->assertSee('Gold 24K')->assertSee('100 g bar')->unmountTableAction();
        $this->get(route('purchase-advance.pdf', $advance))->assertOk()->assertHeader('content-type', 'application/pdf');
        $advance->update(['notes' => 'BAR NOS G701035']);
        $paper = view('pdf.issue-voucher', ['v' => $advance->fresh(), 'from' => Branch::find(1)])->render();
        foreach (['ISSUE VOUCHER', 'Bullion House', 'Remarks: BAR NOS G701035', 'PADV-000001'] as $text) {
            $this->assertStringContainsString($text, $paper);
        }

        $page->callTableAction('receive', $advance, [])->assertHasNoTableActionErrors();
        $this->assertSame('received', $advance->fresh()->status);
        $svc->pay($advance, ['amount' => 353000, 'mode' => 'cash']);   // the balance is paid on delivery
        $this->assertSame(0.0, $advance->fresh()->balance());
        $this->refused(fn () => $svc->cancel($advance, 'x'), 'already closed');
        // material is worth what it weighs — also more than what is left
        $page->callTableAction('top_up', $advance, ['mode' => 'material', 'paid_material' => 'silver', 'paid_purity' => '999', 'paid_weight' => 100, 'paid_rate' => 150,
            'paid_on' => now()->toDateString()])->assertHasNoTableActionErrors();
        $this->assertSame([1015000.0, 0.0], [(float) $advance->fresh()->paid_amount, $advance->fresh()->balance()]);

        $second = $svc->create(['job_title' => 'Necklace'] + $form);
        $this->refused(fn () => $svc->cancel($second, 'late', 200001), 'cannot be more');
        $page->callTableAction('cancel', $second, ['refunded' => 150000, 'reason' => 'Vendor late'])->assertHasNoTableActionErrors();
        $this->assertSame(['cancelled', 150000.0, 0.0], [$second->fresh()->status, (float) $second->fresh()->refunded_amount, $second->fresh()->balance()]);

        $dealer = User::create(['name' => 'D', 'email' => 'd@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $this->branch->id]);
        $dealer->assignRole('distributor');
        $this->actingAs($dealer)->get(route('purchase-advance.pdf', $advance))->assertForbidden();
        Livewire::test(ManagePurchaseAdvances::class)->assertForbidden();
    }
}
