<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\SalesInvoiceResource\Pages;
use App\Filament\Resources\SalesInvoiceResource\RelationManagers;
use App\Models\SalesInvoice;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class SalesInvoiceResource extends BaseResource
{
    use BranchScoped;
    protected static ?string $model = SalesInvoice::class;

    protected static ?string $navigationGroup = 'Sales & Contracts';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    // Board 2026-11-15: the register of bills is called "Manage Sales".
    protected static ?string $navigationLabel = 'Manage Sales';

    protected static ?string $pluralModelLabel = 'Manage Sales';

    protected static ?string $modelLabel = 'Sale';

    /**
     * Board 2026-10-31 (8 / 16): a sales invoice is never edited and never deleted. It can
     * only be CANCELLED (super admin), which restores stock and reverses every activity of
     * the bill; dealer logins just see their own bills.
     */
    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canCreate(): bool
    {
        return false;   // bills are raised on Trade → Sales
    }

    /** How a bill was paid (sales_invoices.payment_type). */
    public const PAY_MODES = [
        'cash' => 'Cash',
        \App\Services\SalesService::PAY_WALLET => "Distributor's cash wallet",
        \App\Services\SalesService::PAY_PARTIAL => 'Partial wallet',
        'online' => 'Online',
        'upi' => 'UPI',
        'cheque' => 'Cheque',
        'fx' => 'FX',
    ];

    /** "Wallet ₹8,000.00 (LJT01) + branch cash ₹2,000.00" of a bill a cash wallet paid in part. */
    public static function walletSplit(SalesInvoice $r): ?string
    {
        if ($r->payment_type !== \App\Services\SalesService::PAY_PARTIAL) {
            return null;
        }
        $base = round((float) $r->grand_total * ((float) ($r->fx_rate ?: 1)), 2);

        return 'Wallet ₹' . \App\Support\Money::group((float) $r->wallet_paid)
            . ($r->walletMember ? ' (' . $r->walletMember->member_code . ')' : '')
            . ' + branch cash ₹' . \App\Support\Money::group(max(0.0, $base - (float) $r->wallet_paid));
    }

    public static function canCancel(SalesInvoice $record): bool
    {
        return (bool) auth()->user()?->isSuperAdmin() && $record->status !== 'cancelled';
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('invoice_no')
                    ->required()
                    ->maxLength(40),
                Forms\Components\DatePicker::make('date')
                    ->required(),
                Forms\Components\TextInput::make('customer_member_id')
                    ->label('Distributor ID')
                    ->numeric(),
                Forms\Components\TextInput::make('customer_name')
                    ->label('Distributor name')
                    ->maxLength(200),
                Forms\Components\TextInput::make('branch_id')
                    ->numeric(),
                Forms\Components\TextInput::make('cross_total')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('discount')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('net_total')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('sgst')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('cgst')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('grand_total')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('received')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('payment_type')
                    ->required(),
                Forms\Components\Placeholder::make('wallet_split')->label('Paid by')
                    ->visible(fn (?SalesInvoice $record) => $record && static::walletSplit($record) !== null)
                    ->content(fn (?SalesInvoice $record) => $record ? static::walletSplit($record) : null),
                Forms\Components\TextInput::make('remarks')
                    ->required(),
                // Cart items — the sale's actual lines, editable like the Sales screen
                // until the invoice's stock QR is redeemed (canEdit gate above).
                Forms\Components\Section::make('Cart items')->schema([
                    Forms\Components\Repeater::make('lines')
                        ->relationship()
                        ->columns(5)
                        ->schema([
                            Forms\Components\TextInput::make('description')->columnSpan(2),
                            Forms\Components\TextInput::make('qty')->label('Qty / weight')->numeric(),
                            Forms\Components\TextInput::make('making')->numeric(),
                            Forms\Components\TextInput::make('wastage')->numeric(),
                            Forms\Components\TextInput::make('line_total')->numeric()->required(),
                        ])
                        ->addActionLabel('Add item')
                        ->defaultItems(0),
                ])->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Board 2026-12-09: the search box finds any detail of a bill — see WideSearch.
                Tables\Columns\TextColumn::make('invoice_no')
                    ->searchable(query: fn (Builder $query, string $search) => \App\Filament\Support\WideSearch::apply($query, $search, [
                        'customer' => ['member_code', 'name', 'phone'], 'plan' => ['code', 'json:name'],
                        'branch' => ['name', 'city', 'phone', 'incharge'],
                    ])),
                // Contract-only schemes (is_invoice = false, e.g. P210/P200/P212/P202)
                // record the billing here for accounting, but issue no tax invoice —
                // the customer's document is the contract.
                Tables\Columns\TextColumn::make('document')
                    ->label('Document')
                    ->badge()
                    ->state(fn ($record) => $record->plan?->is_invoice ?? true ? 'Tax invoice' : 'Contract only')
                    ->color(fn (string $state) => $state === 'Tax invoice' ? 'success' : 'warning'),
                Tables\Columns\TextColumn::make('date')
                    ->date()
                    ->sortable(),
                // Board 2026-11-17: no internal Distributor ID; the name carries the user id,
                // the contact number sits beside it, and the branch is named in full.
                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Distributor')
                    ->formatStateUsing(fn ($state, SalesInvoice $record) => trim((string) ($record->customer?->name ?: $state))
                        . ($record->customer?->member_code ? ' (' . $record->customer->member_code . ')' : ''))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $w) => $w
                        ->where('sales_invoices.customer_name', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn (Builder $m) => $m->where('member_code', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%")))),
                Tables\Columns\TextColumn::make('customer.phone')
                    ->label('Contact Number')
                    // dealer logins see a distributor's phone masked (board 2026-10-31 item 19)
                    ->formatStateUsing(fn ($state) => auth()->user()?->isDistributor() ? \App\Support\Mask::phone($state) : $state)
                    ->placeholder('—')
                    ->searchable(),
                Tables\Columns\TextColumn::make('buyer_gst')->label('B2B / B2C')->badge()
                    ->getStateUsing(fn ($record) => $record->buyer_gst ? 'B2B' : 'B2C')
                    ->color(fn ($state) => $state === 'B2B' ? 'info' : 'gray')
                    ->tooltip(fn ($record) => $record->buyer_gst)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('branch.name')
                    ->label('Billing Branch')
                    // name / city / phone / in-charge (board 2026-11-17) — many dealer branches
                    // share the name "LORD JEWELLER", so the name alone does not say which one
                    ->formatStateUsing(fn ($state, SalesInvoice $record) => implode(' / ', array_filter([
                        trim((string) $state), trim((string) $record->branch?->city),
                        trim((string) $record->branch?->phone), trim((string) $record->branch?->incharge),
                    ])))
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search) => $query->orWhereHas('branch', fn (Builder $b) => $b
                        ->where('name', 'like', "%{$search}%")->orWhere('city', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")->orWhere('incharge', 'like', "%{$search}%")))
                    ->sortable(),
                // Hidden by default (board 2026-11-17) — still one click away under the
                // column toggle and always on the View popup.
                Tables\Columns\TextColumn::make('cross_total')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('discount')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('net_total')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('sgst')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('cgst')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('currency_code')
                    ->label('Ccy')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('grand_total')
                    ->money(fn ($record) => $record->currency_code ?: 'INR')   // shown in the invoice's own currency
                    ->sortable(),
                Tables\Columns\TextColumn::make('received')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('payment_type')->label('Pay mode')
                    ->formatStateUsing(fn (?string $state) => static::PAY_MODES[$state] ?? ucfirst((string) $state))
                    ->description(fn (SalesInvoice $r) => static::walletSplit($r)),
                Tables\Columns\TextColumn::make('remarks'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (?string $state) => ucfirst((string) ($state ?: 'active')))
                    ->color(fn (?string $state) => $state === 'cancelled' ? 'danger' : 'success')
                    ->description(fn (SalesInvoice $r) => $r->status === 'cancelled' && $r->cancelled_at
                        ? 'Cancelled ' . $r->cancelled_at->format('d M Y') . ($r->cancel_reason ? ' — ' . $r->cancel_reason : '')
                        : null),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'branch', 'plan', 'walletMember']))
            ->recordClasses(fn (SalesInvoice $r) => $r->status === 'cancelled' ? 'opacity-60 line-through' : null)
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(['active' => 'Active', 'cancelled' => 'Cancelled']),
                // Board 2026-12-09: cash sales apart from the ones paid out of a distributor's wallet.
                Tables\Filters\SelectFilter::make('payment_type')->label('Pay mode')->options(static::PAY_MODES)->multiple(),
                \App\Filament\Support\CommonFilters::branch(),
                \App\Filament\Support\CommonFilters::dateRange('date', 'Billed'),
                Tables\Filters\TernaryFilter::make('b2b')
                    ->label('B2B / B2C')
                    ->placeholder('All')
                    ->trueLabel('B2B (buyer GSTIN)')
                    ->falseLabel('B2C (consumer)')
                    ->queries(
                        true: fn ($q) => $q->whereNotNull('buyer_gst'),
                        false: fn ($q) => $q->whereNull('buyer_gst'),
                    ),
                Tables\Filters\TernaryFilter::make('redeemed')
                    ->label('Redeemed')
                    ->placeholder('All')
                    ->trueLabel('Redeemed')
                    ->falseLabel('Not redeemed')
                    ->queries(
                        true: fn ($q) => $q->whereHas('redemptionInvoices'),
                        false: fn ($q) => $q->whereDoesntHave('redemptionInvoices'),
                    ),
                Tables\Filters\TernaryFilter::make('is_invoice')
                    ->label('Document')
                    ->placeholder('All')
                    ->trueLabel('Tax invoice')
                    ->falseLabel('Contract only')
                    ->queries(
                        true: fn ($q) => $q->whereHas('plan', fn ($p) => $p->where('is_invoice', true)),
                        false: fn ($q) => $q->whereHas('plan', fn ($p) => $p->where('is_invoice', false)),
                    ),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->modalWidth('5xl'),
                // "Delete" = CANCEL (board 2026-10-31 item 8): stock comes back, contract /
                // coupons / incentive / margins / volumes / QR of the bill are reversed.
                Tables\Actions\Action::make('cancelInvoice')
                    ->label('New Close')   // board 2026-11-25: was "Cancel invoice"
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SalesInvoice $r) => static::canCancel($r))
                    ->requiresConfirmation()
                    ->modalHeading(fn (SalesInvoice $r) => 'New Close — cancel invoice ' . $r->invoice_no)
                    ->modalDescription(fn (SalesInvoice $r) => ($why = app(\App\Services\SalesCancelService::class)->blocker($r))
                        ? 'This bill cannot be cancelled: ' . $why
                        : 'The sold stock returns to the branch; the contract, promotional coupons, sales incentive lines, dealer margins, network volumes and the stock QR of this bill are reversed. The bill stays on record as CANCELLED. This cannot be undone.')
                    ->form(fn (SalesInvoice $r) => app(\App\Services\SalesCancelService::class)->blocker($r) ? [] : [
                        Forms\Components\Textarea::make('reason')->label('Reason for cancellation')->required()->rows(2)->maxLength(255),
                        // Legacy "delete entire member data" (user 2026-11-11): the admin decides
                        // whether the member profile is still needed.
                        Forms\Components\Checkbox::make('delete_member')
                            ->label(fn () => 'Also delete the member profile' . ($r->customer ? ' — ' . $r->customer->member_code . ' ' . $r->customer->name : ''))
                            ->disabled(fn () => app(\App\Services\SalesCancelService::class)->memberDeleteBlocker($r) !== null)
                            ->helperText(fn () => ($why = app(\App\Services\SalesCancelService::class)->memberDeleteBlocker($r))
                                ? 'Not possible: ' . $why . ' To remove the profile anyway, close this and use "Force Close(Old)" on this row.'
                                : 'Tick only when this member was enrolled by mistake. The profile is moved to the deleted-members store and removed from the live data; leave unticked to keep the member.'),
                    ])
                    ->modalSubmitAction(fn ($action, SalesInvoice $r) => app(\App\Services\SalesCancelService::class)->blocker($r) ? $action->hidden() : $action)
                    ->action(function (SalesInvoice $r, array $data) {
                        try {
                            $deleteMember = (bool) ($data['delete_member'] ?? false);
                            app(\App\Services\SalesCancelService::class)->cancel($r, auth()->id(), $data['reason'] ?? null, $deleteMember);
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()
                                ->title('Invoice not cancelled')->body($e->getMessage())->persistent()->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title('Invoice ' . $r->invoice_no . ' cancelled')
                            ->body('Stock restored; contract, coupons, incentive, margins and QR reversed.'
                                . ($deleteMember ? ' Member profile deleted.' : ''))->send();
                    }),
                // User 2026-11-22: the profile is still needed by other bills / paid coupons / a
                // redeemed QR → FORCE DELETE. Every value issued against the member is shown first;
                // what cannot be reversed is charged to the cash stock of the issuing branch.
                Tables\Actions\Action::make('forceDeleteMember')
                    ->label('Force Close(Old)')   // board 2026-11-25: was "Force Delete"
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->visible(fn (SalesInvoice $r) => (bool) auth()->user()?->isSuperAdmin() && $r->customer_member_id && $r->customer !== null)
                    ->modalWidth('7xl')
                    ->modalHeading(fn (SalesInvoice $r) => 'Force Close(Old) — bill ' . $r->invoice_no . ' · ' . $r->customer?->member_code . ' ' . $r->customer?->name)
                    ->modalDescription('Check every value below before you confirm. The settlement of a force-closed contract is done afterwards, on the Settlements page.')
                    ->form(fn (SalesInvoice $r) => [
                        // User 2026-11-25: unticked = THIS contract only (the member stays);
                        // ticked = the member and all their other contracts go too.
                        Forms\Components\Checkbox::make('delete_all')
                            ->label('Delete the member + the rest of their contracts — ' . $r->customer?->member_code . ' ' . $r->customer?->name)
                            ->helperText('Unticked: only this bill / contract (' . $r->invoice_no . ') is force closed and the member stays. Ticked: ALL bills and contracts of the member are closed and the profile is removed.')
                            ->live(),
                        Forms\Components\Placeholder::make('statement')->label('')
                            ->content(fn (Forms\Get $get) => new \Illuminate\Support\HtmlString(view('filament.modals.member-force-delete', [
                                's' => app(\App\Services\MemberForceDeleteService::class)->statement($r->customer, $get('delete_all') ? null : $r),
                            ])->render())),
                        Forms\Components\Textarea::make('reason')->label('Reason for the force delete')->required()->rows(2)->maxLength(255),
                        Forms\Components\Checkbox::make('confirmed')
                            ->label(fn (Forms\Get $get) => 'I have checked the values above. Take back what is in the wallets, charge the rest to the cash stock of the issuing branch (it may go below zero) and '
                                . ($get('delete_all') ? 'cancel every bill and delete this member.' : 'force close this contract only — the member stays.'))
                            ->accepted()
                            ->validationMessages(['accepted' => 'Tick the box to confirm the force delete.']),
                    ])
                    ->modalSubmitActionLabel('Force Close(Old)')
                    ->action(function (SalesInvoice $r, array $data) {
                        $member = $r->customer;
                        $all = (bool) ($data['delete_all'] ?? false);
                        try {
                            abort_unless((bool) auth()->user()?->isSuperAdmin(), 403, 'Only the super admin can force delete.');
                            abort_unless(($data['confirmed'] ?? false) === true, 422, 'Tick the box to confirm the force delete.');
                            $svc = app(\App\Services\MemberForceDeleteService::class);
                            $done = $all
                                ? $svc->delete($member, auth()->id(), (string) ($data['reason'] ?? ''))
                                : $svc->closeContract($r, auth()->id(), (string) ($data['reason'] ?? ''));
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()
                                ->title($all ? 'Member not deleted' : 'Contract not closed')->body($e->getMessage())->persistent()->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title($all ? $member->member_code . ' force deleted' : 'Bill ' . $r->invoice_no . ' force closed')
                            ->body(count($done['bills']) . ' bill(s) / contract(s) closed. ₹' . \App\Support\Money::group($done['totals']['recover'])
                                . ' taken back from wallets. The stock went to Head Office; the branch stock was not deducted.'
                                . ($done['settlements'] ? ' Settle the force-closed contract(s) on the Settlements page.' : ''))
                            ->persistent()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSalesInvoices::route('/'),
        ];
    }
}
