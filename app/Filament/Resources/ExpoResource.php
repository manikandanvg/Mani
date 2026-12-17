<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Resources\ExpoResource\Pages;
use App\Filament\Resources\ExpoResource\RelationManagers;
use App\Livewire\ExpoCart;
use App\Models\Expo;
use App\Models\ExpoEntry;
use App\Models\ExpoParticipant;
use App\Services\ExpoService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists\Components as Info;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Trade — Expo Mela (board 2026-12-16). Head Office creates the expo; every branch opens it, fills
 * its own cart (ExpoCart) and submits it; Head Office reviews the applications of all branches.
 */
class ExpoResource extends BaseResource
{
    protected static ?string $model = Expo::class;

    protected static ?string $navigationGroup = 'Trade';

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Expo Mela';

    protected static ?string $modelLabel = 'Expo';

    protected static ?string $pluralModelLabel = 'Expo Mela';

    protected static ?int $navigationSort = 7;

    /** Head Office has its own "Expo" group (passes, attendance, checkout); a branch finds the expos under Trade. */
    public static function getNavigationGroup(): ?string
    {
        return __(static::isHq() ? 'Expo' : 'Trade');
    }

    public static function isHq(): bool
    {
        $u = auth()->user();

        return $u && ! $u->isDistributor() && ! $u->isSupport();
    }

    /** The dealer's own branch; null = Head Office, every branch. A dealer login with no branch (0) sees nobody. */
    public static function ownBranchId(): ?int
    {
        return static::isHq() ? null : (int) auth()->user()?->branch_id;
    }

    public static function canCreate(): bool
    {
        return static::isHq();
    }

    public static function canEdit(Model $record): bool
    {
        return static::isHq() && $record->status !== 'cancelled';
    }

    /** Cancelled, never deleted — the branches' cost is returned by the cancel. */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** Head Office: applications waiting for approval. A branch: expos it can still book for. */
    public static function getNavigationBadge(): ?string
    {
        $n = static::isHq() ? ExpoEntry::where('status', ExpoEntry::SUBMITTED)->count()
            : Expo::where('status', 'open')->whereRaw('COALESCE(booking_closes_at, ends_at) >= ?', [now()->toDateTimeString()])->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $own = static::ownBranchId();
        $people = ExpoParticipant::selectRaw('COUNT(*)')->join('expo_entries', 'expo_entries.id', '=', 'expo_participants.expo_entry_id')
            ->whereColumn('expo_entries.expo_id', 'expos.id');

        return parent::getEloquentQuery()->select('expos.*')->addSelect([
            'people' => $own === null ? $people->whereIn('expo_entries.status', ExpoEntry::COUNTED) : $people->where('expo_entries.branch_id', $own),
            'waiting' => ExpoEntry::selectRaw('COUNT(*)')->whereColumn('expo_id', 'expos.id')->where('status', ExpoEntry::SUBMITTED),
            'my_status' => ExpoEntry::select('status')->whereColumn('expo_id', 'expos.id')->where('branch_id', (int) $own)->limit(1),
        ]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Event')->columns(2)->schema([
                Forms\Components\TextInput::make('name')->label('Expo name')->required()->maxLength(150)->columnSpanFull(),
                Forms\Components\DateTimePicker::make('starts_at')->label('Starts')->seconds(false)->native(false)->required(),
                Forms\Components\DateTimePicker::make('ends_at')->label('Ends')->seconds(false)->native(false)->required()->after('starts_at'),
                Forms\Components\TextInput::make('expected_participants')->label('Expected participants')->numeric()->integer()->minValue(1)->required(),
                Forms\Components\TextInput::make('participant_fee')->label('Participant fees')->numeric()->prefix('₹')->minValue(0)->maxValue(9999999)->required(),
                Forms\Components\DateTimePicker::make('booking_closes_at')->label('Bookings close (optional)')->seconds(false)->native(false)
                    ->beforeOrEqual('ends_at')->columnSpanFull(),
                Forms\Components\TextInput::make('venue')->required()->maxLength(200),
                Forms\Components\TextInput::make('city')->required()->maxLength(100),
                Forms\Components\Textarea::make('address')->rows(2)->maxLength(1000),
                Forms\Components\Textarea::make('details')->rows(2)->maxLength(2000),
                Forms\Components\TagsInput::make('stores')->label('Jewellery stores taking part')->placeholder('Type a store and press Enter')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('expo_no')->label('Expo #')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable()->wrap(),
                Tables\Columns\TextColumn::make('starts_at')->label('Starts')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('ends_at')->label('Ends')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('venue')->searchable()->description(fn (Expo $r) => $r->city),
                Tables\Columns\TextColumn::make('people')->label(static::isHq() ? 'Participants' : 'My participants')->alignCenter()
                    ->formatStateUsing(fn ($state, Expo $r) => static::isHq() ? $state . ' / ' . $r->expected_participants : $state),
                Tables\Columns\TextColumn::make('participant_fee')->label('Participant fees')->baseMoney(),
                Tables\Columns\TextColumn::make('waiting')->label('Waiting for approval')->alignCenter()->badge()
                    ->color(fn ($state) => $state > 0 ? 'warning' : 'gray')->visible(static::isHq()),
                Tables\Columns\TextColumn::make('my_status')->label('My application')->badge()->visible(! static::isHq())->placeholder('—')
                    ->formatStateUsing(fn ($state) => ExpoEntry::STATUSES[$state] ?? $state)->color(fn ($state) => ExpoEntry::COLORS[$state] ?? 'gray'),
                static::statusBadge(Tables\Columns\TextColumn::make('status')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(Expo::STATUSES),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()->modalWidth('5xl'),
                Tables\Actions\Action::make('toggle')
                    ->label(fn (Expo $r) => $r->status === 'open' ? 'Close bookings' : 'Open bookings')
                    ->icon(fn (Expo $r) => $r->status === 'open' ? 'heroicon-o-lock-closed' : 'heroicon-o-lock-open')->color('gray')
                    ->visible(fn (Expo $r) => static::isHq() && $r->status !== 'cancelled')
                    ->requiresConfirmation()
                    ->action(fn (Expo $r) => $r->update(['status' => $r->status === 'open' ? 'closed' : 'open'])),
                Tables\Actions\Action::make('cancel')->label('Cancel expo')->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (Expo $r) => static::isHq() && $r->status !== 'cancelled')
                    ->requiresConfirmation()
                    ->modalDescription('Every application is cancelled: frozen invoices, QRs and wallet money are released; Spot Booker money and the participant fees go back to each branch\'s cash stock.')
                    ->form([Forms\Components\TextInput::make('reason')->required()->maxLength(200)])
                    ->action(function (Expo $r, array $data) {
                        try {
                            $n = app(ExpoService::class)->cancel($r, $data['reason']);
                        } catch (HttpException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()->title('Expo cancelled — ' . $n . ' application(s) released')->send();
                    }),
            ])
            ->bulkActions([]);
    }

