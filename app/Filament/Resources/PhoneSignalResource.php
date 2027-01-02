<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\PhoneSignalResource\Pages;
use App\Models\PhoneSignal;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Register of every missed call and SMS the L-BOX Pro's SIM received (board 2026-11-28: the
 * box replaces Exotel for number verification). Read-only — rows are written by the box.
 */
class PhoneSignalResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = PhoneSignal::class;

    protected static ?string $navigationGroup = 'L-BOX';

    protected static ?string $navigationIcon = 'heroicon-o-phone-arrow-down-left';

    protected static ?string $navigationLabel = 'Calls & SMS';

    protected static ?string $modelLabel = 'Call / SMS';

    protected static ?string $pluralModelLabel = 'Calls & SMS';

    protected static ?int $navigationSort = 7;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Received')->dateTime('d-m-Y H:i:s')->sortable(),
                Tables\Columns\TextColumn::make('type')->badge()
                    ->formatStateUsing(fn ($state) => $state === PhoneSignal::TYPE_SMS ? 'SMS' : 'Missed call')
                    ->color(fn ($state) => $state === PhoneSignal::TYPE_SMS ? 'info' : 'gray'),
                Tables\Columns\TextColumn::make('phone')->label('Number')
                    ->getStateUsing(fn (PhoneSignal $s) => $s->phone ?: $s->sender),
                Tables\Columns\TextColumn::make('member.name')->label('Distributor')->placeholder('—'),
                Tables\Columns\TextColumn::make('body')->label('SMS text')->limit(60)->tooltip(fn (PhoneSignal $s) => $s->body)->placeholder('—'),
                Tables\Columns\TextColumn::make('result')->badge()
                    ->color(fn ($state) => match ($state) {
                        PhoneSignal::RESULT_VERIFIED => 'success',
                        PhoneSignal::RESULT_UNMATCHED => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('sent_at')->label('SMS sent')->dateTime('d-m-Y H:i:s')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('device.serial_no')->label('Box')->toggleable(),
            ])
            ->filters([
                // User 2027-01-02: the automatic date filter picked sent_at ("Sent from / to"), which
                // only an SMS carries — a day of missed calls listed nothing. The day RECEIVED is meant.
                \App\Filament\Support\CommonFilters::dateRange('created_at', 'Received'),
                Tables\Filters\SelectFilter::make('type')->options([PhoneSignal::TYPE_CALL => 'Missed call', PhoneSignal::TYPE_SMS => 'SMS']),
                Tables\Filters\SelectFilter::make('result')->options([
                    PhoneSignal::RESULT_VERIFIED => 'Verified',
                    PhoneSignal::RESULT_UNMATCHED => 'Unmatched',
                    PhoneSignal::RESULT_IGNORED => 'Ignored',
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPhoneSignals::route('/'),
        ];
    }
}
