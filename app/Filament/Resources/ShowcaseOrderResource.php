<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\ShowcaseOrderResource\Pages;
use App\Models\Branch;
use App\Models\ShowcaseOrder;
use App\Services\ShowcaseService;
use App\Support\Money;
use Filament\Forms;
use Filament\Infolists;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Showcase → Orders. A dealer sees and can withdraw its own orders; Head Office tracks every
 * order: adds the transport charge and approves (the total is then taken from the branch's
 * Digi cash or cash stock), rejects, dispatches, marks delivered, or cancels with a refund.
 */
class ShowcaseOrderResource extends BaseResource
{
    use BranchScoped {
        getEloquentQuery as protected branchScopedQuery;
    }

    protected static ?string $model = ShowcaseOrder::class;

    protected static ?string $navigationGroup = 'Showcase';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Showcase Orders';

    protected static ?string $modelLabel = 'Showcase Order';

    protected static ?string $pluralModelLabel = 'Showcase Orders';

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    public static function getEloquentQuery(): Builder
    {
        return static::branchScopedQuery()->with(['branch', 'items']);
    }

    public static function canCreate(): bool
    {
        return false;   // orders are placed on the Showcase page
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::getEloquentQuery()->where('status', ShowcaseOrder::PENDING)->count();

        return $n > 0 ? (string) $n : null;
    }

