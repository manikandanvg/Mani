<?php

namespace Tests\Feature;

use App\Filament\Resources\SupportTicketResource\Pages\ListSupportTickets;
use App\Livewire\SupportTicketPanel;
use App\Models\Branch;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * User 2026-12-07: a ticket opens in a popup like the Support Chat — the whole conversation in
 * full, a rich-text reply, "Send & close" — for Head Office and for the dealer of the ticket.
 */
class SupportTicketPopupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', 'admin@lordicl.com')->firstOrFail();
        $this->actingAs($this->admin);
    }

    private function ticket(array $attrs = []): SupportTicket
    {
        return SupportTicket::create($attrs + ['subject' => 'Sales incentive pending', 'category' => 'commission',
            'priority' => 'high', 'status' => 'open']);
    }

    private function dealer(Branch $branch, string $email): User
    {
        $user = User::create(['name' => 'Dealer ' . $branch->id, 'email' => $email, 'password' => bcrypt('secret'),
            'status' => 'active', 'branch_id' => $branch->id]);
        $user->assignRole('distributor');

        return $user;
    }

    public function test_the_desk_replies_in_rich_text_from_the_popup(): void
    {
        $ticket = $this->ticket();

        $list = Livewire::test(ListSupportTickets::class)->mountTableAction('chat', $ticket)->assertHasNoTableActionErrors();
        // a click on the row opens the same popup; the row has that one button only
        $this->assertSame('chat', $list->instance()->getTable()->getRecordAction($ticket));
        $this->assertSame([], array_intersect(['edit', 'close', 'reopen'], array_keys($list->instance()->getTable()->getFlatActions())));

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->assertSee('Sales incentive pending')
            ->set('data.reply', '<p>Paid up to your <strong>EP limit</strong>.</p><script>alert(1)</script><ul><li>Rs 25,000</li></ul>')
            ->call('send')
            ->assertDispatched('ticket-updated')
            ->assertSee('EP limit');

        $reply = SupportTicketReply::firstOrFail();
        $this->assertSame($this->admin->id, $reply->user_id);
        $this->assertStringContainsString('<strong>EP limit</strong>', $reply->body_html);
        $this->assertStringNotContainsString('<script', $reply->body_html);
        $this->assertStringContainsString('Paid up to your EP limit.', $reply->body);
        $this->assertStringContainsString('• Rs 25,000', $reply->body);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame($reply->id, $ticket->fresh()->latestReply->id);

        // an empty editor sends nothing
        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])->set('data.reply', '<p> </p>')->call('send');
        $this->assertSame(1, SupportTicketReply::count());
    }

    public function test_the_popup_offers_the_fitting_ready_reply_and_fills_the_editor(): void
    {
        $bot = \App\Services\Support\SupportBot::class;

        // from the wording; when the wording names nothing, from the category; Tamil when written in Tamil
        $this->assertSame('withdrawal', $bot::suggestReplyForTicket($this->ticket(['subject' => 'Withdrawal not received', 'category' => 'general'])));
        $this->assertSame('dealer', $bot::suggestReplyForTicket($this->ticket(['subject' => 'Please help', 'category' => 'stock'])));
        $this->assertSame('general', $bot::suggestReplyForTicket($this->ticket(['subject' => 'Please help', 'category' => 'device'])));
        $this->assertSame('incentive:ta', $bot::suggestReplyForTicket($this->ticket(['subject' => 'கமிஷன் வரவில்லை'])));

        $ticket = $this->ticket();   // "Sales incentive pending"
        $this->assertSame('incentive', $bot::suggestReplyForTicket($ticket));

        $panel = Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->assertSee('Ready reply')
            ->set('data.template', 'under_review');
        $this->assertStringContainsString('update you in this ticket', $panel->get('data.reply'));
        $this->assertStringNotContainsString('this chat', $panel->get('data.reply'));

        $panel->call('send');
        $this->assertStringContainsString('with our accounts team', SupportTicketReply::firstOrFail()->body);
    }

    public function test_send_and_close_closes_the_ticket_and_tells_the_list(): void
    {
        $ticket = $this->ticket();

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->set('data.reply', '<p>Done.</p>')
            ->call('send', true)
            ->assertDispatched('support-ticket-changed');

        $ticket->refresh();
        $this->assertSame('closed', $ticket->status);
        $this->assertSame($this->admin->id, $ticket->closed_by);
        $this->assertNotNull($ticket->closed_at);
        $this->assertSame('Done.', $ticket->replies()->value('body'));

        // the list, with the popup open, hears it: popup shut, ticket gone from the Open tab
        $other = $this->ticket(['subject' => 'Another matter']);
        $list = Livewire::test(ListSupportTickets::class)->mountTableAction('chat', $other);
        $other->update(['status' => 'closed']);
        $list->dispatch('support-ticket-changed')
            ->assertSet('mountedTableActions', [])
            ->assertCanNotSeeTableRecords([$other]);

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])->call('toggleStatus');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->closed_at);
    }

    public function test_a_dealer_reads_and_answers_its_own_ticket_only_and_cannot_close_it(): void
    {
        $mine = Branch::create(['name' => 'Dealer One', 'level' => 'reseller', 'is_active' => true]);
        $theirs = Branch::create(['name' => 'Dealer Two', 'level' => 'reseller', 'is_active' => true]);
        $dealer = $this->dealer($mine, 'dealer.one@example.test');
        $ticket = $this->ticket(['branch_id' => $mine->id]);
        $foreign = $this->ticket(['branch_id' => $theirs->id, 'subject' => 'Someone else']);
        $long = str_repeat('A long answer from Head Office. ', 40);   // far past the old 500-character cut
        SupportTicketReply::create(['ticket_id' => $ticket->id, 'user_id' => $this->admin->id, 'body' => $long,
            'body_html' => '<p>' . $long . '<em>the end</em></p>']);

        $this->actingAs($dealer);
        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])
            ->assertSee('the end')
            ->assertDontSee('Send & close')
            ->assertDontSee('Case facts')
            ->assertDontSee('Ready reply')
            ->set('data.reply', '<p>Thank you</p>')
            ->call('send', true)                      // a dealer cannot close through "send & close"
            ->assertDispatched('ticket-updated');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame($dealer->id, $ticket->replies()->latest('id')->value('user_id'));

        Livewire::test(SupportTicketPanel::class, ['ticketId' => $ticket->id])->call('toggleStatus')->assertForbidden();
        // another branch's ticket is not reachable at all
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(SupportTicketPanel::class, ['ticketId' => $foreign->id]);
    }
}
