<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\MemberChangeResource\Pages;
use App\Models\MemberChange;
use Filament\Forms;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cloud Data → Distributor Change Log (board 2026-12-02): every change of a distributor's bank
 * details or profile picture — from the app or by a staff login. Read-only.
 */
class MemberChangeResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = MemberChange::class;

    protected static ?string $navigationGroup = 'Cloud Data';

    protected static ?string $navigationLabel = 'Distributor Change Log';

    protected static ?string $modelLabel = 'Distributor change';

    protected static ?string $pluralModelLabel = 'Distributor Change Log';

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'distributor-change-log';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('member.branch'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(50)
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Date')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('member.member_code')->label('Distributor')->searchable()->sortable()
                    ->description(fn (MemberChange $r) => $r->member?->name),
                Tables\Columns\TextColumn::make('member.phone')->label('Phone')->searchable()->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('member.branch.name')->label('Branch')->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('kind')->label('Changed')->badge()
                    ->formatStateUsing(fn ($state) => MemberChange::KINDS[$state] ?? ucfirst((string) $state))
                    ->color(fn ($state) => $state === 'bank' ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('old')->label('Before')->state(fn (MemberChange $r) => $r->describe('old'))->wrap(),
                Tables\Columns\TextColumn::make('new')->label('After')->state(fn (MemberChange $r) => $r->describe('new'))->wrap(),
                Tables\Columns\TextColumn::make('source')->label('Changed from')->badge()
                    ->formatStateUsing(fn ($state, MemberChange $r) => $state === 'app' ? 'App (distributor)' : 'Admin' . ($r->changed_by_name ? ' · ' . $r->changed_by_name : ''))
                    ->color(fn ($state) => $state === 'app' ? 'info' : 'gray'),
                Tables\Columns\IconColumn::make('is_first')->label('First entry')->boolean()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')->label('Changed')->options(MemberChange::KINDS),
                Tables\Filters\SelectFilter::make('source')->label('Changed from')->options(['app' => 'App (distributor)', 'admin' => 'Admin']),
                Tables\Filters\Filter::make('created_at')->label('Date interval')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('From'),
                        Forms\Components\DatePicker::make('to')->label('To'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMemberChanges::route('/'),
        ];
    }
}