    /** Head Office staff — the only ones who approve, reject, dispatch or refund. */
    protected static function isHq(): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isDistributor() && ! $u->isSupport();
    }

    /** Run a service call from a table action; a business-rule refusal shows as a notice. */
    protected static function run(\Closure $work, string $done): void
    {
        try {
            $work();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        Notification::make()->success()->title($done)->send();
    }

    public static function itemsTable(ShowcaseOrder $r): HtmlString
    {
        $html = '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left text-gray-500">'
            . '<th class="py-1 pr-4">' . e(__('Product')) . '</th><th class="py-1 pr-4">' . e(__('Category')) . '</th>'
            . '<th class="py-1 text-right">' . e(__('Qty')) . '</th><th class="py-1 pl-4 text-right">' . e(__('Price')) . '</th><th class="py-1 pl-4 text-right">' . e(__('Total')) . '</th></tr></thead><tbody>';
        foreach ($r->items as $i) {
            $html .= '<tr class="border-t border-gray-200 dark:border-white/10"><td class="py-1 pr-4">' . e($i->name) . '</td><td class="py-1 pr-4">' . e($i->category ?: '—')
                . '</td><td class="py-1 text-right">' . e((string) $i->qty) . '</td><td class="py-1 pl-4 text-right">₹' . e(Money::group((float) $i->price))
                . '</td><td class="py-1 pl-4 text-right">₹' . e(Money::group((float) $i->line_total)) . '</td></tr>';
        }

        return new HtmlString($html . '</tbody></table></div>');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns(array_merge([
                Tables\Columns\TextColumn::make('order_no')->label('Order no')->searchable()->sortable()->copyable(),
                Tables\Columns\TextColumn::make('created_at')->label('Ordered')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable()->wrap()
                    ->visible(fn () => static::isHq()),
            ], static::isHq() ? Branch::whoColumns('branch') : [], [
                Tables\Columns\TextColumn::make('items_line')->label('Items')->state(fn (ShowcaseOrder $r) => $r->itemsLine())->wrap()->limit(90),
                Tables\Columns\TextColumn::make('items_total')->label('Items total')->money('INR')->alignRight()->sortable(),
                Tables\Columns\TextColumn::make('transport_charge')->label('Transport')->money('INR')->alignRight()->placeholder('—'),
                Tables\Columns\TextColumn::make('grand_total')->label('Total')->money('INR')->alignRight()->sortable()->weight('bold'),
                Tables\Columns\TextColumn::make('pay_from')->label('Paid from')->formatStateUsing(fn ($state) => ShowcaseOrder::payLabel($state)),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => ShowcaseOrder::statusLabel($state))
                    ->color(fn ($state) => ShowcaseOrder::STATUS_COLORS[$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('tracking_no')->label('Tracking')
                    ->state(fn (ShowcaseOrder $r) => trim(($r->courier ?? '') . ' ' . ($r->tracking_no ?? '')) ?: null)->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('decided_at')->label('Decided')->dateTime('d M Y H:i')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ]))
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(ShowcaseOrder::STATUS_LABELS),
                Tables\Filters\SelectFilter::make('pay_from')->label('Paid from')->options(ShowcaseOrder::PAY_LABELS),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->modalWidth('3xl')
                    ->infolist([
                        Infolists\Components\Grid::make(3)->schema([
                            Infolists\Components\TextEntry::make('order_no')->label('Order no'),
                            Infolists\Components\TextEntry::make('branch.name')->label('Branch'),
                            Infolists\Components\TextEntry::make('status')->badge()
                                ->formatStateUsing(fn ($state) => ShowcaseOrder::statusLabel($state))
                                ->color(fn ($state) => ShowcaseOrder::STATUS_COLORS[$state] ?? 'gray'),
                            Infolists\Components\TextEntry::make('items_total')->label('Items total')->money('INR'),
                            Infolists\Components\TextEntry::make('transport_charge')->label('Transport')->money('INR')->placeholder('—'),
                            Infolists\Components\TextEntry::make('grand_total')->label('Total')->money('INR'),
                            Infolists\Components\TextEntry::make('pay_from')->label('Paid from')->formatStateUsing(fn ($state) => ShowcaseOrder::payLabel($state)),
                            Infolists\Components\TextEntry::make('courier')->placeholder('—'),
                            Infolists\Components\TextEntry::make('tracking_no')->label('Tracking no')->placeholder('—'),
                        ]),
                        Infolists\Components\TextEntry::make('items')->label('Items')->columnSpanFull()
                            ->state(fn (ShowcaseOrder $r) => static::itemsTable($r)),
                        Infolists\Components\TextEntry::make('delivery_address')->label('Deliver to')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('note')->label('Dealer note')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('admin_note')->label('Head Office note')->placeholder('—')->columnSpanFull(),
                    ]),

                Tables\Actions\Action::make('approve')
                    ->label('Approve')->icon('heroicon-o-check')->color('success')
                    ->visible(fn (ShowcaseOrder $r) => static::isHq() && $r->status === ShowcaseOrder::PENDING)
                    ->modalHeading(fn (ShowcaseOrder $r) => __('Approve') . ' ' . $r->order_no)
                    ->modalSubmitActionLabel('Approve and deduct')
                    ->form(fn (ShowcaseOrder $r) => [
                        Forms\Components\Placeholder::make('items')->label('Items')->content(static::itemsTable($r)),
                        Forms\Components\TextInput::make('transport_charge')->label('Transport charge')
                            ->numeric()->minValue(0)->prefix('₹')->required()->default(0)->live(onBlur: true),
                        Forms\Components\Placeholder::make('to_pay')->label('')
                            ->content(function (Forms\Get $get) use ($r) {
                                $grand = round((float) $r->items_total + (float) $get('transport_charge'), 2);
                                $held = ShowcaseService::balances((int) $r->branch_id)[$r->pay_from] ?? 0.0;
                                $short = $held + 0.005 < $grand;

                                return new HtmlString('<div class="text-sm">' . e(__('To deduct')) . ': <b>₹' . e(Money::group($grand)) . '</b> · '
                                    . e(__(ShowcaseOrder::payLabel($r->pay_from))) . ': <b style="color:' . ($short ? '#ab222f' : 'inherit') . '">₹' . e(Money::group($held)) . '</b></div>');
                            }),
                        Forms\Components\Textarea::make('admin_note')->label('Note to the dealer (optional)')->rows(2)->maxLength(500),
                    ])
                    ->action(fn (ShowcaseOrder $r, array $data) => static::run(
                        fn () => app(ShowcaseService::class)->approve($r, (float) $data['transport_charge'], $data['admin_note'] ?? null),
                        __('Order approved — amount deducted'))),

                Tables\Actions\Action::make('reject')
                    ->label('Reject')->icon('heroicon-o-x-mark')->color('danger')
                    ->visible(fn (ShowcaseOrder $r) => static::isHq() && $r->status === ShowcaseOrder::PENDING)
                    ->form([Forms\Components\Textarea::make('reason')->label('Reason')->rows(2)->maxLength(500)->required()])
                    ->action(fn (ShowcaseOrder $r, array $data) => static::run(
                        fn () => app(ShowcaseService::class)->reject($r, $data['reason']), __('Order rejected'))),

                Tables\Actions\Action::make('dispatch')
                    ->label('Dispatch')->icon('heroicon-o-truck')->color('primary')
                    ->visible(fn (ShowcaseOrder $r) => static::isHq() && $r->status === ShowcaseOrder::APPROVED)
                    ->form([
                        Forms\Components\TextInput::make('courier')->label('Courier / transport')->maxLength(120),
                        Forms\Components\TextInput::make('tracking_no')->label('Tracking no')->maxLength(120),
                    ])
                    ->action(fn (ShowcaseOrder $r, array $data) => static::run(
                        fn () => app(ShowcaseService::class)->dispatch($r, $data['courier'] ?? null, $data['tracking_no'] ?? null), __('Marked dispatched'))),

                Tables\Actions\Action::make('deliver')
                    ->label('Delivered')->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn (ShowcaseOrder $r) => static::isHq() && $r->status === ShowcaseOrder::DISPATCHED)
                    ->requiresConfirmation()
                    ->action(fn (ShowcaseOrder $r) => static::run(fn () => app(ShowcaseService::class)->deliver($r), __('Marked delivered'))),

                Tables\Actions\Action::make('refund')
                    ->label('Cancel & refund')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->visible(fn (ShowcaseOrder $r) => static::isHq() && $r->status === ShowcaseOrder::APPROVED)
                    ->modalDescription(fn (ShowcaseOrder $r) => '₹' . Money::group((float) $r->paid_amount) . ' → ' . __(ShowcaseOrder::payLabel($r->pay_from)))
                    ->form([Forms\Components\Textarea::make('reason')->label('Reason')->rows(2)->maxLength(500)->required()])
                    ->action(fn (ShowcaseOrder $r, array $data) => static::run(
                        fn () => app(ShowcaseService::class)->refund($r, $data['reason']), __('Order cancelled — amount returned'))),

                Tables\Actions\Action::make('withdraw')
                    ->label('Cancel order')->icon('heroicon-o-x-circle')->color('gray')
                    ->visible(fn (ShowcaseOrder $r) => ! static::isHq() && $r->status === ShowcaseOrder::PENDING
                        && (int) $r->branch_id === (int) auth()->user()?->branch_id)
                    ->requiresConfirmation()
                    ->action(fn (ShowcaseOrder $r) => static::run(fn () => app(ShowcaseService::class)->cancel($r), __('Order cancelled'))),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShowcaseOrders::route('/'),
        ];
    }
}
