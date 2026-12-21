<?php

namespace App\Filament\Pages;

use App\Models\Bond;
use App\Models\Branch;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\RdEntry;
use App\Models\Stock;
use App\Services\RdCollectionService;
use App\Services\SalesService;
use App\Support\Translatable;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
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
 * Trade — Gold Saving Renewal (board 2026-11-25: was "Gold Saving Collection Entry"; the word "RD" is retired everywhere). Records one monthly installment against an
 * EXISTING RD bond (legacy admin/trade/rdsales): pick the saver, see their schedule,
 * deduct the branch's cash stock, save the renewal. Branch comes from the session.
 */
class RdCollection extends Page implements HasForms
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use \App\Filament\Concerns\HiddenFromSupport;

    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?string $navigationGroup = 'Trade';

    protected static ?string $navigationLabel = 'Gold Saving Renewal';

    protected static ?int $navigationSort = 9;

    protected static ?string $title = 'Gold Saving Renewal';

    protected static string $view = 'filament.pages.rd-collection';

    public ?array $data = [];

    public function mount(): void
    {
        $branchId = auth()->user()?->branch_id ?? Branch::min('id');
        $this->form->fill([
            'branch_id' => $branchId,
            // the branch's cash holding is picked already — the counter cannot skip it
            'cash_stock_id' => $branchId ? RdCollectionService::branchCashStock((int) $branchId)?->id : null,
            'payment_mode' => RdEntry::PAY_CASH,
            'paid_on' => now()->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Saver & schedule')->columns(2)->schema([
                    Select::make('bond_id')
                        ->label('Gold Saving profile')
                        ->required()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => $this->bondOptions($search))
                        ->options(fn () => $this->bondOptions())
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set) {
                            $bond = $state ? Bond::with('plan')->find($state) : null;
                            // Gold-QR RD plans (PLUS1/PLUS2): the renewal amount is fixed the
                            // legacy fetchrdsalesdetails way — prefill it, non-editable.
                            $fixed = null;
                            if ($bond) {
                                try {
                                    $fixed = app(RdCollectionService::class)->renewalQuote($bond)['total'] ?? null;
                                } catch (\Throwable) {
                                    // no live gold rate — the helper text explains, save will refuse
                                }
                            }
                            $set('amount', $fixed ?? ($bond ? (float) $bond->value : null));
                            // the saver most often pays from the own wallet — the ID can be changed
                            $set('wallet_member_code', $bond?->member?->member_code);
                            $set('wallet_code', null);
                            $this->offerWallet();
                        })
                        ->columnSpanFull(),
                    Placeholder::make('schedule')
                        ->label('')
                        ->content(fn (Get $get) => $this->scheduleSummary($get('bond_id')))
                        ->columnSpanFull(),
                ]),
                Section::make('Collection')->columns(2)->schema([
                    // Board 2026-12-15: branch cash, a distributor's cash wallet, or both.
                    Select::make('payment_mode')->label('Paid by')
                        ->options([
                            RdEntry::PAY_CASH => 'Branch Cash',
                            SalesService::PAY_WALLET => "Distributor's cash wallet",
                            SalesService::PAY_PARTIAL => 'Partial — cash wallet + branch cash',
                        ])
                        ->default(RdEntry::PAY_CASH)->required()->selectablePlaceholder(false)->live()
                        ->afterStateUpdated(fn () => $this->offerWallet()),
                    TextInput::make('wallet_member_code')->label('Distributor ID (cash wallet holder)')
                        ->visible(fn (Get $get) => static::usesWallet($get))
                        ->required()->maxLength(30)->live(onBlur: true)
                        ->afterStateUpdated(fn () => $this->offerWallet())
                        ->helperText(fn (Get $get) => $this->walletHint($get('wallet_member_code'))),
                    TextInput::make('wallet_amount')->label('From the cash wallet (₹)')->prefix('₹')
                        ->visible(fn (Get $get) => $get('payment_mode') === SalesService::PAY_PARTIAL)
                        ->required()->numeric()->minValue(0.01)->live(onBlur: true)
                        ->helperText(fn (Get $get) => (float) $get('wallet_amount') > 0 && ($rest = round($this->dueBase() - (float) $get('wallet_amount'), 2)) > 0
                            ? new HtmlString('Branch cash to collect: <b>₹' . \App\Support\Money::group($rest) . '</b>') : null),
                    TextInput::make('wallet_code')->label("Distributor's code (cash wallet)")
                        ->visible(fn (Get $get) => static::usesWallet($get))
                        ->required()->numeric()->length(6)
                        ->suffixAction(\Filament\Forms\Components\Actions\Action::make('sendWalletCode')
                            ->label('Send code')->icon('heroicon-o-paper-airplane')
                            ->action(fn () => $this->sendWalletCode())),
                    Select::make('cash_stock_id')
                        ->visible(fn (Get $get) => $get('payment_mode') !== SalesService::PAY_WALLET)
                        ->label('Cash stock (this branch)')
                        ->options(fn (Get $get) => $this->cashStockOptions($get('branch_id')))
                        ->helperText(fn (Get $get) => $this->cashHint($get))
                        // complaint 2026-11-18: it was optional and empty, so renewals deducted nothing
                        ->required()
                        // board 2026-12-16: a plain select — the searchable one kept showing the balance
                        // of before the last renewal until the page was refreshed
                        ->native()->selectablePlaceholder(false),
                    TextInput::make('amount')
                        ->label('Payment received (₹)')
                        ->numeric()
                        ->minValue(1)
                        ->required()
                        // Lord's board 2026-11-13: no Gold Saving renewal amount is editable
                        ->disabled()
                        ->dehydrated()
                        ->helperText(function (Get $get) {
                            $bond = Bond::with('plan')->find($get('bond_id'));
                            if (! $bond?->plan) {
                                return null;
                            }
                            // show how the fixed amount is built, so the counter can answer the saver
                            try {
                                $q = app(RdCollectionService::class)->renewalQuote($bond);
                            } catch (\Throwable) {
                                return 'Fixed: current gold price (incl. making/wastage/GST) — not editable. No live gold rate set.';
                            }
                            if (! $q) {
                                return null;
                            }
                            $money = fn (float $v) => '₹' . \App\Support\Money::group($v);
                            if ($q['mode'] === 'bond_value') {
                                return 'Fixed, not editable: the first month amount of this contract (' . $money($q['total']) . ' every month).';
                            }
                            $b = $q['breakup'];
                            $pct = fn (float $v) => rtrim(rtrim(number_format($v, 2), '0'), '.') . ' %';
                            $mg = rtrim(rtrim(number_format($b['grams'] * 1000, 1), '0'), '.');

                            return 'Fixed, not editable: ' . $q['units'] . ' × ' . $mg . ' mg at the price of today ' . $money($b['total']) . ' each ('
                                . $mg . ' mg gold ' . $money($b['metal'])
                                . ' + making ' . $pct($b['making_pct']) . ' ' . $money($b['making'])
                                . ' + wastage ' . $pct($b['wastage_pct']) . ' ' . $money($b['wastage'])
                                . ' + GST ' . $pct($b['gst_pct']) . ' ' . $money($b['gst'])
                                . ', Charge Brackets). A gold QR for ' . $q['units'] . ' × ' . $mg . ' mg is given with this payment.';
                        }),
                    Textarea::make('remarks')->label('Remarks')->rows(2)->columnSpanFull(),
                    Hidden::make('branch_id'),
                ]),
            ])
            ->statePath('data');
    }

    protected static function usesWallet(Get $get): bool
    {
        return in_array($get('payment_mode'), SalesService::WALLET_MODES, true);
    }

    /** The branch's cash stock as it stands NOW, and what this renewal leaves of it. */
    protected function cashHint(Get $get): ?HtmlString
    {
        $branchId = (int) $get('branch_id');
        if (! $branchId) {
            return null;
        }
        $money = fn (float $v) => '₹' . \App\Support\Money::group($v);
        $held = (float) (RdCollectionService::branchCashStock($branchId, false)?->quantity ?? 0);
        $need = (float) $get('amount');
        if ($get('payment_mode') === SalesService::PAY_PARTIAL) {
            $need -= (float) $get('wallet_amount') / (Branch::find($branchId)?->fxRateToBase() ?: 1.0);
        }
        $need = round(max(0.0, $need), 2);
        if (($short = RdCollectionService::cashShortage($branchId, $need)) !== null) {
            return new HtmlString('<span style="color:#dc2626;font-weight:600">' . e($short) . '</span>');
        }

        return new HtmlString('Available <b>' . $money($held) . '</b>' . ($need > 0 ? ' — after this renewal <b>' . $money($held - $need) . '</b>' : ''));
    }

    /** The renewal amount in INR base — what a cash wallet is asked for. */
    protected function dueBase(): float
    {
        return round((float) ($this->data['amount'] ?? 0) * (Branch::find($this->data['branch_id'] ?? null)?->fxRateToBase() ?? 1.0), 2);
    }

    protected function walletHeld(?string $code): ?float
    {
        $member = filled($code) ? Member::where('member_code', strtoupper(trim($code)))->first() : null;

        return $member ? round((float) (MemberWallet::where('member_id', $member->id)->value('cash_balance') ?? 0), 2) : null;
    }

    /** Partial: everything the wallet holds, when that is less than the renewal. */
    protected function offerWallet(): void
    {
        $held = $this->walletHeld($this->data['wallet_member_code'] ?? null);
        $this->data['wallet_amount'] = ($this->data['payment_mode'] ?? null) === SalesService::PAY_PARTIAL && $held > 0 && $held < $this->dueBase() ? $held : null;
    }

    protected function walletHint(?string $code): ?HtmlString
    {
        if (blank($code)) {
            return null;
        }
        $member = Member::where('member_code', strtoupper(trim($code)))->first();
        if (! $member) {
            return new HtmlString('<span style="color:#dc2626">No distributor has this ID.</span>');
        }

        return new HtmlString(e($member->name) . ' — cash wallet <b>₹' . \App\Support\Money::group((float) $this->walletHeld($code)) . '</b>');
    }

    /** The code that lets this branch take the money — to the wallet holder's app inbox. */
    protected function sendWalletCode(): void
    {
        $bond = Bond::with('member')->find($this->data['bond_id'] ?? null);
        try {
            abort_unless($bond, 422, 'Pick the Gold Saving profile first.');
            $sales = app(SalesService::class);
            $payer = $sales->walletPayer(['wallet_member_code' => $this->data['wallet_member_code'] ?? null], $bond->member);
            $due = $this->dueBase();
            if (($this->data['payment_mode'] ?? null) === SalesService::PAY_PARTIAL) {
                $due = SalesService::partialWalletAmount($this->data['wallet_amount'] ?? 0, $due);
            }
            $sales->sendWalletCode((int) $this->data['branch_id'], (int) $payer->id, $due,
                $bond->member && $bond->member_id !== $payer->id ? $bond->member->name . ' (' . $bond->member->member_code . ')' : null,
                RdCollectionService::walletPurpose($bond->id));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }
        Notification::make()->success()->title('Code sent to the app inbox of ' . $payer->name . ' (' . $payer->member_code . ')')->send();
    }

    /** Active RD/Gold-Saving bonds, labelled member (code) — plan — ₹installment. */
    protected function bondOptions(?string $search = null): array
    {
        $locale = Translatable::defaultLocale();

        return Bond::query()
            ->with(['member', 'plan'])
            ->whereHas('plan', fn ($q) => $q->where('type', 'rd'))
            // closed = term ended; kept in the list for the late dues (collect() checks the date)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere(fn ($c) => $c->where('status', 'closed')
                ->whereHas('plan', fn ($p) => $p->where('rd_qr_grams', '>', 0))
                ->whereIn('id', \App\Models\MemberContract::query()->whereNull('settled_on')->whereNotIn('status', ['cancelled', 'force_closed'])
                    ->whereDate('end_date', '>=', now()->subMonths(2)->toDateString())->select('bond_id'))))
            ->when($search, fn ($q) => $q->whereHas('member', fn ($m) => $m
                ->where('name', 'like', "%{$search}%")
                ->orWhere('member_code', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->latest('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Bond $b) => [
                $b->id => sprintf(
                    '%s (%s) — %s — ₹%s',
                    $b->member?->name ?? 'Distributor',
                    $b->member?->member_code ?? '—',
                    $b->plan ? Translatable::pick($b->plan->name, $locale) : 'Gold Saving',
                    \App\Support\Money::group((float) $b->value)
                ),
            ])
            ->all();
    }

    protected function cashStockOptions(?int $branchId): array
    {
        if (! $branchId) {
            return [];
        }

        return Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->with('catalogProduct')
            ->get()
            ->mapWithKeys(fn (Stock $s) => [
                $s->id => ($s->catalogProduct?->code ?? 'CASH') . ' — balance ₹' . \App\Support\Money::group((float) $s->quantity),
            ])
            ->all();
    }

    protected function scheduleSummary($bondId): HtmlString
    {
        if (! $bondId || ! ($bond = Bond::with('plan')->find($bondId))) {
            return new HtmlString('<span class="text-sm text-gray-500">Select a saver to see their schedule.</span>');
        }
        // Value-based: a single 3×monthly collection counts as 3 dues (board fix 2026-08-09).
        // The Gold Saving registration payment is due #1 (user 2026-11-06: registration +
        // 2 renewals = 3 paid, 8 pending of 11 — it had shown 2 / 11 and 9 pending).
        $paid = RdCollectionService::duesPaid($bond);
        $total = (int) ($bond->lvlcom_count ?: $bond->plan?->validity_months ?: 0);
        $pending = $total > 0 ? max(0, $total - $paid) : null;
        $next = $paid + 1;

        $rows = [
            ['Installment value', \App\Support\Money::inr((float) $bond->value)],
            ['Collected so far', $paid . ($total ? " / {$total}" : '') . ' (incl. registration)'],
            ['This collection is due #', (string) $next],
            ['Pending', $pending === null ? '—' : (string) $pending],
        ];
        $html = '<div class="grid grid-cols-2 gap-2 text-sm">';
        foreach ($rows as [$k, $v]) {
            $html .= '<div class="text-gray-500">' . e($k) . '</div><div class="font-semibold">' . e($v) . '</div>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        // a refusal (not enough cash stock, 2026-11-25; scheme rules) is shown as a message, never an error page
        try {
            $entry = app(RdCollectionService::class)->collect([
                'bond_id' => $data['bond_id'],
                'branch_id' => $data['branch_id'],
                'amount' => $data['amount'],
                'cash_stock_id' => $data['cash_stock_id'] ?? null,
                'created_by' => auth()->id(),
                'payment_mode' => $data['payment_mode'] ?? RdEntry::PAY_CASH,
                'wallet_member_code' => $data['wallet_member_code'] ?? null,
                'wallet_code' => $data['wallet_code'] ?? null,
                'wallet_amount' => $data['wallet_amount'] ?? null,
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            Notification::make()->danger()->title('Renewal not saved')->body($e->getMessage())->persistent()->send();

            return;
        }

        // A multi-month payment covers a run of dues — say so ("Due #2–4"), not just the first.
        $bond = Bond::find($data['bond_id']);
        $monthly = (float) ($bond?->value ?: 0);
        // fixed-amount G11 entries are always exactly one due (the gold price moves)
        $units = $monthly > 0 && (float) ($bond->plan?->rd_qr_grams ?? 0) <= 0
            ? max(1, (int) round((float) $entry->value / $monthly)) : 1;
        $label = $units > 1
            ? 'Dues #' . $entry->due_count . '–' . ($entry->due_count + $units - 1)
            : 'Due #' . $entry->due_count;

        Notification::make()
            ->success()
            ->title('Renewal saved')
            ->body($label . ' for ₹' . \App\Support\Money::group((float) $entry->value) . ' recorded.'
                . ($bond?->plan?->is_contract ? ' The updated contract was sent to the saver (app notification + inbox).' : ''))
            // Board 2026-11-15: open the contract as it now stands, straight from the confirmation.
            ->actions($bond?->plan?->is_contract ? [
                \Filament\Notifications\Actions\Action::make('contract')->label('View updated contract')
                    ->url(route('contract.pdf', $bond->id), shouldOpenInNewTab: true)->button(),
            ] : [])
            ->persistent()
            ->send();

        $this->form->fill([
            'branch_id' => $data['branch_id'],
            'cash_stock_id' => RdCollectionService::branchCashStock((int) $data['branch_id'])?->id,
            'payment_mode' => RdEntry::PAY_CASH,
            'paid_on' => now()->toDateString(),
        ]);
    }
}
