<?php

namespace App\Filament\Resources\DigiAutopayResource\Pages;

use App\Filament\Resources\DigiAutopayResource;
use App\Services\Payment\DigiAutopayService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class ListDigiAutopays extends ListRecords
{
    protected static string $resource = DigiAutopayResource::class;

    protected static ?string $title = 'Daily AutoPay';

    /**
     * Is the server's timer alive? The every-minute scheduler stamps a heartbeat; the
     * once-a-day cron stamps its own. Whichever is fresher is what the server runs on.
     *
     * @return array{ok: bool, label: string}
     */
    public static function timer(): array
    {
        $minute = Cache::get('scheduler:last-run');
        $daily = Cache::get('cron:last-run');
        if ($minute && Carbon::parse($minute)->gt(now()->subMinutes(5))) {
            return ['ok' => true, 'label' => 'Timer: running (every minute)'];
        }
        if ($daily && Carbon::parse($daily)->gt(now()->subHours(26))) {
            return ['ok' => true, 'label' => 'Timer: running (daily, last ' . Carbon::parse($daily)->format('d M H:i') . ')'];
        }
        $last = collect([$minute, $daily])->filter()->map(fn ($t) => Carbon::parse($t))->max();

        return ['ok' => false, 'label' => 'Timer: NOT running' . ($last ? ' — last seen ' . $last->diffForHumans() : ' — never seen')];
    }

    protected function getHeaderActions(): array
    {
        return [
            // The state of the server's cron, as a button so it needs no text on the page.
            Actions\Action::make('timer')
                ->label(fn () => static::timer()['label'])
                ->icon(fn () => static::timer()['ok'] ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
                ->color(fn () => static::timer()['ok'] ? 'success' : 'danger')
                ->modalHeading('Server timer')
                ->modalDescription(function () {
                    $run = Cache::get('digi-autopay:last-run');

                    return 'Every-minute scheduler last seen: ' . (($t = Cache::get('scheduler:last-run')) ? Carbon::parse($t)->format('d M Y H:i') : 'never')
                        . ' · Daily cron last seen: ' . (($t = Cache::get('cron:last-run')) ? Carbon::parse($t)->format('d M Y H:i') : 'never')
                        . ' · AutoPay job last ran: ' . ($run ? Carbon::parse($run['at'])->format('d M Y H:i') . ' (' . $run['raised'] . ' raised, ' . $run['failed'] . ' failed)' : 'never')
                        . '. The server\'s cron must run "php artisan schedule:run" every minute (or "php artisan cron:run" once a day).';
                })
                ->modalSubmitAction(false)->modalCancelActionLabel('Close'),

            Actions\Action::make('syncAll')->label('Check all with Razorpay')->icon('heroicon-o-arrow-path')->color('gray')
                ->action(function () {
                    $n = app(DigiAutopayService::class)->syncOpen();
                    Notification::make()->success()->title($n . ' plan(s) checked with Razorpay')->send();
                }),

            Actions\Action::make('raiseNow')->label('Raise today\'s debits now')->icon('heroicon-o-play')->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Raises today\'s debit for every active plan that does not have one yet. The bank debits about a day later. Running it twice the same day raises nothing new.')
                ->action(function () {
                    $r = app(DigiAutopayService::class)->raiseDue();
                    Cache::forever('digi-autopay:last-run', ['at' => now()->toIso8601String()] + $r);
                    Notification::make()->success()
                        ->title("Debits raised: {$r['raised']} · could not be raised: {$r['failed']}")
                        ->send();
                }),
        ];
    }
}
