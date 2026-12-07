<?php

namespace App\Filament\Resources\SalesReturnResource\Pages;

use App\Filament\Resources\SalesReturnResource;
use App\Services\SalesReturnService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CreateSalesReturn extends CreateRecord
{
    protected static string $resource = SalesReturnResource::class;

    /**
     * Funnel creation through the service: live-rate valuation, return number, coin
     * product resolution. Service 422s surface as a notification on the form.
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            $user = auth()->user();
            $branchId = $user?->isDistributor() ? $user->branch_id : ($data['branch_id'] ?? $user?->branch_id);
            abort_unless($branchId, 422, 'Pick the branch this return belongs to.');

            // Board 2026-12-05: a pending QR picked under "Branch bill number" — taken back for cash stock.
            if ($qrId = SalesReturnService::qrIdFromBill($data['bill_no'] ?? null)) {
                return app(SalesReturnService::class)->createFromQr([
                    'branch_id' => $branchId,
                    'member_id' => $data['member_id'] ?? null,
                    'qr_id' => $qrId,
                    // the cart is the auto cart, never what the browser sent (user 2026-12-05)
                    'lines' => app(SalesReturnService::class)->autoCart($qrId, (int) $branchId),
                    'otp_code' => $data['otp_code'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => auth()->id(),
                ]);
            }

            // Board 2026-12-06: several items of one bill at once — one return per item, one code for all
            $returns = app(SalesReturnService::class)->createForBill([
                'branch_id' => $branchId,
                'member_id' => $data['member_id'] ?? null,
                'bill_no' => $data['bill_no'] ?? null,
                'lines' => $data['bill_lines'] ?? [],
                'otp_code' => $data['otp_code'] ?? null,
                'collect_on' => $data['collect_on'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            if (count($returns) > 1) {
                Notification::make()->success()
                    ->title(count($returns) . ' sales returns recorded: ' . implode(', ', array_map(fn ($r) => $r->return_no, $returns)))
                    ->body('Total ₹' . \App\Support\Money::group(array_sum(array_map(fn ($r) => (float) $r->total_value, $returns))))
                    ->send();
            }

            return $returns[0];
        } catch (HttpException $e) {
            Notification::make()->danger()
                ->title('Cannot record sales return')
                ->body($e->getMessage())
                ->persistent()
                ->send();
            $this->halt();
        }
    }

    /**
     * User 2026-12-07: Redeem QR sends a settlement QR here (?qr=id&branch=id) — the form opens
     * with the branch, the distributor, the QR and its auto cart already picked. A QR this branch
     * may not take back (not pending, another branch's) fills nothing.
     */
    protected function afterFill(): void
    {
        $qr = ($id = (int) request()->query('qr')) ? \App\Models\RedeemableQr::find($id) : null;
        if (! $qr || ! $qr->member_id) {
            return;
        }
        $user = auth()->user();
        $branchId = (int) ($user?->isDistributor() ? $user->branch_id : (request()->query('branch') ?: ($this->data['branch_id'] ?? 0)));
        $key = SalesReturnService::QR_PREFIX . $qr->id;
        $service = app(SalesReturnService::class);
        if (! $branchId || ! isset($service->pendingQrOptions((int) $qr->member_id, $branchId)[$key])) {
            return;
        }

        $this->form->fill([
            'branch_id' => $branchId,
            'member_id' => (int) $qr->member_id,
            'bill_no' => $key,
            'bill_lines' => [],
            'qr_lines' => $service->autoCart($qr->id, $branchId),
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
