<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\RdEntryResource\Pages;
use App\Models\RdEntry;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Manage Gold Saving (GS) collections — the renewal installments recorded via the
 * Gold Saving Renewal page. Read-only list (entries are created by the collection flow).
 */
class RdEntryResource extends BaseResource
{
    use BranchScoped;

    protected static ?string $model = RdEntry::class;

    protected static ?string $navigationGroup = 'Sales & Contracts';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationLabel = 'GS Collection (Gold Saving)';

    protected static ?string $modelLabel = 'Gold Saving collection';

    protected static ?string $pluralModelLabel = 'GS Collection (Gold Saving)';

    public static function canCreate(): bool
    {
        return false;   // collections are recorded through the Gold Saving Renewal page
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('paid_on', 'desc')
            ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with('walletMember'))
            ->columns([
                // Board 2026-12-09: the search box finds any detail of a collection — see WideSearch.
                Tables\Columns\TextColumn::make('paid_on')->label('Date')->date()->sortable()
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $search) => \App\Filament\Support\WideSearch::apply($query, $search, [
                        'member' => ['member_code', 'name', 'phone'], 'branch' => ['name', 'city', 'phone', 'incharge'],
                        'bond' => ['invoice_no'], 'bond.plan' => ['code', 'json:name'], 'bond.memberContract' => ['contract_no'],
                    ])),
                Tables\Columns\TextColumn::make('bond_id')->label('Bond')->sortable(),
                Tables\Columns\TextColumn::make('bond.invoice_no')->label('Contract / invoice')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('member.name')->label('Distributor')->searchable()
                    ->description(fn (RdEntry $r) => $r->member?->member_code),
                Tables\Columns\TextColumn::make('due_count')->label('Due #')->badge()->sortable(),
                Tables\Columns\TextColumn::make('value')->label('Amount')->baseMoney()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->baseMoney()->label('Total collected')),
                Tables\Columns\TextColumn::make('payment_mode')->label('Paid by')->badge()->sortable()
                    ->formatStateUsing(fn (?string $state) => RdEntry::PAY_MODES[$state] ?? ucfirst((string) $state))
                    ->color(fn (?string $state) => ['wallet' => 'info', 'partial' => 'warning'][$state] ?? 'gray')
                    ->description(fn (RdEntry $r) => (float) $r->wallet_paid <= 0 ? null
                        : 'Wallet ₹' . \App\Support\Money::group((float) $r->wallet_paid) . ($r->walletMember ? ' (' . $r->walletMember->member_code . ')' : '')
                            . (($cash = RdEntry::branchCashPart($r)) > 0 ? ' + branch cash ₹' . \App\Support\Money::group($cash) : '')),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->since()->label('Recorded')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                \App\Filament\Support\CommonFilters::branch(),
                Tables\Filters\SelectFilter::make('payment_mode')->label('Paid by')->options(RdEntry::PAY_MODES)->multiple(),
                Tables\Filters\Filter::make('paid_on')
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('from'),
                        \Filament\Forms\Components\DatePicker::make('until'),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('paid_on', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('paid_on', '<=', $d))),
            ])
            // Board 2026-11-15: the contract as it stands AFTER this collection (the PDF is rebuilt
            // each time it is opened, so it always carries every due paid so far).
            ->actions([
                Tables\Actions\Action::make('contract')
                    ->label('View contract')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (RdEntry $r) => $r->bond_id !== null)
                    ->url(fn (RdEntry $r) => route('contract.pdf', $r->bond_id))
                    ->openUrlInNewTab(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRdEntries::route('/'),
        ];
    }
}
