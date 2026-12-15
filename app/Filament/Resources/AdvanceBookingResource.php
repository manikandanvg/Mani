<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\AdvanceBookingResource\Pages;
use App\Models\AdvanceBooking;
use App\Models\Branch;
use App\Models\Plan;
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
        return static::branchScopedQuery()->with(['branch', 'catalogProduct', 'plan', 'payments', 'orderRequest', 'decider']);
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

    /**
     * The booking form (header "New booking"). Board 2026-12-09: a wide popup — scheme and a FREE
     * booking value (the scheme minimum or more), the booker's name and phone in place of the
     * "purpose", the stock items the booker expects to purchase (a dummy cart — recorded only) and the booker's documents.
     */
    public static function bookingForm(): array
    {
        return [
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\Select::make('branch_id')->label('Branch')
                    ->options(fn () => Branch::fullOptions(true))
                    ->visible(fn () => static::isHq())
                    ->searchable()->required()->columnSpanFull(),
                // user 2026-12-06: the fund is held as cash stock (old gold / silver bookings keep their label)
                Forms\Components\Hidden::make('kind')->default('cash'),
                Forms\Components\Select::make('plan_id')->label('Scheme')
                    ->options(fn (Get $get) => static::schemeOptions(static::formBranch($get)))
                    ->searchable()->required()->live()
                    ->afterStateUpdated(function ($state, Forms\Set $set) {
                        $min = (float) (Plan::find($state)?->min_value ?? 0);
                        $set('target_amount', $min > 0 ? $min : null);
                        $set('amount', $min > 0 ? AdvanceBooking::advanceFor($min) : null);
                    }),
                Forms\Components\TextInput::make('target_amount')->label('Booking value (₹)')
                    ->numeric()->required()->prefix('₹')
                    ->disabled(fn (Get $get) => blank($get('plan_id')))->dehydrated()
                    ->minValue(fn (Get $get) => (float) (Plan::find($get('plan_id'))?->min_value ?? 0) ?: 1)
                    ->maxValue(fn (Get $get) => (float) (Plan::find($get('plan_id'))?->max_value ?? 0) ?: null)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Forms\Set $set, Get $get) => $set('amount', static::advanceOf($get) ?: null)),
                Forms\Components\TextInput::make('booker_name')->label('Booker name')->required()->maxLength(150),
                Forms\Components\TextInput::make('booker_phone')->label('Booker phone number')->tel()->required()
                    ->regex('/^\+?[0-9]{10,15}$/')->maxLength(20)
                    ->validationMessages(['regex' => 'Enter the phone number in digits (10 to 15).']),
                Forms\Components\TextInput::make('booker_area')->label('Area')->required()->maxLength(150),
            ]),
            Forms\Components\Repeater::make('items')->label('Stock items expected to purchase')
                ->schema([
                    Forms\Components\Select::make('catalog_product_id')->label('Item')
                        ->options(fn () => AdvanceBookingService::itemOptions())
                        ->searchable()->required()->distinct()
                        ->disableOptionsWhenSelectedInSiblingRepeaterItems()->columnSpan(3),
                    Forms\Components\TextInput::make('quantity')->label('Units')->numeric()->integer()->minValue(1)->required()->default(1),
                ])
                ->columns(4)->defaultItems(0)->reorderable(false)->addActionLabel('Add item'),
            Forms\Components\Grid::make(2)->schema(
                static::paymentFields('Advance paid now (₹) — ' . AdvanceBooking::ADVANCE_PCT . ' % of the booking value', booking: true)),
            Forms\Components\FileUpload::make('documents')->label('Documents — application form, Aadhaar, photograph, PAN')
                ->multiple()->maxFiles(10)
                ->disk('local')->directory('advance-booking-documents')->visibility('private')
                ->acceptedFileTypes(['image/*', 'application/pdf'])->maxSize(10240)
                ->downloadable(false)->openable(false)->appendFiles()
                ->panelLayout('grid'),
        ];
    }

    /** The branch a new booking is for: the dealer's own, else the one picked. */
    protected static function formBranch(Get $get): ?Branch
    {
        $u = auth()->user();
        $id = $u?->isDistributor() ? $u->branch_id : $get('branch_id');

        return $id ? Branch::find($id) : null;
    }

    /** Active schemes with a minimum, billable at that kind of branch. */
    public static function schemeOptions(?Branch $branch): array
    {
        return Plan::where('is_active', true)->where('min_value', '>', 0)
            ->availableFor($branch?->kindForSchemes(), ! $branch || $branch->level === 'hq')
            ->orderBy('code')->get()
            ->mapWithKeys(fn (Plan $p) => [$p->id => $p->code . ' — ' . (Translatable::pick($p->name) ?: $p->code)
                . ' (minimum ₹' . Money::group((float) $p->min_value) . ')'])->all();
    }

    /** The value typed on the booking form, 0 until a scheme is chosen. */
    public static function valueOf(Get|array $from): float
    {
        $read = fn (string $key) => is_array($from) ? ($from[$key] ?? null) : $from($key);

        return filled($read('plan_id')) ? round((float) $read('target_amount'), 2) : 0.0;
    }

    protected static function advanceOf(Get $get): float
    {
        return AdvanceBooking::advanceFor(static::valueOf($get));
    }

    /** Amount + bank reference + receipt of one payment (the advance of a booking, or a top-up). */
    public static function paymentFields(string $amountLabel = 'Amount paid (₹)', bool $booking = false): array
    {
        return [
            Forms\Components\TextInput::make('amount')->label($amountLabel)->numeric()->required()->prefix('₹')
                ->minValue(fn (Get $get) => $booking ? max(1, static::advanceOf($get)) : 1)
                ->maxValue(fn (Get $get) => $booking && static::valueOf($get) > 0 ? static::valueOf($get) : null),
            Forms\Components\TextInput::make('urn_no')->label('UTR / URN number')->required()->maxLength(60),
            Forms\Components\DatePicker::make('paid_on')->label('Paid on')->default(now())->maxDate(now())->required()->native(false),
            // Board 2026-12-08: every payment carries its receipt. Private disk; opened through
            // /admin/advance-booking-receipts (auth, branch-scoped).
            Forms\Components\FileUpload::make('attachment')->label('Payment receipt (image / PDF)')
                ->disk('local')->directory('advance-booking-receipts')->visibility('private')
                ->acceptedFileTypes(['image/*', 'application/pdf'])->maxSize(10240)
                ->downloadable(false)->openable(false)
                ->required()
                ->validationMessages(['required' => 'Attach the payment receipt (an image or a PDF).']),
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
                    ->description(fn (AdvanceBooking $r) => $r->kind === 'cash' ? null : $r->catalogProduct?->code)
                    ->toggleable(),
                // Board 2026-12-09: who booked, what stock, which papers — all on the row.
                Tables\Columns\TextColumn::make('booker_name')->label('Booker')->searchable()->sortable()->placeholder('—')->wrap(),
                Tables\Columns\TextColumn::make('booker_phone')->label('Booker phone')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('booker_area')->label('Area')->searchable()->sortable()->placeholder('—')->wrap(),
                Tables\Columns\TextColumn::make('items')->label('Expected to purchase')
                    ->state(fn (AdvanceBooking $r) => $r->itemLines() ?: null)
                    ->listWithLineBreaks()->placeholder('—'),
                Tables\Columns\TextColumn::make('documents')->label('Documents')
                    ->state(fn (AdvanceBooking $r) => static::documentLinks($r))
                    ->html()->placeholder('—'),
                Tables\Columns\TextColumn::make('receipts')->label('Payment receipts')
                    ->state(fn (AdvanceBooking $r) => ($links = $r->payments->filter(fn ($p) => filled($p->attachment))->values()
                        ->map(fn ($p, $i) => '<a href="' . e(route('advance-booking.receipt', $p)) . '" target="_blank" class="text-primary-600 underline" '
                            . 'style="margin-right:.5rem;white-space:nowrap">Receipt ' . ($i + 1) . '</a>')->implode(' ')) !== ''
                        ? new \Illuminate\Support\HtmlString($links) : null)
                    ->html()->placeholder('—'),
                Tables\Columns\TextColumn::make('plan.code')->label('Scheme')->placeholder('—')->sortable()->toggleable()
                    ->description(fn (AdvanceBooking $r) => $r->plan ? Translatable::pick($r->plan->name) : null),
                // the "purpose" of a booking made before 2026-12-09
                Tables\Columns\TextColumn::make('purpose')->searchable()->wrap()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('target_amount')->label('Booking value')->baseMoney()->sortable(),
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
                Tables\Actions\ViewAction::make()->modalWidth('5xl'),
                Tables\Actions\Action::make('top_up')->label('Top-up')->icon('heroicon-o-plus-circle')->color('primary')
                    ->modalHeading(fn (AdvanceBooking $r) => 'Top-up — ' . $r->booking_no . ' (₹' . Money::group($r->balance()) . ' left)')
                    ->modalWidth('md')
                    ->form(static::paymentFields())
                    ->visible(fn (AdvanceBooking $r) => $r->status === AdvanceBooking::STATUS_OPEN && ! $r->isFullyPaid())
                    ->action(function (AdvanceBooking $r, array $data) {
                        try {
                            app(AdvanceBookingService::class)->topUp($r, (float) $data['amount'], $data['urn_no'], $data['paid_on'] ?? null, null, auth()->id(),
                                $data['attachment'] ?? null);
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

    /** "Document 1 · Document 2 …" — each opens the file (private disk, auth + branch-scoped route). */
    public static function documentLinks(AdvanceBooking $r): ?\Illuminate\Support\HtmlString
    {
        $docs = array_values((array) $r->documents);
        if ($docs === []) {
            return null;
        }

        return new \Illuminate\Support\HtmlString(collect($docs)->map(fn ($path, $i) => '<a href="' . e(route('advance-booking.document', [$r->id, $i]))
            . '" target="_blank" class="text-primary-600 underline" style="margin-right:.5rem;white-space:nowrap">Document ' . ($i + 1) . '</a>')->implode(' '));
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
                Infolists\Components\TextEntry::make('plan.code')->label('Scheme')->placeholder('—')
                    ->formatStateUsing(fn ($state, AdvanceBooking $r) => trim($state . ' — ' . Translatable::pick($r->plan?->name ?? []), ' —')),
                Infolists\Components\TextEntry::make('booker_name')->label('Booker name')->placeholder('—'),
                Infolists\Components\TextEntry::make('booker_phone')->label('Booker phone number')->placeholder('—')->copyable(),
                Infolists\Components\TextEntry::make('booker_area')->label('Area')->placeholder('—'),
                Infolists\Components\TextEntry::make('purpose')->placeholder('—')->visible(fn (AdvanceBooking $r) => filled($r->purpose)),
                Infolists\Components\TextEntry::make('items')->label('Stock items expected to purchase')
                    ->state(fn (AdvanceBooking $r) => $r->itemLines() ?: null)->listWithLineBreaks()->placeholder('—'),
                Infolists\Components\TextEntry::make('documents')->label('Documents')
                    ->state(fn (AdvanceBooking $r) => static::documentLinks($r))->html()->placeholder('—')->columnSpan(2),
                Infolists\Components\TextEntry::make('target_amount')->label('Booking value')->baseMoney(),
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
                Infolists\Components\RepeatableEntry::make('payments')->label('')->columns(4)->schema([
                    Infolists\Components\TextEntry::make('paid_on')->label('Paid on')->date('d M Y'),
                    Infolists\Components\TextEntry::make('amount')->baseMoney(),
                    Infolists\Components\TextEntry::make('urn_no')->label('UTR / URN number')->copyable(),
                    Infolists\Components\TextEntry::make('attachment')->label('Payment receipt')->placeholder('—')
                        ->formatStateUsing(fn () => 'Open')->color('primary')
                        ->url(fn (\App\Models\AdvanceBookingPayment $record) => $record->attachment ? route('advance-booking.receipt', $record) : null, true),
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
