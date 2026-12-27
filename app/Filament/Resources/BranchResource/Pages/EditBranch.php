<?php

namespace App\Filament\Resources\BranchResource\Pages;

use App\Filament\Resources\BranchResource;
use App\Models\Branch;
use App\Services\Activity\ActivityLogger;
use App\Support\Money;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;

class EditBranch extends EditRecord
{
    protected static string $resource = BranchResource::class;

    /** The Digi cash the form was opened with — a change is saved only against this figure. */
    public ?float $digiLoaded = null;

    /** [new balance, reason] typed by the admin, held between "before save" and "after save". */
    protected ?array $digiEdit = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function afterFill(): void
    {
        $this->digiLoaded = round((float) $this->record->digi_cash_balance, 2);
    }

    /** user 2026-12-27: the Digi cash never rides the plain save — it is applied under a lock, with its reason. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->digiEdit = null;
        if (array_key_exists('digi_cash_balance', $data) && $data['digi_cash_balance'] !== null && $data['digi_cash_balance'] !== ''
            && abs(round((float) $data['digi_cash_balance'], 2) - (float) $this->digiLoaded) >= 0.005) {
            $this->digiEdit = [round((float) $data['digi_cash_balance'], 2), trim((string) ($data['digi_cash_reason'] ?? ''))];
        }
        unset($data['digi_cash_balance'], $data['digi_cash_reason']);

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->digiEdit) {
            [$new, $reason] = $this->digiEdit;
            $this->digiEdit = null;
            $loaded = (float) $this->digiLoaded;
            $now = DB::transaction(function () use ($new, $reason, $loaded) {
                $branch = Branch::whereKey($this->record->getKey())->lockForUpdate()->firstOrFail();
                $now = round((float) $branch->digi_cash_balance, 2);
                if (abs($now - $loaded) >= 0.005) {
                    return $now;   // an approval / order moved it while the form was open
                }
                Branch::whereKey($branch->id)->update(['digi_cash_balance' => $new]);
                ActivityLogger::log('branch', 'digi_cash_edited',
                    'Digi cash of ' . $branch->name . ' changed by hand: ₹' . Money::group($now) . ' → ₹' . Money::group($new) . ' — ' . $reason, [
                        'subject' => $branch,
                        'details' => ['branch_id' => $branch->id, 'from' => $now, 'to' => $new, 'change' => round($new - $now, 2),
                            'reason' => $reason, 'by' => auth()->id()],
                    ]);

                return null;
            });
            $now === null
                ? Notification::make()->success()->title('Digi cash: ' . Money::inr($loaded) . ' → ' . Money::inr($new))->send()
                : Notification::make()->danger()->persistent()
                    ->title('Digi cash not changed')
                    ->body('The balance moved to ' . Money::inr($now) . ' while this page was open. Check it and enter the figure again.')->send();
        }
        $this->record->refresh();
        $this->digiLoaded = round((float) $this->record->digi_cash_balance, 2);
        $this->data['digi_cash_balance'] = $this->digiLoaded;
        $this->data['digi_cash_reason'] = null;
    }
}
