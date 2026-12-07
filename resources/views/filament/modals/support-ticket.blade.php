{{-- Ticket popup (user 2026-12-07): the ticket as a conversation + rich-text reply in a modal. --}}
@livewire(\App\Livewire\SupportTicketPanel::class, ['ticketId' => $record->id], key('support-ticket-' . $record->id))
