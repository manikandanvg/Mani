<?php

namespace App\Filament\Resources\BranchResource\Pages;

use App\Filament\Resources\BranchResource;
use App\Services\Geo\BranchPincodeFiller;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListBranches extends ListRecords
{
    protected static string $resource = BranchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Board 2026-10-31 (common 1): pincode is the key of the network hierarchy —
            // fill the missing ones from the address / city against the pincode master.
            Actions\Action::make('fillPincodes')
                ->label('Auto-fill missing pincodes')
                ->icon('heroicon-o-map-pin')
                ->color('gray')
                ->visible(fn () => ! auth()->user()?->isDistributor())
                ->requiresConfirmation()
                ->modalHeading('Auto-fill missing pincodes')
                ->modalDescription('For every branch without a pincode: a 6-digit PIN found in the address is used as-is; otherwise the city / address is matched against the pincode master. Branches that cannot be resolved stay empty — use the "Missing pincode" filter + Export to get the Excel list.')
                ->action(function () {
                    $r = app(BranchPincodeFiller::class)->fillAll();
                    Notification::make()->success()
                        ->title("Pincodes filled: {$r['filled']} · still missing: {$r['missing']}")
                        ->body($r['missing'] > 0 ? 'Filter the table by "Missing pincode" and export to Excel for the rest.' : 'Every branch now has a pincode.')
                        ->send();
                }),
            // Board 2026-12-02: the store locator places a branch from its pincode. A batch a
            // click (the map service allows one look-up a second); the nightly job does the rest.
            Actions\Action::make('locateByPincode')
                ->label(fn () => 'Locate on map by pincode (' . number_format(\App\Services\Geocode\BranchLocator::missing()->count()) . ')')
                ->icon('heroicon-o-globe-asia-australia')
                ->color('gray')
                ->visible(fn () => ! auth()->user()?->isDistributor() && \App\Services\Geocode\BranchLocator::missing()->exists())
                ->action(function () {
                    @set_time_limit(120);
                    $locator = app(\App\Services\Geocode\BranchLocator::class);
                    $done = 0;
                    $started = microtime(true);
                    foreach (\App\Services\Geocode\BranchLocator::missing()->orderBy('id')->limit(200)->get() as $branch) {
                        if (microtime(true) - $started > 40) {
                            break;
                        }
                        if (\Illuminate\Support\Facades\Cache::has('branch-locator:miss:' . $branch->id)) {
                            continue;   // tried today, the map service does not know it
                        }
                        $pin = preg_replace('/\D/', '', (string) $branch->pincode);
                        $cached = \Illuminate\Support\Facades\Cache::has('branch-locator:pin:' . $pin);
                        if ($locator->locate($branch)) {
                            $done++;
                        }
                        if (! $cached) {
                            usleep(1_100_000);
                        }
                    }
                    $left = \App\Services\Geocode\BranchLocator::missing()->count();
                    Notification::make()->success()
                        ->title("Placed on the map: {$done} · still waiting: {$left}")
                        ->body($left > 0 ? 'Click again for the next batch — the rest are also done every night.' : null)
                        ->send();
                }),
            Actions\CreateAction::make(),
        ];
    }
}
