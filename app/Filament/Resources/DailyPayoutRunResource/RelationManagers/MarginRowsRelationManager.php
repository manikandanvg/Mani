<?php

namespace App\Filament\Resources\DailyPayoutRunResource\RelationManagers;

use App\Models\ResellerCommission;
use App\Support\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/** The billing / renewal / gold / silver margin entries the run settled. */
class MarginRowsRelationManager extends RelationManager
{
    protected static string $relationship = 'marginRows';

    protected static ?string $title = 'Margin entries';

    public const TYPES = [
        ResellerCommission::COM_BILL_MARGIN => 'Billing Margin',
        ResellerCommission::COM_RD_RENEWAL_MARGIN => 'Gold Saving Renewal Margin',
        ResellerCommission::COM_GOLD_MARGIN => 'Gold Margin',
        ResellerCommission::COM_SILVER_MARGIN => 'Silver Margin',
    ];

    public function table(Table $table): Table
    {
        $money = fn ($state) => Money::inr((float) $state);

        return $table
            ->defaultSort('id')
            ->modifyQueryUsing(fn ($query) => $query->with(['branch.distributorUser.memberAccount', 'referenceMember']))
            ->columns([
                Tables\Columns\TextColumn::make('com_type_id')->label('Income')
                    ->formatStateUsing(fn ($state) => self::TYPES[(int) $state] ?? (string) $state),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable(),
                Tables\Columns\TextColumn::make('paid_to')->label('Paid to')
                    ->state(fn (ResellerCommission $r) => $r->payeeMember()?->member_code ?? 'No member wallet')
                    ->description(fn (ResellerCommission $r) => $r->payeeMember()?->name),
                Tables\Columns\TextColumn::make('bill_date')->label('Bill date')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('invoice_no')->label('Bill')->placeholder('—')->searchable(),
                Tables\Columns\TextColumn::make('referenceMember.member_code')->label('Billed to')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('com_value')->label('Gross')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('tds')->label('TDS')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('service_charge')->label('Service charge')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('net_amount')->label('Net')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('paid_on')->label('Paid')->date('d M Y')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('com_type_id')->label('Income')->options(self::TYPES),
            ])
            ->paginated([25, 50, 100, 250]);
    }
}
