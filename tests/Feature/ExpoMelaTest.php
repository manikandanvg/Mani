<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpoResource;
use App\Filament\Resources\ExpoResource\Pages\ManageExpos;
use App\Filament\Resources\ExpoResource\Pages\ViewExpo;
use App\Filament\Resources\ExpoResource\RelationManagers\EntriesRelationManager;
use App\Livewire\ExpoCart;
use App\Models\Bond;
use App\Models\Branch;
use App\Models\DigiGoldTxn;
use App\Models\CatalogProduct;
use App\Models\Expo;
use App\Models\ExpoEntry;
use App\Models\ExpoEntryItem as Item;
use App\Models\ExpoParticipant;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\Plan;
use App\Models\Rank;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\RedemptionLine;
use App\Models\SaleLine;
use App\Models\SalesInvoice;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ExpoService;
use App\Services\Redeem\RedemptionCancelService;
use App\Services\Redeem\RedemptionService;
use App\Services\SalesReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Expo Mela (board 2026-12-16). */
class ExpoMelaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $hq;

    private Branch $branch;

    private Branch $other;

    private User $admin;

    private User $dealer;

    private CatalogProduct $cash;

    private CatalogProduct $coin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Role::firstOrCreate(['name' => 'distributor']);
        Role::firstOrCreate(['name' => 'super_admin']);
        $this->hq = Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Salem Branch', 'city' => 'Salem', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        $this->other = Branch::create(['name' => 'Erode Branch', 'city' => 'Erode', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        $this->cash = CatalogProduct::create(['code' => '3', 'name' => ['en' => 'CASH'], 'material' => 'cash', 'gst_pct' => 0, 'is_active' => true]);
        $this->coin = CatalogProduct::create(['code' => 'G1', 'name' => ['en' => '1 g Gold'], 'material' => 'gold', 'default_weight' => 1, 'making_charge_pct' => 5, 'wastage_charge_pct' => 5, 'gst_pct' => 3, 'is_active' => true]);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
        Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Member'], 'depth' => 0, 'is_active' => true]);
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'hq@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->admin->assignRole('super_admin');
        $this->dealer = $this->login('Asaju Mirat', $this->branch);
        $this->stock($this->branch, 1000);
        $this->actingAs($this->admin);
    }

    private function login(string $name, Branch $branch): User
    {
        $u = User::forceCreate(['name' => $name, 'email' => str($name)->slug() . '@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $branch->id]);
        $u->assignRole('distributor');

        return $u;
    }

    private function stock(Branch $branch, ?float $set = null): float
    {
        $row = Stock::firstOrCreate(['branch_id' => $branch->id, 'catalog_product_id' => $this->cash->id, 'order_line_id' => 0], ['quantity' => 0]);
        if ($set !== null) {
            $row->update(['quantity' => $set]);
        }

        return (float) $row->fresh()->quantity;
    }

    private function member(string $code, Branch $branch): Member
    {
        $m = Member::forceCreate(['member_code' => $code, 'name' => 'Person ' . $code, 'phone' => '9' . str_pad((string) (Member::max('id') + 1), 9, '0', STR_PAD_LEFT),
            'branch_id' => $branch->id, 'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::value('id')]);
        MemberWallet::create(['member_id' => $m->id, 'cash_balance' => 5000, 'digi_gold_grams' => 1.5]);

        return $m;
    }

    private function qr(Member $m, string $code, array $extra = [], string $planType = 'digital'): RedeemableQr
    {
        $plan = Plan::firstOrCreate(['code' => 'P-' . $planType], ['name' => ['en' => 'Scheme ' . $planType], 'plan_type' => 1, 'type' => $planType, 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $bond = Bond::create(['member_id' => $m->id, 'plan_id' => $plan->id, 'branch_id' => $m->branch_id, 'bond_date' => now(), 'value' => 25000, 'invoice_no' => 'INV-' . $code, 'status' => 'active']);

        return RedeemableQr::create($extra + ['bond_id' => $bond->id, 'member_id' => $m->id, 'branch_id' => $m->branch_id, 'invoice_no' => 'INV-' . $code,
            'qr_code' => $code, 'qr_mode' => 'gold', 'kind' => 'billing', 'gram_worth' => 2, 'cash_worth' => 25000, 'status' => 'pending']);
    }

    private function expo(array $extra = []): Expo
    {
        return Expo::create($extra + ['name' => 'Salem Mela', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11), 'venue' => 'Town Hall',
            'city' => 'Salem', 'expected_participants' => 50, 'participant_fee' => 200])->fresh();
    }

    /** A redemption invoice: coins already in the distributor's hands. */
    private function redeemed(Member $m, string $no, float $pieces): RedemptionInvoice
    {
        $qr = $this->qr($m, 'RQ' . $no, ['status' => 'redeemed']);
        $inv = RedemptionInvoice::forceCreate(['invoice_no' => $no, 'invoice_date' => now()->toDateString(), 'redeemable_qr_id' => $qr->id, 'bond_id' => $qr->bond_id,
            'member_id' => $m->id, 'branch_id' => $m->branch_id, 'grand_total' => 33000]);
        RedemptionLine::forceCreate(['redemption_invoice_id' => $inv->id, 'catalog_product_id' => $this->coin->id, 'description' => '1 G GOLD', 'unit_weight' => 1,
            'quantity' => $pieces, 'rate' => 10000, 'making' => 0, 'wastage' => 0, 'line_total' => 10000 * $pieces]);

        return $inv;
    }

    private function add(Expo $expo, Member $m, string $type, string|int $source, ?float $quantity = null, ?User $by = null): Item
    {
        return app(ExpoService::class)->addItem($expo, ['member_id' => $m->id, 'type' => $type, 'source' => (string) $source, 'quantity' => $quantity], $by ?? $this->dealer);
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

    private function applications(Expo $expo)
    {
        return Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $expo, 'pageClass' => ViewExpo::class]);
    }

    /** A filled, submitted application of the Salem branch: cash 1,000 + one QR, two people. */
    private function submitted(Expo $expo): array
    {
        $svc = app(ExpoService::class);
        $a = $this->member('LJE01', $this->branch);
        $b = $this->member('LJE02', $this->branch);
        $qr = $this->qr($b, 'QRB');
        $this->add($expo, $a, Item::CASH_WALLET, 'cash', 1000);
        $this->add($expo, $b, Item::BILL_QR, $qr->id);
        $svc->addPerson($expo, $a->id, $this->dealer);
        $svc->addPerson($expo, $b->id, $this->dealer);

        return [$svc->submit($expo, $this->dealer), $a, $b, $qr];
    }

    public function test_head_office_creates_an_expo_with_a_participant_fee_and_every_branch_sees_it(): void
    {
        $data = ['name' => 'Salem Mela', 'starts_at' => now()->addDays(10)->toDateTimeString(), 'ends_at' => now()->addDays(11)->toDateTimeString(),
            'expected_participants' => 50, 'venue' => 'Town Hall', 'city' => 'Salem', 'stores' => ['ABC Jewellers']];
        Livewire::test(ManageExpos::class)->callAction('create', data: $data)->assertHasActionErrors(['participant_fee' => 'required']);
        Livewire::test(ManageExpos::class)->callAction('create', data: $data + ['participant_fee' => 250])->assertHasNoActionErrors();
        $expo = Expo::firstOrFail();
        $this->assertSame(['EXPO-0001', 'open', 250.0, $this->admin->id], [$expo->expo_no, $expo->status, (float) $expo->participant_fee, (int) $expo->created_by]);

        $this->actingAs($this->dealer);
        Livewire::test(ManageExpos::class)->assertCanSeeTableRecords([$expo])->assertActionHidden('create')
            ->assertTableActionHidden('edit', $expo)->assertTableActionHidden('cancel', $expo);
        $this->get(ExpoResource::getUrl('view', ['record' => $expo]))->assertOk()->assertSee('Town Hall')->assertSeeLivewire(ExpoCart::class)
            ->assertDontSeeLivewire(EntriesRelationManager::class);
        $this->assertSame('1', ExpoResource::getNavigationBadge());
    }

    public function test_each_type_offers_what_the_distributor_has_and_fills_its_items(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $this->redeemed($m, 'RDM-1', 3);
        $bill = $this->qr($m, 'QRBILL');
        $settlement = $this->qr($m, 'QRSET', ['kind' => 'settlement', 'cash_worth' => 12000]);
        $this->qr($m, 'QRUSED', ['status' => 'redeemed']);
        $b = $this->branch->id;

        $this->assertSame(['RDM-1'], array_keys($svc->sources($b, $m->id, Item::BILL)));
        $this->assertSame([$bill->id], array_keys($svc->sources($b, $m->id, Item::BILL_QR)));
        $this->assertSame([$settlement->id], array_keys($svc->sources($b, $m->id, Item::SETTLEMENT_QR)));
        $this->assertSame(['gold' => 'Digi Gold — 1.5 g'], $svc->sources($b, $m->id, Item::DIGI_WALLET));
        $this->assertSame(['cash' => 'Cash Wallet — ₹5,000.00'], $svc->sources($b, $m->id, Item::CASH_WALLET));

        // a bill: every item of it, valued as on Sales Returns (3 g × 10,000 + PCR 50 a gram)
        $row = $this->add($expo, $m, Item::BILL, 'RDM-1');
        $this->assertSame([3.0, 3.0, 30150.0, '1 G GOLD'], [(float) $row->pieces, (float) $row->gold_grams, (float) $row->amount, $row->lines[0]['name']]);
        // a QR: its auto cart, worth what Sales Returns gives for it
        $returns = app(SalesReturnService::class);
        $quote = $returns->quoteQr($bill->id, $b, $returns->autoCart($bill->id, $b));
        $row = $this->add($expo, $m, Item::BILL_QR, $bill->id);
        $this->assertGreaterThan(0, $quote['credit']);
        $this->assertSame([$quote['pieces'], $quote['grams'], $quote['credit']], [(float) $row->pieces, (float) $row->gold_grams, (float) $row->amount]);
        $row = $this->add($expo, $m, Item::DIGI_WALLET, 'gold', 0.5);
        $this->assertSame([0.5, 5000.0], [(float) $row->gold_grams, (float) $row->amount]);

        $this->refused(fn () => $this->add($expo, $m, Item::BILL, 'RDM-1'), 'already in the cart');
        $this->refused(fn () => $this->add($expo, $m, Item::BILL_QR, $settlement->id), 'does not belong');
        $this->refused(fn () => $this->add($expo, $m, Item::CASH_WALLET, 'cash', 5001), 'holds only');
        $far = $this->member('LJE09', $this->other);
        $this->refused(fn () => $this->add($expo, $far, Item::CASH_WALLET, 'cash', 1), 'distributor of this branch');
        $this->refused(fn () => $this->add($expo, $m, Item::CASH_WALLET, 'cash', 1, $this->admin), 'files its own');

        // a draft freezes nothing
        $this->assertNull(Item::holdOnQr($bill));
        $this->assertSame(1.5, (float) MemberWallet::find($m->id)->digi_gold_grams);
    }

    public function test_the_dealer_fills_the_cart_on_the_screen_and_submits(): void
    {
        $expo = $this->expo();
        $a = $this->member('LJE01', $this->branch);
        $b = $this->member('LJE02', $this->branch);
        $far = $this->member('LJE09', $this->other);
        $qr = $this->qr($b, 'QRB');
        $this->actingAs($this->dealer);

        $page = Livewire::test(ExpoCart::class, ['expoId' => $expo->id])
            ->set('data.member_id', $a->id)->set('data.type', Item::CASH_WALLET)
            ->assertSet('data.source', 'cash')->assertSet('data.quantity', 5000.0)          // offered in full
            ->set('data.quantity', 1000)->set('data.description', 'Necklace')->call('add')->assertHasNoErrors()->assertSet('data.member_id', $a->id)->assertSet('data.type', null)
            ->set('data.member_id', $b->id)->set('data.type', Item::BILL_QR)->assertSet('data.source', (string) $qr->id)
            ->assertSee('1 G GOLD')->call('add')->assertHasNoErrors()
            ->assertSee('Person LJE01')->assertSee('QRB')->assertSee('Total distributors: 2')->assertActionDoesNotExist('nothing');
        $page->set('data.member_id', $far->id)->set('data.type', Item::CASH_WALLET)->assertSet('sources', []);   // another branch's distributor shows nothing
        $page->call('addPerson')->assertHasFormErrors(['member_id' => 'required'], 'personForm');
        $page->set('person.member_id', $a->id)->call('addPerson')->assertHasNoErrors()->assertSee('Participants (1 / 10)');

        $page->callAction('submit')->assertSee('Waiting for approval')->assertDontSee('Add to cart');
        $entry = ExpoEntry::firstOrFail();
        $this->assertSame(['submitted', 2, 1], [$entry->status, $entry->items()->whereNotNull('held_at')->count(), $entry->people()->count()]);
        $this->assertSame(800.0, $this->stock($this->branch));

        // board 2026-12-22: the dealer has no remove button for a cart row — Head Office removes it
        $page->callAction('correct')->assertSee('Add to cart');
        $this->assertFalse(method_exists(ExpoCart::class, 'removeItemAction'));
        $cashRow = (int) $entry->items()->where('type', Item::CASH_WALLET)->value('id');
        $this->refused(fn () => app(ExpoService::class)->removeItem($cashRow, $this->dealer), 'Head Office only');
        app(ExpoService::class)->removeItem($cashRow, $this->admin);
        $this->assertSame([1, 5000.0], [$entry->items()->count(), (float) MemberWallet::find($a->id)->cash_balance]);
        $this->get(ExpoResource::getUrl('view', ['record' => $expo]))->assertOk()->assertSee('QRB');
    }

    public function test_submitting_freezes_everything_and_takes_the_fees(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $inv = $this->redeemed($m, 'RDM-1', 3);
        $qr = $this->qr($m, 'QRBILL');
        $this->refused(fn () => $svc->submit($expo, $this->dealer), 'Add at least one invoice');
        $this->add($expo, $m, Item::BILL, 'RDM-1');
        $this->add($expo, $m, Item::BILL_QR, $qr->id);
        $this->add($expo, $m, Item::DIGI_WALLET, 'gold', 0.5);
        $this->add($expo, $m, Item::CASH_WALLET, 'cash', 2000);
        $this->refused(fn () => $svc->submit($expo, $this->dealer), 'Add the participants');
        $svc->addPerson($expo, $m->id, $this->dealer);

        $this->stock($this->branch, 100);
        $this->refused(fn () => $svc->submit($expo, $this->dealer), 'Not enough cash stock');
        $this->assertSame([0, 5000.0], [Item::whereNotNull('held_at')->count(), (float) MemberWallet::find($m->id)->cash_balance]);   // nothing half done
        $this->stock($this->branch, 1000);
        $svc->submit($expo, $this->dealer);

        $wallet = MemberWallet::find($m->id);
        $this->assertSame([3000.0, 1.0], [(float) $wallet->cash_balance, (float) $wallet->digi_gold_grams]);
        $this->assertSame(['debit', 'expo', 1.0], [DigiGoldTxn::value('type'), DigiGoldTxn::value('source'), (float) DigiGoldTxn::value('balance_after')]);
        $move = StockMovement::where('ref_type', 'expo')->firstOrFail();
        $this->assertSame([-200.0, 800.0], [(float) $move->qty_change, (float) $move->balance_after]);

        // the QR can be used nowhere, the bill cannot be returned or cancelled
        $returns = app(SalesReturnService::class);
        $this->refused(fn () => app(RedemptionService::class)->lookup('QRBILL', $this->branch->id), 'frozen for expo EXPO-0001');
        $this->assertSame([], $returns->pendingQrOptions($m->id, $this->branch->id));
        $this->assertStringContainsString('frozen for expo', $returns->checkBill('RDM-1', $m->id, $this->branch->id)['message']);
        $this->assertStringContainsString('frozen for expo', app(RedemptionCancelService::class)->blocker($inv));
        $this->assertSame([], $svc->sources($this->branch->id, $m->id, Item::BILL));

        $this->refused(fn () => $this->add($expo, $m, Item::DIGI_WALLET, 'gold', 0.1), 'submitted and frozen');
    }

    public function test_a_gold_purchase_bill_goes_in_by_its_pending_qr_then_by_its_number(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $qr = $this->qr($m, 'G1', [], 'gold');
        $sale = SalesInvoice::forceCreate(['invoice_no' => 'INV-G1', 'date' => now()->toDateString(), 'customer_name' => 'X', 'customer_member_id' => $m->id,
            'branch_id' => $this->branch->id, 'grand_total' => 33000, 'status' => 'paid']);
        SaleLine::forceCreate(['invoice_id' => $sale->id, 'catalog_product_id' => $this->coin->id, 'description' => 'gold', 'qty' => 2, 'rate' => 10000, 'making' => 0, 'wastage' => 0]);

        // the coins are not handed over yet: one entry for them, under Bill QR
        $this->assertSame([], $svc->sources($this->branch->id, $m->id, Item::BILL));
        $this->assertSame([$qr->id], array_keys($svc->sources($this->branch->id, $m->id, Item::BILL_QR)));
        $row = $this->add($expo, $m, Item::BILL_QR, $qr->id);
        $this->assertSame([2.0, 2.0, 20100.0, 'G1', 'INV-G1'], [(float) $row->pieces, (float) $row->gold_grams, (float) $row->amount, $row->reference, $row->invoice_no]);
        $svc->addPerson($expo, $m->id, $this->dealer);
        $svc->submit($expo, $this->dealer);
        $this->assertStringContainsString('frozen', app(SalesReturnService::class)->checkBill('INV-G1', $m->id, $this->branch->id)['message']);
        $this->assertStringContainsString('frozen', app(\App\Services\SalesCancelService::class)->blocker($sale));
        $this->assertStringContainsString('EXPO-0001', implode(' ', app(\App\Services\MemberForceDeleteService::class)->blockers($m)));
        $svc->correct($expo, $this->dealer);
        $svc->removeItem($row->id, $this->admin);

        $qr->update(['status' => 'redeemed']);
        $this->assertSame(['INV-G1'], array_keys($svc->sources($this->branch->id, $m->id, Item::BILL)));
    }

    public function test_two_bills_of_one_contract_are_different_coins_but_a_sale_and_its_redemption_are_the_same(): void
    {
        $m = $this->member('LJE01', $this->branch);
        $a = $this->redeemed($m, 'RDM-1', 1);
        $b = $this->redeemed($m, 'RDM-2', 1);
        $b->update(['bond_id' => $a->bond_id]);
        $this->assertSame(['RDM-1', $a->bond->invoice_no], SalesReturnService::sameCoins('RDM-1'));
        $this->assertEqualsCanonicalizing([$a->bond->invoice_no, 'RDM-1', 'RDM-2'], SalesReturnService::sameCoins($a->bond->invoice_no));
        $expo = $this->expo();
        $this->add($expo, $m, Item::BILL, 'RDM-1');
        $this->add($expo, $m, Item::BILL, 'RDM-2');
        $this->assertSame(2, Item::count());
    }

    public function test_people_need_a_distributor_id_and_are_limited(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $this->refused(fn () => $svc->addPerson($expo, 0, $this->dealer), 'Enter the distributor ID');
        $this->refused(fn () => $svc->addPerson($expo, 999999, $this->dealer), 'Enter the distributor ID');
        $people = array_map(fn ($i) => $this->member('LJP' . $i, $this->branch), range(1, ExpoService::MAX_PEOPLE + 1));
        $svc->addPerson($expo, $people[0]->id, $this->dealer);
        $this->refused(fn () => $svc->addPerson($expo, $people[0]->id, $this->dealer), 'already on the list');
        foreach (array_slice($people, 1, ExpoService::MAX_PEOPLE - 1) as $p) {
            $svc->addPerson($expo, $p->id, $this->dealer);
        }
        $this->refused(fn () => $svc->addPerson($expo, end($people)->id, $this->dealer), 'up to 10');
        $this->assertSame(10, ExpoParticipant::count());
    }

    /** User 2026-12-24: a participant may be a distributor of any branch — found by the full ID or phone, as a Spot Booker. */
    public function test_a_participant_may_be_a_distributor_of_any_branch(): void
    {
        $expo = $this->expo();
        $far = $this->member('LJE99', $this->other);
        $this->assertFalse(app(ExpoService::class)->cartMembers($this->branch->id, 'Person')->whereKey($far->id)->exists());
        $this->assertTrue(app(ExpoService::class)->cartMembers($this->branch->id, 'LJE99')->whereKey($far->id)->exists());
        $this->actingAs($this->dealer);
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->set('person.member_id', $far->id)->call('addPerson');
        $this->assertSame([$far->id], ExpoParticipant::pluck('member_id')->all());
    }

    /** User 2026-12-24: the balance, or a part of it, from the buyer's cash wallet — agreed with the code, back on an undo. */
    public function test_the_balance_is_paid_from_the_buyers_cash_wallet_in_full_or_in_part(): void
    {
        [$expo, , $a] = $this->approvedToday();   // a: 1,000 frozen, 4,000 left in the cash wallet
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $held = fn () => (float) MemberWallet::find($a->id)->cash_balance;
        $this->assertSame(4000.0, $held());

        $data = ['member_id' => $a->id, 'lines' => $this->jewel(1000), 'payments' => [['mode' => 'wallet', 'amount' => 5000]]];
        $this->refused(fn () => $svc->sendCode($expo, $data, $this->admin), 'more than the balance');
        $data = ['member_id' => $a->id, 'lines' => $this->jewel(10000), 'payments' => [['mode' => 'wallet', 'amount' => 4500], ['mode' => 'cash', 'amount' => 5800]]];
        $this->refused(fn () => $svc->sendCode($expo, $data, $this->admin), 'holds ₹4,000');

        // partial: 630 from the wallet, 400 in cash — the code is for exactly that wallet amount
        $data = ['member_id' => $a->id, 'lines' => $this->jewel(1000), 'payments' => [['mode' => 'wallet', 'amount' => 630], ['mode' => 'cash', 'amount' => 400]]];
        $svc->sendCode($expo, $data, $this->admin);
        $code = $this->codeOf($a);
        $more = ['payments' => [['mode' => 'wallet', 'amount' => 1030]], 'otp_code' => $code] + $data;
        $this->refused(fn () => $svc->checkout($expo, $more, $this->admin), 'changed after');
        $sale = $svc->checkout($expo, $data + ['otp_code' => $code], $this->admin);
        $this->assertSame([1030.0, 630.0, 3370.0], [(float) $sale->collected, $sale->walletPaid(), $held()]);
        $svc->cancel($sale, 'mistake', $this->admin);
        $this->assertSame(4000.0, $held());

        // in full
        $sale = $this->buy($expo, $a, [], $this->jewel(1000), [['mode' => 'wallet', 'amount' => 1030]]);
        $this->assertSame([1030.0, 2970.0], [$sale->walletPaid(), $held()]);
        $this->get(route('expo.sale', $sale))->assertOk();

        // on the screen: picking the wallet offers what is due, at most what it holds
        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $a->id)->set('data.item_ids', [])->set('data.lines', $this->jewel(1000));
        $key = array_key_first($page->get('data.payments'));
        $page->set("data.payments.$key.mode", 'wallet')->assertSet("data.payments.$key.amount", 1030.0)->assertSee('Cash wallet holds');
    }

    /** Board 2026-12-25: the dealer collects the money itself — the balance leaves the cash stock of the buyer's branch. */
    public function test_the_balance_is_paid_from_the_cash_stock_of_the_buyers_branch(): void
    {
        [$expo, , $a] = $this->approvedToday();   // Salem: 1,000 of cash stock less 400 of fees
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $this->assertSame(600.0, $this->stock($this->branch));
        $this->assertSame($this->branch->id, $svc->branchOf($expo, $a->id)->id);

        $data = ['member_id' => $a->id, 'lines' => $this->jewel(1000), 'payments' => [['mode' => 'cash_stock', 'amount' => 1030]]];
        $this->refused(fn () => $svc->sendCode($expo, $data, $this->admin), 'cash stock holds ₹600');
        $this->stock($this->branch, 5000);
        $over = ['payments' => [['mode' => 'cash_stock', 'amount' => 2000]]] + $data;
        $this->refused(fn () => $svc->sendCode($expo, $over, $this->admin), 'more than the balance');

        // a part from the cash stock, the rest in cash — the code is for exactly that amount
        $data['payments'] = [['mode' => 'cash_stock', 'amount' => 630], ['mode' => 'cash', 'amount' => 400]];
        $svc->sendCode($expo, $data, $this->admin);
        $code = $this->codeOf($a);
        $more = ['payments' => [['mode' => 'cash_stock', 'amount' => 1030]], 'otp_code' => $code] + $data;
        $this->refused(fn () => $svc->checkout($expo, $more, $this->admin), 'changed after');
        $sale = $svc->checkout($expo, $data + ['otp_code' => $code], $this->admin);
        $this->assertSame([1030.0, 630.0, 0.0, 4370.0, $this->branch->id], [(float) $sale->collected, $sale->stockPaid(), $sale->walletPaid(), $this->stock($this->branch), (int) $sale->branch_id]);
        $this->assertStringContainsString('Salem Branch cash stock ₹630', $sale->paidBy());
        $this->assertSame(4000.0, (float) MemberWallet::find($a->id)->cash_balance);   // the buyer's wallet is not touched
        $this->get(route('expo.sale', $sale))->assertOk();
        $svc->cancel($sale, 'mistake', $this->admin);
        $this->assertSame(5000.0, $this->stock($this->branch));

        // on the screen the mode carries the branch's name and offers what is due, at most what the stock holds
        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $a->id)->set('data.item_ids', [])->set('data.lines', $this->jewel(1000));
        $key = array_key_first($page->get('data.payments'));
        $page->assertSee('Salem Branch cash stock')->set("data.payments.$key.mode", 'cash_stock')->assertSet("data.payments.$key.amount", 1030.0)->assertSee('cash stock holds');
    }

    /** Board 2026-12-25: a QR redeemed while it lay in a draft cart is taken out, so the Submit goes through. */
    public function test_a_qr_redeemed_after_it_went_into_the_cart_is_removed(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $a = $this->member('LJE01', $this->branch);
        $gone = $this->qr($a, 'QRGONE');
        $kept = $this->qr($a, 'QRKEPT');
        $this->add($expo, $a, Item::BILL_QR, $gone->id);
        $this->add($expo, $a, Item::BILL_QR, $kept->id);
        $svc->addPerson($expo, $a->id, $this->dealer);

        // a redeemed QR never goes into a cart
        $used = $this->qr($a, 'QRUSED', ['status' => 'redeemed']);
        $this->refused(fn () => $this->add($expo, $a, Item::BILL_QR, $used->id), 'redeemed');

        $gone->update(['status' => 'redeemed', 'redeemed_at' => now(), 'redeem_branch_id' => $this->branch->id]);
        $this->refused(fn () => $svc->submit($expo, $this->dealer), 'redeemed');
        $this->assertSame(['QRGONE'], $svc->unusableRows($expo)->pluck('reference')->all());

        // the dealer presses Submit: the row is taken out and the cart is shown again
        $this->actingAs($this->dealer);
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->callAction('submit')->assertNotified('Removed from the cart — cannot be used');
        $this->assertSame(['QRKEPT'], Item::pluck('reference')->all());
        $this->assertSame(ExpoEntry::DRAFT, ExpoEntry::value('status'));
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->callAction('submit')->assertNotified('Submitted — waiting for Head Office approval');
        $this->assertNotNull(Item::value('held_at'));

        // Head Office clears every cart of the expo at once; a frozen row is never touched
        $b = $this->member('LJE09', $this->other);
        $late = $this->qr($b, 'QRLATE');
        $this->add($expo, $b, Item::BILL_QR, $late->id, null, $this->login('Erode Dealer', $this->other));
        $late->update(['status' => 'redeemed']);
        // … and every other row the Submit refuses: a wallet that no longer holds the amount. A Spot Booker stays.
        $dealer2 = User::where('email', 'erode-dealer@example.test')->first();
        $this->add($expo, $b, Item::CASH_WALLET, 'cash', 3000, $dealer2);
        $this->stock($this->other, 9000);
        $this->add($expo, $b, Item::SPOT_BOOKER, 'cash', 500, $dealer2);
        MemberWallet::where('member_id', $b->id)->update(['cash_balance' => 10]);
        $this->actingAs($this->admin);
        $this->assertSame(['QRLATE', null], $svc->unusableRows($expo)->pluck('reference')->all());
        $this->applications($expo)->callTableAction('removeUnusable')->assertNotified('2 row(s) removed from 1 cart(s)');
        $this->assertSame(['QRKEPT', null], Item::orderBy('id')->pluck('reference')->all());
        $this->assertSame([Item::BILL_QR, Item::SPOT_BOOKER], Item::orderBy('id')->pluck('type')->all());
        // the list of applications exports (it failed on every table inside another record's page)
        $this->applications($expo)->callTableAction('export_csv')->assertFileDownloaded();
        $this->applications($expo)->callTableAction('export_xlsx')->assertFileDownloaded();
    }

    /** User 2026-12-24: the "expo_user" role — the Expo desks and nothing else. */
    public function test_expo_desk_staff_open_only_the_expo_desks(): void
    {
        [$expo, $entry, $a, $b] = $this->approvedToday();
        Role::firstOrCreate(['name' => 'expo_user']);
        $staff = User::forceCreate(['name' => 'Gate', 'email' => 'gate@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $staff->assignRole('expo_user');
        $this->assertFalse($this->admin->isExpoUser());
        $this->actingAs($staff);

        foreach ([\App\Filament\Pages\ExpoPasses::class, \App\Filament\Pages\ExpoAttendanceRegister::class, \App\Filament\Pages\ExpoCheckout::class] as $page) {
            $this->get($page::getUrl())->assertOk();
        }
        $this->get(\App\Filament\Pages\ExpoAttendanceRegister::getUrl())->assertSee('Premium Passes')->assertSee('Checkout')->assertDontSee('Support Tickets')->assertDontSee('Dashboard');
        foreach (['/admin', ExpoResource::getUrl('index'), ExpoResource::getUrl('view', ['record' => $expo]), \App\Filament\Pages\Sales::getUrl(),
            \App\Filament\Resources\SupportTicketResource::getUrl('index')] as $url) {
            $this->get($url)->assertRedirect(\App\Filament\Pages\ExpoAttendanceRegister::getUrl());
        }

        // the gate and the counter work; Head Office decisions stay with Head Office
        $pass = $entry->people()->where('member_id', $a->id)->first();
        $this->assertFalse(app(\App\Services\ExpoPassService::class)->enter($expo, $a->phone)['again']);   // by phone
        Livewire::test(\App\Filament\Pages\ExpoAttendanceRegister::class)->callTableAction('enter', $entry->people()->where('member_id', $b->id)->first())->assertSee('Entry granted');
        $this->assertSame(2, \App\Models\ExpoAttendance::count());
        Livewire::test(\App\Filament\Pages\ExpoPasses::class)->searchTable('LJE01')->assertCanSeeTableRecords([$pass])->assertCanNotSeeTableRecords($entry->people()->where('member_id', $b->id)->get());
        $this->get(route('expo.pass', $pass))->assertOk();

        $svc = app(\App\Services\ExpoCheckoutService::class);
        $data = ['member_id' => $a->id, 'item_ids' => [], 'lines' => $this->jewel(1000), 'payments' => [['mode' => 'cash', 'amount' => 1030]]];
        $svc->sendCode($expo, $data, $staff);
        $sale = $svc->checkout($expo, $data + ['otp_code' => $this->codeOf($a)], $staff);
        $this->get(route('expo.sale', $sale))->assertOk();
        $this->get(route('redemption.pdf', $sale->invoice))->assertOk();
        $this->get(route('redemption.pdf', $this->redeemed($a, 'RINV-9', 1)))->assertForbidden();
        $this->get(route('contract.pdf', \App\Models\Bond::firstOrFail()))->assertForbidden();
        $this->refused(fn () => $svc->cancel($sale, 'x', $staff), 'Head Office only');
        $this->refused(fn () => app(ExpoService::class)->releaseUnused($entry->items()->value('id'), $staff), 'Head Office only');
        $this->refused(fn () => app(ExpoService::class)->cancel($expo, 'x', $staff), 'Head Office only');
        Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $a->id)->assertActionHidden('release')->assertTableActionHidden('undo', $sale);
    }

    public function test_a_correction_before_the_approval_moves_only_what_changed(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        [$entry, $a, $b, $qr] = $this->submitted($expo);
        $this->assertSame([600.0, 4000.0], [$this->stock($this->branch), (float) MemberWallet::find($a->id)->cash_balance]);

        $expo->update(['status' => 'closed']);   // bookings over: a correction is still possible
        $svc->correct($expo, $this->dealer);
        $this->assertNotNull(Item::holdOnQr($qr));   // still frozen while it is corrected
        $this->refused(fn () => $svc->approve($entry, null, $this->admin), 'not waiting');

        $svc->removeItem($entry->items->firstWhere('type', Item::BILL_QR)->id, $this->admin);
        $this->assertNull(Item::holdOnQr($qr));
        $svc->removePerson($expo, $entry->people()->where('member_id', $b->id)->value('id'), $this->dealer);
        $this->assertSame(800.0, $this->stock($this->branch));
        $this->add($expo, $b, Item::CASH_WALLET, 'cash', 500);
        $svc->submit($expo, $this->dealer);
        $this->assertSame([800.0, 4000.0, 4500.0, 2], [$this->stock($this->branch), (float) MemberWallet::find($a->id)->cash_balance,
            (float) MemberWallet::find($b->id)->cash_balance, $entry->fresh()->revision]);

        $this->refused(fn () => $svc->approve($entry, 1, $this->admin), 'open it again');   // reviewed before the correction
        $svc->approve($entry, 2, $this->admin);
        $this->refused(fn () => $svc->correct($expo, $this->dealer), 'can no longer be changed');
        $this->refused(fn () => $svc->removeItem((int) $entry->items()->value('id'), $this->dealer), 'Head Office only');
        $this->refused(fn () => $svc->reject($entry, 'late', $this->admin), 'not waiting');
    }

    public function test_head_office_reviews_approves_and_rejects(): void
    {
        $expo = $this->expo();
        [$entry, $a, , $qr] = $this->submitted($expo);
        $erode = $this->login('Erode Owner', $this->other);
        $this->stock($this->other, 1000);
        $c = $this->member('LJE03', $this->other);
        $draft = $this->add($expo, $c, Item::CASH_WALLET, 'cash', 100, $erode)->entry;

        $this->assertSame('1', ExpoResource::getNavigationBadge());
        $this->assertSame(1, collect(\App\Support\AdminTodo::items())->firstWhere('label', 'Expo Mela')['count']);
        $this->get(ExpoResource::getUrl('view', ['record' => $expo]))->assertOk()->assertSeeLivewire(EntriesRelationManager::class)->assertDontSeeLivewire(ExpoCart::class);
        // board 2026-12-22: a cart never submitted is listed too — only Head Office can remove a row of it
        $this->applications($expo)->assertCanSeeTableRecords([$entry, $draft])->assertSee('Salem Branch')
            ->mountTableAction('review', $entry)->assertSee('Person LJE01')->assertSee('QRB')->assertSee('Total distributors: 2');
        $s = app(ExpoService::class)->summary($expo);
        $this->assertSame([1, 1, 2, 400.0, 2], [$s['branches'], $s['waiting'], $s['people'], $s['fees'], $s['distributors']]);

        $this->applications($expo)->callTableAction('reject', $entry, ['reason' => 'wrong QR'])->assertHasNoTableActionErrors()->assertDispatched('expo-changed');
        $this->assertSame(['rejected', 'wrong QR', 1000.0, 5000.0], [$entry->fresh()->status, $entry->fresh()->reject_reason, $this->stock($this->branch),
            (float) MemberWallet::find($a->id)->cash_balance]);
        $this->assertNull(Item::holdOnQr($qr));

        app(ExpoService::class)->submit($expo, $this->dealer);   // corrected and sent again
        $this->assertSame(600.0, $this->stock($this->branch));
        // Approve from inside the review popup
        $this->applications($expo)->mountTableAction('review', $entry)->call('mountTableAction', 'approve')->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame('approved', $entry->fresh()->status);
        $this->assertNotNull(Item::holdOnQr($qr));

        $this->actingAs($this->dealer);
        $this->refused(fn () => app(ExpoService::class)->approve($entry), 'Head Office only');
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->assertSee('Approved')->assertActionHidden('correct')->assertSee('Add to cart');   // board 2026-12-21: still adds
    }

    public function test_one_qr_and_one_person_go_with_one_branch_only(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $erode = $this->login('Erode Owner', $this->other);
        $this->stock($this->other, 1000);
        $m = $this->member('LJE05', $this->branch);
        $qr = $this->qr($m, 'QRM', ['branch_id' => $this->other->id]);   // both branches may take it
        foreach ([$this->dealer, $erode] as $by) {
            $this->add($expo, $m, Item::BILL_QR, $qr->id, null, $by);
        }
        $svc->addPerson($expo, $m->id, $this->dealer);
        $svc->addPerson($expo, $m->id, $erode);
        $svc->submit($expo, $this->dealer);
        $this->refused(fn () => $svc->submit($expo, $erode), 'already coming with Salem Branch');
        $svc->removePerson($expo, ExpoParticipant::latest('id')->value('id'), $erode);
        $svc->addPerson($expo, $this->member('LJE06', $this->other)->id, $erode);
        $this->refused(fn () => $svc->submit($expo, $erode), 'frozen for expo');
        $this->assertSame(1000.0, $this->stock($this->other));
    }

    public function test_cancelling_the_expo_releases_every_application(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        [$entry, $a, , $qr] = $this->submitted($expo);
        $svc->approve($entry, null, $this->admin);
        $this->refused(fn () => $svc->cancel($expo, 'rain', $this->dealer), 'Head Office only');
        $this->assertSame(1, $svc->cancel($expo, 'rain', $this->admin));
        $this->assertSame(['cancelled', 1000.0, 5000.0], [$entry->fresh()->status, $this->stock($this->branch), (float) MemberWallet::find($a->id)->cash_balance]);
        $this->assertNull(Item::holdOnQr($qr));
        $this->refused(fn () => $this->add($expo, $a, Item::CASH_WALLET, 'cash', 1), 'closed');
    }

    /** An approved application at an expo that is on today. */
    private function approvedToday(): array
    {
        $expo = $this->expo();
        [$entry, $a, $b, $qr] = $this->submitted($expo);
        app(ExpoService::class)->approve($entry, null, $this->admin);
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);

        return [$expo->fresh(), $entry->fresh(), $a, $b, $qr];
    }

    public function test_the_approval_issues_a_premium_pass_shown_in_my_documents_and_to_the_admin(): void
    {
        [$expo, $entry, $a] = $this->approvedToday();
        $pass = $entry->people()->where('member_id', $a->id)->first();
        $this->assertStringStartsWith('EXPO-0001-P', $pass->pass_no);
        $this->assertCount(2, $entry->people->pluck('pass_code')->filter()->unique());

        \Laravel\Sanctum\Sanctum::actingAs($a, ['*']);
        $doc = $this->getJson('/api/v1/member/documents')->assertOk()->json('data.0');
        $this->assertSame(['premium_pass', 'Premium Pass — Salem Mela', $pass->pass_no], [$doc['type'], $doc['title'], $doc['reference']]);
        $this->assertStringStartsWith('%PDF', $this->get($doc['download_url'])->assertOk()->getContent());

        $this->actingAs($this->admin);
        Livewire::test(\App\Filament\Pages\ExpoPasses::class)->assertCanSeeTableRecords([$pass])->assertSee('Person LJE01');
        $this->get(route('expo.pass', $pass))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->dealer);
        $this->get(route('expo.pass', $pass))->assertForbidden();
        foreach ([\App\Filament\Pages\ExpoPasses::class, \App\Filament\Pages\ExpoAttendanceRegister::class, \App\Filament\Pages\ExpoCheckout::class] as $page) {
            $this->assertFalse($page::canAccess());
        }
        $this->assertSame('Trade', ExpoResource::getNavigationGroup());
    }

    public function test_a_pass_is_shared_to_the_app_and_opens_in_any_browser_until_the_expo_ends(): void
    {
        [, $entry, $a] = $this->approvedToday();
        $pass = $entry->people()->where('member_id', $a->id)->first();
        $a->notifications()->delete();
        Livewire::test(\App\Filament\Pages\ExpoPasses::class)->callTableAction('share', $pass)->assertHasNoTableActionErrors();
        $route = $a->notifications()->first()->data['route'];
        $this->assertStringStartsWith('/viewer/pdf?url=http', $route);   // a screen of the installed app
        parse_str(explode('?', $route, 2)[1], $q);
        auth()->logout();
        $this->assertStringStartsWith('%PDF', $this->get($q['url'])->assertOk()->getContent());
        $this->get(route('expo.pass.open', $pass))->assertForbidden();   // unsigned
        $this->travel(2)->days();
        $this->get($q['url'])->assertForbidden();
    }

    public function test_the_attendance_register_grants_entry_once_a_day(): void
    {
        [$expo, $entry, $a] = $this->approvedToday();
        $pass = $entry->people()->where('member_id', $a->id)->first();
        $this->get(\App\Filament\Pages\ExpoAttendanceRegister::getUrl())->assertOk();
        Livewire::test(\App\Filament\Pages\ExpoAttendanceRegister::class)->assertSet('expoId', $expo->id)
            ->call('scan', 'WRONG')->assertSee('No Premium Pass found')
            ->call('scan', $pass->pass_code)->assertSee('Entry granted')->assertSee('Person LJE01')
            ->call('scan', $pass->pass_code)->assertSee('Already entered today')
            ->assertCanSeeTableRecords($entry->people);
        $this->assertSame(1, \App\Models\ExpoAttendance::count());

        $svc = app(\App\Services\ExpoPassService::class);
        $this->refused(fn () => $svc->enter($expo, $pass->pass_code, $this->dealer), 'Head Office only');
        $this->travel(2)->days();
        $this->refused(fn () => $svc->enter($expo, $pass->pass_code), 'over');
        $other = $this->expo(['name' => 'Second']);
        $this->refused(fn () => $svc->find($other, $pass->pass_code), 'another expo');
    }

    /** One jewellery row worth $value before the 3 % GST. */
    private function jewel(float $value, array $extra = []): array
    {
        return [$extra + ['description' => 'Ring', 'metal' => 'gold', 'net_weight' => 1, 'rate' => $value, 'making_pct' => 0, 'wastage_pct' => 0]];
    }

    /** The code in the buyer's app inbox. */
    private function codeOf(Member $m): string
    {
        $bodies = $m->notifications()->get()->map(fn ($n) => json_encode($n->data))->filter(fn ($b) => str_contains($b, 'Expo checkout code'));
        $this->assertSame(1, preg_match('/Give the code (\d{6})/', (string) $bodies->first(), $x));
        $m->notifications()->delete();

        return $x[1];
    }

    private function buy(Expo $expo, Member $m, array $items, array $lines, array $payments = []): \App\Models\ExpoSale
    {
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $data = ['member_id' => $m->id, 'item_ids' => $items, 'lines' => $lines, 'payments' => $payments];
        $svc->sendCode($expo, $data, $this->admin);

        return $svc->checkout($expo, $data + ['otp_code' => $this->codeOf($m)], $this->admin);
    }

    /** User 2026-12-28: the Sales table of the checkout shows the grams by metal, and its Excel export carries them for the audit. */
    public function test_the_sales_table_shows_the_grams_and_the_export_carries_the_audit_columns(): void
    {
        [$expo, , $a] = $this->approvedToday();
        $lines = [['description' => 'Ring', 'metal' => 'gold', 'net_weight' => 2.5, 'rate' => 1000, 'making_pct' => 0, 'wastage_pct' => 0],
            ['description' => 'Chain', 'metal' => 'gold', 'net_weight' => 1.25, 'rate' => 1000, 'making_pct' => 0, 'wastage_pct' => 0],
            ['description' => 'Anklet', 'metal' => 'silver', 'net_weight' => 10, 'rate' => 100, 'making_pct' => 0, 'wastage_pct' => 0]];
        $sale = $this->buy($expo, $a, [], $lines, [['mode' => 'cash', 'amount' => 4893]]);   // 3,750 + 1,000, GST 142.50 — collected in whole rupees

        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.expo_id', $expo->id)
            ->assertTableColumnStateSet('gold_grams', 3.75, $sale)->assertTableColumnFormattedStateSet('gold_grams', '3.75', $sale)
            ->assertTableColumnStateSet('silver_grams', 10.0, $sale)
            ->assertTableColumnStateSet('taxable', 4750.0, $sale)->assertTableColumnStateSet('gst', 142.5, $sale)
            ->assertTableColumnStateSet('status', 'Billed', $sale);
        $page->callTableAction('export_csv')->assertFileDownloaded();

        $csv = (new \ReflectionMethod(\App\Filament\Support\TableExport::class, 'data'))->invoke(null, $page->instance());
        $row = array_combine($csv[0], $csv[1][0]);
        $this->assertSame(['3.75', '10', '4750', '142.5', 'Billed', 'Admin'], [$row['Gold (g)'], $row['Silver (g)'], $row['Taxable value'], $row['GST'], $row['Status'], $row['Billed by']]);
    }

    public function test_the_jewellery_is_priced_like_the_sales_cart(): void
    {
        \App\Models\ChargeBracket::forceCreate(['material' => 'gold', 'wt_from' => 8.001, 'wt_to' => 800, 'making_pct' => 2.5, 'wastage_pct' => 2.5]);
        [$expo, , , $b] = $this->approvedToday();
        // 15 g at 11,800 per gram: 1,77,000 + MC 4,425 + WC 4,425, then GST 5,575.50
        $row = \App\Services\ExpoCheckoutService::price(['net_weight' => 15, 'rate' => 11800, 'making_pct' => 2.5, 'wastage_pct' => 2.5]);
        $this->assertSame(['value' => 177000.0, 'making' => 4425.0, 'wastage' => 4425.0, 'gst' => 5575.5, 'amount' => 191425.5], $row);

        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $b->id);
        $key = array_key_first($page->get('data.lines'));
        $this->assertEquals(10000, $page->get("data.lines.$key.rate"));            // today's rate
        $page->set("data.lines.$key.net_weight", 15);
        $this->assertEquals([2.5, 2.5], [$page->get("data.lines.$key.making_pct"), $page->get("data.lines.$key.wastage_pct")]);
        $page->set("data.lines.$key.rate", 11800)->assertSee('1,91,425.50')->assertSee('5,575.50');
        $this->assertSame(191425.5, $page->instance()->totals()['total']);
    }

    public function test_the_checkout_needs_the_distributors_code(): void
    {
        [$expo, , $a] = $this->approvedToday();
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $data = ['member_id' => $a->id, 'lines' => $this->jewel(1000), 'payments' => [['mode' => 'cash', 'amount' => 1030]]];
        $this->refused(fn () => $svc->checkout($expo, $data, $this->admin), 'Enter the code');
        $this->refused(fn () => $svc->checkout($expo, $data + ['otp_code' => '123456'], $this->admin), 'send the code first');
        $this->refused(fn () => $svc->sendCode($expo, $data, $this->dealer), 'Head Office only');
        $svc->sendCode($expo, $data, $this->admin);
        $code = $this->codeOf($a);
        $this->refused(fn () => $svc->checkout($expo, $data + ['otp_code' => $code === '111111' ? '222222' : '111111'], $this->admin), 'Wrong code');
        $this->refused(fn () => $svc->checkout($expo, ['lines' => $this->jewel(2000), 'payments' => [['mode' => 'cash', 'amount' => 2060]], 'otp_code' => $code] + $data, $this->admin), 'changed after');
        $this->assertNotNull($svc->checkout($expo, $data + ['otp_code' => $code], $this->admin)->otp_verified_at);
        $this->refused(fn () => $svc->checkout($expo, $data + ['otp_code' => $code], $this->admin), 'send the code first');   // once only
    }

    public function test_head_office_bills_the_jewellery_and_an_undo_puts_everything_back(): void
    {
        [$expo, $entry, $a, $b, $qr] = $this->approvedToday();
        $item = $entry->items()->where('member_id', $b->id)->first();
        $moves = StockMovement::count();
        $sale = $this->buy($expo, $b, [$item->id], $this->jewel(1000, ['making_pct' => 5, 'wastage_pct' => 5]));
        $inv = $sale->invoice;
        $this->assertSame([1, 1100.0, 33.0, 1133.0, 'paid', null], [(int) $inv->branch_id, (float) $inv->taxable_total, (float) $inv->cgst + (float) $inv->sgst, (float) $inv->grand_total, $inv->payment_mode, $inv->redeemable_qr_id]);
        $this->assertSame($moves, StockMovement::count());
        $this->assertSame(1, (int) $qr->fresh()->redeem_branch_id);
        $this->get(route('redemption.pdf', $inv))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->refused(fn () => app(\App\Services\BranchOrderService::class)->createFromRedemption($inv->fresh(), $this->admin->id), 'nothing to restock');
        $this->assertStringContainsString('undo that checkout', (string) app(RedemptionCancelService::class)->blocker($inv->fresh()));
        Livewire::test(\App\Filament\Resources\RedemptionInvoiceResource\Pages\ListRedemptionInvoices::class)->assertCanSeeTableRecords([$inv])->assertSee('no restock');

        $svc = app(\App\Services\ExpoCheckoutService::class);
        $back = (float) $sale->cash_returned;
        $this->assertSame(round((float) $item->amount - 1133, 2), $back);
        MemberWallet::find($b->id)->update(['cash_balance' => 0]);
        $this->refused(fn () => $svc->cancel($sale, 'mistake', $this->admin), 'already spent');
        $this->assertSame('redeemed', $qr->fresh()->status);
        MemberWallet::find($b->id)->update(['cash_balance' => $back + 10]);
        $this->refused(fn () => $svc->cancel($sale, 'mistake', $this->dealer), 'Head Office only');
        Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->callTableAction('undo', $sale, ['reason' => 'Wrong item'])->assertHasNoTableActionErrors();
        $this->assertSame([10.0, 'pending', true], [(float) MemberWallet::find($b->id)->cash_balance, $qr->fresh()->status, $inv->fresh()->trashed()]);
        $this->assertNull($item->fresh()->expo_sale_id);
        $this->refused(fn () => app(RedemptionService::class)->lookup('QRB'), 'frozen');   // still kept for this expo
        $this->refused(fn () => $svc->cancel($sale, 'again', $this->admin), 'already undone');
        $this->get(route('expo.sale', $sale))->assertOk();
        $this->assertSame(1, \App\Models\ExpoSale::count());
        $this->assertNotSame($inv->invoice_no, $this->buy($expo, $b, [$item->id], $this->jewel(2000))->invoice->invoice_no);
    }

    public function test_the_checkout_spends_what_is_frozen_and_collects_the_balance(): void
    {
        [$expo, $entry, $a, $b, $qr] = $this->approvedToday();   // a: cash 1,000 · b: one QR
        $worth = (float) $entry->items()->where('member_id', $b->id)->value('amount');
        $this->get(\App\Filament\Pages\ExpoCheckout::getUrl())->assertOk();
        $item = $entry->items()->where('member_id', $b->id)->first();

        $value = round(($worth + 500) / 1.03, 2);
        $total = \App\Services\ExpoCheckoutService::price($this->jewel($value)[0])['amount'];
        $due = (float) round($total - $worth);   // the balance is collected in whole rupees
        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)
            ->call('scan', $entry->people()->where('member_id', $b->id)->value('pass_code'))
            ->assertSet('data.member_id', $b->id)->assertSet('data.item_ids', [(string) $item->id])
            ->set('data.lines', $this->jewel($value))
            ->set('data.payments', [['mode' => 'upi', 'amount' => 400, 'reference' => 'U1']])
            ->call('sendCode');
        $page->set('data.otp_code', $this->codeOf($b))
            ->callAction('complete');
        $this->assertSame(0, \App\Models\ExpoSale::count());   // about 500 is due
        $page->set('data.payments', [['mode' => 'upi', 'amount' => 400, 'reference' => 'U1'], ['mode' => 'cash', 'amount' => round($due - 400, 2)]])->callAction('complete')->assertHasNoActionErrors();
        $sale = \App\Models\ExpoSale::firstOrFail();
        $this->assertSame(['EXS-0001', $total, $worth, $due, 0.0], [$sale->sale_no, (float) $sale->total, (float) $sale->credit_used, (float) $sale->collected, (float) $sale->cash_returned]);
        $this->assertSame('redeemed', $qr->fresh()->status);
        $this->refused(fn () => app(RedemptionService::class)->lookup('QRB'), 'already redeemed');
        $this->get(route('expo.sale', $sale))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->refused(fn () => app(ExpoService::class)->cancel($expo, 'x', $this->admin), 'already sold');

        // a wallet is used in part: 515 of 1,000, the rest goes back; nothing is left to spend
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $cash = $entry->items()->where('member_id', $a->id)->value('id');
        $this->buy($expo, $a, [$cash], $this->jewel(500));      // 515
        $this->assertSame(4485.0, (float) MemberWallet::find($a->id)->cash_balance);
        $this->refused(fn () => $svc->checkout($expo, ['member_id' => $a->id, 'item_ids' => [$cash], 'lines' => $this->jewel(500)], $this->admin), 'already used');
        // a pass holder with nothing frozen pays all of it
        $sale = $this->buy($expo, $a, [], $this->jewel(900), [['mode' => 'cash', 'amount' => 927]]);
        $this->assertSame([927.0, 0.0, $this->branch->id], [(float) $sale->collected, (float) $sale->credit_used, (int) $sale->branch_id]);
    }

    /** User 2026-12-26: the dealer never added participants, so the cart is still a draft — its distributors buy all the same. */
    public function test_a_draft_cart_without_participants_is_spent_at_the_checkout(): void
    {
        $expo = $this->expo();
        $a = $this->member('LJE01', $this->branch);
        $b = $this->member('LJE02', $this->branch);
        $qr = $this->qr($b, 'QRB');
        $cash = $this->add($expo, $a, Item::CASH_WALLET, 'cash', 1000);
        $item = $this->add($expo, $b, Item::BILL_QR, $qr->id);
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        $expo = $expo->fresh();
        $entry = $item->entry;
        $this->assertSame([ExpoEntry::DRAFT, 0, null], [$entry->status, $entry->people()->count(), $item->fresh()->held_at]);

        $svc = app(\App\Services\ExpoCheckoutService::class);
        $this->assertSame([$a->id, $b->id], array_keys($svc->buyers($expo)));
        $this->assertSame([$item->id], $svc->available($expo, $b->id)->pluck('id')->all());
        $this->assertSame($this->branch->id, $svc->branchOf($expo, $b->id)->id);
        Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $b->id)
            ->assertSet('data.item_ids', [(string) $item->id])->assertSee('Application: Draft');

        // nothing leaves the wallet until the checkout; then 515 of the 1,000 is spent and the rest goes back
        $this->assertSame(5000.0, (float) MemberWallet::find($a->id)->cash_balance);
        $sale = $this->buy($expo, $a, [$cash->id], $this->jewel(500));
        $this->assertSame([515.0, 0.0, $this->branch->id], [(float) $sale->credit_used, (float) $sale->collected, (int) $sale->branch_id]);
        $this->assertSame(4485.0, (float) MemberWallet::find($a->id)->cash_balance);
        $this->assertNotNull($cash->fresh()->held_at);

        // the QR is frozen and spent in one go
        $worth = (float) $item->amount;
        $this->buy($expo, $b, [$item->id], $this->jewel(round($worth / 1.03, 2) + 1000), [['mode' => 'cash', 'amount' => 1030]]);
        $this->assertSame('redeemed', $qr->fresh()->status);
        $this->assertSame([], $svc->available($expo, $b->id)->all());

        // a row that can no longer be used is named, not offered
        $c = $this->member('LJE03', $this->branch);
        $expo->update(['starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]);
        $gone = $this->add($expo->fresh(), $c, Item::BILL_QR, $this->qr($c, 'QRC')->id);
        $gone->qr->update(['status' => 'redeemed']);
        [$usable, $refused] = $svc->cart($expo, $c->id);
        $this->assertSame([0, 1], [$usable->count(), count($refused)]);
        $this->assertStringContainsString('QRC', $refused[0]);

        // a buyer stays on the list after buying; only a rejected application is refused
        $this->assertSame([$a->id, $b->id, $c->id], array_keys($svc->buyers($expo)));
        $entry->update(['status' => ExpoEntry::REJECTED]);
        $this->assertSame([[], null], [$svc->buyers($expo), $svc->branchOf($expo, $a->id)]);
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        $this->refused(fn () => $svc->checkout($expo->fresh(), ['member_id' => $a->id, 'lines' => $this->jewel(500)], $this->admin), 'Pick the distributor');
    }

    /** User 2026-12-26: one person holds several IDs under one phone number — all their cart rows pay one checkout, with one code. */
    public function test_ids_of_one_phone_number_are_spent_in_one_checkout(): void
    {
        [$expo, $entry, $a, $b, $qr] = $this->approvedToday();
        $c = $this->member('LJE03', $this->branch);
        $c->update(['phone' => $b->phone]);
        $other = $this->add($expo, $c, Item::BILL_QR, $this->qr($c, 'QRC')->id);
        $mine = $entry->items()->where('member_id', $b->id)->first();
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $this->assertSame([$mine->id, $other->id], $svc->available($expo, $b->id)->pluck('id')->all());
        $this->assertSame([$mine->id, $other->id], $svc->available($expo, $c->id)->pluck('id')->all());
        $this->assertCount(1, $svc->available($expo, $a->id));   // another phone: its own row only
        Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $b->id)
            ->assertSet('data.item_ids', [(string) $mine->id, (string) $other->id])->assertSee('Person LJE03 (LJE03)');

        $worth = round((float) $mine->amount + (float) $other->fresh()->amount, 2);
        $lines = $this->jewel(round(($worth + 500) / 1.03, 2));
        $total = \App\Services\ExpoCheckoutService::price($lines[0])['amount'];
        $sale = $this->buy($expo, $b, [$mine->id, $other->id], $lines, [['mode' => 'cash', 'amount' => round($total - $worth, 2)]]);
        $this->assertSame([$b->id, $worth, 2], [(int) $sale->member_id, (float) $sale->credit_used, $sale->items()->count()]);
        $this->assertSame(['redeemed', 'redeemed'], [$qr->fresh()->status, $other->qr->fresh()->status]);
        $this->assertSame([], $svc->available($expo, $c->id)->all());
    }

    public function test_a_bill_gives_its_coins_to_head_office_and_what_is_over_goes_back(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $this->redeemed($m, 'RDM-1', 3);
        $this->add($expo, $m, Item::BILL, 'RDM-1');              // 30,150
        $this->add($expo, $m, Item::DIGI_WALLET, 'gold', 1);     // 10,000
        $this->add($expo, $m, Item::CASH_WALLET, 'cash', 1000);
        $svc->addPerson($expo, $m->id, $this->dealer);
        $entry = $svc->submit($expo, $this->dealer);
        $svc->approve($entry, null, $this->admin);
        $expo->update(['starts_at' => now()->subHour()]);
        $ids = $entry->items()->pluck('id', 'type');
        $buy = fn (float $amount, array $types) => $this->buy($expo, $m, $ids->only($types)->values()->all(), $this->jewel($amount));

        $this->refused(fn () => $buy(20000, [Item::BILL, Item::DIGI_WALLET]), 'not needed');
        $sale = $buy(34126.21, [Item::BILL, Item::DIGI_WALLET]);   // 35,150: half of the gram is enough
        $wallet = MemberWallet::find($m->id);
        $this->assertSame([1.0, 4000.0], [(float) $wallet->digi_gold_grams, (float) $wallet->cash_balance]);
        $this->assertSame(3.0, (float) Stock::where('branch_id', 1)->where('catalog_product_id', $this->coin->id)->value('quantity'));
        $this->assertFalse(app(SalesReturnService::class)->checkBill('RDM-1', $m->id, $this->branch->id)['ok']);   // never returned a second time

        // undone: the coins leave Head Office, the half gram is frozen again — then bought afresh
        app(\App\Services\ExpoCheckoutService::class)->cancel($sale, 'mistake', $this->admin);
        $this->assertSame([0.5, 0.0], [(float) MemberWallet::find($m->id)->digi_gold_grams, (float) Stock::where('branch_id', 1)->where('catalog_product_id', $this->coin->id)->value('quantity')]);
        $buy(34126.21, [Item::BILL, Item::DIGI_WALLET]);
        $this->assertSame(1.0, (float) MemberWallet::find($m->id)->digi_gold_grams);

        $this->refused(fn () => $svc->releaseUnused($ids[Item::CASH_WALLET], $this->dealer), 'Head Office only');
        Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.member_id', $m->id)->callAction('release');
        $this->assertSame(5000.0, (float) MemberWallet::find($m->id)->cash_balance);
        $this->refused(fn () => $svc->releaseUnused($ids[Item::BILL], $this->admin), 'not frozen');
    }

    public function test_a_bill_worth_more_than_the_jewellery_pays_the_rest_to_the_cash_wallet(): void
    {
        $s = app(\App\Services\ExpoCheckoutService::class)->settle(100, collect([
            (new Item)->forceFill(['id' => 1, 'type' => Item::CASH_WALLET, 'amount' => 50]), (new Item)->forceFill(['id' => 2, 'type' => Item::BILL, 'amount' => 80])]));
        $this->assertSame([80.0, 20.0, 30.0, 0.0], [$s['used'][2], $s['used'][1], $s['left'][1], $s['balance']]);
        [$expo, , , $b] = $this->approvedToday();
        $item = Item::where('member_id', $b->id)->first();
        $this->buy($expo, $b, [$item->id], $this->jewel(1000));
        $this->assertSame(round(5000 + (float) $item->amount - 1030, 2), (float) MemberWallet::find($b->id)->cash_balance);
    }

    /** Board 2026-12-21: an approved application still takes rows and people — at once — and gives nothing back. */
    public function test_after_the_approval_the_dealer_adds_but_never_removes(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        [$entry, $a, $b] = $this->submitted($expo);
        $svc->approve($entry, null, $this->admin);
        $this->assertSame(600.0, $this->stock($this->branch));
        $this->assertTrue(ExpoService::addable($expo, $entry->fresh()));
        $this->assertFalse(ExpoService::editable($expo, $entry->fresh()));

        // a row is frozen the moment it is added
        $item = $this->add($expo, $b, Item::CASH_WALLET, 'cash', 500);
        $this->assertNotNull($item->held_at);
        $this->assertSame(4500.0, (float) MemberWallet::find($b->id)->cash_balance);
        $this->refused(fn () => $this->add($expo, $b, Item::CASH_WALLET, 'cash', 100), 'already in the cart');

        // a participant pays the fee and gets the pass at once
        $c = $this->member('LJE03', $this->branch);
        $person = $svc->addPerson($expo, $c->id, $this->dealer);
        $this->assertNotNull($person->pass_no);
        $this->assertNotNull($person->charged_at);
        $this->assertSame(400.0, $this->stock($this->branch));

        // nothing leaves an approved application
        $this->refused(fn () => $svc->removeItem($item->id, $this->dealer), 'Head Office only');
        $this->refused(fn () => $svc->removePerson($expo, $person->id, $this->dealer), 'can no longer be changed');
        $this->assertSame([3, 3, 'approved'], [$entry->items()->count(), $entry->people()->count(), $entry->fresh()->status]);

        // on the screen: the forms stay, the remove buttons are gone
        $this->actingAs($this->dealer);
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->assertSee('Add to cart')->assertSee('Add participant')->assertDontSee('Remove');
        $this->assertSame(3, $entry->items()->count());

        // Head Office removes a row at the branch's request (the Review popup): what was frozen goes back
        $this->actingAs($this->admin);
        Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $expo, 'pageClass' => ViewExpo::class])
            ->mountTableAction('review', $entry)->assertSee('Remove')->call('removeCartItem', $item->id);
        $this->assertSame([2, 5000.0], [$entry->items()->count(), (float) MemberWallet::find($b->id)->cash_balance]);
        $this->actingAs($this->dealer);

        // the expo is over: nothing more
        $expo->update(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDay()]);
        $this->refused(fn () => $this->add($expo, $a, Item::DIGI_WALLET, 'gold', 0.5), 'Bookings for this expo are closed');
    }

    /** Board 2026-12-21: a Spot Booker goes in any number of times, with the coins held; every row names the jewellery. */
    public function test_spot_bookers_repeat_and_rows_carry_the_jewellery_and_the_coins_held(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $this->stock($this->branch, 5000);
        $data = fn (float $amount, int $coins, string $what) => ['member_id' => $m->id, 'type' => Item::SPOT_BOOKER, 'source' => 'cash',
            'quantity' => $amount, 'coins' => $coins, 'description' => $what];
        $first = $svc->addItem($expo, $data(1000, 3, 'Gold chain 8 g'), $this->dealer);
        $second = $svc->addItem($expo, $data(1500, 5, 'Silver anklet'), $this->dealer);
        $this->assertSame([3, 'Gold chain 8 g', 5, 'Silver anklet'], [$first->coins_held, $first->description, $second->coins_held, $second->description]);
        $this->refused(fn () => $svc->addItem($expo, $data(2600, 1, "Ring"), $this->dealer), 'has only ₹2,500.00 left');   // together within the cash stock
        $wallet = $svc->addItem($expo, ['member_id' => $m->id, 'type' => Item::CASH_WALLET, 'source' => 'cash', 'quantity' => 100, 'coins' => 9, 'description' => ' '], $this->dealer);
        $this->assertSame([null, null], [$wallet->coins_held, $wallet->description]);   // coins belong to a Spot Booker only

        $svc->addPerson($expo, $m->id, $this->dealer);
        $entry = $svc->submit($expo, $this->dealer);
        $this->assertSame(2300.0, $this->stock($this->branch));   // 5,000 − 1,000 − 1,500 − 200 fee
        $this->assertSame('Gold chain 8 g', $first->fresh()->description);   // the re-pricing of the submission keeps it

        // Head Office reads the jewellery, the coins held and the in-charge's phone
        $this->branch->update(['incharge' => 'Ravi Kumar', 'phone' => '9876501234']);
        $this->actingAs($this->admin);
        $this->applications($expo)->assertSee('Ravi Kumar')->assertSee('9876501234')
            ->mountTableAction('review', $entry)->assertSee('Gold chain 8 g')->assertSee('Coins held: 5')->assertSee('9876501234');
    }

    /** User 2026-12-17: two Spot Bookers of 1,000 went into the cart on a cash stock of 1,003. */
    public function test_spot_bookers_together_never_exceed_the_cash_stock(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        [$a, $b] = [$this->member('LJE01', $this->branch), $this->member('LJE02', $this->branch)];
        $this->stock($this->branch, 1003);
        $first = $this->add($expo, $a, Item::SPOT_BOOKER, 'cash', 600);
        $this->refused(fn () => $this->add($expo, $b, Item::SPOT_BOOKER, 'cash', 600), 'has only ₹403.00 left');

        $this->actingAs($this->dealer);
        $page = Livewire::test(ExpoCart::class, ['expoId' => $expo->id])
            ->set('data.member_id', $b->id)->set('data.type', Item::SPOT_BOOKER)
            ->assertSet('sources', ['cash' => 'Branch cash stock — ₹403.00 left'])
            ->set('data.quantity', 403)->assertSet('problem', null)
            // a participant's fee (200) comes out of the same cash stock
            ->set('person.member_id', $a->id)->call('addPerson')
            ->assertSet('sources', ['cash' => 'Branch cash stock — ₹203.00 left'])->assertSee('has only');
        $svc->removeItem($first->id, $this->admin);   // Head Office, at the branch's request
        $page->set('data.type', Item::SPOT_BOOKER)
            ->assertSet('sources', ['cash' => 'Branch cash stock — ₹803.00 left'])->assertSet('problem', null);
        $page->set('data.quantity', 803)->set('data.description', 'Ring')->call('add')->assertHasFormErrors(['coins' => 'required'], 'cartForm')
            ->set('data.coins', 4)->call('add')->assertHasNoErrors()
            ->set('data.type', Item::SPOT_BOOKER)->assertSet('sources', []);
        $svc->submit($expo, $this->dealer);
        $this->assertSame(0.0, $this->stock($this->branch));
    }

    /** User 2026-12-23: a Spot Booker need not be of the branch — anything else in the cart still must be. */
    public function test_a_spot_booker_may_be_a_distributor_of_any_branch(): void
    {
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $own = $this->member('LJE01', $this->branch);
        $out = $this->member('LJX77', $this->other);
        $this->stock($this->branch, 10000);

        // found by the full ID or phone only; the branch's own by any part
        $found = fn (string $q) => $svc->cartMembers($this->branch->id, $q)->pluck('member_code')->sort()->values()->all();
        $this->assertSame(['LJE01'], $found('Person'));
        $this->assertSame([], $found('LJX'));
        $this->assertSame(['LJX77'], $found(' LJX77 '));
        $this->assertSame(['LJX77'], $found($out->phone));

        $this->actingAs($this->dealer);
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])
            ->set('data.member_id', $out->id)->set('data.type', Item::CASH_WALLET)->assertSet('sources', [])
            ->set('data.type', Item::SPOT_BOOKER)->assertSet('data.source', 'cash')
            ->set('data.quantity', 4000)->set('data.coins', 1)->set('data.description', 'Ring')->call('add')->assertHasNoErrors();
        $this->assertSame([$out->id, 4000.0], [(int) Item::value('member_id'), (float) Item::value('amount')]);

        $this->refused(fn () => $this->add($expo, $out, Item::CASH_WALLET, 'cash', 100), 'distributor of this branch');
        $svc->addPerson($expo, $own->id, $this->dealer);
        $svc->submit($expo, $this->dealer);
        $this->assertSame(5800.0, $this->stock($this->branch));   // 4,000 Spot Booker + 200 fee
        $this->assertSame(5000.0, (float) MemberWallet::find($out->id)->cash_balance);
    }

    /** Board 2026-12-17: the distributor keeps the coins; the dealer's cash stock pays for the jewellery. */
    public function test_a_spot_booker_is_paid_from_the_branch_cash_stock(): void
    {
        $this->assertSame('Invoice', Item::TYPES[Item::BILL]);
        $expo = $this->expo();
        $svc = app(ExpoService::class);
        $m = $this->member('LJE01', $this->branch);
        $this->stock($this->branch, 10000);

        // the screen: the branch cash stock is offered, the amount is typed
        $this->actingAs($this->dealer);
        Livewire::test(ExpoCart::class, ['expoId' => $expo->id])->assertSee('Spot Booker')
            ->set('data.member_id', $m->id)->set('data.type', Item::SPOT_BOOKER)
            ->assertSet('data.source', 'cash')->assertSet('data.quantity', null)->assertSet('problem', null)
            ->set('data.quantity', 10001)->assertSee('holds only')
            ->set('data.quantity', 9900)->set('data.coins', 2)->set('data.description', 'Bangle')->call('add')->assertHasNoErrors()->assertSee('Spot Booker from cash stock');
        $this->assertSame(10000.0, $this->stock($this->branch));    // a draft takes nothing
        $svc->addPerson($expo, $m->id, $this->dealer);
        $this->refused(fn () => $svc->submit($expo, $this->dealer), 'Not enough cash stock');   // 200 of fees on top
        $this->assertSame(10000.0, $this->stock($this->branch));
        $svc->removeItem((int) Item::value('id'), $this->admin);
        $this->add($expo, $m, Item::SPOT_BOOKER, 'cash', 5000);
        $entry = $svc->submit($expo, $this->dealer);
        $this->assertSame([4800.0, 5000.0], [$this->stock($this->branch), (float) MemberWallet::find($m->id)->cash_balance]);

        // rejected: back to the cash stock, then submitted again
        $this->actingAs($this->admin);
        $svc->reject($entry, 'Check', $this->admin);
        $this->assertSame(10000.0, $this->stock($this->branch));
        $entry = $svc->submit($expo, $this->dealer);
        $svc->approve($entry, null, $this->admin);
        $expo->update(['starts_at' => now()->subHour()]);

        // 3,090 of jewellery: 1,910 returns to the cash stock, nothing to the distributor's wallet
        $item = $entry->items()->first();
        $hq = StockMovement::where('branch_id', 1)->count();
        $sale = $this->buy($expo, $m, [$item->id], $this->jewel(3000));
        $this->assertSame([3090.0, 0.0, 6710.0, 5000.0], [(float) $sale->credit_used, (float) $sale->cash_returned, $this->stock($this->branch), (float) MemberWallet::find($m->id)->cash_balance]);

        // undone: refused while the cash stock has spent it, else the full amount is set aside again
        $checkout = app(\App\Services\ExpoCheckoutService::class);
        $this->stock($this->branch, 100);
        $this->refused(fn () => $checkout->cancel($sale, 'mistake', $this->admin), 'Not enough cash stock');
        $this->stock($this->branch, 6710);
        $checkout->cancel($sale, 'mistake', $this->admin);
        $this->assertSame([4800.0, $hq], [$this->stock($this->branch), StockMovement::where('branch_id', 1)->count()]);
        $svc->releaseUnused($item->id, $this->admin);
        $this->assertSame(9800.0, $this->stock($this->branch));
    }

    /** User 2026-12-27: small QRs of several customers of one branch pay ONE bill — every owner agrees with their own code. */
    public function test_small_qrs_of_several_distributors_pay_one_joint_bill_each_owner_with_their_own_code(): void
    {
        $expo = $this->expo();
        [$a, $b, $c] = [$this->member('LJE01', $this->branch), $this->member('LJE02', $this->branch), $this->member('LJE03', $this->branch)];
        $rows = collect([$a, $b, $c])->map(fn (Member $m, int $k) => $this->add($expo, $m, Item::BILL_QR, $this->qr($m, 'QRJ' . $k)->id));
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        $expo = $expo->fresh();
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $this->assertSame([$this->branch->id], array_keys($svc->branches($expo)));
        $this->assertSame($rows->pluck('id')->all(), $svc->branchCart($expo, $this->branch->id)[0]->pluck('id')->all());
        $this->assertSame([$a->id, $b->id, $c->id], array_keys($svc->branchBuyers($expo, $this->branch->id)));
        $this->assertSame([], $svc->branchCart($expo, $this->other->id)[0]->all());
        $worth = (float) $rows[0]->fresh()->amount;   // the three QRs are worth the same
        $wallet = fn (Member $m) => (float) MemberWallet::find($m->id)->cash_balance;

        // two of the three QRs, billed to the third distributor; the balance in cash
        $lines = $this->jewel(round((2 * $worth + 500) / 1.03, 2));
        $total = \App\Services\ExpoCheckoutService::price($lines[0])['amount'];
        $due = (float) round($total - 2 * $worth);
        $page = Livewire::test(\App\Filament\Pages\ExpoCheckout::class)->set('data.mode', 'branch')->set('data.branch_id', $this->branch->id)
            ->assertSet('data.item_ids', [])->assertSee('Person LJE01 (LJE01)')->assertSee('Person LJE03 (LJE03)')
            ->callFormComponentAction('item_ids', 'tickAll')->assertSet('data.item_ids', $rows->map(fn (Item $i) => (string) $i->id)->all())
            ->callFormComponentAction('item_ids', 'tickNone')->assertSet('data.item_ids', [])
            ->set('data.item_ids', [(string) $rows[0]->id, (string) $rows[1]->id])->set('data.member_id', $c->id)
            ->set('data.lines', $lines)->set('data.payments', [['mode' => 'cash', 'amount' => $due]]);
        $this->assertSame([$a->id, $b->id], $page->instance()->signers()->pluck('id')->all());
        $page->call('sendCode');
        [$codeA, $codeB] = [$this->codeOf($a), $this->codeOf($b)];
        $this->assertSame(0, $c->notifications()->count());   // owns nothing ticked: no code asked
        $page->set('data.codes', ['m' . $a->id => $codeA, 'm' . $b->id => $codeB === '111111' ? '222222' : '111111'])->callAction('complete');
        $this->assertSame(0, \App\Models\ExpoSale::count());   // one wrong code stops the bill, the right one stays good
        $page->set('data.codes', ['m' . $a->id => $codeA, 'm' . $b->id => $codeB])->callAction('complete')->assertHasNoActionErrors()
            ->assertSet('data.mode', 'branch')->assertSet('data.branch_id', $this->branch->id);
        $sale = \App\Models\ExpoSale::firstOrFail();
        $this->assertSame([$c->id, $this->branch->id, 2, true], [(int) $sale->member_id, (int) $sale->branch_id, $sale->items()->count(), $sale->joint()]);
        $this->assertSame([$total, 2 * $worth, $due, 0.0], [(float) $sale->total, (float) $sale->credit_used, (float) $sale->collected, (float) $sale->cash_returned]);
        $this->assertSame(['redeemed', 'redeemed', 'pending'], $rows->map(fn (Item $i) => $i->qr->fresh()->status)->all());
        $this->assertStringContainsString('Person LJE03', json_encode($a->notifications()->first()->data));   // told whose jewellery it paid
        $this->get(route('expo.sale', $sale))->assertOk();
        $this->assertSame([$rows[2]->id], $svc->branchCart($expo, $this->branch->id)[0]->pluck('id')->all());

        // a QR worth more than the jewellery: what is over goes to its OWNER, not to the buyer
        $data = ['mode' => 'branch', 'branch_id' => $this->branch->id, 'member_id' => $a->id, 'item_ids' => [$rows[2]->id], 'lines' => $this->jewel(1000)];
        $before = [$wallet($a), $wallet($c)];
        $this->refused(fn () => $svc->sendCodes($expo, $data, $this->dealer), 'Head Office only');
        $this->refused(fn () => $svc->sendCodes($expo, ['item_ids' => [$rows[0]->id]] + $data, $this->admin), 'already used');
        $this->assertSame([$c->id], array_keys($svc->sendCodes($expo, $data, $this->admin)));
        $this->refused(fn () => $svc->checkout($expo, $data, $this->admin), 'enter the code');
        $this->refused(fn () => $svc->sendCodes($expo, $data, $this->admin, $a->id), 'No code is needed');
        $old = $this->codeOf($c);
        $svc->sendCodes($expo, $data, $this->admin, $c->id);   // sent again to one: the earlier code is dead
        $this->assertNotNull($old);
        $second = $svc->checkout($expo, $data + ['codes' => [$c->id => $this->codeOf($c)]], $this->admin);
        $over = round($worth - 1030, 2);
        $this->assertSame([$before[0], round($before[1] + $over, 2), [$c->id => $over], $over],
            [$wallet($a), $wallet($c), $second->backs(), (float) $second->cash_returned]);
        // the buyer's own wallet may pay a part: then the buyer gives a code too
        $this->assertSame([$a->id, $c->id], $svc->signers(collect([$rows[2]->fresh()]), $a->id, 100.0));

        $tiles = $svc->dashboard($expo);
        $this->assertSame(['2', '2', '3 · ₹' . \App\Support\Money::group(round(2 * $worth + 1030, 2))], [$tiles['Bills'], $tiles['Joint bills'], $tiles['QRs handled']]);
        $this->assertSame(['₹' . \App\Support\Money::group(round($total + 1030, 2)), '₹' . \App\Support\Money::group($due)],
            [$tiles['Total billed']['value'], $tiles['Collected at the counter']['value']]);

        // the undo takes it back from the owner and frees the QR
        $svc->cancel($second, 'mistake', $this->admin);
        $this->assertSame([$before[1], 'pending', null], [$wallet($c), $rows[2]->qr->fresh()->status, $rows[2]->fresh()->expo_sale_id]);
        $this->assertSame('1 (+1 undone)', $svc->dashboard($expo)['Bills']);
    }

    /** User 2026-12-27: no QR pays twice — not by the one-distributor checkout, not by a joint bill, not one after the other. */
    public function test_a_qr_is_never_spent_twice_by_either_kind_of_checkout(): void
    {
        $expo = $this->expo();
        $erode = $this->login('Erode Dealer', $this->other);
        [$a, $b] = [$this->member('LJE01', $this->branch), $this->member('LJE02', $this->branch)];
        [$qa, $qb] = [$this->qr($a, 'QRX1'), $this->qr($b, 'QRX2')];
        $mine = $this->add($expo, $a, Item::BILL_QR, $qa->id);
        $other = $this->add($expo, $b, Item::BILL_QR, $qb->id);
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        $expo = $expo->fresh();
        $svc = app(\App\Services\ExpoCheckoutService::class);
        $worth = (float) $mine->fresh()->amount;
        $lines = $this->jewel(round($worth / 1.03, 2) + 1000);
        $cash = [['mode' => 'cash', 'amount' => 1030]];
        $joint = fn (array $ids, Member $buyer) => ['mode' => 'branch', 'branch_id' => $this->branch->id, 'member_id' => $buyer->id, 'item_ids' => $ids, 'lines' => $lines, 'payments' => $cash];

        // 1. spent by the one-distributor checkout → gone from the branch list, refused on a joint bill
        $this->buy($expo, $a, [$mine->id], $lines, $cash);
        $this->assertSame('redeemed', $qa->fresh()->status);
        $this->assertSame([$other->id], $svc->branchCart($expo, $this->branch->id)[0]->pluck('id')->all());
        $this->assertSame([$other->id], $svc->branchCart($expo, $this->branch->id, false)[0]->pluck('id')->all());   // the screen's list too
        $this->assertSame([], $svc->available($expo, $a->id)->all());
        $this->refused(fn () => $svc->sendCodes($expo, $joint([$mine->id], $b), $this->admin), 'already used');
        $this->refused(fn () => $svc->sendCodes($expo, $joint([$mine->id, $other->id], $b), $this->admin), 'already used');
        $this->refused(fn () => $svc->checkout($expo, $joint([$mine->id], $b) + ['codes' => [$a->id => '123456']], $this->admin), 'already used');
        $this->refused(fn () => $svc->checkout($expo, ['member_id' => $a->id, 'item_ids' => [$mine->id], 'lines' => $lines, 'payments' => $cash, 'otp_code' => '123456'], $this->admin), 'already used');

        // 2. spent by a joint bill → gone from its owner's own checkout and from the next joint bill
        $data = $joint([$other->id], $a);
        $svc->sendCodes($expo, $data, $this->admin);
        $code = $this->codeOf($b);
        $svc->checkout($expo, $data + ['codes' => [$b->id => $code]], $this->admin);
        $this->assertSame('redeemed', $qb->fresh()->status);
        $this->assertSame([[], []], [$svc->available($expo, $b->id)->all(), $svc->branchCart($expo, $this->branch->id)[0]->all()]);
        $this->refused(fn () => $svc->checkout($expo, $data + ['codes' => [$b->id => $code]], $this->admin), 'already used');   // the same click twice
        $this->refused(fn () => $svc->checkout($expo, ['member_id' => $b->id, 'item_ids' => [$other->id], 'lines' => $lines, 'payments' => $cash, 'otp_code' => $code], $this->admin), 'already used');
        $this->assertSame(2, \App\Models\ExpoSale::count());
        $this->assertSame(2, Item::whereNotNull('expo_sale_id')->count());

        // 3. the same QR lying in the carts of TWO branches (both drafts): the first checkout wins, the other row is refused everywhere
        $c = $this->member('LJE03', $this->branch);
        $qc = $this->qr($c, 'QRX3');
        $expo->update(['starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]);
        $here = $this->add($expo->fresh(), $c, Item::BILL_QR, $qc->id);
        RedeemableQr::whereKey($qc->id)->update(['branch_id' => $this->other->id]);
        Bond::whereKey($qc->bond_id)->update(['branch_id' => $this->other->id]);
        try {
            $there = $this->add($expo->fresh(), $c, Item::BILL_QR, $qc->id, null, $erode);
        } catch (HttpException) {
            $there = null;   // the other branch may not take this QR at all: nothing to spend twice
        }
        $expo->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        $expo = $expo->fresh();
        if ($there) {
            // both rows ticked on one bill: the second freeze is refused, nothing is saved
            $both = ['member_id' => $c->id, 'item_ids' => [$here->id, $there->id], 'lines' => $this->jewel(round(3 * $worth / 1.03, 2)), 'payments' => [['mode' => 'cash', 'amount' => $worth]]];
            $svc->sendCode($expo, $both, $this->admin);
            try {
                $svc->checkout($expo, $both + ['otp_code' => $this->codeOf($c)], $this->admin);
                $this->fail('one QR paid twice on one bill');
            } catch (HttpException) {
                $this->assertSame(['pending', 2], [$qc->fresh()->status, \App\Models\ExpoSale::count()]);
            }
        }
        $pick = $svc->available($expo, $c->id)->first();
        $this->buy($expo, $c, [$pick->id], $lines, $cash);
        $this->assertSame('redeemed', $qc->fresh()->status);
        $this->assertSame([], $svc->available($expo, $c->id)->all());
        foreach ([$this->branch, $this->other] as $branch) {
            $this->assertSame([], $svc->branchCart($expo, $branch->id)[0]->all());
            $this->assertSame([], $svc->branchCart($expo, $branch->id, false)[0]->all());   // nor on the screen's remembered list
        }
        $this->assertSame(3, \App\Models\ExpoSale::count());
        $this->assertSame(3, Item::whereNotNull('expo_sale_id')->count());
        $this->assertSame(3, RedeemableQr::where('status', 'redeemed')->count());
    }
}
