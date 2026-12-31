<?php

namespace App\Filament\Pages;

use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Services\BranchOrderService;
use App\Support\Translatable;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

/**
 * Trade — Order Form. A distributor builds a cart of catalog products (priced live) and
 * submits a stock order to Head Office (legacy admin/trade/purchaseorderform). HQ approves
 * it in "Order Requests", which adds the items to this branch's stock.
 */
class OrderForm extends Page implements HasForms
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use \App\Filament\Concerns\HiddenFromSupport;

    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationGroup = 'Trade';

    protected static ?string $navigationLabel = 'Order Form';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Order Form — request stock from your supplier';

    protected static string $view = 'filament.pages.order-form';

    /** Legacy ordering window: stock orders may be placed only between these hours, IST. */
    public const ORDER_OPEN_HOUR = 9;   // 9:00 AM

    public const ORDER_CLOSE_HOUR = 21; // 9:00 PM

    public const ORDER_TIMEZONE = 'Asia/Kolkata';

    public ?array $data = [];

    public static function orderingOpen(): bool
    {
        $hour = now()->timezone(self::ORDER_TIMEZONE)->hour;

        return $hour >= self::ORDER_OPEN_HOUR && $hour < self::ORDER_CLOSE_HOUR;
    }

    /**
     * Super admin / the HQ branch order round the clock — the 9–9 window disciplines
     * dealer branches only.
     */
    public static function windowExempt(): bool
    {
        $user = auth()->user();

        return (bool) ($user && ($user->hasRole('super_admin') || $user->branch_id === null
            || (int) $user->branch_id === \App\Services\SalesService::HQ_BRANCH_ID));
    }

    /** The one line kept under the title (user 2026-11-27): the dealers' ordering hours. */
    public function getSubheading(): ?string
    {
        // Head Office may order at any hour, so for it the window is never closed
        return static::windowExempt() || static::orderingOpen()
            ? 'Ordering window 9:00 AM – 9:00 PM · OPEN now'
            : 'Ordering window 9:00 AM – 9:00 PM · CLOSED now';
    }

    public function mount(): void
    {
        $this->form->fill($this->blankState());
    }

    /** Head Office staff (not a dealer login): may pick the branch the order is for (user 2026-11-22). */
    protected static function hqUser(): bool
    {
        $user = auth()->user();

        return (bool) ($user && ! $user->isDistributor() && ! $user->isSupport());
    }

    /** The branch a fresh form starts on: the dealer's own; Head Office's for HQ staff. */
    protected function defaultBranchId(): ?int
    {
        return auth()->user()?->branch_id ?? Branch::min('id');
    }

    protected function blankState(?int $branchId = null): array
    {
        return [
            'branch_id' => $branchId ?? $this->defaultBranchId(),
            'payment_type' => 'cash',
            'lines' => [],
            'attachments' => [],
            'urn_no' => null,
            'urn_amount' => null,
        ];
    }

    /** The URN of the payment is mandatory on the Order Form (not on Head Office's Branch Sales). */
    protected function urnRequired(): bool
    {
        return true;
    }

    protected function paymentOptions(): array
    {
        return ['cash' => 'Cash', 'cheque' => 'Cheque', 'online' => 'Online', 'digi_cash' => 'Digi Cash (wallet)', 'others' => 'Others'];
    }

    /** Every branch, for the Head Office branch picker. */
    protected function branchOptions(bool $withHq = true): array
    {
        return Branch::query()
            ->when(! $withHq, fn ($q) => $q->where('id', '!=', \App\Services\SalesService::HQ_BRANCH_ID))
            ->orderBy('name')->get()
            ->mapWithKeys(fn (Branch $b) => [$b->id => trim($b->name . ($b->city ? ' · ' . $b->city : '')
                . ($b->incharge ? ' · ' . $b->incharge : '') . ($b->is_active ? '' : ' · INACTIVE'))])
            ->all();
    }

    protected function branchLabel(): string
    {
        return 'Branch this order is for';
    }

    protected function branchHelp(): string
    {
        return 'Head Office can place the order on behalf of any branch — the stock is added to that branch on approval.';
    }

    /** Head Office picks the branch; a dealer's form carries its own branch, unseen. */
    protected function branchField(): \Filament\Forms\Components\Field
    {
        if (! static::hqUser()) {
            return Hidden::make('branch_id');
        }

        return Select::make('branch_id')
            ->label($this->branchLabel())
            ->options(fn () => $this->branchOptions())
            ->searchable()->required()->live()
            ->helperText($this->branchHelp());
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make(static::hqUser() ? 'Branch' : 'Supplier')->schema(array_merge(
                    static::hqUser() ? [$this->branchField()] : [],
                    [Placeholder::make('supplier')->label('')
                        ->content(fn (Get $get) => $this->supplierBanner($get('branch_id') ? (int) $get('branch_id') : null))],
                )),
                Section::make('Items')->schema([
                    // Dealer's per-order ceiling, one quiet line (user 2026-11-03: no running total).
                    // … plus the minimum order (user 2026-11-13) — both shown as a hint.
                    Placeholder::make('order_limit_banner')->label('')
                        ->visible(fn () => $this->orderLimitsHint() !== null)
                        ->content(fn () => $this->orderLimitsHint()),
                    Repeater::make('lines')
                        ->label('')
                        ->addActionLabel('Add item')
                        ->columns(12)
                        ->live()
                        ->schema([
                            Select::make('catalog_product_id')
                                ->label('Product')
                                ->options(fn () => $this->productOptions())
                                ->searchable()
                                ->required()
                                ->live()
                                // Piece-count model (board 2026-08-09, same as Sales billing):
                                // picking a product presets Qty 1 × its per-piece grams.
                                ->afterStateUpdated(function ($state, Set $set) {
                                    $cp = $state ? CatalogProduct::find($state) : null;
                                    if (! $cp) {
                                        return;
                                    }
                                    if ($cp->material === 'cash' || (float) $cp->default_weight <= 0) {
                                        $set('unit_weight', null);
                                        $set('qty', null);
                                        $set('weight', null);

                                        return;
                                    }
                                    $set('unit_weight', $cp->default_weight);
                                    $set('qty', 1);
                                    $set('weight', $cp->default_weight);
                                })
                                ->columnSpan(5),
                            TextInput::make('qty')
                                ->label('Qty (pcs)')
                                ->numeric()->integer()->minValue(1)->step(1)->default(1)
                                ->live(onBlur: true)
                                ->hidden(fn (Get $get) => (float) $get('unit_weight') <= 0)
                                ->afterStateUpdated(function ($state, Set $set, Get $get) {
                                    // snap to whole pieces (rules only fire on submit)
                                    $pcs = max(1, (int) $state);
                                    $set('qty', $pcs);
                                    $unit = (float) $get('unit_weight');
                                    if ($unit > 0) {
                                        $set('weight', round($pcs * $unit, 4));
                                    }
                                })
                                ->columnSpan(1),
                            TextInput::make('weight')
                                ->label(fn (Get $get) => (float) $get('unit_weight') > 0 ? 'Weight (g)' : 'Weight (g) / Cash ₹')
                                ->numeric()
                                ->minValue(0.0001)
                                ->maxValue(BranchOrderService::MAX_LINE_QTY)
                                ->required()
                                ->live(onBlur: true)
                                // derived from Qty × per-piece grams; typed only for cash/unweighted items
                                ->readOnly(fn (Get $get) => (float) $get('unit_weight') > 0)
                                ->columnSpan(3),
                            TextInput::make('unit_weight')->hidden(),
                            Placeholder::make('line_total')
                                ->label('Line total')
                                ->content(fn (Get $get) => new HtmlString(
                                    '<span class="font-semibold">₹' .
                                    \App\Support\Money::group($this->lineTotal($get('catalog_product_id'), (float) $get('weight'))) .
                                    '</span>'
                                ))
                                ->columnSpan(3),
                        ]),
                ]),
                Section::make('Payment & summary')->columns(2)->schema(array_merge([
                    Select::make('payment_type')
                        ->options(fn () => $this->paymentOptions())
                        ->default('cash')->required()
                        ->live()   // the URN field below is not asked for a Digi Cash (wallet) payment
                        ->helperText(fn (Get $get) => array_key_exists('digi_cash', $this->paymentOptions())
                            ? 'Digi cash available: ₹' . \App\Support\Money::group((float) (Branch::find($get('branch_id'))?->digi_cash_balance ?? 0))
                            : null),
                    Textarea::make('payment_remarks')->label('Payment remarks')->rows(2),
                    Placeholder::make('summary')
                        ->label('')
                        ->content(fn (Get $get) => $this->summary($get('lines') ?? []))
                        ->columnSpanFull(),
                ], static::hqUser() ? [] : [$this->branchField()])),
                // User 2027-01-01: the bank account the order is paid into (new account name
                // LORDICL GLOBAL GOLD PRIVATE LIMITED) — not on Head Office's own Branch Sales.
                Section::make('Bank details')
                    ->icon('heroicon-o-building-library')
                    ->visible(fn () => $this->urnRequired())
                    ->schema([
                        Placeholder::make('company_bank')->hiddenLabel()
                            ->content(fn (Get $get) => \App\Support\CompanyBank::block(
                                Branch::find((int) ($get('branch_id') ?: auth()->user()?->branch_id))?->orderSupplier())),
                    ]),
                // Payment proof (board phase-1, 2026-08-21; reworked 2026-08-26 item 2.2):
                // its own section with image previews. Files go to the PRIVATE disk and
                // are streamed through an auth-guarded route, so they open for HQ / the
                // supplier on any host — no dependence on the public/storage symlink.
                Section::make('Payment proof')
                    ->visible(fn () => $this->urnRequired())   // not on Head Office's own Branch Sales
                    ->icon('heroicon-o-paper-clip')
                    ->description('Attach the transaction receipt, screenshot or bank slip for this payment — your supplier checks it on the approval screen. Up to 5 files (JPG, PNG, WebP or PDF), 8 MB each.')
                    ->schema([
                        FileUpload::make('attachments')
                            ->hiddenLabel()
                            ->multiple()->maxFiles(5)->maxSize(8192)->appendFiles()
                            ->disk('local')->directory('order-receipts')->visibility('private')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                            ->previewable()
                            ->panelLayout('grid')->imagePreviewHeight('120')
                            ->uploadingMessage('Uploading receipt…')
                            ->storeFileNamesIn('attachment_names')
                            ->columnSpanFull(),
                    ]),
                // User 2026-11-11: the payment's URN is mandatory and can pay for ONE order
                // only — the same number cannot be requested again.
                Section::make('URN number')
                    ->icon('heroicon-o-hashtag')
                    ->description('The URN / UTR / transaction reference number printed on the payment proof above, and the amount paid on it. If your order limit made you split one payment over two orders, enter the SAME URN and the SAME amount on each — together they cannot exceed the amount paid. A URN can never be used by another branch.')
                    ->columns(2)
                    ->visible(fn (Get $get) => $this->urnRequired() && $get('payment_type') !== 'digi_cash')
                    ->schema([
                        TextInput::make('urn_no')
                            ->label('URN number')
                            ->required(fn () => $this->urnRequired())
                            ->minLength(4)->maxLength(60)
                            ->regex('/^[A-Za-z0-9][A-Za-z0-9\\- ]*$/')
                            ->validationMessages(['regex' => 'Use only letters and numbers.'])
                            ->dehydrateStateUsing(fn ($state) => BranchOrderService::normalizeUrn($state))
                            ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                $paid = is_numeric($get('urn_amount')) ? round((float) $get('urn_amount'), 2) : null;
                                if ($why = BranchOrderService::urnProblem($value, (int) $get('branch_id'), $paid)) {
                                    $fail($why);
                                }
                            }),
                        TextInput::make('urn_amount')
                            ->label('Amount paid on this URN (₹)')
                            ->numeric()->minValue(1)->prefix('₹')
                            ->required(fn (Get $get) => $this->urnRequired() || filled($get('urn_no')))
                            ->helperText('The full amount of that bank transaction — not just this order\'s share.'),
                    ]),
            ])
            ->statePath('data');
    }

    /**
     * The distributor's order limits as one hint line: "Minimum order ₹15,000 · Maximum order
     * (per order) ₹5,00,000". Null for admin / HQ staff, who have neither.
     */
    protected function orderLimitsHint(): ?HtmlString
    {
        $user = auth()->user();
        if (! $user || ! $user->isDistributor()) {
            return null;
        }
        $parts = [];
        if (($min = BranchOrderService::orderMinimumFor($user)) > 0) {
            $parts[] = e(__('Minimum order')) . ' <b>₹' . \App\Support\Money::group($min) . '</b>';
        }
        if (($max = (float) $user->orderLimit()) > 0) {
            $parts[] = e(__('Maximum order (per order)')) . ' <b>₹' . \App\Support\Money::group($max) . '</b>';
        }

        return $parts
            ? new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">' . implode(' &nbsp;·&nbsp; ', $parts)
                . ' <span class="text-xs">(' . e(__('order value including GST')) . ')</span></span>')
            : null;
    }

    /** Shows the branch this order will be placed with (its source), with a link to change it. */
    protected function supplierBanner(?int $branchId = null): HtmlString
    {
        if (static::hqUser()) {
            $branch = $branchId ? Branch::find($branchId) : null;
            $source = $branch?->orderSupplier();

            return new HtmlString('<div class="text-sm">' . ($branch
                ? 'Stock for <span class="font-semibold">' . e($branch->name) . '</span> — supplied by <span class="font-semibold">'
                    . e($source?->name ?? 'Head Office') . '</span>.'
                : 'Select the branch that receives the stock.') . '</div>');
        }
        $branch = auth()->user()?->branch;
        $source = $branch?->orderSupplier();   // only a supplier the board matrix allows
        $name = $source?->name ?? 'Head Office';

        $html = '<div class="text-sm">Your stock orders go to <span class="font-semibold">' . e($name) . '</span>.'
            . ($source ? ' <span class="text-gray-500">Cash-stock orders always go to Head Office.</span>' : '');
        if (auth()->user()?->isDistributor()) {
            $html .= ' <span class="text-gray-500"><a class="text-primary-600 underline" href="' . e(\App\Filament\Resources\BranchSourceChangeRequestResource::getUrl('index')) . '">' . e(__('Change supplier')) . '</a></span>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    protected function productOptions(): array
    {
        $locale = Translatable::defaultLocale();

        return CatalogProduct::where('is_active', true)
            ->where('is_custom_order', false)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (CatalogProduct $p) => [
                $p->id => $p->code . ' — ' . Translatable::pick($p->name, $locale) . ' (' . strtoupper($p->material) . ')'
                    . ((float) $p->default_weight > 0
                        ? ' · ' . rtrim(rtrim(number_format((float) $p->default_weight, 4), '0'), '.') . ' g/pc'
                        : ''),
            ])
            ->all();
    }

    protected function lineTotal($cpId, float $weight): float
    {
        if (! $cpId || $weight <= 0) {
            return 0.0;
        }
        $cp = CatalogProduct::find($cpId);
        if (! $cp) {
            return 0.0;
        }

        return app(BranchOrderService::class)
            ->priceLine($cp, $weight, LiveRate::latestFor('IN'))['line_total'];
    }

    protected function summary(array $lines): HtmlString
    {
        $svc = app(BranchOrderService::class);
        $rate = LiveRate::latestFor('IN');
        $cross = 0.0;
        $gst = 0.0;
        $count = 0;
        foreach ($lines as $l) {
            if (empty($l['catalog_product_id']) || (float) ($l['weight'] ?? 0) <= 0) {
                continue;
            }
            $cp = CatalogProduct::find($l['catalog_product_id']);
            if (! $cp) {
                continue;
            }
            $p = $svc->priceLine($cp, (float) $l['weight'], $rate);
            $cross += $p['subtotal'];
            $gst += $p['gst'];
            $count++;
        }
        $grand = $cross + $gst;
        $rows = [
            ['Items', (string) $count],
            ['Cross total', \App\Support\Money::inr($cross)],
            ['GST', \App\Support\Money::inr($gst)],
            ['Grand total', \App\Support\Money::inr($grand)],
        ];

        // Approximate equivalent in the viewer's currency (the order itself is in INR).
        $fxCode = \App\Support\Money::current();
        if (strtoupper($fxCode) !== strtoupper(\App\Support\Money::base()?->code ?? 'INR') && $grand > 0) {
            $sym = \App\Support\Money::currency($fxCode)?->symbol ?? '';
            $rows[] = ['Approx. (' . strtoupper($fxCode) . ')', $sym . ' ' . \App\Support\Money::group(\App\Support\Money::convert($grand, $fxCode), 2, strtoupper($fxCode))];
        }

        // The distributor's per-order ceiling (user 2026-11-03: each order on its own).
        $user = auth()->user();
        if ($user && $user->isDistributor()) {
            if (($min = BranchOrderService::orderMinimumFor($user)) > 0) {
                $rows[] = ['Minimum order', \App\Support\Money::inr($min)];
            }
            $limit = $user->orderLimit();
            if ($limit > 0) {
                $rows[] = ['Maximum order (per order)', \App\Support\Money::inr($limit)];
            }
        }
        $html = '<div class="grid grid-cols-4 gap-2 text-sm">';
        foreach ($rows as [$k, $v]) {
            $html .= '<div><div class="text-gray-500">' . e($k) . '</div><div class="font-semibold text-base">' . e($v) . '</div></div>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    public function save(): void
    {
        if (! static::orderingOpen() && ! static::windowExempt()) {
            Notification::make()
                ->warning()
                ->title('Ordering window closed')
                ->body('Stock orders can be placed only between 9:00 AM and 9:00 PM.')
                ->send();

            return;
        }

        $data = $this->form->getState();
        // a dealer orders for its own branch only — whatever the form state says
        if (! static::hqUser()) {
            $data['branch_id'] = auth()->user()?->branch_id ?? $data['branch_id'];
        }

        try {
            $request = app(BranchOrderService::class)->submit([
                'branch_id' => $data['branch_id'],
                'requested_by' => auth()->id(),
                'payment_type' => $data['payment_type'] ?? 'cash',
                'payment_remarks' => $data['payment_remarks'] ?? null,
                'urn_no' => $data['urn_no'] ?? null,
                'urn_amount' => $data['urn_amount'] ?? null,
                'urn_required' => true,
                'lines' => $data['lines'] ?? [],
                'attachments' => $data['attachments'] ?? [],
                'attachment_names' => $data['attachment_names'] ?? [],
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Business-rule rejections (order limit, digi-cash balance, …) arrive as
            // abort(422) — show them on the form, not as a Livewire error screen.
            Notification::make()->danger()
                ->title('Order not submitted')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            return;
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()
                ->title('Order not submitted')
                ->body('Something went wrong while submitting — nothing was saved. Please try again.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Order submitted')
            ->body($request->request_no . ' sent to Head Office for approval (₹' . \App\Support\Money::group((float) $request->grand_total) . ').')
            ->send();

        $this->form->fill($this->blankState((int) $data['branch_id']));
    }
}
