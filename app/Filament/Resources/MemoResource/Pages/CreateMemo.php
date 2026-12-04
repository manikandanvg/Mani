<?php

namespace App\Filament\Resources\MemoResource\Pages;

use App\Filament\Resources\MemoResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateMemo extends CreateRecord
{
    protected static string $resource = MemoResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        return $data;
    }

    /** Saving IS sending: push + inbox to every app-registered distributor. */
    protected function afterCreate(): void
    {
        MemoResource::broadcast($this->getRecord());
        [$title, $body] = MemoResource::sendSummary($this->getRecord());

        Notification::make()->success()->title($title)->body($body)->send();
    }

    protected function getCreatedNotification(): ?Notification
    {
        return null;   // the "Memo sent" toast above replaces the generic "Created"
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