    /** The same status badge on the list and on the expo page: past its closing time it reads "Bookings closed". */
    protected static function statusBadge($component)
    {
        return $component->badge()
            ->state(fn (Expo $record) => $record->status === 'open' && ! $record->isOpen() ? 'closed' : $record->status)
            ->formatStateUsing(fn ($state) => Expo::STATUSES[$state] ?? $state)
            ->color(fn ($state) => ['open' => 'success', 'cancelled' => 'danger'][$state] ?? 'gray');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Info\Section::make('Event')->columns(4)->collapsible()->schema([
                Info\TextEntry::make('starts_at')->label('Starts')->dateTime('d M Y H:i'),
                Info\TextEntry::make('ends_at')->label('Ends')->dateTime('d M Y H:i'),
                Info\TextEntry::make('booking_closes_at')->label('Bookings close')->dateTime('d M Y H:i')->placeholder('When the expo ends'),
                static::statusBadge(Info\TextEntry::make('status')),
                Info\TextEntry::make('venue')->formatStateUsing(fn ($state, Expo $record) => $state . ', ' . $record->city),
                Info\TextEntry::make('address')->placeholder('—')->columnSpan(2),
                Info\TextEntry::make('expected_participants')->label('Expected participants'),
                Info\TextEntry::make('participant_fee')->label('Participant fees')->baseMoney(),
                Info\TextEntry::make('stores')->label('Jewellery stores')->badge()->placeholder('—')->columnSpan(2),
                Info\TextEntry::make('details')->placeholder('—')->columnSpan(2),
            ]),
            Info\ViewEntry::make('summary')->hiddenLabel()->columnSpanFull()->view('filament.expo.summary')->visible(static::isHq())
                ->state(fn (Expo $record) => app(ExpoService::class)->summary($record)),
            Info\Livewire::make(ExpoCart::class, fn (Expo $record) => ['expoId' => $record->id])->key('expo-cart')->columnSpanFull()
                ->visible(! static::isHq()),
        ]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\EntriesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageExpos::route('/'),
            'view' => Pages\ViewExpo::route('/{record}'),
        ];
    }
}
