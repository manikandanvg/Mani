<?php

namespace App\Livewire;

use App\Filament\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Livewire\Component;

/**
 * One ticket as a conversation, shown in a popup on the ticket list (user 2026-12-07): the ticket,
 * its files, every reply in full, and a rich-text reply box — so Head Office answers without
 * leaving the list, and the dealer reads the whole answer instead of a cut table cell.
 *
 * A reply is stored twice, like the Support Chat: `body_html` (as formatted) and `body` (plain —
 * the push notification and the search use it).
 */
class SupportTicketPanel extends Component implements HasForms
{
    use InteractsWithForms;

    public int $ticketId;

    public ?array $data = [];

    public function mount(int $ticketId): void
    {
        $this->ticketId = $ticketId;
        $this->ticket();   // 404 when the ticket is not the viewer's to see
        $this->form->fill();
    }

    /** The ticket, through the resource's own scope: a dealer reaches its branch's tickets only. */
    public function ticket(): SupportTicket
    {
        abort_unless(auth()->check(), 403);

        return SupportTicketResource::getEloquentQuery()->findOrFail($this->ticketId);
    }

    /** How many of a branch's newest tickets the popup reads as one conversation. */
    public const HISTORY = 40;

    /**
     * User 2026-12-12: Head Office reads the BRANCH, not one ticket — every ticket of the ticket's
     * branch, oldest first, with its number, files and replies, as one conversation like the
     * Support Chat. A dealer (and a ticket with no branch) reads the one ticket, as before — and so
     * does everybody for a settlement / cancel request (board 2026-12-15).
     *
     * @return \Illuminate\Support\Collection<int, SupportTicket>
     */
    public function conversation(SupportTicket $ticket): \Illuminate\Support\Collection
    {
        $with = ['member', 'branch', 'opener.roles', 'assignee', 'closer',
            'replies' => fn ($q) => $q->with('user.roles')->orderBy('created_at')->orderBy('id')];

        if (! static::isDesk() || ! $ticket->branch_id || $ticket->standsAlone()) {
            return collect([$ticket->load($with)]);
        }

        $all = SupportTicketResource::getEloquentQuery()->mergeable()->where('branch_id', $ticket->branch_id)
            ->with($with)->latest('id')->limit(self::HISTORY)->get();
        if (! $all->contains('id', $ticket->id)) {
            $all->push($ticket->load($with));   // an old ticket found by a search: shown with the newest
        }

        return $all->sortBy('id')->values();
    }

    /** Another ticket of the same branch becomes the one the reply / close goes to. */
    public function pick(int $id): void
    {
        abort_unless(static::isDesk(), 403);
        $current = $this->ticket();
        $target = SupportTicketResource::getEloquentQuery()->findOrFail($id);
        abort_unless($current->branch_id && (int) $target->branch_id === (int) $current->branch_id
            && ! $current->standsAlone() && ! $target->standsAlone(), 404);

        $this->ticketId = $target->id;
        $this->suggestedKey = null;
        $this->form->fill();
    }

