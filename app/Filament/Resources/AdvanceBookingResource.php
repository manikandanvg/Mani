<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\AdvanceBookingResource\Pages;
use App\Models\AdvanceBooking;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Services\AdvanceBookingService;
use App\Support\Money;
use App\Support\Translatable;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Trade — Advance Bookings (board 2026-12-02). A dealer books gold, silver or cash stock,
 * says what it is for and tops the booking up as the money comes in; Head Office holds the
 * fund. Approve stays disabled until the whole amount is collected — until then Head Office
 * can only reject (the money returns to the branch Digi cash).
 */
class AdvanceBookingResource extends BaseResource
{
    use BranchScoped {
        getEloquentQuery as branchScopedQuery;
    }

    protected static ?string $model = AdvanceBooking::class;

    protected static ?string $navigationGroup = 'Trade';

    protected static ?string $navigationIcon = 'heroicon-o-bookmark-square';

    protected static ?string $navigationLabel = 'Advance Bookings';

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return static::branchScopedQuery()->with(['branch', 'catalogProduct', 'payments', 'orderRequest', 'decider']);
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::isHq()) {
            return null;
        }
        $n = AdvanceBooking::where('status', AdvanceBooking::STATUS_OPEN)->whereColumn('paid_amount', '>=', 'target_amount')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function isHq(): bool
    {
        $u = auth()->user();

        return $u && ! $u->isDistributor() && ! $u->isSupport();
    }

    /** The booking form (header "New booking"). */
    public static function bookingForm(): array
    {
        return [
            Forms\Components\Select::make('branch_id')->label('Branch')
                ->options(fn () => Branch::fullOptions(true))
                ->visible(fn () => static::isHq())
                ->searchable()->required(),
            Forms\Components\Select::make('kind')->label('Booking for')
                // user 2026-12-06: gold and silver are no longer booked — cash stock only (old bookings keep their label)
                ->options(AdvanceBooking::BOOKABLE)->default('cash')->required()->native(false)->live()
                ->afterStateUpdated(fn (Forms\Set $set) => $set('catalog_product_id', null)),
            Forms\Components\Select::make('catalog_product_id')->label('Item')
                ->options(fn (Get $get) => in_array($get('kind'), ['gold', 'silver'], true)
                    ? CatalogProduct::where('material', $get('kind'))->where('is_active', true)->orderBy('code')->get()
                        ->filter(fn (CatalogProduct $p) => $p->unitWeight() > 0)
                        ->mapWithKeys(fn (CatalogProduct $p) => [$p->id => $p->code . ' — ' . Translatable::pick($p->name)])->all()
                    : [])
                ->visible(fn (Get $get) => in_array($get('kind'), ['gold', 'silver'], true))
                ->searchable()->required(),
            Forms\Components\TextInput::make('purpose')->label('Purpose')->required()->maxLength(255),
            Forms\Components\TextInput::make('target_amount')->label('Amount to be collected (₹)')
                ->numeric()->minValue(1)->required()->prefix('₹'),
            ...static::paymentFields('Paid now (₹)'),
        ];
    }

    /** Amount + bank reference of one top-up. */
    public static function paymentFields(string $amountLabel = 'Amount paid (₹)'): array
    {
        return [
            Forms\Components\TextInput::make('amount')->label($amountLabel)->numeric()->minValue(1)->required()->prefix('₹'),
            Forms\Components\TextInput::make('urn_no')->label('UTR / URN number')->required()->maxLength(60),
            Forms\Components\DatePicker::make('paid_on')->label('Paid on')->default(now())->maxDate(now())->required()->native(false),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('booking_no')->label('Booking #')->searchable()->sortable()->copyable(),
                Tables\Columns\TextColumn::make('created_at')->label('Booked')->dateTime('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('kind')->label('For')->badge()
                    ->formatStateUsing(fn ($state) => AdvanceBooking::KINDS[$state] ?? $state)
                    ->description(fn (AdvanceBooking $r) => $r->kind === 'cash' ? null : $r->catalogProduct?->code),
                Tables\Columns\TextColumn::make('purpose')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('target_amount')->label('To collect')->baseMoney()->sortable(),
                Tables\Columns\TextColumn::make('paid_amount')->label('Held by Head Office')->baseMoney()->sortable()
                    ->description(fn (AdvanceBooking $r) => $r->payments->count() . ' payment(s)'),
                Tables\Columns\TextColumn::make('balance')->label('Balance')
                    ->state(fn (AdvanceBooking $r) => $r->status === AdvanceBooking::STATUS_OPEN ? $r->balance() : null)
                    ->formatStateUsing(fn ($state) => '₹' . Money::group((float) $state))->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state, AdvanceBooking $r) => $state === AdvanceBooking::STATUS_OPEN
                        ? ($r->isFullyPaid() ? 'Collected — waiting for approval' : 'Collecting')
                        : ucfirst((string) $state))
                    ->color(fn ($state, AdvanceBooking $r) => match (true) {
                        $state === AdvanceBooking::STATUS_APPROVED => 'success',
                        $state === AdvanceBooking::STATUS_REJECTED => 'danger',
                        $r->isFullyPaid() => 'info',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('orderRequest.request_no')->label('Order #')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('decided_at')->label('Decided')->dateTime('d M Y')->placeholder('—')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    AdvanceBooking::STATUS_OPEN => 'Open',
                    AdvanceBooking::STATUS_APPROVED => 'Approved',
                    AdvanceBooking::STATUS_REJECTED => 'Rejected',
                ]),
                Tables\Filters\SelectFilter::make('kind')->label('For')->options(AdvanceBooking::KINDS),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->modalWidth('3xl'),
                Tables\Actions\Action::make('top_up')->label('Top-up')->icon('heroicon-o-plus-circle')->color('primary')
                    ->modalHeading(fn (AdvanceBooking $r) => 'Top-up — ' . $r->booking_no . ' (₹' . Money::group($r->balance()) . ' left)')
                    ->modalWidth('md')
                    ->form(static::paymentFields())
                    ->visible(fn (AdvanceBooking $r) => $r->status === AdvanceBooking::STATUS_OPEN && ! $r->isFullyPaid())
                    ->action(function (AdvanceBooking $r, array $data) {
                        try {
                            app(AdvanceBookingService::class)->topUp($r, (float) $data['amount'], $data['urn_no'], $data['paid_on'] ?? null, null, auth()->id());
                        } catch (HttpException $e) {
                            Notification::make()->danger()->title('Could not add the top-up')->body($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()->title('₹' . Money::group((float) $data['amount']) . ' added to ' . $r->booking_no)->send();
                    }),
                Tables\Actions\Action::make('approve')->label('Approve')->icon('heroicon-o-check-circle')->color('success')
                    ->requiresConfirmation()
                    ->modalDescription(function (AdvanceBooking $r) {
                        $q = app(AdvanceBookingService::class)->quote($r);

                        return $r->kind === 'cash'
                            ? '₹' . Money::group($q['value']) . ' is added to the cash stock of ' . ($r->branch?->name ?? 'the branch') . '.'
                            : rtrim(rtrim(number_format($q['pieces'], 4), '0'), '.') . ' × ' . ($r->catalogProduct?->code ?? 'item') . ' at today\'s rate (₹'
                                . Money::group($q['unit_price']) . ' a piece) = ₹' . Money::group($q['value']) . ' goes to the stock of '
                                . ($r->branch?->name ?? 'the branch') . ($q['remainder'] > 0 ? '; ₹' . Money::group($q['remainder']) . ' goes to its Digi cash.' : '.');
                    })
                    ->visible(fn (AdvanceBooking $r) => static::isHq() && $r->status === AdvanceBooking::STATUS_OPEN)
                    // board: until the whole amount is collected, Head Office can only reject
                    ->disabled(fn (AdvanceBooking $r) => ! $r->isFullyPaid())
                    ->tooltip(fn (AdvanceBooking $r) => $r->isFullyPaid() ? null : '₹' . Money::group($r->balance()) . ' still to be collected')
                    ->action(function (AdvanceBooking $r) {
                        try {
                            $b = app(AdvanceBookingService::class)->approve($r);
                        } catch (HttpException $e) {
                            Notification::make()->danger()->title('Could not approve')->body($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()->title($b->booking_no . ' approved')
                            ->body('Stock allocated on order ' . ($b->orderRequest?->request_no ?? '') . '.')->send();
                    }),
                Tables\Actions\Action::make('reject')->label('Reject')->icon('heroicon-o-x-circle')->color('danger')
                    ->modalHeading(fn (AdvanceBooking $r) => 'Reject ' . $r->booking_no)
                    ->modalDescription(fn (AdvanceBooking $r) => '₹' . Money::group((float) $r->paid_amount) . ' returns to the Digi cash of ' . ($r->branch?->name ?? 'the branch') . '.')
                    ->modalWidth('md')
                    ->form([Forms\Components\Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(255)])
                    ->visible(fn (AdvanceBooking $r) => static::isHq() && $r->status === AdvanceBooking::STATUS_OPEN)
                    ->action(function (AdvanceBooking $r, array $data) {
                        try {
                            app(AdvanceBookingService::class)->reject($r, (string) $data['reason']);
                        } catch (HttpException $e) {
                            Notification::make()->danger()->title('Could not reject')->body($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->warning()->title($r->booking_no . ' rejected — money returned to the branch Digi cash')->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Advance booking')->columns(3)->schema([
                Infolists\Components\TextEntry::make('booking_no')->label('Booking #'),
                Infolists\Components\TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                Infolists\Components\TextEntry::make('created_at')->label('Booked')->dateTime('d M Y H:i'),
                Infolists\Components\TextEntry::make('branch.name')->label('Branch'),
                Infolists\Components\TextEntry::make('kind')->label('For')->formatStateUsing(fn ($state) => AdvanceBooking::KINDS[$state] ?? $state),
                Infolists\Components\TextEntry::make('catalogProduct.code')->label('Item')->placeholder('—'),
                Infolists\Components\TextEntry::make('purpose')->columnSpanFull(),
                Infolists\Components\TextEntry::make('target_amount')->label('To collect')->baseMoney(),
                Infolists\Components\TextEntry::make('paid_amount')->label('Held by Head Office')->baseMoney(),
                Infolists\Components\TextEntry::make('balance')->label('Balance')->state(fn (AdvanceBooking $r) => '₹' . Money::group($r->balance())),
                Infolists\Components\TextEntry::make('orderRequest.request_no')->label('Stock allocated on order')->placeholder('—'),
                Infolists\Components\TextEntry::make('pieces')->label('Pieces / amount given')->numeric(decimalPlaces: 2)->placeholder('—'),
                Infolists\Components\TextEntry::make('rate')->label('Rate of the approval day')->baseMoney()->placeholder('—'),
                Infolists\Components\TextEntry::make('refunded_amount')->label('Returned to branch Digi cash')->baseMoney()->placeholder('—'),
                Infolists\Components\TextEntry::make('decider.name')->label('Decided by')->placeholder('—'),
                Infolists\Components\TextEntry::make('decided_at')->label('Decided on')->dateTime('d M Y H:i')->placeholder('—'),
                Infolists\Components\TextEntry::make('decision_note')->label('Note / reason')->placeholder('—')->columnSpanFull(),
            ]),
            Infolists\Components\Section::make('Payments')->schema([
                Infolists\Components\RepeatableEntry::make('payments')->label('')->columns(3)->schema([
                    Infolists\Components\TextEntry::make('paid_on')->label('Paid on')->date('d M Y'),
                    Infolists\Components\TextEntry::make('amount')->baseMoney(),
                    Infolists\Components\TextEntry::make('urn_no')->label('UTR / URN number')->copyable(),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageAdvanceBookings::route('/'),
        ];
    }
}
