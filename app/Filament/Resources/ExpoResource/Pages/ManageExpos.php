<?php

namespace App\Filament\Resources\ExpoResource\Pages;

use App\Filament\Resources\ExpoResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManageExpos extends ManageRecords
{
    protected static string $resource = ExpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('New expo')->modalWidth('5xl')->createAnother(false)
                ->mutateFormDataUsing(fn (array $data) => ['created_by' => auth()->id()] + $data),
        ];
    }
}
