<?php

namespace App\Filament\Resources\MobileDeviceResource\Pages;

use App\Filament\Resources\MobileDeviceResource;
use App\Http\Middleware\EnforceMinAppVersion;
use App\Services\DeviceTrustService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListMobileDevices extends ListRecords
{
    protected static string $resource = MobileDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Board 2026-12-03: trusted-device checks (SIM, screen lock, device key, Google Play).
            Actions\Action::make('deviceChecks')
                ->label(fn () => 'Device checks: ' . DeviceTrustService::MODES[DeviceTrustService::mode()])
                ->icon('heroicon-o-shield-check')
                ->color(fn () => DeviceTrustService::mode() === 'enforce' ? 'warning' : 'gray')
                ->visible(fn () => ! auth()->user()?->isDistributor() && ! auth()->user()?->isSupport())
                ->modalHeading('Device checks')
                ->modalDescription('Report only records what each phone proves and stops nobody. Enforce blocks a phone that fails a check and tells Head Office.')
                ->modalWidth('md')->modalSubmitActionLabel('Save')
                ->form([
                    Forms\Components\Radio::make('mode')->label('')->options(DeviceTrustService::MODES)
                        ->default(fn () => DeviceTrustService::mode())->required(),
                    Forms\Components\Placeholder::make('google')->label('Google Play Integrity')
                        ->content(fn () => DeviceTrustService::integrityConfigured()
                            ? 'Key on file — project ' . config('services.google_play.cloud_project_number')
                            : 'No Google key on file (Website → Testimonials → Play Store key)'),
                ])
                ->action(function (array $data) {
                    DeviceTrustService::setMode($data['mode']);
                    Notification::make()->success()->title('Device checks: ' . DeviceTrustService::MODES[$data['mode']])->send();
                }),
            // Board 2026-12-03: every app older than this is signed out and must update before
            // it can sign in again. Empty = no minimum.
            Actions\Action::make('minVersion')
                ->label(fn () => 'Minimum app version: ' . (EnforceMinAppVersion::minimum() ?? 'none'))
                ->icon('heroicon-o-arrow-up-circle')
                ->color(fn () => EnforceMinAppVersion::minimum() ? 'warning' : 'gray')
                ->visible(fn () => ! auth()->user()?->isDistributor() && ! auth()->user()?->isSupport())
                ->modalHeading('Minimum app version')
                ->modalDescription('Phones on an older version are signed out at once and cannot sign in until they update. Set it only after the new version can be downloaded from the Play Store. Leave empty to allow every version.')
                ->modalWidth('md')
                ->modalSubmitActionLabel('Save')
                ->form([
                    Forms\Components\TextInput::make('version')->label('Oldest version allowed')
                        ->placeholder('3.11.17')->default(fn () => EnforceMinAppVersion::minimum())
                        ->regex('/^\d+(\.\d+){1,3}$/')->maxLength(20),
                    Forms\Components\Checkbox::make('sure')->label('The new version is live on the Play Store')
                        ->accepted(fn (Forms\Get $get) => filled($get('version')))
                        ->visible(fn (Forms\Get $get) => filled($get('version')))->live(),
                ])
                ->action(function (array $data) {
                    EnforceMinAppVersion::setMinimum($data['version'] ?? null);
                    $min = EnforceMinAppVersion::minimum();
                    Notification::make()->success()
                        ->title($min ? 'Minimum app version is now ' . $min : 'Minimum app version removed')
                        ->body($min ? 'Older apps are signed out on their next request.' : 'Every version may use the system.')
                        ->send();
                }),
        ];
    }
}
