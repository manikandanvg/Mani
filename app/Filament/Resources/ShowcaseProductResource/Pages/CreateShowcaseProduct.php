<?php

namespace App\Filament\Resources\ShowcaseProductResource\Pages;

use App\Filament\Resources\ShowcaseProductResource;
use Filament\Resources\Pages\CreateRecord;

class CreateShowcaseProduct extends CreateRecord
{
    protected static string $resource = ShowcaseProductResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
