<?php

namespace App\Filament\Resources\ExpoResource\RelationManagers;

use App\Filament\Resources\ExpoResource;
use App\Models\Branch;
use App\Models\ExpoEntry;
use App\Models\ExpoEntryItem;
use App\Services\ExpoService;
use App\Support\Money;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Head Office: the application of every branch for this expo — review, approve, reject. */
class EntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'entries';

    protected static ?string $title = 'Branch applications';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return ExpoResource::isHq();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            // a cart never submitted is listed too: only Head Office can remove a row of it
            ->modifyQueryUsing(fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNotNull('expo_entries.submitted_at')->orWhereHas('items'))
                ->with('branch.distributorUser')->withCount('people')
                ->withSum('people', 'fee')->withSum('items', 'pieces')->withSum('items', 'gold_grams')->withSum('items', 'silver_grams')->withSum('items', 'amount')
                ->addSelect(['distributors' => ExpoEntryItem::selectRaw('COUNT(DISTINCT member_id)')->whereColumn('expo_entry_id', 'expo_entries.id')])
                // what waits for a decision first, the oldest of it on top
                ->orderByRaw("CASE WHEN expo_entries.status = 'submitted' THEN 0 ELSE 1 END")->orderBy('expo_entries.submitted_at'))
            ->recordAction('review')
            ->columns([
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable()->weight('bold')
                    ->description(fn (ExpoEntry $record) => $record->branch?->city),
                // Board 2026-12-21: who to call — Branch Incharge and the staff phone
                ...array_slice(Branch::whoColumns('branch'), 0, 2),
                Tables\Columns\TextColumn::make('submitted_at')->label('Submitted')->dateTime('d M Y H:i'),
                Tables\Columns\TextColumn::make('distributors')->alignCenter(),
                Tables\Columns\TextColumn::make('items_sum_pieces')->label('Items')->alignCenter()->formatStateUsing(fn ($state) => ExpoService::grams((float) $state)),
                Tables\Columns\TextColumn::make('net_weight')->label('Net weight')
                    ->state(fn (ExpoEntry $record) => ExpoService::weight((float) $record->items_sum_gold_grams, (float) $record->items_sum_silver_grams)),
                Tables\Columns\TextColumn::make('items_sum_amount')->label('Amount')->baseMoney()->weight('bold'),
                Tables\Columns\TextColumn::make('people_count')->label('Participants')->alignCenter(),
                Tables\Columns\TextColumn::make('people_sum_fee')->label('Participant fees')->baseMoney(),
                Tables\Columns\TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => ExpoEntry::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => ExpoEntry::COLORS[$state] ?? 'gray'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(ExpoEntry::STATUSES),
                Tables\Filters\SelectFilter::make('branch_id')->label('Branch')->options(fn () => Branch::fullOptions())->searchable(),
            ])
            ->actions([
                Tables\Actions\Action::make('review')->label('Review')->icon('heroicon-o-eye')->modalWidth('7xl')
                    ->modalHeading(fn (ExpoEntry $record) => $record->branch?->name . ' — ' . $this->getOwnerRecord()->name)
                    ->modalContent(fn (ExpoEntry $record) => view('filament.expo.review', [
                        'entry' => $record->load('items.member', 'people.member', 'branch', 'submittedBy', 'decidedBy')]))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->extraModalFooterActions([$this->approveAction()->cancelParentActions(), $this->rejectAction()->cancelParentActions()]),
                $this->approveAction(),
                $this->rejectAction(),
            ])
            // the export toolbar of every table, and — board 2026-12-25 — the carts cleared of what the Submit would refuse
            ->headerActions([
                Tables\Actions\Action::make('removeUnusable')->label('Remove unusable rows')->icon('heroicon-o-trash')->color('danger')
                    ->requiresConfirmation()->modalWidth('3xl')
                    ->modalHeading('Remove what cannot be used from every cart')
                    ->modalDescription(function () {
                        $rows = app(ExpoService::class)->unusableRows($this->getOwnerRecord());

                        return new \Illuminate\Support\HtmlString($rows->isEmpty() ? e(__('Every row of every cart can be used.'))
                            : '<div style="text-align:left;max-height:50vh;overflow:auto">' . $rows->map(fn (ExpoEntryItem $i) => '<div style="margin-bottom:.4rem"><b>' . e($i->entry->branch?->name) . '</b> — '
                                . e(ExpoService::rowName($i)) . '<br><span style="color:#dc2626">' . e($i->reason) . '</span></div>')->implode('')
                            . '</div><div style="margin-top:.6rem">' . e($rows->count() . ' row(s) are removed from the carts without asking the dealers; each dealer is told. Frozen rows are not touched.') . '</div>');
                    })
                    ->action(function () {
                        try {
                            $gone = app(ExpoService::class)->removeUnusable($this->getOwnerRecord());
                        } catch (HttpException $e) {
                            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                            return;
                        }
                        Notification::make()->success()->title($gone->count() . ' row(s) removed from ' . $gone->pluck('expo_entry_id')->unique()->count() . ' cart(s)')->send();
                        $this->dispatch('expo-changed');
                    }),
                ...\App\Filament\Support\TableExport::actions(),
            ])
            ->bulkActions([]);
    }

    protected function approveAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('approve')->label('Approve')->icon('heroicon-o-check-circle')->color('success')
            ->visible(fn (ExpoEntry $record) => $record->status === ExpoEntry::SUBMITTED)
            ->requiresConfirmation()
            ->modalDescription(function (ExpoEntry $record) {
                $t = ExpoService::totals($record->items()->get());

                return $record->branch?->name . ': ' . $t['distributors'] . ' distributor(s), ₹' . Money::group($t['amount']) . ', '
                    . $record->people()->count() . ' participant(s). After the approval the dealer can still add to it, but nothing can be removed.';
            })
            ->fillForm(fn (ExpoEntry $record) => ['revision' => $record->revision])
            ->form([Forms\Components\Hidden::make('revision')])
            ->action(fn (ExpoEntry $record, array $data, Tables\Actions\Action $action) => $this->decide(
                fn () => app(ExpoService::class)->approve($record, (int) $data['revision']), 'Application approved', $action));
    }

    protected function rejectAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('reject')->label('Reject')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (ExpoEntry $record) => in_array($record->status, [ExpoEntry::SUBMITTED, ExpoEntry::CORRECTING], true))
            ->requiresConfirmation()
            ->modalDescription('The frozen invoices, QRs and wallet money are released; Spot Booker money and the participant fees go back to the branch cash stock. The dealer can correct and submit again.')
            ->form([Forms\Components\TextInput::make('reason')->required()->maxLength(200)])
            ->action(fn (ExpoEntry $record, array $data, Tables\Actions\Action $action) => $this->decide(
                fn () => app(ExpoService::class)->reject($record, $data['reason']), 'Application rejected', $action));
    }

    /** Board 2026-12-22: a cart row is removed by Head Office only, at the branch's request (the Review popup). */
    public function removeCartItem(int $itemId): void
    {
        try {
            app(ExpoService::class)->removeItem($itemId);
        } catch (HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        Notification::make()->success()->title('Removed from the cart')->send();
        $this->dispatch('expo-changed');
    }

    protected function decide(\Closure $do, string $done, Tables\Actions\Action $action): void
    {
        try {
            $do();
        } catch (HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action->halt();
        }
        Notification::make()->success()->title($done)->send();
        $this->dispatch('expo-changed');
    }
}
