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
            // User 2026-12-23: more files on an open ticket — a document the desk asked for again,
            // a proof for the dealer. Added to the ticket's own files.
            Forms\Components\FileUpload::make('files')
                ->hiddenLabel()
                ->visible(fn () => $this->ticket()->status === 'open')
                ->placeholder(__('Add files (photo / PDF)'))
                ->multiple()->maxFiles(5)->disk('local')->directory('ticket-attachments')->visibility('private')->maxSize(10240)
                ->acceptedFileTypes(['image/*', 'application/pdf'])
                ->downloadable(false)->openable(false),
        ])->statePath('data');
    }

    /** The requested name / mobile number is written into the distributor's record (super admin). */
    public function applyChange(): void
    {
        $ticket = \App\Services\Support\TicketDesk::apply($this->ticket());
        \Filament\Notifications\Notification::make()->success()->title(__('Changed in the distributor\'s record'))
            ->body($ticket->member?->member_code . ' · ' . $ticket->member?->name . ' · ' . $ticket->member?->phone)->send();
        $this->dispatch('ticket-updated');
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
        $state = $this->form->getState();
        $html = trim((string) ($state['reply'] ?? ''));
        $plain = SupportChatPanel::plain($html);
        $files = $ticket->status === 'open' ? array_values((array) ($state['files'] ?? [])) : [];
        if ($plain === '' && $files === []) {
            return;
        }
        if ($files !== []) {
            $ticket->update(['attachments' => array_values(array_merge((array) ($ticket->attachments ?? []), $files))]);
            $note = trans_choice('{1} :n file attached.|[2,*] :n files attached.', count($files), ['n' => count($files)]);
            $plain = trim($plain . "\n" . $note);
            $html .= '<p><em>' . e($note) . '</em></p>';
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
        $ticket = $this->ticket()->load(['member', 'branch', 'opener.roles', 'assignee', 'closer',
            'replies' => fn ($q) => $q->with('user.roles')->orderBy('created_at')->orderBy('id')]);

        return view('livewire.support-ticket-panel', [
            'ticket' => $ticket,
            'isDesk' => static::isDesk(),
            'request' => \App\Services\Support\TicketDesk::rows($ticket),
            'documentLabels' => \App\Services\Support\TicketDesk::documentLabels($ticket),
            'guides' => \App\Services\Support\TicketDesk::guides($ticket->category, $ticket->member, $ticket->subject),
            'canApply' => \App\Services\Support\TicketDesk::canApply($ticket),
            'facts' => static::isDesk() && $ticket->member
                ? \App\Services\Support\SupportBot::factsForMember($ticket->member) : [],
        ]);
    }
}
