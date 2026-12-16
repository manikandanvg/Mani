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
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'open')),
            'closed' => Tab::make(__('Closed'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'closed')),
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
