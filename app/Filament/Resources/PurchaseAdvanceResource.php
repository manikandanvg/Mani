<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\PurchaseAdvanceResource\Pages;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Purchase;
use App\Models\PurchaseAdvance;
use App\Models\PurchaseAdvancePayment;
use App\Models\Vendor;
use App\Services\PurchaseAdvanceService;
use App\Support\Money;
use App\Support\Translatable;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Trade — Advance Payment Vouchers (board 2026-12-15): what Head Office paid a vendor in advance
 * to book a jewelry item or bullion, with top-ups, receipts and the item booked. The purchase
 * twin of Advance Bookings.
 */
class PurchaseAdvanceResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = PurchaseAdvance::class;

    protected static ?string $slug = 'purchase-advances';

    protected static ?string $navigationGroup = 'Trade';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Advance Payment Voucher';

    protected static ?string $modelLabel = 'advance payment voucher';

    protected static ?string $pluralModelLabel = 'Advance Payment Vouchers (Purchase)';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['vendor', 'catalogProduct', 'payments', 'purchase', 'closer', 'creator']);
    }

    public static function voucherForm(): array
    {
        $total = function (Set $set, Get $get) {
            $net = round((float) $get('rate') * (float) $get('quantity'), 2);
            $set('net_total', $net > 0 ? $net : null);
        };

        return [
            Forms\Components\Grid::make(3)->schema([
                Forms\Components\Select::make('vendor_id')->label('Vendor')
                    ->options(fn () => Vendor::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->searchable()->required()
                    ->createOptionForm([
                        Forms\Components\TextInput::make('code')->required()->maxLength(30)->unique('vendors', 'code'),
                        Forms\Components\TextInput::make('name')->required()->maxLength(200),
                        Forms\Components\TextInput::make('phone')->tel()->maxLength(20),
                        Forms\Components\TextInput::make('gst_no')->label('GSTIN')->maxLength(25),
                        Forms\Components\TextInput::make('pan')->label('PAN')->maxLength(10),
                        Forms\Components\TextInput::make('address')->maxLength(255),
                        Forms\Components\TextInput::make('city')->maxLength(80),
                        Forms\Components\TextInput::make('state')->maxLength(80),
                    ])
                    ->createOptionUsing(fn (array $data) => Vendor::create($data + ['country' => 'IN', 'is_active' => true])->id),
                Forms\Components\DatePicker::make('voucher_date')->label('Voucher date')->default(now())->maxDate(now()->endOfDay())->required()->native(false),
                Forms\Components\DatePicker::make('expected_on')->label('Expected delivery')->native(false),
                Forms\Components\Select::make('item_type')->label('Booking')->options(PurchaseAdvance::ITEM_TYPES)->default('jewelry')->required()->selectablePlaceholder(false),
                Forms\Components\Select::make('catalog_product_id')->label('Product (catalogue)')
                    ->options(fn () => static::productOptions())->searchable()->live()->columnSpan(2)
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($total) {
                        if (! ($p = CatalogProduct::find($state))) {
                            return;
                        }
                        $set('material', $p->material);
                        $set('purity', $p->default_purity);
                        if (blank($get('job_title'))) {
                            $set('job_title', Translatable::pick($p->name) ?: $p->code);
                        }
                        static::fillRate($p->material, $set);
                        $total($set, $get);
                    }),
                Forms\Components\Select::make('material')->options(PurchaseAdvance::MATERIALS)->required()->live()
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($total) {
                        static::fillRate($state, $set);
                        $total($set, $get);
                    }),
                Forms\Components\TextInput::make('job_title')->label('Job work title')->required()->maxLength(200)->columnSpan(2),
                Forms\Components\TextInput::make('purity')->maxLength(20),
                Forms\Components\TextInput::make('rate')->label('Rate (₹)')->numeric()->required()->minValue(0.01)->prefix('₹')
                    ->live(onBlur: true)->afterStateUpdated(fn (Set $set, Get $get) => $total($set, $get)),
                Forms\Components\Grid::make(2)->columnSpan(1)->schema([
                    Forms\Components\TextInput::make('quantity')->numeric()->required()->minValue(0.0001)
                        ->live(onBlur: true)->afterStateUpdated(fn (Set $set, Get $get) => $total($set, $get)),
                    Forms\Components\Select::make('unit')->options(PurchaseAdvance::UNITS)->default('g')->required()->selectablePlaceholder(false),
                ]),
                Forms\Components\TextInput::make('net_total')->label('Net total (₹)')->numeric()->required()->minValue(0.01)->prefix('₹')->live(onBlur: true),
                Forms\Components\Textarea::make('notes')->label('Remarks')->rows(1)->maxLength(400)->columnSpan(2),
            ]),
            Forms\Components\FileUpload::make('attachments')->label('Item booked — photo, design or quotation')
                ->multiple()->maxFiles(10)
                ->disk('local')->directory('purchase-advance-items')->visibility('private')
                ->acceptedFileTypes(['image/*', 'application/pdf'])->maxSize(10240)
                ->downloadable(false)->openable(false)->appendFiles()->panelLayout('grid'),
            Forms\Components\Section::make('Advance paid now')->compact()->columns(2)
                ->schema(static::paymentFields(fn (Get $get) => (float) $get('net_total') ?: null)),
        ];
    }

    /** One payment to the vendor: the advance of a new voucher, or a top-up. */
    public static function paymentFields(?\Closure $max = null): array
    {
        $given = fn (Get $get) => $get('mode') === PurchaseAdvancePayment::MATERIAL;
        $worth = function (Set $set, Get $get) {
            $amount = round((float) $get('paid_weight') * (float) $get('paid_rate'), 2);
            $set('amount', $amount > 0 ? $amount : null);
        };

        return [
            Forms\Components\Select::make('mode')->label('Paid by')->options(PurchaseAdvancePayment::MODES)->default('bank')->required()
                ->selectablePlaceholder(false)->live()
                ->afterStateUpdated(fn ($state, Set $set, Get $get) => $state === PurchaseAdvancePayment::MATERIAL ? $worth($set, $get) : null),
            // paid in material instead of money (user 2026-12-23): amount = weight × the bullion price typed
            Forms\Components\Select::make('paid_material')->label('Material given')->options(PurchaseAdvance::MATERIALS)->default('gold')
                ->required()->selectablePlaceholder(false)->visible($given),
            Forms\Components\TextInput::make('paid_purity')->label('Purity')->maxLength(20)->default('24K')->required()->visible($given),
            Forms\Components\TextInput::make('paid_weight')->label('Weight (g)')->numeric()->required()->minValue(0.0001)->suffix('g')->visible($given)
                ->live(onBlur: true)->afterStateUpdated($worth),
            Forms\Components\TextInput::make('paid_rate')->label('Bullion price per gram (₹)')->numeric()->required()->minValue(0.01)->prefix('₹')->visible($given)
                ->live(onBlur: true)->afterStateUpdated($worth),
            Forms\Components\TextInput::make('amount')->label(fn (Get $get) => $given($get) ? 'Value of the material (₹)' : 'Amount paid (₹)')
                ->numeric()->required()->prefix('₹')->minValue(0.01)->readOnly($given)
                // material given is worth what it weighs: it may be more than what is left (user 2026-12-23)
                ->maxValue(fn (Get $get) => $given($get) || $max === null ? null : $max($get)),
            Forms\Components\TextInput::make('reference_no')->label(fn (Get $get) => $given($get) ? 'Reference / bar number' : 'UTR / cheque number')->maxLength(60)
                ->required(fn (Get $get) => ! in_array($get('mode'), ['cash', PurchaseAdvancePayment::MATERIAL], true)),
            Forms\Components\DatePicker::make('paid_on')->label('Paid on')->default(now())->maxDate(now()->endOfDay())->required()->native(false),
            Forms\Components\FileUpload::make('attachment')->label('Receipt (image / PDF)')
                ->disk('local')->directory('purchase-advance-receipts')->visibility('private')
                ->acceptedFileTypes(['image/*', 'application/pdf'])->maxSize(10240)
                ->downloadable(false)->openable(false)->columnSpanFull(),
        ];
    }

    /** Today's gold / silver price into the rate box; any other material is typed. */
    protected static function fillRate(?string $material, Set $set): void
    {
        if (in_array($material, ['gold', 'silver'], true) && ($rate = (float) (LiveRate::latestFor('IN')?->{$material} ?? 0)) > 0) {
            $set('rate', round($rate, 2));
        }
    }

    protected static function productOptions(): array
    {
        return CatalogProduct::where('is_active', true)->where('material', '!=', 'cash')->orderBy('code')->get()
            ->mapWithKeys(fn (CatalogProduct $p) => [$p->id => $p->code . ' — ' . Translatable::pick($p->name)])->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('voucher_no')->label('Voucher #')->searchable()->sortable()->copyable(),
                Tables\Columns\TextColumn::make('voucher_date')->label('Date')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('vendor.name')->label('Vendor')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('job_title')->label('Job work title')->searchable()->wrap()
                    ->description(fn (PurchaseAdvance $r) => $r->productLabel()),
                Tables\Columns\TextColumn::make('item_type')->label('Booking')->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => PurchaseAdvance::ITEM_TYPES[$state] ?? $state)->toggleable(),
                Tables\Columns\TextColumn::make('material')->badge()
                    ->formatStateUsing(fn ($state) => PurchaseAdvance::MATERIALS[$state] ?? $state),
                Tables\Columns\TextColumn::make('purity')->placeholder('—'),
                Tables\Columns\TextColumn::make('rate')->baseMoney()->sortable(),
                Tables\Columns\TextColumn::make('quantity')->formatStateUsing(fn ($state, PurchaseAdvance $r) => $r->quantityLabel())->sortable(),
                Tables\Columns\TextColumn::make('net_total')->label('Net total')->baseMoney()->sortable(),
                Tables\Columns\TextColumn::make('paid_amount')->label('Paid')->baseMoney()->sortable()
                    ->description(fn (PurchaseAdvance $r) => $r->payments->count() . ' payment(s)'
                        . (($n = $r->payments->where('mode', PurchaseAdvancePayment::MATERIAL)->count()) ? ' · ' . $n . ' in material' : '')),
                Tables\Columns\TextColumn::make('balance')->label('Balance')->state(fn (PurchaseAdvance $r) => $r->balance())
                    ->formatStateUsing(fn ($state) => '₹' . Money::group((float) $state))->alignEnd(),
                Tables\Columns\TextColumn::make('files')->label('Attachments')->state(fn (PurchaseAdvance $r) => static::fileLinks($r))->html()->placeholder('—'),
                Tables\Columns\TextColumn::make('expected_on')->label('Expected')->date('d M Y')->placeholder('—')->sortable()
                    ->color(fn (PurchaseAdvance $r) => $r->status === PurchaseAdvance::STATUS_OPEN && $r->expected_on?->isPast() && ! $r->expected_on->isToday() ? 'danger' : null),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => PurchaseAdvance::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => ['open' => 'warning', 'received' => 'success', 'cancelled' => 'danger'][$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('purchase.ref_no')->label('Purchase #')->placeholder('—')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(PurchaseAdvance::STATUSES),
                Tables\Filters\SelectFilter::make('vendor_id')->label('Vendor')->options(fn () => Vendor::orderBy('name')->pluck('name', 'id'))->searchable(),
                Tables\Filters\SelectFilter::make('material')->options(PurchaseAdvance::MATERIALS),
                Tables\Filters\SelectFilter::make('item_type')->label('Booking')->options(PurchaseAdvance::ITEM_TYPES),
                \App\Filament\Support\CommonFilters::dateRange('voucher_date', 'Voucher date'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->modalWidth('5xl'),
                Tables\Actions\Action::make('top_up')->label('Top-up')->icon('heroicon-o-plus-circle')->color('primary')
                    ->modalHeading(fn (PurchaseAdvance $r) => 'Top-up — ' . $r->voucher_no . ' (₹' . Money::group($r->balance()) . ' left)')
                    ->modalWidth('2xl')
                    ->form(fn (PurchaseAdvance $r) => [Forms\Components\Grid::make(2)->schema(static::paymentFields(fn () => $r->balance()))])
                    ->visible(fn (PurchaseAdvance $r) => $r->status !== PurchaseAdvance::STATUS_CANCELLED)
                    ->action(fn (PurchaseAdvance $r, array $data) => static::attempt(
                        fn () => app(PurchaseAdvanceService::class)->pay($r, $data),
                        '₹' . Money::group((float) $data['amount']) . ' added to ' . $r->voucher_no)),
                Tables\Actions\Action::make('receive')->label('Goods received')->icon('heroicon-o-check-circle')->color('success')
                    ->modalHeading(fn (PurchaseAdvance $r) => 'Goods received — ' . $r->voucher_no)->modalWidth('md')
                    ->form(fn (PurchaseAdvance $r) => [
                        Forms\Components\Select::make('purchase_id')->label('Purchase entry of these goods')
                            ->options(fn () => Purchase::where('vendor_id', $r->vendor_id)->latest('id')->limit(100)->get()
                                ->mapWithKeys(fn (Purchase $p) => [$p->id => $p->ref_no . ' — ' . $p->purchase_date?->format('d M Y') . ' — ₹' . Money::group((float) $p->grand_total)]))
                            ->searchable(),
                        Forms\Components\Textarea::make('note')->rows(2)->maxLength(255),
                    ])
                    ->visible(fn (PurchaseAdvance $r) => $r->status === PurchaseAdvance::STATUS_OPEN)
                    ->action(fn (PurchaseAdvance $r, array $data) => static::attempt(
                        fn () => app(PurchaseAdvanceService::class)->receive($r, ((int) ($data['purchase_id'] ?? 0)) ?: null, $data['note'] ?? null),
                        $r->voucher_no . ' closed — goods received')),
                Tables\Actions\Action::make('cancel')->label('Cancel')->icon('heroicon-o-x-circle')->color('danger')
                    ->modalHeading(fn (PurchaseAdvance $r) => 'Cancel ' . $r->voucher_no)->modalWidth('md')
                    ->form(fn (PurchaseAdvance $r) => [
                        Forms\Components\TextInput::make('refunded')->label('Returned by the vendor (₹)')->numeric()->required()->prefix('₹')
                            ->default((float) $r->paid_amount)->minValue(0)->maxValue((float) $r->paid_amount),
                        Forms\Components\Textarea::make('reason')->required()->rows(2)->maxLength(255),
                    ])
                    ->visible(fn (PurchaseAdvance $r) => $r->status === PurchaseAdvance::STATUS_OPEN)
                    ->action(fn (PurchaseAdvance $r, array $data) => static::attempt(
                        fn () => app(PurchaseAdvanceService::class)->cancel($r, (string) $data['reason'], (float) $data['refunded']),
                        $r->voucher_no . ' cancelled')),
                Tables\Actions\Action::make('print')->label('Issue voucher')->icon('heroicon-o-printer')->color('gray')
                    ->url(fn (PurchaseAdvance $r) => route('purchase-advance.pdf', $r))->openUrlInNewTab(),
            ])
            ->bulkActions([]);
    }

    /** Run a service call; a refusal is shown as a message, never an error page. */
    protected static function attempt(\Closure $do, string $done): void
    {
        try {
            $do();
        } catch (HttpException $e) {
            Notification::make()->danger()->title('Not saved')->body($e->getMessage())->persistent()->send();

            return;
        }
        Notification::make()->success()->title($done)->send();
    }

    /** "Item 1 · Receipt 1 …" — private disk, opened through the Head Office only routes. */
    public static function fileLinks(PurchaseAdvance $r): ?HtmlString
    {
        $link = fn (string $url, string $label) => '<a href="' . e($url) . '" target="_blank" class="text-primary-600 underline" style="margin-right:.5rem;white-space:nowrap">' . e($label) . '</a>';
        $links = collect(array_values((array) $r->attachments))->map(fn ($path, $i) => $link(route('purchase-advance.item', [$r->id, $i]), 'Item ' . ($i + 1)))
            ->merge($r->payments->filter(fn ($p) => filled($p->attachment))->values()
                ->map(fn ($p, $i) => $link(route('purchase-advance.receipt', $p->id), 'Receipt ' . ($i + 1))));

        return $links->isEmpty() ? null : new HtmlString($links->implode(' '));
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $E = Infolists\Components\TextEntry::class;

        return $infolist->schema([
            Infolists\Components\Section::make('Voucher')->columns(3)->schema([
                $E::make('voucher_no')->label('Voucher #'),
                $E::make('voucher_date')->label('Date')->date('d M Y'),
                $E::make('status')->badge()->formatStateUsing(fn ($state) => PurchaseAdvance::STATUSES[$state] ?? $state),
                $E::make('vendor.name')->label('Vendor'),
                $E::make('vendor.phone')->label('Vendor phone')->placeholder('—'),
                $E::make('vendor.gst_no')->label('Vendor GSTIN')->placeholder('—'),
                $E::make('item_type')->label('Booking')->formatStateUsing(fn ($state) => PurchaseAdvance::ITEM_TYPES[$state] ?? $state),
                $E::make('job_title')->label('Job work title'),
                $E::make('product')->label('Product')->state(fn (PurchaseAdvance $r) => $r->productLabel())->placeholder('—'),
                $E::make('material')->formatStateUsing(fn ($state) => PurchaseAdvance::MATERIALS[$state] ?? $state),
                $E::make('purity')->placeholder('—'),
                $E::make('rate')->baseMoney(),
                $E::make('quantity')->formatStateUsing(fn ($state, PurchaseAdvance $r) => $r->quantityLabel()),
                $E::make('net_total')->label('Net total')->baseMoney(),
                $E::make('paid_amount')->label('Paid')->baseMoney(),
                $E::make('balance')->state(fn (PurchaseAdvance $r) => '₹' . Money::group($r->balance())),
                $E::make('expected_on')->label('Expected delivery')->date('d M Y')->placeholder('—'),
                $E::make('files')->label('Attachments')->state(fn (PurchaseAdvance $r) => static::fileLinks($r))->html()->placeholder('—'),
                $E::make('notes')->label('Remarks')->placeholder('—')->columnSpanFull(),
            ]),
            Infolists\Components\Section::make('Payments')->schema([
                Infolists\Components\RepeatableEntry::make('payments')->label('')->columns(6)->schema([
                    $E::make('paid_on')->label('Paid on')->date('d M Y'),
                    $E::make('amount')->baseMoney(),
                    $E::make('mode')->label('Paid by')->formatStateUsing(fn ($state) => PurchaseAdvancePayment::MODES[$state] ?? $state),
                    $E::make('given')->label('Material given')->state(fn (PurchaseAdvancePayment $record) => $record->materialLabel())->placeholder('—'),
                    $E::make('reference_no')->label('UTR / cheque number')->placeholder('—')->copyable(),
                    $E::make('attachment')->label('Receipt')->placeholder('—')->formatStateUsing(fn () => 'Open')->color('primary')
                        ->url(fn (PurchaseAdvancePayment $record) => $record->attachment ? route('purchase-advance.receipt', $record->id) : null, true),
                ]),
            ]),
            Infolists\Components\Section::make('Closing')->columns(3)->visible(fn (PurchaseAdvance $r) => $r->status !== PurchaseAdvance::STATUS_OPEN)->schema([
                $E::make('purchase.ref_no')->label('Purchase #')->placeholder('—'),
                $E::make('refunded_amount')->label('Returned by the vendor')->baseMoney()->placeholder('—'),
                $E::make('closed_at')->label('Closed')->dateTime('d M Y H:i'),
                $E::make('closer.name')->label('Closed by')->placeholder('—'),
                $E::make('closing_note')->label('Note / reason')->placeholder('—')->columnSpan(2),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePurchaseAdvances::route('/')];
    }
}
