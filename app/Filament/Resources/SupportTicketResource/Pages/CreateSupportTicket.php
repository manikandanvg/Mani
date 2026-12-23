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
        // User 2026-12-23: the same change is not asked twice — the open request is the one to reply on.
        if ($twin = \App\Services\Support\TicketDesk::openTwin((string) ($data['category'] ?? ''), (int) ($data['member_id'] ?? 0) ?: null)) {
            \Filament\Notifications\Notification::make()->warning()->persistent()
                ->title($twin->ticket_no . ' is already open for this request')
                ->body('Raised on ' . $twin->created_at->format('d M Y') . '. Open that ticket and reply there — a second ticket is not needed.')->send();
            $this->halt();
        }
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

    /**
     * User 2026-12-23: a change request is stored as data — the form's fields become
     * `details`, the named documents become the attachments (each remembered by its name), and
     * the subject is written from them.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $desk = \App\Services\Support\TicketDesk::class;
        $category = (string) ($data['category'] ?? '');
        if ($desk::isChangeRequest($category)) {
            $member = \App\Models\Member::find($data['member_id'] ?? null);
            $files = $documents = [];
            foreach (array_keys($desk::DOCUMENTS[$category]) as $key) {
                foreach (array_values((array) ($data['doc_' . $key] ?? [])) as $path) {
                    $documents[$key][] = count($files);
                    $files[] = $path;
                }
            }
            $details = $desk::details($category, $member, [
                'new_phone' => $data['req_new_phone'] ?? null, 'new_name' => $data['req_new_name'] ?? null,
                'relation' => $data['req_relation'] ?? null, 'kyc_field' => $data['req_kyc_field'] ?? null,
                'new_value' => $data['req_new_value'] ?? null, 'reason' => $data['req_reason'] ?? null,
            ], $data['subject'] ?? null);
            $data['details'] = $details + ['documents' => $documents];
            $data['attachments'] = $files;
            $data['subject'] = $desk::subject($category, $member, $details);
        }

        return array_filter($data, fn ($key) => ! str_starts_with((string) $key, 'req_') && ! str_starts_with((string) $key, 'doc_'), ARRAY_FILTER_USE_KEY);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
