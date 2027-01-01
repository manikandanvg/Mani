<?php

namespace App\Filament\Resources\DailyPayoutRunResource\Pages;

use App\Filament\Resources\DailyPayoutRunResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Storage;

class ViewDailyPayoutRun extends ViewRecord
{
    protected static string $resource = DailyPayoutRunResource::class;

    public function getTitle(): string
    {
        return 'Daily payout ' . $this->record->label() . ' — entries';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('downloadLog')
                ->label('Log file')->icon('heroicon-o-document-text')->color('gray')
                ->visible(fn () => DailyPayoutRunResource::hasLog($this->record))
                ->action(fn () => response()->download(Storage::disk('local')->path($this->record->log_path))),
        ];
    }
}
