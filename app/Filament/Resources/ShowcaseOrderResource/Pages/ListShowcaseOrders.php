<?php

namespace App\Filament\Resources\ShowcaseOrderResource\Pages;

use App\Filament\Resources\ShowcaseOrderResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListShowcaseOrders extends ListRecords
{
    protected static string $resource = ShowcaseOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('shop')->label('Open Showcase')->icon('heroicon-o-gift')
                ->url(\App\Filament\Pages\Showcase::getUrl()),
        ];
    }
}
