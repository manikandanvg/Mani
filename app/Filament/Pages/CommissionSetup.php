<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Services\CommissionApprovalService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * System — Commission Setup (board spec 2026-08-09). Per-stream TDS % and service
 * charge % applied at the commission-approval gate. Stored in the settings table
 * (group 'commission', key = stream, value = {"tds": %, "service": %}); unset
 * streams fall back to the 5% / 5% defaults. CBC is a coupon and stays exempt —
 * shown here read-only so the exemption is visible policy, not a gap.
 */
class CommissionSetup extends Page implements HasForms
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use \App\Filament\Concerns\HqOnly;
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationGroup = 'System';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Commission Setup';

    protected static ?string $title = 'Commission Setup';

    protected static string $view = 'filament.pages.commission-setup';

    public ?array $data = [];

    /** Streams that take deductions (everything except the exempt CBC coupon). */
    protected static function configurableTypes(): array
    {
        return array_diff_key(CommissionApprovalService::TYPES, ['CBC' => true]);
    }

    public function mount(): void
    {
        $fill = [];
        foreach (array_keys(static::configurableTypes()) as $type) {
            [$tds, $svc] = CommissionApprovalService::chargesFor($type);
            $cfg = CommissionApprovalService::chargeConfig($type);
            $fill[$type] = ['tds' => $tds, 'service' => $svc,
                'slab_from' => (float) ($cfg['slab_from'] ?? 0), 'slab_tds' => (float) ($cfg['slab_tds'] ?? $tds), 'slab_service' => (float) ($cfg['slab_service'] ?? $svc)];
        }
        $cbc = CommissionApprovalService::cbcSplit(100);   // percentages of the whole coupon
        $dealer = CommissionApprovalService::cbcSplit(100, true);
        $fill['CBC'] = ['cash_pct' => $cbc['cash_pct'], 'tds' => $cbc['tds_pct'], 'service' => $cbc['service_pct'],
            'dealer_cash_pct' => $dealer['cash_pct'], 'dealer_tds' => $dealer['tds_pct'], 'dealer_service' => $dealer['service_pct']];
        $fill['digi_market_fee'] = \App\Services\Wallet\DigiMarketService::platformFeePct();
        $fill['customize'] = [
            'gold_margin_per_g' => \App\Support\CustomizeOrderPricing::marginPerGram('gold'),
            'silver_margin_per_g' => \App\Support\CustomizeOrderPricing::marginPerGram('silver'),
            'gst_pct' => \App\Support\CustomizeOrderPricing::gstPct(),
            'coin_product_id' => \App\Support\CustomizeOrderPricing::coinProduct()?->id,
        ];
        $fill['sales_return'] = ['convenience_per_g' => \App\Services\SalesReturnService::convenienceRate()];
        $this->form->fill($fill);
    }

    protected function getFormActions(): array
    {
        return [];
    }

    public function form(Form $form): Form
    {
        $sections = [];

        foreach (static::configurableTypes() as $type => $label) {
            $sections[] = Forms\Components\Section::make($label)
                ->compact()
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make("{$type}.tds")
                        ->label('TDS %')
                        ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                    Forms\Components\TextInput::make("{$type}.service")
                        ->label('Service charge %')
                        ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                    // Legacy slab (admin/reports): a month total of ₹14,050 or more was deducted 20 % in all,
                    // below it 10 %. 0 = no slab. For GAP the basis is the member's month total.
                    Forms\Components\TextInput::make("{$type}.slab_from")
                        ->label('Slab from (₹ month total, 0 = off)')
                        ->numeric()->minValue(0)->default(0)->prefix('₹')->columnSpanFull(),
                    Forms\Components\TextInput::make("{$type}.slab_tds")
                        ->label('TDS % above slab')
                        ->numeric()->minValue(0)->maxValue(30)->suffix('%'),
                    Forms\Components\TextInput::make("{$type}.slab_service")
                        ->label('Service % above slab')
                        ->numeric()->minValue(0)->maxValue(30)->suffix('%'),
                ]);
        }

        // Board 2026-11-01: a coupon of ₹12,000 → ₹6,000 sales profit to the cash wallet, ₹1,200
        // TDS + service withheld on the whole coupon, ₹4,800 to the coupon wallet (HQ reference only).
        $sections[] = Forms\Components\Section::make(CommissionApprovalService::TYPES['CBC'])
            ->compact()
            ->columns(3)
            ->description(__('Legacy month report format. Member plans: sales profit % to the cash wallet, TDS and service withheld, the remainder to the coupon wallet, which only Head Office sees. Dealership plans (Taluka, District, Zonal, Regional — the switch is on each plan): the whole coupon is cash, the TDS is withheld from it (10,000 → 1,000 TDS, 9,000 to the wallet), nothing to the coupon wallet.'))
            ->schema([
                Forms\Components\TextInput::make('CBC.cash_pct')
                    ->label('Member plans: sales profit % → cash wallet')
                    ->numeric()->minValue(0)->maxValue(100)->required()->suffix('%'),
                Forms\Components\TextInput::make('CBC.tds')
                    ->label('Member plans: TDS %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                Forms\Components\TextInput::make('CBC.service')
                    ->label('Member plans: service charge %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                Forms\Components\TextInput::make('CBC.dealer_cash_pct')
                    ->label('Dealership plans: cash %')
                    ->numeric()->minValue(0)->maxValue(100)->required()->suffix('%'),
                Forms\Components\TextInput::make('CBC.dealer_tds')
                    ->label('Dealership plans: TDS %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                Forms\Components\TextInput::make('CBC.dealer_service')
                    ->label('Dealership plans: service charge %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
            ]);

        // Board 2026-08-11: fee withheld when a distributor transfers Digi
        // Gold/Silver back to the cash wallet (both metals, % of live value).
        $sections[] = Forms\Components\Section::make(__('Digi Market'))
            ->compact()
            ->description(__('Platform fee charged when Digi Gold/Silver is transferred back into the cash wallet.'))
            ->schema([
                Forms\Components\TextInput::make('digi_market_fee')
                    ->label('Platform fee %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
            ]);

        // Board 2026-08-26: distributor Customize Order Form pricing — price per gram =
        // live rate + this marginal cost + the distributor's own cost, GST on top.
        $sections[] = Forms\Components\Section::make(__('Customize Order pricing'))
            ->compact()
            ->columns(2)
            ->description(__('Marginal cost added per gram on the distributor Customize Order Form (on top of the live rate); making/wastage come from the Charge Brackets for the weight, then GST. The coin item is what RD customers hand back as part-payment.'))
            ->schema([
                Forms\Components\TextInput::make('customize.gold_margin_per_g')
                    ->label('Gold marginal cost (₹/g)')
                    ->numeric()->minValue(0)->required()->prefix('₹'),
                Forms\Components\TextInput::make('customize.silver_margin_per_g')
                    ->label('Silver marginal cost (₹/g)')
                    ->numeric()->minValue(0)->required()->prefix('₹'),
                Forms\Components\TextInput::make('customize.gst_pct')
                    ->label('GST %')
                    ->numeric()->minValue(0)->maxValue(30)->required()->suffix('%'),
                Forms\Components\Select::make('customize.coin_product_id')
                    ->label('Gold Saving coin catalog item')
                    ->options(fn () => \App\Support\CustomizeOrderPricing::coinProductOptions())
                    ->searchable()->native(false),
            ]);

        // 2026-11-28: what Head Office adds per gram on a returned gold coin (Sales Returns).
        $sections[] = Forms\Components\Section::make(__('Sales Return'))
            ->compact()
            ->schema([
                Forms\Components\TextInput::make('sales_return.convenience_per_g')
                    ->label('Potential cost-reduction amount (PCR AMOUNT) on a returned gold coin (₹/g)')
                    ->numeric()->minValue(0)->required()->prefix('₹'),
            ]);

        return $form->schema([
            Forms\Components\Grid::make(2)->schema($sections),
        ])->statePath('data');
    }

    public function save(): void
    {
        $d = $this->form->getState();

        foreach (array_keys(static::configurableTypes()) as $type) {
            Setting::updateOrCreate(
                ['group' => 'commission', 'key' => $type],
                ['value' => json_encode([
                    'tds' => (float) $d[$type]['tds'],
                    'service' => (float) $d[$type]['service'],
                    'slab_from' => (float) ($d[$type]['slab_from'] ?? 0),
                    'slab_tds' => (float) ($d[$type]['slab_tds'] ?? $d[$type]['tds']),
                    'slab_service' => (float) ($d[$type]['slab_service'] ?? $d[$type]['service']),
                ]), 'type' => 'json'],
            );
        }

        Setting::updateOrCreate(
            ['group' => 'commission', 'key' => 'CBC'],
            ['value' => json_encode([
                'cash_pct' => (float) ($d['CBC']['cash_pct'] ?? CommissionApprovalService::CBC_CASH_PCT),
                'tds' => (float) ($d['CBC']['tds'] ?? CommissionApprovalService::TDS_PCT),
                'service' => (float) ($d['CBC']['service'] ?? CommissionApprovalService::SERVICE_PCT),
                'dealer_cash_pct' => (float) ($d['CBC']['dealer_cash_pct'] ?? CommissionApprovalService::CBC_DEALER_CASH_PCT),
                'dealer_tds' => (float) ($d['CBC']['dealer_tds'] ?? CommissionApprovalService::CBC_DEALER_TDS_PCT),
                'dealer_service' => (float) ($d['CBC']['dealer_service'] ?? CommissionApprovalService::CBC_DEALER_SERVICE_PCT),
            ]), 'type' => 'json'],
        );

        CommissionApprovalService::forgetCharges();

        Setting::updateOrCreate(
            ['group' => 'digi_market', 'key' => 'platform_fee_pct'],
            ['value' => (string) (float) $d['digi_market_fee'], 'type' => 'float'],
        );

        \App\Support\CustomizeOrderPricing::save([
            'gold_margin_per_g' => (float) ($d['customize']['gold_margin_per_g'] ?? 0),
            'silver_margin_per_g' => (float) ($d['customize']['silver_margin_per_g'] ?? 0),
            'gst_pct' => (float) ($d['customize']['gst_pct'] ?? \App\Support\CustomizeOrderPricing::DEFAULT_GST_PCT),
            'coin_product_id' => $d['customize']['coin_product_id'] ?? null,
        ]);

        \App\Services\SalesReturnService::saveConvenienceRate((float) ($d['sales_return']['convenience_per_g'] ?? \App\Services\SalesReturnService::CONVENIENCE_PER_GRAM));

        Notification::make()->success()
            ->title(__('Commission charges saved'))
            ->body(__('New rates apply to every approval from now on; already-approved rows are untouched.'))
            ->send();
    }
}
