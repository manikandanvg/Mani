<?php

namespace App\Filament\Resources\SupportTicketResource\Pages;

use App\Filament\Resources\SupportTicketResource;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListSupportTickets extends ListRecords
{
    protected static string $resource = SupportTicketResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // User 2026-12-12: the ticket twin of "Merge duplicate chats" — by branch.
            \Filament\Actions\Action::make('merge_branch_tickets')
                ->label('Merge branch tickets')
                ->icon('heroicon-o-arrows-pointing-in')
                ->color('warning')
                ->visible(fn () => ! SupportTicketResource::forDealer() && \App\Models\SupportTicket::hasMergedColumn())
                ->requiresConfirmation()
                ->modalHeading('Merge branch tickets')
                ->modalDescription(function () {
                    $svc = app(\App\Services\Support\TicketMergeService::class);
                    $open = $svc->groups();
                    $all = $svc->groups(true);
                    if ($all->isEmpty()) {
                        return 'No branch has more than one ticket to merge (Settlement and Cancel Invoice/Contract tickets are left out).';
                    }

                    return $open->count() . ' branch(es) have more than one OPEN ticket (' . $open->sum->count() . ' tickets); counting closed tickets too, '
                        . $all->count() . ' branch(es) have ' . $all->sum->count() . ' tickets between them. '
                        . 'Each branch\'s tickets become ONE ticket with the whole conversation in the order it was written; '
                        . 'the past ticket numbers stay on it. Settlement and Cancel Invoice/Contract tickets are left out. No message is sent. This cannot be undone.';
                })
                ->form([
                    \Filament\Forms\Components\Checkbox::make('with_closed')
                        ->label('Also merge each branch\'s CLOSED tickets (the whole history in one ticket)')
                        ->default(false),
                ])
                ->action(function (array $data) {
                    $r = app(\App\Services\Support\TicketMergeService::class)->mergeAll((bool) ($data['with_closed'] ?? false));
                    \Filament\Notifications\Notification::make()->success()
                        ->title($r['removed'] ? "{$r['removed']} ticket(s) merged — {$r['branches']} branch(es) now have one ticket each" : 'Nothing to merge')
                        ->send();
                    $this->resetPage();
                }),
            \Filament\Actions\CreateAction::make(),
        ];
    }

    /** Head Office sees this page as "Distributors Ticket" (board 2026-11-15). */
    public function getTitle(): string
    {
        return SupportTicketResource::forDealer() ? __('Tickets') : __('Distributors Ticket');
    }

    public function getBreadcrumb(): ?string
    {
        return $this->getTitle();
    }

    public function getTabs(): array
    {
        return [
            // NB: the parameter MUST be named $query — Filament injects it by name,
            // and a mis-named param silently receives a model-less Builder instead.
            'open' => Tab::make(__('Open'))
                ->modifyQueryUsing(fn (Builder $query) => SupportTicketResource::onePerBranch($query->where('status', 'open'), 'open', $this)),
            'closed' => Tab::make(__('Closed'))
                ->modifyQueryUsing(fn (Builder $query) => SupportTicketResource::onePerBranch($query->where('status', 'closed'), 'closed', $this)),
        ];
    }

    /**
     * A ticket was closed / reopened INSIDE the popup (SupportTicketPanel): shut the popup — the
     * ticket has left the tab it was opened from — and draw the list again.
     */
    #[\Livewire\Attributes\On('support-ticket-changed')]
    public function ticketChanged(): void
    {
        if (filled($this->mountedTableActions)) {
            $this->unmountTableAction();
        }
        $this->resetPage();
    }

    public function getDefaultActiveTab(): string
    {
        return 'open';
    }
}
