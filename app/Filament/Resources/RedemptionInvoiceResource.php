<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Resources\RedemptionInvoiceResource\Pages;
use App\Models\BranchOrderRequest;
use App\Models\RedemptionInvoice;
use App\Services\BranchOrderService;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only register of redemption TAX INVOICES (raised by the Redeem-QR screen).
 * Distributors see only their own branch's invoices; HQ sees all. No create/edit —
 * invoices are produced solely by the redemption flow.
 */
class RedemptionInvoiceResource extends BaseResource
{
    protected static ?string $model = RedemptionInvoice::class;

    protected static ?string $navigationGroup = 'Sales & Contracts';

    protected static ?string $navigationLabel = 'Redemption Invoices';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?int $navigationSort = 6;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        // cancelled redemptions stay listable through the Cancelled filter (soft-deleted rows)
        $query = parent::getEloquentQuery()->withoutGlobalScopes([\Illuminate\Database\Eloquent\SoftDeletingScope::class])
            ->with(['member', 'branch', 'restockOrder', 'salesReturn', 'lines.catalogProduct']);

        // Branch scope: a distributor login sees only its own branch's invoices.
        $user = auth()->user();
        if ($user && method_exists($user, 'isDistributor') && $user->isDistributor() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('invoice_date', 'desc')
            ->columns([
                // the old system's invoice number (Reference no) finds the invoice too (user 2026-11-16)
                // Board 2026-12-09: the search box finds any detail of an invoice — see WideSearch.
                Tables\Columns\TextColumn::make('invoice_no')->label('Invoice')->sortable()
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $search) => \App\Filament\Support\WideSearch::apply($query, $search, [
                        'member' => ['member_code', 'name', 'phone'], 'branch' => ['name', 'city', 'phone', 'incharge'],
                        'qr' => ['qr_code', 'invoice_no'], 'lines' => ['description'],
                    ]))
                    ->description(fn (RedemptionInvoice $r) => $r->isResale() ? 'Re-sales invoice · ' . $r->salesReturn->return_no
                        : ($r->legacy_restock !== null && filled($r->reference_no) ? 'Ref ' . $r->reference_no : null)),
                Tables\Columns\TextColumn::make('invoice_date')->label('Date')->date()->sortable(),
                Tables\Columns\TextColumn::make('member.name')->label('Distributor')->searchable()
                    ->description(fn ($record) => $record->member?->member_code),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('taxable_total')->label('Taxable')->baseMoney()->toggleable(),
                Tables\Columns\TextColumn::make('grand_total')->label('Grand total')->baseMoney()->sortable(),
                Tables\Columns\IconColumn::make('dealer_created')->label('Dealer A/C')->boolean()->toggleable(),
                Tables\Columns\TextColumn::make('payment_mode')->label('Payment')->badge()
                    ->color(fn ($state) => $state === 'pending' ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('restock')->label('Restock')->badge()
                    ->state(fn (RedemptionInvoice $r) => static::restockState($r))
                    ->color(fn (string $state) => match ($state) {
                        'Re-Stocked', 'Paid to Digi cash' => 'success',
                        'Pending', 'Pending — Digi cash', 'Not raised' => 'warning',
                        'Rejected' => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (RedemptionInvoice $r) => $r->restockOrder?->request_no),
            ])
            ->recordClasses(fn (RedemptionInvoice $r) => $r->trashed() && ! $r->isResale() ? 'opacity-60 line-through' : null)
            ->filters([
                // User 2026-12-06: the invoice of a sales return on a QR is a RE-SALES INVOICE — its own choice here.
                Tables\Filters\SelectFilter::make('trashed')->label('Invoices')
                    ->placeholder('Active only')
                    ->options(['all' => 'Active and cancelled', 'cancelled' => 'Cancelled only', 'resale' => 'Re-sales invoices'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'all' => $query,
                        'cancelled' => $query->whereNotNull('redemption_invoices.deleted_at')->whereDoesntHave('salesReturn'),
                        'resale' => $query->whereHas('salesReturn'),
                        default => $query->whereNull('redemption_invoices.deleted_at'),
                    }),
                \App\Filament\Support\CommonFilters::branch(),
                \App\Filament\Support\CommonFilters::dateRange('invoice_date', 'Invoiced'),
                Tables\Filters\SelectFilter::make('payment_mode')
                    ->options(['pending' => 'Pending', 'passed' => 'Passed', 'paid' => 'Paid', 'cash' => 'Cash']),
                // User 2026-11-16: which invoices still wait for their stock — same wording as the Restock badge.
                Tables\Filters\SelectFilter::make('restock_stage')->label('Stock stage')
                    ->options(['not_raised' => 'Not raised', 'pending' => 'Pending', 'restocked' => 'Re-Stocked', 'rejected' => 'Rejected / Cancelled'])
                    ->query(fn (Builder $query, array $data) => static::applyRestockStage($query, $data['value'] ?? null)),
            ])
            ->actions([
                Tables\Actions\Action::make('pdf')
                    // a cancelled invoice opens too, stamped CANCELLED (user 2026-12-05)
                    ->label(fn (RedemptionInvoice $record) => $record->isResale() ? 'Re-sales invoice' : ($record->trashed() ? 'Cancelled invoice' : 'Tax invoice'))
                    ->color(fn (RedemptionInvoice $record) => $record->trashed() ? 'gray' : 'primary')
                    ->icon('heroicon-o-printer')
                    ->url(fn (RedemptionInvoice $record) => route('redemption.pdf', $record), shouldOpenInNewTab: true),
                // Restock: the branch gave out stock on this redemption — raise an order to
                // its supplier (HQ) for the same items, which replenishes the branch on approval.
                Tables\Actions\Action::make('restock')
                    ->label('Raise restock order')
                    ->icon('heroicon-o-inbox-arrow-down')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Raise restock order')
                    ->modalDescription('Check the items, then choose what you need.')
                    ->modalContent(fn (RedemptionInvoice $record) => static::restockPreview($record))
                    // Board 2026-12-27: the dealer decides — the stock back, or the invoice amount in its branch Digi cash.
                    ->form(fn (RedemptionInvoice $record) => [
                        \Filament\Forms\Components\Radio::make('want')->label('What do you need?')->required()->default('stock')
                            // both choices always show; the Digi one is greyed out, with the reason, where it cannot be taken
                            ->options([
                                'stock' => 'I need the stock',
                                'digi' => 'I need the branch Digi wallet' . (($digi = BranchOrderService::digiCreditFor($record)) > 0 ? ' — ' . \App\Support\Money::inr($digi) : ''),
                            ])
                            ->descriptions($digi > 0 ? [] : ['digi' => (int) $record->branch_id === \App\Services\SalesService::HQ_BRANCH_ID
                                ? 'Not for this invoice: it was redeemed at Head Office, which has no Digi wallet. Open a dealer branch\'s invoice.'
                                : 'Not for this invoice: it has no amount.'])
                            ->disableOptionWhen(fn (string $value) => $value === 'digi' && $digi <= 0),
                    ])
                    ->modalSubmitActionLabel('Confirm')
                    ->visible(fn (RedemptionInvoice $record) => static::canRestock($record))
                    // Board 2026-12-05: shut until the branch has billed a share of its order limit — released 2026-12-27 (BranchOrderService::$restockRule).
                    ->disabled(fn (RedemptionInvoice $record) => BranchOrderService::restockHold($record->branch_id) !== null)
                    ->tooltip(fn (RedemptionInvoice $record) => BranchOrderService::restockHold($record->branch_id)['message'] ?? null)
                    ->action(function (RedemptionInvoice $record, array $data) {
                        $digi = ($data['want'] ?? 'stock') === 'digi';
                        try {
                            $request = app(BranchOrderService::class)->createFromRedemption($record, auth()->id(), $digi);
                        } catch (\Throwable $e) {
                            Notification::make()->danger()->title('Could not raise restock order')->body($e->getMessage())->send();

                            return;
                        }
                        Notification::make()->success()
                            ->title(($digi ? 'Digi cash request ' : 'Restock order ') . $request->request_no . ' raised — waiting for Head Office approval')
                            ->body($digi
                                ? \App\Support\Money::inr((float) $request->digi_credit) . ' is credited to your branch Digi cash once Head Office approves. No stock is added.'
                                : 'Sent to your supplier for approval — the stock is added to your branch once approved.')
                            ->send();
                    }),
                // Undo a redemption made by mistake (user 2026-11-17) — Head Office only, and only
                // before a restock order is raised: stock returns, the QR is live again.
                Tables\Actions\Action::make('cancelRedemption')
                    ->label('Cancel redemption')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (RedemptionInvoice $record) => (bool) auth()->user()?->isSuperAdmin() && ! $record->trashed())
                    ->requiresConfirmation()
                    ->modalHeading(fn (RedemptionInvoice $record) => 'Cancel redemption ' . $record->invoice_no)
                    ->modalDescription(fn (RedemptionInvoice $record) => ($why = app(\App\Services\Redeem\RedemptionCancelService::class)->blocker($record))
                        ? 'This redemption cannot be cancelled: ' . $why
                        : 'The items given out return to the branch stock, the margin of this redemption is taken back and the QR becomes active again, so it can be redeemed afresh with the right items. The invoice stays on record as CANCELLED. This cannot be undone.')
                    ->form(fn (RedemptionInvoice $record) => app(\App\Services\Redeem\RedemptionCancelService::class)->blocker($record) ? [] : [
                        \Filament\Forms\Components\Textarea::make('reason')->label('Reason for cancellation')->required()->rows(2)->maxLength(255),
                    ])
                    ->modalSubmitAction(fn ($action, RedemptionInvoice $record) => app(\App\Services\Redeem\RedemptionCancelService::class)->blocker($record) ? $action->hidden() : $action)
                    ->action(function (RedemptionInvoice $record, array $data, $livewire) {
                        try {
                            app(\App\Services\Redeem\RedemptionCancelService::class)->cancel($record, auth()->id(), $data['reason'] ?? null);
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            Notification::make()->danger()->title('Redemption not cancelled')->body($e->getMessage())->persistent()->send();

                            return;
                        }
                        // The row on screen was loaded BEFORE the cancel: reload it, or it keeps its
                        // "Raise restock order" / "Cancel redemption" buttons until the page is refreshed
                        // (complaint 2026-11-19).
                        $livewire->flushCachedTableRecords();
                        Notification::make()->success()->title('Redemption ' . $record->invoice_no . ' cancelled')
                            ->body('Stock returned to the branch; the QR is active again.')->send();
                    }),
            ])
            ->bulkActions([]);
    }

    /**
     * A restock (re-order) can be raised for any redemption that hasn't been re-ordered yet —
     * neither here nor in legacy (user 2026-11-04: imported legacy redemptions whose restock was
     * already ORDERED / APPROVED there must not offer a second order).
     */
    protected static function canRestock(RedemptionInvoice $record): bool
    {
        return ! $record->trashed()   // cancelled, or a QR taken back on Sales Returns: gave out nothing
            && $record->expo_sale_id === null
            && $record->restockOrder === null
            && ! static::restockedInLegacy($record)
            && ! static::isCustomized($record)
            && static::copyOf($record) === null;
    }

    /** @var array<int, ?RedemptionInvoice> per-request memo of copyOf() */
    protected static array $copies = [];

    /** Board 2026-12-21: the old system saved this redemption more than once — the original it is a copy of. */
    public static function copyOf(RedemptionInvoice $record): ?RedemptionInvoice
    {
        if ($record->legacy_restock === null) {
            return null;
        }

        if (! array_key_exists($record->id, static::$copies)) {
            static::$copies[$record->id] = BranchOrderService::duplicateOf($record);
        }

        return static::$copies[$record->id];
    }

    /** Legacy tbl_qrsalesinvoice.paymenttype ORDERED / APPROVED = the dealer already bought the stock back. */
    public static function restockedInLegacy(RedemptionInvoice $record): bool
    {
        return in_array((string) $record->legacy_restock, ['ordered', 'approved'], true);
    }

    /**
     * Board phase 2 (2026-08-28): a QR from a customized-order sale (pieces carried by the
     * CUSTOM-AU / CUSTOM-AG system items) redeems as a plain G10 metal plan and is NEVER
     * restocked — the pieces were made to order, there is nothing to re-order.
     */
    public static function isCustomized(RedemptionInvoice $record): bool
    {
        $record->loadMissing('lines.catalogProduct');

        return $record->lines->contains(fn ($l) => (bool) $l->catalogProduct?->is_custom_order);
    }

    /** Preview of the lines + value the restock order will request (priced at the live rate). */
    protected static function restockPreview(RedemptionInvoice $record): \Illuminate\Support\HtmlString
    {
        $p = app(BranchOrderService::class)->previewFromRedemption($record);

        if ($p['count'] === 0) {
            return new \Illuminate\Support\HtmlString(
                '<div style="padding:.75rem;color:#ab222f">This redemption has no stock items to restock.</div>'
            );
        }

        $fmt = fn ($n) => \App\Support\Money::inr((float) $n);
        $wt = fn ($l) => $l['material'] === 'vessel'
            ? rtrim(rtrim(number_format($l['weight'], 2), '0'), '.') . ' pc'
            : rtrim(rtrim(number_format($l['weight'], 3), '0'), '.') . ' g';

        // Board 2026-11-27: how many coins the quantity means — "4 g × 3".
        $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
        $coins = fn ($l) => $l['material'] === 'vessel' ? $num($l['pieces']) . ' pc'
            : (($l['unit_weight'] ?? 0) > 0 && ($l['pieces'] ?? 0) > 0 ? $num($l['unit_weight']) . ' g × ' . $num($l['pieces']) : '—');

        $rows = '';
        foreach ($p['lines'] as $l) {
            $rows .= '<tr>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee">' . e($l['description'])
                . ($l['code'] ? ' <span style="color:#9ca3af">[' . e($l['code']) . ']</span>' : '') . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee;text-align:right;font-weight:600;white-space:nowrap">' . e($coins($l)) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee;text-align:right">' . e($wt($l)) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #eee;text-align:right;font-variant-numeric:tabular-nums">' . $fmt($l['line_total']) . '</td>'
                . '</tr>';
        }

        $foot = fn (string $k, $v, string $extra = '') =>
            '<tr><td colspan="3" style="padding:4px 8px;text-align:right;color:#6b7280;' . $extra . '">' . $k . '</td>'
            . '<td style="padding:4px 8px;text-align:right;font-variant-numeric:tabular-nums;' . $extra . '">' . $fmt($v) . '</td></tr>';

        $html = '<div style="border:1px solid #e5e7eb;border-radius:.6rem;overflow:hidden">'
            . '<table style="width:100%;border-collapse:collapse;font-size:.85rem">'
            . '<thead><tr style="background:#f9fafb">'
            . '<th style="padding:6px 8px;text-align:left">Item</th>'
            . '<th style="padding:6px 8px;text-align:right">Coins (size × nos)</th>'
            . '<th style="padding:6px 8px;text-align:right">Total qty</th>'
            . '<th style="padding:6px 8px;text-align:right">Value</th>'
            . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '<tfoot>'
            . $foot('Cross total', $p['cross'])
            . $foot('GST', $p['gst'])
            . $foot('Grand total', $p['grand'], 'font-weight:700;color:#111827;border-top:1px solid #e5e7eb')
            . '</tfoot>'
            . '</table></div>'
            . '<div style="margin-top:.5rem;font-size:.72rem;color:#9ca3af">Priced at the current live rate · ' . $p['count'] . ' item(s).</div>';

        return new \Illuminate\Support\HtmlString($html);
    }

    /** The "Stock stage" filter — the same buckets restockState() shows on the badge. */
    public static function applyRestockStage(Builder $query, ?string $stage): Builder
    {
        $done = ['approved', 'in_transit', 'delivered', 'billed'];
        $legacyDone = fn (Builder $q) => $q->whereIn('legacy_restock', ['ordered', 'approved']);
        $customized = fn (Builder $q) => $q->whereHas('lines.catalogProduct', fn (Builder $p) => $p->where('is_custom_order', true));

        return match ($stage) {
            'pending' => $query->whereHas('restockOrder', fn (Builder $o) => $o->where('status', 'pending')),
            'rejected' => $query->whereHas('restockOrder', fn (Builder $o) => $o->whereIn('status', ['rejected', 'cancelled'])),
            'restocked' => $query->where(fn (Builder $q) => $q
                ->whereHas('restockOrder', fn (Builder $o) => $o->whereIn('status', $done))
                ->orWhere(fn (Builder $l) => $l->whereDoesntHave('restockOrder')->where($legacyDone)->whereNot($customized))),
            // legacy_restock is NULL on a new-system invoice — "NOT IN (…)" alone would drop those rows
            'not_raised' => $query->whereDoesntHave('restockOrder')->whereNull('expo_sale_id')
                ->where(fn (Builder $q) => $q->whereNull('legacy_restock')->orWhereNotIn('legacy_restock', ['ordered', 'approved']))
                ->whereNot($customized),
            default => $query,
        };
    }

    /** Badge text for the restock column. */
    protected static function restockState(RedemptionInvoice $record): string
    {
        if ($record->expo_sale_id !== null) {
            return 'Expo — no restock';
        }
        if ($record->restockOrder === null && static::isCustomized($record)) {
            return 'Customized — no restock';
        }
        if ($record->restockOrder === null && static::restockedInLegacy($record)) {
            return 'Re-Stocked';   // bought back from HQ in legacy (ORDERED / APPROVED there)
        }
        if ($record->restockOrder === null && ($original = static::copyOf($record)) !== null) {
            return 'Copy of ' . $original->invoice_no . ' — no restock';
        }
        if ($record->restockOrder?->status === 'approved' && $record->restockOrder->stock_given_manually) {
            return 'Given manually';
        }
        // board 2026-12-27: the dealer took the invoice amount in its branch Digi cash instead of the stock
        if ($record->restockOrder?->wantsDigiCash() && in_array($record->restockOrder->status, ['approved', 'pending'], true)) {
            return $record->restockOrder->status === 'approved' ? 'Paid to Digi cash' : 'Pending — Digi cash';
        }

        return match ($record->restockOrder?->status) {
            'approved' => 'Re-Stocked',
            'pending' => 'Pending',
            'rejected' => 'Rejected',
            'cancelled' => 'Cancelled',
            'in_transit', 'delivered', 'billed' => 'Re-Stocked',
            default => 'Not raised',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRedemptionInvoices::route('/'),
        ];
    }
}
