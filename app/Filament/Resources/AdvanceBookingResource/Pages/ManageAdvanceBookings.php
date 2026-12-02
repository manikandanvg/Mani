<?php

namespace App\Filament\Resources\AdvanceBookingResource\Pages;

use App\Filament\Resources\AdvanceBookingResource;
use App\Services\AdvanceBookingService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ManageAdvanceBookings extends ManageRecords
{
    protected static string $resource = AdvanceBookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('book')->label('New booking')->icon('heroicon-o-plus')
                ->modalHeading('New advance booking')->modalWidth('lg')
                ->form(AdvanceBookingResource::bookingForm())
                ->action(function (array $data) {
                    $user = auth()->user();
                    $branchId = $user?->isDistributor() ? $user->branch_id : ($data['branch_id'] ?? null);
                    try {
                        abort_unless($branchId, 422, 'Pick the branch this booking belongs to.');
                        $booking = app(AdvanceBookingService::class)->create(['branch_id' => $branchId, 'requested_by' => auth()->id()] + $data);
                    } catch (HttpException $e) {
                        Notification::make()->danger()->title('Could not book')->body($e->getMessage())->persistent()->send();

                        return;
                    }
                    Notification::make()->success()->title($booking->booking_no . ' booked')->send();
                }),
        ];
    }
}
