<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ExpoDesk;
use App\Filament\Concerns\HqOnly;
use App\Filament\Concerns\TranslatesNavigation;
use App\Models\Branch;
use App\Models\Expo;
use App\Models\ExpoEntryItem as Item;
use App\Models\ExpoSale;
use App\Services\ExpoCheckoutService;
use App\Services\ExpoPassService;
use App\Services\ExpoService;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

/** The jewellery counter of an expo: scan the pass, tick what is spent, collect the balance (Head Office). */
class ExpoCheckout extends Page implements HasForms, HasTable
{
    use ExpoDesk, HqOnly, InteractsWithForms, InteractsWithTable;
    use TranslatesNavigation;

    protected static ?string $slug = 'expo-checkout';

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationGroup = 'Expo';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Checkout';

    protected static ?string $title = 'Expo Checkout';

    protected static string $view = 'filament.pages.expo-checkout';

    public ?array $data = [];

    public function mount(): void
    {
        $this->start($this->currentExpoId());
    }

    /** One reading of the buyer's cart a request: rows of a cart not approved yet are priced afresh each time. */
    protected array $carts = [];

    /**
     * $branchId (user 2026-12-27): a joint bill — the rows of several distributors of that branch pay it,
     * nothing is ticked to begin with. Null = the ordinary checkout of one distributor.
     */
    protected function start(?int $expoId, ?int $memberId = null, ?int $branchId = null): void
    {
        $this->carts = [];
        $this->data = ['mode' => $branchId ? 'branch' : 'member', 'branch_id' => $branchId];   // cart() reads the mode
        $this->form->fill(['expo_id' => $expoId, 'mode' => $branchId ? 'branch' : 'member', 'branch_id' => $branchId, 'member_id' => $memberId,
            'item_ids' => $branchId ? [] : $this->items($expoId, $memberId)->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'lines' => [['metal' => 'gold', 'rate' => app(ExpoCheckoutService::class)->rate('gold') ?: null]], 'otp_code' => null, 'codes' => [], 'payments' => [['mode' => 'cash']]]);
    }

    protected function expo(): ?Expo
    {
        return Expo::find((int) ($this->data['expo_id'] ?? 0));
    }

    /** A joint bill of a branch is being made. */
    public function pooled(): bool
    {
        return ($this->data['mode'] ?? 'member') === 'branch';
    }

    /**
     * The rows offered under "Pays with": the buyer's own — on a joint bill, every row of the branch's cart.
     *
     * @return array{0: Collection, 1: array<int, string>}  usable rows · rows that cannot be used, with the reason
     */
    protected function cart(?int $expoId, ?int $memberId): array
    {
        if ($this->pooled()) {
            $branchId = (int) ($this->data['branch_id'] ?? 0);

            return $this->carts[$expoId . ':b' . $branchId] ??= $expoId && $branchId && ($expo = Expo::find($expoId))
                ? app(ExpoCheckoutService::class)->branchCart($expo, $branchId, false) : [collect(), []];
        }

        return $this->carts[$expoId . ':' . $memberId] ??= $expoId && $memberId && ($expo = Expo::find($expoId))
            ? app(ExpoCheckoutService::class)->cart($expo, $memberId) : [collect(), []];
    }

    /** The ticked rows. */
    protected function ticked(): Collection
    {
        $d = $this->data ?? [];

        return $this->items((int) ($d['expo_id'] ?? 0), (int) ($d['member_id'] ?? 0))->whereIn('id', array_map('intval', (array) ($d['item_ids'] ?? [])));
    }

    /** Joint bill: who must give a code — the owner of every ticked row, and the buyer when the buyer's wallet pays. @return Collection<int, \App\Models\Member> */
    public function signers(): Collection
    {
        if (! $this->pooled() || blank($this->data['member_id'] ?? null)) {
            return collect();
        }
        $wallet = $this->totals()['balance'] > 0 ? (float) collect($this->data['payments'] ?? [])->where('mode', ExpoSale::WALLET)->sum(fn ($p) => (float) ($p['amount'] ?? 0)) : 0.0;
        $ids = app(ExpoCheckoutService::class)->signers($this->ticked(), (int) $this->data['member_id'], $wallet);

        return \App\Models\Member::whereIn('id', $ids)->orderBy('name')->get();
    }

