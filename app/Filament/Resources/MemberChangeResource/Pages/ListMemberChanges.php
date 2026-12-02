<?php

namespace App\Filament\Resources\MemberChangeResource\Pages;

use App\Filament\Resources\MemberChangeResource;
use Filament\Resources\Pages\ListRecords;

class ListMemberChanges extends ListRecords
{
    protected static string $resource = MemberChangeResource::class;

    protected static ?string $title = 'Distributor Change Log';

    protected function getHeaderActions(): array
    {
        return [];
    }
}
