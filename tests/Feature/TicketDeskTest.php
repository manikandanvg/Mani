<?php

namespace Tests\Feature;

use App\Filament\Resources\SupportTicketResource\Pages\CreateSupportTicket;
use App\Livewire\SupportTicketPanel;
use App\Models\Branch;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\Rank;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use App\Models\User;
use App\Services\Support\SupportBot;
use App\Services\Support\TicketDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * User 2026-12-23: the branch ticket desk — a mobile number / name change and "switch the account
 * to another person" are categories with their own form and named documents; what the dealer
 * types picks the category and fills the form; the same request is not raised twice; the ticket
 * points to the Track screens; Head Office applies the change from the ticket. Tickets are not merged.
 */
class TicketDeskTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Member $member;

    private User $admin;

    private User $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        foreach (['distributor', 'super_admin'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }
        Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Taluka Branch', 'city' => 'Salem', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Member'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'LJW0017594', 'name' => 'AMUTHA', 'phone' => '9751625978', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'hq@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->admin->assignRole('super_admin');
        $this->dealer = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id]);
        $this->dealer->assignRole('distributor');
        $this->actingAs($this->dealer);
    }

    private function file(string $name): UploadedFile
    {
        return UploadedFile::fake()->image($name, 200, 200);
    }

    public function test_what_the_dealer_types_names_the_category_the_distributor_and_the_new_number(): void
    {
        $this->assertSame('phone_change', TicketDesk::categoryOf('i want change phone no'));
        $this->assertSame('phone_change', TicketDesk::categoryOf('MOBILE NUMBER CHANGING OLD 9790981102 To NEW 9843855515'));
        $this->assertSame('phone_change', TicketDesk::categoryOf('Mob no change oldno-9344283935 new no- 9629192371'));
        $this->assertSame('name_change', TicketDesk::categoryOf('Name Correction in spelling for this ID'));
        $this->assertSame('account_transfer', TicketDesk::categoryOf('Changing old id to new person'));
        $this->assertSame('kyc_change', TicketDesk::categoryOf('PAN CARD CHANGE'));
        $this->assertSame('incentive', TicketDesk::categoryOf('Sales incentive pending'));
        $this->assertSame('old_system', TicketDesk::categoryOf('OLD DIGI GOLD TRANSFER TO NEW APP REQUEST'));
        $this->assertSame('sales_return', TicketDesk::categoryOf('Sales return still pending SR-000170'));
        // "mobile app" is not a number change, a gold wallet is not the old wallet
        $this->assertNull(TicketDesk::categoryOf('Mobile app not open'));
        $this->assertNotSame('old_system', TicketDesk::categoryOf('Digi gold wallet amount debited'));
        $this->assertNull(TicketDesk::categoryOf('Please help'));

        $read = TicketDesk::read('I’d no ljw0017594 Mobile number change old no 9751625978 new no 8754750714');
        $this->assertSame(['category' => 'phone_change', 'member_id' => $this->member->id, 'new_phone' => '8754750714', 'new_name' => null], $read);
        // one number only: it is the new one when it is not the number on record
        $this->assertSame('9865810953', TicketDesk::read('PHONENUMBER CHANGE TO 9865810953', $this->member->id)['new_phone']);
        $this->assertNull(TicketDesk::read('phone number change 9751625978', $this->member->id)['new_phone']);
        $this->assertSame('Vetrivelan', TicketDesk::read('Change the Name of Distributor (Amutha to Vetrivelan)')['new_name']);
    }

    public function test_a_mobile_number_change_is_raised_as_a_form_with_the_three_documents(): void
    {
        // typing the request opens the right form, filled in
        $form = Livewire::test(CreateSupportTicket::class)
            ->fillForm(['subject' => 'ljw0017594 mobile number change old 9751625978 new 8754750714'])
            ->assertFormSet(['category' => 'phone_change', 'member_id' => $this->member->id, 'req_new_phone' => '8754750714'])
            ->assertFormFieldIsVisible('doc_letter')->assertFormFieldIsVisible('doc_aadhaar')->assertFormFieldIsVisible('doc_pan')
            ->assertFormFieldIsHidden('attachments')->assertFormFieldIsHidden('req_new_name');

        // every document is required, and the number must be a new one
        $form->fillForm(['priority' => 'medium', 'req_reason' => 'Lost the SIM', 'req_new_phone' => '9751625978',
            'doc_letter' => [$this->file('letter.jpg')]])
            ->call('create')
            ->assertHasFormErrors(['doc_aadhaar' => 'required', 'doc_pan' => 'required', 'req_new_phone']);
        $this->assertSame(0, SupportTicket::count());

        $form->fillForm(['req_new_phone' => '8754750714', 'doc_aadhaar' => [$this->file('aadhaar.jpg')], 'doc_pan' => [$this->file('pan.jpg')]])
            ->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::firstOrFail();
        $this->assertSame('phone_change', $ticket->category);
        $this->assertSame('Mobile number change — LJW0017594 AMUTHA — 9751625978 → 8754750714', $ticket->subject);
        $this->assertSame($this->branch->id, $ticket->branch_id);
        $this->assertSame(['phone' => '8754750714'], $ticket->details['new']);
        $this->assertSame(['name' => 'AMUTHA', 'phone' => '9751625978'], $ticket->details['old']);
        $this->assertSame('Lost the SIM', $ticket->details['reason']);
        $this->assertStringContainsString('ljw0017594 mobile number change', $ticket->details['typed']);
        $this->assertCount(3, $ticket->attachments);
        $this->assertSame(['letter' => [0], 'aadhaar' => [1], 'pan' => [2]], $ticket->details['documents']);
        $this->assertSame('Aadhaar card', TicketDesk::documentLabels($ticket)[1]);

        // the same change is not asked twice while the first is open — and nothing is merged
        Livewire::test(CreateSupportTicket::class)
            ->fillForm(['subject' => 'phone number change', 'member_id' => $this->member->id, 'priority' => 'medium', 'req_new_phone' => '8754750715',
                'req_reason' => 'Again', 'doc_letter' => [$this->file('l.jpg')], 'doc_aadhaar' => [$this->file('a.jpg')], 'doc_pan' => [$this->file('p.jpg')]])
            ->call('create')->assertNotified($ticket->ticket_no . ' is already open for this request');
        $this->assertSame(1, SupportTicket::count());
        // another kind of request for the same distributor is its own ticket
        $this->assertNull(TicketDesk::openTwin('name_change', $this->member->id));
    }

    public function test_switching_the_account_to_another_person_asks_for_the_new_persons_details_and_documents(): void
    {
        $form = Livewire::test(CreateSupportTicket::class)
            ->fillForm(['subject' => 'Changing old id to new person', 'member_id' => $this->member->id, 'priority' => 'high'])
            ->assertFormSet(['category' => 'account_transfer'])
            ->assertFormFieldIsVisible('req_new_name')->assertFormFieldIsVisible('req_new_phone')->assertFormFieldIsVisible('req_relation');
        $form->call('create')->assertHasFormErrors(['req_new_name' => 'required', 'req_relation' => 'required', 'req_reason' => 'required',
            'doc_letter' => 'required', 'doc_aadhaar' => 'required', 'doc_pan' => 'required']);

        $form->fillForm(['req_new_name' => ' vetrivelan  k ', 'req_new_phone' => '9843855515', 'req_relation' => 'Son', 'req_reason' => 'Holder is abroad',
            'doc_letter' => [$this->file('l.jpg')], 'doc_aadhaar' => [$this->file('a.jpg')], 'doc_pan' => [$this->file('p.jpg')]])
            ->call('create')->assertHasNoFormErrors();

        $ticket = SupportTicket::firstOrFail();
        $this->assertSame('account_transfer', $ticket->category);
        $this->assertSame('Switch account — LJW0017594 AMUTHA → VETRIVELAN K (9843855515)', $ticket->subject);
        $this->assertSame(['name' => 'VETRIVELAN K', 'phone' => '9843855515', 'relation' => 'Son'], $ticket->details['new']);
        $this->assertSame('PAN card of the new person', TicketDesk::documentLabels($ticket)[2]);
    }

    public function test_an_ordinary_ticket_keeps_its_subject_and_its_single_attachment_rule(): void
    {
        Livewire::test(CreateSupportTicket::class)
            ->fillForm(['subject' => 'Sales incentive pending for INV-B56-0589', 'member_id' => $this->member->id, 'priority' => 'medium'])
            ->assertFormSet(['category' => 'incentive'])
            ->assertFormFieldIsVisible('attachments')->assertFormFieldIsHidden('doc_letter')
            ->call('create')->assertHasFormErrors(['attachments' => 'required']);

        // a category the dealer chose itself is not overruled by the wording
        Livewire::test(CreateSupportTicket::class)
            ->fillForm(['category' => 'general', 'subject' => 'Sales incentive pending', 'member_id' => $this->member->id, 'priority' => 'medium',
                'attachments' => [$this->file('shot.jpg')]])
            ->assertFormSet(['category' => 'general'])
            ->call('create')->assertHasNoFormErrors();
        $ticket = SupportTicket::firstOrFail();
        $this->assertSame('Sales incentive pending', $ticket->subject);
        $this->assertNull($ticket->details);
    }

    private function request(array $new = ['phone' => '8754750714'], string $category = 'phone_change'): SupportTicket
    {
        return SupportTicket::create(['subject' => 'Mobile number change — LJW0017594 AMUTHA — 9751625978 → 8754750714', 'category' => $category,
            'priority' => 'medium', 'status' => 'open', 'member_id' => $this->member->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->dealer->id,
            'attachments' => ['ticket-attachments/l.jpg', 'ticket-attachments/a.jpg', 'ticket-attachments/p.jpg'],
            'details' => ['type' => $category, 'old' => ['name' => 'AMUTHA', 'phone' => '9751625978'], 'new' => $new, 'reason' => 'Lost the SIM',
                'documents' => ['letter' => [0], 'aadhaar' => [1], 'pan' => [2]]]]);
    }

    public function test_the_popup_shows_the_request_and_head_office_applies_it(): void
    {
        $ticket = $this->request();

        // the dealer sees its request and the Track screen, but cannot apply it
        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->assertSee('Mobile Number Change')->assertSee('9751625978')->assertSee('8754750714')->assertSee('Lost the SIM')
            ->assertSee('Aadhaar card')->assertSee('Track Distributor')
            ->assertDontSee('Apply change')
            ->call('applyChange')->assertForbidden();
        $this->assertSame('9751625978', $this->member->fresh()->phone);

        $this->actingAs($this->admin);
        $this->assertSame('docs_missing', SupportBot::suggestReplyForTicket($ticket));
        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->assertSee('Apply change')
            ->call('applyChange')
            ->assertNotified('Changed in the distributor\'s record')
            ->assertDontSee('Apply change');

        $this->assertSame('8754750714', $this->member->fresh()->phone);
        $this->assertSame('AMUTHA', $this->member->fresh()->name);
        $change = MemberChange::where('kind', 'profile')->firstOrFail();
        $this->assertSame(['phone' => '9751625978'], $change->old);
        $this->assertSame('Mobile 8754750714', $change->describe('new'));
        $this->assertStringContainsString('Mobile number: 9751625978 → 8754750714', SupportTicketReply::firstOrFail()->body);
        $this->assertNotEmpty($ticket->fresh()->details['applied_at']);
        $this->assertSame('open', $ticket->fresh()->status);          // closing stays a decision of the desk
        $this->assertFalse(TicketDesk::canApply($ticket->fresh()));   // once only

        // a switch of the holder writes the name and the number together
        $switch = $this->request(['name' => 'VETRIVELAN K', 'phone' => '9843855515', 'relation' => 'Son'], 'account_transfer');
        TicketDesk::apply($switch);
        $this->assertSame(['VETRIVELAN K', '9843855515'], [$this->member->fresh()->name, $this->member->fresh()->phone]);
    }

    public function test_more_files_are_added_to_an_open_ticket_from_the_popup(): void
    {
        $ticket = $this->request();

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->set('data.files', [$this->file('letter-signed.jpg')])
            ->call('send')
            ->assertDispatched('ticket-updated');

        $this->assertCount(4, $ticket->fresh()->attachments);
        $this->assertSame('1 file attached.', SupportTicketReply::firstOrFail()->body);
        $this->assertSame($this->dealer->id, SupportTicketReply::firstOrFail()->user_id);
    }

    public function test_ready_replies_cover_the_change_requests_and_the_track_guides(): void
    {
        $options = SupportBot::options();
        foreach (['phone_change', 'name_change', 'account_transfer', 'use_form', 'docs_missing', 'change_done', 'change_refused',
            'guide_earning', 'guide_distributor', 'guide_qr', 'guide_stock', 'sales_return', 'old_system', 'phone_change:ta'] as $key) {
            $this->assertArrayHasKey($key, $options);
            $this->assertNotEmpty(SupportBot::body($key));
        }
        // the Support Chat: a distributor is told to go through the branch, with the three documents
        $this->assertSame('phone_change', SupportBot::topicOf('I want to change my mobile number'));
        $this->assertSame('name_change', SupportBot::topicOf('name correction in my id'));
        $this->assertSame('account_transfer', SupportBot::topicOf('please switch my id to my son'));
        $this->assertStringContainsString('request letter signed by you and by the dealer', SupportBot::body('phone_change'));
        $this->assertStringContainsString('Aadhaar card of the new person', SupportBot::body('account_transfer'));
        // no template carries anybody's detail
        foreach (array_keys(config('support_replies.templates')) as $key) {
            $this->assertNull(SupportBot::personalDetailIn((string) SupportBot::body($key)), $key);
        }

        // tickets: a plain ticket asking for a change is sent to the form; an incentive ticket to Track Earning
        $plain = SupportTicket::create(['subject' => 'Mobile number change', 'category' => 'general', 'priority' => 'medium', 'status' => 'open']);
        $this->assertSame('use_form', SupportBot::suggestReplyForTicket($plain));
        $incentive = SupportTicket::create(['subject' => 'Please check', 'category' => 'incentive', 'priority' => 'medium', 'status' => 'open']);
        $this->assertSame('guide_earning', SupportBot::suggestReplyForTicket($incentive));
        $this->assertStringContainsString('reply in this ticket', SupportBot::ticketHtml('guide_earning'));

        // settlements (user 2026-12-23): the chat explains the route; a ticket gets "under process" or "raise it as one"
        $this->assertSame('settlement', SupportBot::topicOf('my forward contract has expired please give settlement'));
        $this->assertSame('settlement', SupportBot::topicOf('G12 plan matured'));
        $this->assertSame('settlement', SupportBot::topicOf('Expiry G 12 scheme'));
        $this->assertSame('settlement', TicketDesk::categoryOf('Expiry G 12 scheme'));
        $this->assertSame('login', SupportBot::topicOf('otp expired, cannot login'));   // not every "expired" is a contract
        $this->assertSame('settlement_raise', SupportBot::suggestReplyForTicket(
            SupportTicket::create(['subject' => 'Expiry G 12 scheme', 'category' => 'scheme', 'priority' => 'medium', 'status' => 'open'])));
        $this->assertSame('gold_saving', SupportBot::topicOf('gold saving renewal not updated'));
        $settle = SupportTicket::create(['subject' => 'Gold saving plan settlement', 'category' => 'settlement', 'priority' => 'medium', 'status' => 'open']);
        $this->assertSame('settlement_progress', SupportBot::suggestReplyForTicket($settle));
        $wrong = SupportTicket::create(['subject' => 'The forward contract has expired so please give Settlement', 'category' => 'scheme', 'priority' => 'medium', 'status' => 'open']);
        $this->assertSame('settlement_raise', SupportBot::suggestReplyForTicket($wrong));
        foreach (['settlement', 'settlement_raise', 'settlement_progress', 'settlement_not_due', 'settlement_done'] as $key) {
            $this->assertArrayHasKey($key, $options);
        }

        $this->actingAs($this->admin);
        $labels = fn (string $category) => array_column(TicketDesk::guides($category, $this->member), 'label');
        $this->assertSame(['Track Earning', 'Track Distributor'], $labels('incentive'));
        $this->assertSame(['Track QR', 'Track Stock'], $labels('sales_return'));
        $this->assertStringContainsString('q=LJW0017594', TicketDesk::guides('incentive', $this->member)[0]['url']);
        $this->assertSame([], TicketDesk::guides('device'));

        // Board 2026-12-25: a settlement ticket opens the Settlements page on the contract it names, else on the distributor
        $this->assertSame(['Track settlement', 'Track Distributor', 'Track QR'], $labels('settlement'));
        $plan = \App\Models\Plan::create(['code' => 'G5', 'name' => ['en' => 'Retailer'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $bond = \App\Models\Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => now(), 'value' => 25000, 'invoice_no' => 'INV-000777', 'status' => 'active']);
        \App\Models\MemberContract::forceCreate(['contract_no' => 'LJC-000123', 'member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_id' => $bond->id,
            'amount' => 25000, 'start_date' => '2025-01-01', 'end_date' => '2026-01-01', 'status' => 'matured']);
        $this->assertSame('LJC-000123', TicketDesk::settlementSearch($this->member, 'Need settlement for ljc-000123 please'));
        $this->assertSame('LJC-000123', TicketDesk::settlementSearch($this->member, 'Contract matured, bill INV-000777'));
        $this->assertSame('LJW0017594', TicketDesk::settlementSearch($this->member, 'Contract Matured - G5 RETAILER'));
        $this->assertNull(TicketDesk::settlementSearch(null, 'Forward contract settlement - reg'));
        $url = TicketDesk::guides('settlement', $this->member, 'Need settlement LJC-000123')[0]['url'];
        $this->assertStringContainsString('tableSearch=LJC-000123', $url);
        $this->get($url)->assertOk()->assertSee('LJC-000123');
    }

    public function test_open_tickets_are_put_into_the_category_their_subject_names(): void
    {
        $make = fn (string $subject, ?string $category, string $status = 'open') => SupportTicket::create(
            ['subject' => $subject, 'category' => $category, 'priority' => 'medium', 'status' => $status]);
        $phone = $make('Mobile number change', 'general');
        $name = $make('Name change', 'app');
        $margin = $make('Bill margin not received', 'commission');
        $cancel = $make('Cancellation of wrongly put contract', 'billing');   // never INTO a request Head Office acts on
        $stock = $make('Cash stock is in Negative value', 'billing');          // billing → stock is no narrower home
        $closed = $make('Mobile number change', 'general', 'closed');

        $this->artisan('support:recategorise-tickets')->expectsOutputToContain('3 open ticket(s) would move.')->assertSuccessful();
        $this->assertSame('general', $phone->fresh()->category);

        $this->artisan('support:recategorise-tickets --apply')->expectsOutputToContain('3 open ticket(s) moved.')->assertSuccessful();
        $this->assertSame(['phone_change', 'name_change', 'incentive', 'billing', 'billing', 'general'],
            [$phone->fresh()->category, $name->fresh()->category, $margin->fresh()->category, $cancel->fresh()->category,
                $stock->fresh()->category, $closed->fresh()->category]);
        $this->artisan('support:recategorise-tickets --apply')->expectsOutputToContain('0 open ticket(s) moved.')->assertSuccessful();
    }
}