    /** One code box per owner, each with its own "Send again". */
    protected function codeFields(): array
    {
        $rows = $this->ticked()->groupBy('member_id');

        return $this->signers()->map(fn (\App\Models\Member $m) => Forms\Components\TextInput::make('codes.m' . $m->id)
            ->label($m->name . ' (' . $m->member_code . ')')->numeric()->length(6)->autocomplete(false)->required()
            ->helperText(collect($rows[$m->id] ?? [])->map(fn (Item $i) => Item::TYPES[$i->type] . ($i->reference ? ' ' . $i->reference : '') . ' ₹' . Money::group((float) $i->amount))->implode(' · ') ?: 'Cash wallet')
            ->suffixAction(Forms\Components\Actions\Action::make('again' . $m->id)->label('Send again')->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->sendCode($m->id))))->all();
    }

    /** The counter at a glance. */
    public function dashboard(): array
    {
        return ($expo = $this->expo()) ? app(ExpoCheckoutService::class)->dashboard($expo) : [];
    }

    protected function items(?int $expoId, ?int $memberId): Collection
    {
        return $this->cart($expoId, $memberId)[0];
    }

    /** MC / WC % follow the weight (Charge Brackets); Head Office may change them after that. */
    protected function setCharges(Get $get, Set $set): void
    {
        $c = app(ExpoCheckoutService::class)->charges((string) $get('metal'), (float) $get('net_weight'));
        $set('making_pct', $c['making_pct']);
        $set('wastage_pct', $c['wastage_pct']);
    }

    /** A pass scanned: its holder is the buyer. */
    public function scan(string $code): void
    {
        $this->attempt(function () use ($code) {
            abort_unless($expo = $this->expo(), 422, 'Pick the expo first.');
            $this->start($expo->id, (int) app(ExpoPassService::class)->find($expo, $code)->member_id);
        });
    }

    public function form(Form $form): Form
    {
        $service = app(ExpoCheckoutService::class);

        return $form->statePath('data')->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\Select::make('expo_id')->label('Expo')->options(fn () => $this->expoOptions())->required()->live()
                    ->afterStateUpdated(fn ($state) => $this->start((int) $state ?: null)),
                // user 2026-12-27: small QRs of several customers of one branch are billed at once
                Forms\Components\ToggleButtons::make('mode')->label('Bill for')->inline()->live()->default('member')
                    ->options(['member' => 'One distributor', 'branch' => 'Branch — several distributors'])
                    ->afterStateUpdated(function (Get $get, Set $set) {
                        $this->carts = [];
                        $set('branch_id', null);
                        $set('member_id', null);
                        $set('item_ids', []);
                        $set('codes', []);
                    }),
                Forms\Components\Select::make('branch_id')->label('Branch')->required()->live()->searchable()->visible(fn () => $this->pooled())
                    ->options(fn (Get $get) => ($e = Expo::find((int) $get('expo_id'))) ? $service->branches($e) : [])
                    ->afterStateUpdated(function (Set $set) {
                        $set('member_id', null);
                        $set('item_ids', []);
                        $set('codes', []);
                    }),
                Forms\Components\Select::make('member_id')->label(fn () => $this->pooled() ? 'Bill made out to (distributor)' : 'Buyer (distributor)')->required()->live()->searchable()
                    ->options(fn (Get $get) => ! ($e = Expo::find((int) $get('expo_id'))) ? []
                        : ($this->pooled() ? $service->branchBuyers($e, (int) $get('branch_id') ?: null) : $service->buyers($e)))
                    ->afterStateUpdated(fn ($state, Get $get, Set $set) => $this->pooled() ? null : $set('item_ids',
                        $this->items((int) $get('expo_id'), (int) $state)->pluck('id')->map(fn ($id) => (string) $id)->all())),
            ]),
            Forms\Components\Section::make('Pays with')->visible(fn (Get $get) => filled($get($this->pooled() ? 'branch_id' : 'member_id')))->schema([
                Forms\Components\CheckboxList::make('item_ids')->hiddenLabel()->live(debounce: 500)
                    ->searchable(fn () => $this->pooled())
                    // Select all / none on the server: the browser's own bulk toggle ticked only one row of a live list (user 2026-12-27)
                    ->hintActions([
                        Forms\Components\Actions\Action::make('tickAll')->label('Select all')->icon('heroicon-m-check-circle')->visible(fn () => $this->pooled())
                            ->action(fn (Get $get, Set $set) => $set('item_ids', $this->items((int) $get('expo_id'), (int) $get('member_id'))->pluck('id')->map(fn ($id) => (string) $id)->all())),
                        Forms\Components\Actions\Action::make('tickNone')->label('Clear')->icon('heroicon-m-x-circle')->color('gray')->visible(fn () => $this->pooled())
                            ->action(fn (Set $set) => $set('item_ids', [])),
                    ])
                    ->options(fn (Get $get) => $this->items((int) $get('expo_id'), (int) $get('member_id'))->mapWithKeys(fn (Item $i) => [$i->id => Item::TYPES[$i->type]
                        . ($i->reference ? ' ' . $i->reference : ($i->metal ? ' ' . ucfirst($i->metal) : '')) . ' — ₹' . Money::group((float) $i->amount)
                        // another ID of the same phone number (user 2026-12-26) — on a joint bill, always the owner
                        . (! $this->pooled() && (int) $i->member_id === (int) $get('member_id') ? '' : ' — ' . $i->member?->name . ' (' . $i->member?->member_code . ')')])->all())
                    ->descriptions(fn (Get $get) => $this->items((int) $get('expo_id'), (int) $get('member_id'))->mapWithKeys(fn (Item $i) => [$i->id => implode(' · ', array_filter([
                        $i->description ? 'Wants: ' . $i->description : null, $i->coins_held !== null ? 'Coins held: ' . $i->coins_held : null,
                        collect($i->lines)->map(fn ($l) => (empty($l['pieces']) ? '' : ExpoService::grams((float) $l['pieces']) . ' × ') . $l['name'])->implode(', '),
                        ExpoService::weight((float) $i->gold_grams, (float) $i->silver_grams), $i->entry->branch?->name,
                        $i->entry->status === \App\Models\ExpoEntry::APPROVED ? null : 'Application: ' . (\App\Models\ExpoEntry::STATUSES[$i->entry->status] ?? $i->entry->status)]))])->all())
                    ->visible(fn (Get $get) => $this->items((int) $get('expo_id'), (int) $get('member_id'))->isNotEmpty()),
                Forms\Components\Placeholder::make('refused')->label('Cannot be used')
                    ->content(fn (Get $get) => new \Illuminate\Support\HtmlString(implode('<br>', array_map('e', $this->cart((int) $get('expo_id'), (int) $get('member_id'))[1]))))
                    ->visible(fn (Get $get) => $this->cart((int) $get('expo_id'), (int) $get('member_id'))[1] !== []),
                Forms\Components\Placeholder::make('nothing')->hiddenLabel()
                    ->content(fn () => $this->pooled() ? 'The cart of this branch holds nothing that can be used.' : 'Nothing is frozen for this distributor — the full amount is collected.')
                    ->visible(fn (Get $get) => $this->items((int) $get('expo_id'), (int) $get('member_id'))->isEmpty()),
            ]),
            Forms\Components\Section::make('Jewellery selected')->visible(fn (Get $get) => filled($get('member_id')))->schema([
                Forms\Components\Repeater::make('lines')->hiddenLabel()->minItems(1)->reorderable(false)->addActionLabel('Add jewellery')
                    ->columns(['default' => 2, 'md' => 12])->live()
                    ->schema([
                        Forms\Components\Select::make('store')->options(fn () => collect($this->expo()?->stores)->mapWithKeys(fn ($s) => [$s => $s])->all())
                            ->visible(fn () => ! empty($this->expo()?->stores))->columnSpan(['default' => 2, 'md' => 4]),
                        Forms\Components\TextInput::make('description')->label('Item')->required()->maxLength(200)
                            ->columnSpan(fn () => empty($this->expo()?->stores) ? 'full' : 8),
                        Forms\Components\Select::make('metal')->options(ExpoCheckoutService::METALS)->required()->default('gold')->selectablePlaceholder(false)->live()->columnSpan(['md' => 2])
                            ->afterStateUpdated(function ($state, Get $get, Set $set) use ($service) {
                                $set('rate', $service->rate((string) $state) ?: null);
                                $this->setCharges($get, $set);
                            }),
                        Forms\Components\TextInput::make('net_weight')->label('Net weight (g)')->numeric()->minValue(0.001)->required()->live(onBlur: true)->columnSpan(['md' => 2])
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->setCharges($get, $set)),
                        Forms\Components\TextInput::make('rate')->label('Rate per gram (₹)')->numeric()->minValue(0.01)->required()->live(onBlur: true)->columnSpan(['md' => 2])
                            ->default(fn () => $service->rate('gold') ?: null),
                        Forms\Components\TextInput::make('making_pct')->label('MC %')->numeric()->minValue(0)->maxValue(100)->required()->live(onBlur: true),
                        Forms\Components\TextInput::make('wastage_pct')->label('WC %')->numeric()->minValue(0)->maxValue(100)->required()->live(onBlur: true),
                        Forms\Components\Placeholder::make('line')->label('Line total')->columnSpan(['default' => 2, 'md' => 4])
                            ->content(function (Get $get) {
                                $p = ExpoCheckoutService::price(['net_weight' => $get('net_weight'), 'rate' => $get('rate'), 'making_pct' => $get('making_pct'), 'wastage_pct' => $get('wastage_pct')]);
                                $m = fn (string $k) => '₹' . Money::group($p[$k]);

                                return new \Illuminate\Support\HtmlString('<div style="font-size:1.15rem;font-weight:700">' . $m('amount') . '</div><div class="text-xs text-gray-500">'
                                    . $m('value') . ' + MC ' . $m('making') . ' + WC ' . $m('wastage') . ' + GST ' . $m('gst') . '</div>');
                            }),
                    ]),
            ]),
            Forms\Components\Section::make('Payment')->visible(fn (Get $get) => filled($get('member_id')))->schema([
                Forms\Components\View::make('filament.expo.checkout-summary'),
                Forms\Components\Repeater::make('payments')->label('Balance collected')->visible(fn () => $this->totals()['balance'] > 0)
                    ->reorderable(false)->addActionLabel('Add payment')->columns(3)->live()
                    ->schema([
                        // the buyer's cash wallet pays all of the balance or a part of it, as on a bill (user 2026-12-24)
                        // … and so does the cash stock of the buyer's branch, under the branch's name (board 2026-12-25)
                        Forms\Components\Select::make('mode')->options(fn () => $this->modes())->required()->default('cash')->selectablePlaceholder(false)->live()
                            ->afterStateUpdated(function ($state, Get $get, Set $set) {
                                if (in_array($state, [ExpoSale::WALLET, ExpoSale::STOCK], true) && blank($get('amount'))) {
                                    $t = $this->totals();
                                    $set('amount', min($state === ExpoSale::WALLET ? $this->walletHeld() : $this->stockHeld(), max(0, round($t['balance'] - $t['collected'], 2))) ?: null);
                                }
                            })
                            ->helperText(fn (Get $get) => match ($get('mode')) {
                                ExpoSale::WALLET => 'Cash wallet holds ₹' . Money::group($this->walletHeld()),
                                ExpoSale::STOCK => $this->payerBranch()?->name . ' cash stock holds ₹' . Money::group($this->stockHeld()),
                                default => null,
                            }),
                        Forms\Components\TextInput::make('amount')->label('Amount (₹)')->numeric()->minValue(0.01)->required()->live(onBlur: true)
                            ->placeholder(fn () => (string) (float) max(0, round($this->totals()['balance'] - $this->totals()['collected'], 2))),
                        Forms\Components\TextInput::make('reference')->label('Payment reference')->maxLength(100),
                    ]),
                Forms\Components\TextInput::make('otp_code')->label('Distributor\'s code')->required()->numeric()->length(6)->autocomplete(false)
                    ->placeholder('Code from the distributor\'s app')->maxWidth('md')->visible(fn () => ! $this->pooled())
                    ->suffixAction(Forms\Components\Actions\Action::make('sendCode')->label('Send code')->icon('heroicon-o-paper-airplane')->button()
                        ->action(fn () => $this->sendCode())),
                // a joint bill: every owner of a ticked row agrees with their own code (user 2026-12-27)
                Forms\Components\Fieldset::make('Codes of the distributors')->visible(fn () => $this->pooled() && $this->signers()->isNotEmpty())->columns(['default' => 1, 'md' => 3])
                    ->schema(fn () => array_merge($this->codeFields(), [
                        Forms\Components\Actions::make([Forms\Components\Actions\Action::make('sendCodes')
                            ->label(fn () => 'Send codes to ' . $this->signers()->count() . ' distributor(s)')->icon('heroicon-o-paper-airplane')->button()
                            ->action(fn () => $this->sendCode())])->columnSpanFull(),
                    ])),
            ]),
        ]);
    }

    /** @return array{total: float, credit: float, balance: float, collected: float, cash: float, digi: float, spot: float, idle: ?Item, ...} */
    public function totals(): array
    {
        $d = $this->data ?? [];
        $items = $this->ticked();
        $cart = collect($d['lines'] ?? [])->map(fn ($l) => ExpoCheckoutService::price((array) $l));
        $s = app(ExpoCheckoutService::class)->settle((float) $cart->sum('amount'), $items);
        $left = fn (string $to) => round((float) $items->filter(fn (Item $i) => (in_array($i->type, [Item::DIGI_WALLET, Item::SPOT_BOOKER], true) ? $i->type : Item::CASH_WALLET) === $to)->sum(fn (Item $i) => $s['left'][$i->id]), 2);

        return $s + ['value' => (float) $cart->sum('value'), 'charges' => (float) $cart->sum('making') + (float) $cart->sum('wastage'), 'gst' => (float) $cart->sum('gst'),
            'available' => round((float) $items->sum('amount'), 2), 'cash' => $left(Item::CASH_WALLET), 'digi' => $left(Item::DIGI_WALLET), 'spot' => $left(Item::SPOT_BOOKER),
            'collected' => $s['balance'] > 0 ? round((float) collect($d['payments'] ?? [])->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2) : 0.0];
    }

    /** What the buyer's cash wallet holds now. */
    public function walletHeld(): float
    {
        return app(ExpoService::class)->balance((int) ($this->data['member_id'] ?? 0) ?: null, Item::CASH_WALLET);
    }

    /** The branch the buyer came with — its cash stock may pay the balance. */
    public function payerBranch(): ?Branch
    {
        $expo = $this->expo();
        if ($this->pooled()) {   // a joint bill: the branch picked
            return Branch::find((int) ($this->data['branch_id'] ?? 0));
        }

        return $expo ? app(ExpoCheckoutService::class)->branchOf($expo, (int) ($this->data['member_id'] ?? 0) ?: null) : null;
    }

    /** What the service reads: on a joint bill the codes by distributor id. */
    protected function payload(array $data): array
    {
        $data['codes'] = collect($data['codes'] ?? [])->mapWithKeys(fn ($code, $key) => [(int) ltrim((string) $key, 'm') => $code])->all();
        if (! $this->pooled()) {
            $data['mode'] = 'member';
            $data['branch_id'] = null;
        }

        return $data;
    }

    public function stockHeld(): float
    {
        return ($b = $this->payerBranch()) ? app(ExpoService::class)->cashStock((int) $b->id) : 0.0;
    }

    /** How the balance may be paid: the cash stock carries the branch's name, and is left out when the buyer came with no branch. */
    protected function modes(): array
    {
        $modes = ExpoSale::MODES;
        if ($branch = $this->payerBranch()) {
            $modes[ExpoSale::STOCK] = $branch->name . ' cash stock';
        } else {
            unset($modes[ExpoSale::STOCK]);
        }

        return $modes;
    }

    /** $only: a joint bill's code sent again to one distributor. */
    public function sendCode(?int $only = null): void
    {
        if ($this->pooled()) {
            $sent = $this->attempt(fn () => app(ExpoCheckoutService::class)->sendCodes(Expo::findOrFail((int) ($this->data['expo_id'] ?? 0)), $this->payload($this->data), null, $only));
            if ($sent !== null) {
                $missed = \App\Models\Member::whereIn('id', array_keys(array_filter($sent, fn ($how) => $how === 'inbox')))->get()->map(fn ($m) => $m->name . ' (' . $m->member_code . ')');
                $missed->isEmpty()
                    ? Notification::make()->success()->title(count($sent) . ' code(s) sent — app and WhatsApp')->send()
                    : Notification::make()->warning()->title(count($sent) . ' code(s) sent — not reached: ' . $missed->implode(', '))
                        ->body('The app is on no phone and WhatsApp did not go through. The code waits in the app inbox.')->persistent()->send();
            }

            return;
        }
        $sent = $this->attempt(fn () => app(ExpoCheckoutService::class)->sendCode(Expo::findOrFail((int) ($this->data['expo_id'] ?? 0)), $this->data));
        match ($sent) {
            null => null,
            'both' => Notification::make()->success()->title('Code sent to the distributor\'s app and by WhatsApp')->send(),
            'app' => Notification::make()->success()->title('Code sent to the distributor\'s app')->body('WhatsApp did not go through.')->send(),
            'whatsapp' => Notification::make()->success()->title('Code sent by WhatsApp to the distributor\'s registered number')->send(),
            default => Notification::make()->warning()->title('The code could not be sent — it is in the app inbox')->body('The app is on no phone and WhatsApp did not go through. Check the distributor\'s registered number.')->persistent()->send(),
        };
    }

    public function completeAction(): Action
    {
        return Action::make('complete')->label('Complete checkout')->icon('heroicon-o-check-circle')->size('lg')->requiresConfirmation()
            ->modalDescription(function () {
                $t = $this->totals();

                return 'Jewellery ₹' . Money::group($t['total']) . ' — ₹' . Money::group($t['credit']) . ' by invoice / QR / wallet / Spot Booker, ₹' . Money::group($t['balance']) . ' collected now.';
            })
            ->action(function () {
                $branchId = $this->pooled() ? (int) ($this->data['branch_id'] ?? 0) : null;
                $data = $this->payload($this->form->getState());
                if ($this->totals()['balance'] <= 0) {
                    $data['payments'] = [];
                }
                $sale = $this->attempt(fn () => app(ExpoCheckoutService::class)->checkout(Expo::findOrFail($data['expo_id']), $data));
                if ($sale && $branchId) {   // the next joint bill of the same branch
                    Notification::make()->success()->title($sale->sale_no . ' — ' . $sale->member?->name . ' — ₹' . Money::group((float) $sale->total))->persistent()
                        ->actions([\Filament\Notifications\Actions\Action::make('invoice')->label('Tax invoice')->button()->url(route('redemption.pdf', $sale->invoice), shouldOpenInNewTab: true),
                            \Filament\Notifications\Actions\Action::make('receipt')->label('Receipt')->button()->url(route('expo.sale', $sale), shouldOpenInNewTab: true)])->send();
                    $this->start((int) $data['expo_id'], null, $branchId);

                    return;
                }
                if ($sale) {
                    Notification::make()->success()->title($sale->sale_no . ' — ' . $sale->member?->name . ' — ₹' . Money::group((float) $sale->total))->persistent()
                        ->actions([\Filament\Notifications\Actions\Action::make('invoice')->label('Tax invoice')->button()->url(route('redemption.pdf', $sale->invoice), shouldOpenInNewTab: true),
                            \Filament\Notifications\Actions\Action::make('receipt')->label('Receipt')->button()->url(route('expo.sale', $sale), shouldOpenInNewTab: true)])->send();
                    $this->start((int) $data['expo_id']);
                }
            });
    }

    /** What the distributor does not want to spend goes back: QR and bill usable again, money in the wallet. */
    public function releaseAction(): Action
    {
        return Action::make('release')->label('Release ticked')->icon('heroicon-o-lock-open')->color('gray')->requiresConfirmation()
            ->visible(fn () => ! auth()->user()?->isExpoUser())   // Head Office decides what goes back
            ->modalDescription('The ticked invoices and QRs can be used again, wallet money goes back to the wallet and a Spot Booker\'s money to the branch cash stock. They can no longer be spent at this expo.')
            ->action(function () {
                $service = app(ExpoService::class);
                $n = $this->attempt(fn () => \Illuminate\Support\Facades\DB::transaction(
                    fn () => collect($this->data['item_ids'] ?? [])->each(fn ($id) => $service->releaseUnused((int) $id))->count()));
                if ($n) {
                    Notification::make()->success()->title($n . ' released')->send();
                }
                $this->start((int) $this->data['expo_id'], (int) ($this->data['member_id'] ?? 0) ?: null, $this->pooled() ? (int) ($this->data['branch_id'] ?? 0) ?: null : null);
            });
    }

    /** Net weight of one metal on a sale; null = none of it (the column shows —). */
    protected static function gramsOf(ExpoSale $sale, string $metal): ?float
    {
        $grams = round((float) $sale->lines->where('metal', $metal)->sum(fn ($l) => (float) $l->net_weight), 4);

        return $grams > 0 ? $grams : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Sales')
            ->query(fn () => ExpoSale::query()->with('member', 'branch', 'lines', 'invoice', 'createdBy')->where('expo_id', (int) ($this->data['expo_id'] ?? 0)))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('sale_no')->label('Sale #')->searchable()->weight('bold')
                    ->description(fn (ExpoSale $record) => $record->cancelled_at ? 'Cancelled — ' . $record->cancel_reason : null)
                    ->color(fn (ExpoSale $record) => $record->cancelled_at ? 'danger' : null),
                Tables\Columns\TextColumn::make('invoice.invoice_no')->label('Tax invoice')->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Date')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('member.name')->label('Buyer')->searchable()->description(fn (ExpoSale $record) => $record->member?->member_code),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch'),
                Tables\Columns\TextColumn::make('jewellery')->wrap()->state(fn (ExpoSale $record) => $record->lines->map(fn ($l) => $l->description . ($l->store ? ' (' . $l->store . ')' : ''))->implode(', ')),
                // the weight billed, by metal (user 2026-12-28) — the Export → Excel of this table carries it for the audit
                Tables\Columns\TextColumn::make('gold_grams')->label('Gold (g)')->alignEnd()->placeholder('—')
                    ->state(fn (ExpoSale $record) => self::gramsOf($record, 'gold'))->formatStateUsing(fn ($state) => ExpoService::grams((float) $state)),
                Tables\Columns\TextColumn::make('silver_grams')->label('Silver (g)')->alignEnd()->placeholder('—')
                    ->state(fn (ExpoSale $record) => self::gramsOf($record, 'silver'))->formatStateUsing(fn ($state) => ExpoService::grams((float) $state)),
                // for the auditor: off on the screen (the column picker shows them), always in the export
                Tables\Columns\TextColumn::make('rates')->label('Rate per gram')->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (ExpoSale $record) => $record->lines->map(fn ($l) => ucfirst((string) $l->metal) . ' ' . (float) $l->rate)->unique()->implode(', ')),
                Tables\Columns\TextColumn::make('taxable')->label('Taxable value')->alignEnd()->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (ExpoSale $record) => round((float) $record->lines->sum(fn ($l) => (float) $l->value + (float) $l->making + (float) $l->wastage), 2)),
                Tables\Columns\TextColumn::make('gst')->label('GST')->alignEnd()->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (ExpoSale $record) => round((float) $record->lines->sum(fn ($l) => (float) $l->gst), 2)),
                Tables\Columns\TextColumn::make('total')->baseMoney()->weight('bold'),
                Tables\Columns\TextColumn::make('credit_used')->label('By bill / QR / wallet')->baseMoney(),
                Tables\Columns\TextColumn::make('collected')->label('Collected')->baseMoney(),
                Tables\Columns\TextColumn::make('paid_by')->label('Paid by')->state(fn (ExpoSale $record) => collect($record->payments)->pluck('mode')->unique()->map(fn ($m) => $record->modeLabel($m))->implode(', '))->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (ExpoSale $record) => $record->cancelled_at ? 'Cancelled ' . $record->cancelled_at->format('d M Y H:i') . ' — ' . $record->cancel_reason : 'Billed'),
                Tables\Columns\TextColumn::make('createdBy.name')->label('Billed by')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Branch')->options(fn () => Branch::fullOptions())->searchable(),
            ])
            ->actions([
                Tables\Actions\Action::make('invoice')->label('Tax invoice')->icon('heroicon-o-document-text')->visible(fn (ExpoSale $record) => $record->invoice !== null)
                    ->url(fn (ExpoSale $record) => route('redemption.pdf', $record->invoice), shouldOpenInNewTab: true),
                Tables\Actions\Action::make('receipt')->icon('heroicon-o-printer')->url(fn (ExpoSale $record) => route('expo.sale', $record), shouldOpenInNewTab: true),
                Tables\Actions\Action::make('undo')->label('Undo')->icon('heroicon-o-arrow-uturn-left')->color('danger')
                    ->visible(fn (ExpoSale $record) => $record->cancelled_at === null && (bool) auth()->user()?->isSuperAdmin())
                    ->requiresConfirmation()->modalHeading(fn (ExpoSale $record) => 'Undo ' . $record->sale_no)
                    ->modalDescription(fn (ExpoSale $record) => 'The tax invoice is cancelled and what it was paid with is frozen for this expo again.'
                        . (($cash = round((float) $record->collected - $record->walletPaid() - $record->stockPaid(), 2)) > 0 ? ' Hand back ₹' . Money::group($cash) . ' to the distributor.' : '')
                        . ($record->walletPaid() > 0 ? ' ₹' . Money::group($record->walletPaid()) . ' returns to the cash wallet.' : '')
                        . ($record->stockPaid() > 0 ? ' ₹' . Money::group($record->stockPaid()) . ' returns to the cash stock of ' . $record->branch?->name . '.' : ''))
                    ->form([Forms\Components\Textarea::make('reason')->required()->rows(2)->maxLength(255)])
                    ->action(function (ExpoSale $record, array $data) {
                        if ($this->attempt(fn () => app(ExpoCheckoutService::class)->cancel($record, $data['reason']))) {
                            Notification::make()->success()->title($record->sale_no . ' undone')->send();
                            $this->flushCachedTableRecords();
                            $this->start((int) ($this->data['expo_id'] ?? 0) ?: null, (int) ($this->data['member_id'] ?? 0) ?: null, $this->pooled() ? (int) ($this->data['branch_id'] ?? 0) ?: null : null);
                        }
                    }),
            ])
            ->bulkActions([]);
    }
}