    /** Head Office / support desk (closing and reopening stay theirs). */
    public static function isDesk(): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isDistributor();
    }

    public function form(Form $form): Form
    {
        $bot = \App\Services\Support\SupportBot::class;

        return $form->schema([
            // Ready replies, as in the Support Chat: fixed texts with no member data in them. The one
            // that fits the ticket is offered first; picking one fills the editor, still editable.
            Forms\Components\Select::make('template')
                ->hiddenLabel()
                ->visible(fn () => static::isDesk())   // the desk's texts — a dealer writes its own
                ->placeholder(fn () => __('Ready reply — suggested: :t', ['t' => $bot::ticketOptions()[$this->suggested()] ?? '—']))
                ->options(function () use ($bot) {
                    $all = $bot::ticketOptions();
                    $first = $this->suggested();

                    return isset($all[$first]) ? [$first => $all[$first]] + $all : $all;
                })
                ->searchable()->live()->dehydrated(false)
                ->afterStateUpdated(fn ($state, Forms\Set $set) => $state ? $set('reply', $bot::ticketHtml($state)) : null),
            Forms\Components\RichEditor::make('reply')
                ->hiddenLabel()
                ->placeholder(__('Type a reply…'))
                ->toolbarButtons(['bold', 'italic', 'underline', 'strike', 'bulletList', 'orderedList', 'link', 'blockquote', 'undo', 'redo'])
                ->maxLength(8000),
        ])->statePath('data');
    }

    /** The ready reply that fits this ticket (worked out once per request). */
    protected function suggested(): string
    {
        return $this->suggestedKey ??= \App\Services\Support\SupportBot::suggestReplyForTicket($this->ticket());
    }

    protected ?string $suggestedKey = null;

    public function send(bool $close = false): void
    {
        $ticket = $this->ticket();
        $html = trim((string) ($this->form->getState()['reply'] ?? ''));
        $plain = SupportChatPanel::plain($html);
        if ($plain === '') {
            return;
        }

        SupportTicketReply::create([
            'ticket_id' => $ticket->id,
            'user_id' => auth()->id(),
            'body' => $plain,
            'body_html' => SupportChatPanel::clean($html),
        ]);
        $this->form->fill();

        if ($close && static::isDesk() && $ticket->status === 'open') {
            $this->setStatus($ticket, 'closed');

            return;
        }
        $this->dispatch('ticket-updated');
    }

    public function toggleStatus(): void
    {
        abort_unless(static::isDesk(), 403);
        $ticket = $this->ticket();
        $this->setStatus($ticket, $ticket->status === 'open' ? 'closed' : 'open');
    }

    /**
     * User 2026-12-12: "Close all tickets" — every OPEN ticket of the branch is closed in one click.
     * Each one is closed the same way as by its own button (its distributor gets the usual
     * "ticket resolved" notice). Settlement / cancel requests are closed one by one, never here.
     */
    public function closeAll(): void
    {
        abort_unless(static::isDesk(), 403);
        $ticket = $this->ticket();
        abort_unless($ticket->branch_id && ! $ticket->standsAlone(), 404);

        SupportTicketResource::getEloquentQuery()->mergeable()->where('branch_id', $ticket->branch_id)->where('status', 'open')
            ->orderBy('id')->get()
            ->each(fn (SupportTicket $t) => $t->update(['status' => 'closed', 'closed_by' => auth()->id(), 'closed_at' => now()]));

        $this->dispatch('support-ticket-changed');
    }

    protected function setStatus(SupportTicket $ticket, string $status): void
    {
        $ticket->update($status === 'closed'
            ? ['status' => 'closed', 'closed_by' => auth()->id(), 'closed_at' => now()]
            : ['status' => 'open', 'closed_by' => null, 'closed_at' => null]);
        // the list behind the popup shuts it and drops the ticket from the tab it was opened from
        $this->dispatch('support-ticket-changed');
    }

    /** A reply as safe HTML — the formatted text when there is one, else the plain text. */
    public static function bodyHtml(SupportTicketReply $reply): string
    {
        return filled($reply->body_html)
            ? SupportChatPanel::clean((string) $reply->body_html)
            : nl2br(e((string) $reply->body));
    }

    public function render()
    {
        $tickets = $this->conversation($this->ticket());
        $ticket = $tickets->firstWhere('id', $this->ticketId);

        return view('livewire.support-ticket-panel', [
            'ticket' => $ticket,     // the one the reply / close goes to
            'tickets' => $tickets,   // the conversation: the branch's tickets (one for a dealer)
            'earlier' => static::isDesk() && $ticket->branch_id && ! $ticket->standsAlone()
                ? max(0, SupportTicketResource::getEloquentQuery()->mergeable()->where('branch_id', $ticket->branch_id)->count() - $tickets->count()) : 0,
            'isDesk' => static::isDesk(),
            'facts' => static::isDesk() && $ticket->member
                ? \App\Services\Support\SupportBot::factsForMember($ticket->member) : [],
        ]);
    }
}
