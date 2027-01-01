<?php

namespace App\Filament\Resources\DailyPayoutRunResource\RelationManagers;

use App\Models\CommissionLedger;
use App\Support\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/** The Sales Incentive entries the run settled. */
class LedgerRowsRelationManager extends RelationManager
{
    protected static string $relationship = 'ledgerRows';

    protected static ?string $title = 'Sales Incentive entries';

    public function table(Table $table): Table
    {
        $money = fn ($state) => Money::inr((float) $state);

        return $table
            ->defaultSort('id')
            ->columns([
                Tables\Columns\TextColumn::make('member.member_code')->label('Earner')->searchable()
                    ->description(fn (CommissionLedger $r) => $r->member?->name),
                Tables\Columns\TextColumn::make('earned_on')->label('Earned')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('invoice_no')->label('Bill')->placeholder('—')->searchable(),
                Tables\Columns\TextColumn::make('level')->label('Level')->numeric(),
                Tables\Columns\TextColumn::make('fromMember.member_code')->label('From')->searchable()
                    ->description(fn (CommissionLedger $r) => $r->fromMember?->name),
                Tables\Columns\TextColumn::make('bond_id')->label('Contract #')->numeric()->toggleable(),
                Tables\Columns\TextColumn::make('amount')->label('Gross')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('tds')->label('TDS')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('service_charge')->label('Service charge')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('net_amount')->label('Net to wallet')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('paid_on')->label('Paid')->date('d M Y')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('level')->options(array_combine(range(1, 10), range(1, 10))),
            ])
            ->paginated([25, 50, 100, 250]);
    }
}
