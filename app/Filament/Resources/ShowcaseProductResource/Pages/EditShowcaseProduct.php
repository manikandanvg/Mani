<?php

namespace App\Filament\Resources\ShowcaseProductResource\Pages;

use App\Filament\Resources\ShowcaseProductResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditShowcaseProduct extends EditRecord
{
    protected static string $resource = ShowcaseProductResource::class;

    /** A product that was ordered stays (its orders keep their own copy of name and price) — hide it instead. */
    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
