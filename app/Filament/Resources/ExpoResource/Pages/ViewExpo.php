<?php

namespace App\Filament\Resources\ExpoResource\Pages;

use App\Filament\Resources\ExpoResource;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

class ViewExpo extends ViewRecord
{
    protected static string $resource = ExpoResource::class;

    public function getTitle(): string
    {
        return $this->record->expo_no . ' — ' . $this->record->name;
    }

    /** An application was approved or rejected in the list below: the totals are drawn again. */
    #[On('expo-changed')]
    public function refreshTotals(): void
    {
        $this->record->refresh();
    }
}
