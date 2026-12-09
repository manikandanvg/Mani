<?php

namespace App\Filament\Resources\SupportTicketResource\Pages;

use App\Filament\Resources\SupportTicketResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSupportTicket extends CreateRecord
{
    protected static string $resource = SupportTicketResource::class;

    /**
     * Board 2026-12-09: a "Settlements" ticket goes through only when Head Office can settle
     * something for that distributor today — otherwise the raiser is told why and nothing is created.
     */
    protected function beforeCreate(): void
    {
        $data = $this->data ?? [];
        if (($data['category'] ?? null) !== 'settlement') {
            return;
        }
        $why = \App\Services\ContractSettlementService::ticketBlock(\App\Models\Member::find($data['member_id'] ?? null));
        if ($why !== null) {
            \Filament\Notifications\Notification::make()->danger()->persistent()
                ->title('Settlement ticket not raised')->body($why)->send();
            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
