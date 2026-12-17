<?php

namespace App\Filament\Resources\PurchaseAdvanceResource\Pages;

use App\Filament\Resources\PurchaseAdvanceResource;
use App\Services\PurchaseAdvanceService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ManagePurchaseAdvances extends ManageRecords
{
    protected static string $resource = PurchaseAdvanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('voucher')->label('New voucher')->icon('heroicon-o-plus')
                ->modalHeading('New advance payment voucher')->modalWidth('5xl')
                ->form(PurchaseAdvanceResource::voucherForm())
                ->action(function (array $data, Actions\Action $action) {
                    try {
                        $advance = app(PurchaseAdvanceService::class)->create($data);
                    } catch (HttpException $e) {
                        Notification::make()->danger()->title('Voucher not saved')->body($e->getMessage())->persistent()->send();
                        $action->halt();
                    }
                    Notification::make()->success()->title($advance->voucher_no . ' saved')
                        ->actions([\Filament\Notifications\Actions\Action::make('pdf')->label('Open issue voucher')->button()
                            ->url(route('purchase-advance.pdf', $advance), shouldOpenInNewTab: true)])
                        ->send();
                }),
        ];
    }
}
