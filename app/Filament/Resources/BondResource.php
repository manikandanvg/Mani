<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\BondResource\Pages;
use App\Filament\Resources\BondResource\RelationManagers;
use App\Models\Bond;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class BondResource extends BaseResource
{
    // Distributors see (and show QRs for) their own branch's bonds; HQ sees all.
    use BranchScoped;
    protected static ?string $model = Bond::class;

    protected static ?string $navigationGroup = 'Sales & Contracts';

    protected static ?int $navigationSort = 1;

    // Board 2026-10-24: a bond is shown as a "Contract" (the MemberContract register is "Settlements").
    protected static ?string $navigationLabel = 'Contracts';

    protected static ?string $modelLabel = 'Contract';

    protected static ?string $pluralModelLabel = 'Contracts';

    protected static ?string $navigationIcon = 'heroicon-o-document-check';

    /**
     * Board fix 2026-08-09: a bond is a financial instrument — dealer logins may view,
     * print contracts and send QRs, but never edit or delete. Enforced here (not just
     * hidden buttons) so direct URLs are rejected too.
     */
    /**
     * Board 2026-11-15: nobody edits or deletes a contract from this list — Head Office
     * included. A wrong bill is cancelled from Manage Sales, which reverses everything.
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

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('member_id')
                    ->required()
                    ->numeric(),
                Forms\Components\TextInput::make('plan_id')
                    ->required()
                    ->numeric(),
                Forms\Components\TextInput::make('branch_id')
                    ->numeric(),
                Forms\Components\TextInput::make('product_id')
                    ->numeric(),
                Forms\Components\DatePicker::make('bond_date')
                    ->required(),
                Forms\Components\TextInput::make('value')
                    ->required()
                    ->numeric(),
                Forms\Components\TextInput::make('invoice_no')
                    ->maxLength(40),
                Forms\Components\TagsInput::make('lvlcom')
                    ->helperText('Captured per-level commission amounts'),
                Forms\Components\TextInput::make('cbc_value')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\TextInput::make('cbc_count')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\TextInput::make('cbc_issued')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\TextInput::make('lvlcom_count')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\TextInput::make('lvlcom_issued')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\TextInput::make('epin_value')
                    ->required()
                    ->numeric()
                    ->default(0.00),
                Forms\Components\DatePicker::make('return_date'),
                Forms\Components\TextInput::make('mou_id')
                    ->numeric(),
                Forms\Components\Select::make('status')
                    ->options(['active' => 'Active', 'closed' => 'Closed', 'cancelled' => 'Cancelled'])
                    ->default('active')
                    ->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Surface soonest-to-expire bonds first for renewal awareness.
            ->defaultSort('bond_date', 'asc')
            ->columns([
                // User 2026-11-15: the contract number, first on the row (copyable, searchable).
                // Board 2026-12-09: the search box finds any detail of a contract — see WideSearch.
                Tables\Columns\TextColumn::make('memberContract.contract_no')->label('Contract No')
                    ->searchable(query: fn (Builder $query, string $search) => \App\Filament\Support\WideSearch::apply($query, $search, [
                        'member' => ['member_code', 'name', 'phone'], 'plan' => ['code', 'json:name'],
                        'branch' => ['name', 'city', 'phone', 'incharge'], 'memberContract' => ['contract_no', 'status'],
                    ]))
                    ->copyable()->placeholder('—')->weight('bold'),
                Tables\Columns\TextColumn::make('invoice_no')->label('Invoice')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('member.name')->label('Distributor')->searchable(),
                // Board 2026-12-09: User ID and phone in columns of their own, so the Excel export carries them.
                Tables\Columns\TextColumn::make('member.member_code')->label('User ID')->searchable()->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('member.phone')->label('Phone Number')->placeholder('—')->searchable()
                    // dealer logins see a distributor's phone masked (board 2026-10-31 item 19)
                    ->formatStateUsing(fn ($state) => auth()->user()?->isDistributor() ? \App\Support\Mask::phone($state) : $state),
                Tables\Columns\TextColumn::make('plan.code')->label('Scheme')->sortable()
                    ->description(fn (Bond $r) => \App\Support\Translatable::pick($r->plan?->name)),
                Tables\Columns\TextColumn::make('value')->baseMoney()->sortable(),
                Tables\Columns\TextColumn::make('bond_date')->label('Start')->date()->sortable(),
                Tables\Columns\TextColumn::make('expires_on')
                    ->label('Expiry')
                    ->state(fn (Bond $r) => $r->expires_on)
                    ->date()
                    ->badge()
                    ->color(fn (Bond $r) => match (true) {
                        ! $r->expires_on => 'gray',
                        $r->expires_on->isPast() => 'danger',
                        $r->expires_on->lte(now()->addDays(30)) => 'warning',
                        default => 'success',
                    })
                    ->description(fn (Bond $r) => $r->expires_on?->diffForHumans()),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn ($state) => match ($state) {
                        'active' => 'success', 'cancelled' => 'danger', default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Board 2026-10-31 (6): the list opens on ACTIVE contracts; clear the filter for all.
                Tables\Filters\SelectFilter::make('status')
                    ->options(['active' => 'Active', 'closed' => 'Closed', 'cancelled' => 'Cancelled'])
                    ->default('active'),
                Tables\Filters\SelectFilter::make('plan_id')->label('Scheme')
                    ->options(fn () => \App\Models\Plan::orderBy('code')->get()
                        ->mapWithKeys(fn ($p) => [$p->id => trim($p->code . ' — ' . (\App\Support\Translatable::pick($p->name) ?? ''))])->all())
                    ->searchable(),
            ])
            ->actions([
                Tables\Actions\Action::make('contract')
                    ->label('Contract')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (Bond $record) => (bool) $record->plan?->is_contract)
                    ->url(fn (Bond $record) => route('contract.pdf', $record))
                    ->openUrlInNewTab(),
                // Redeemable Stock QR — click to view (minted on first view, one per bond).
                // Both QR actions only exist for plans flagged is_redeem (schema v2).
                Tables\Actions\Action::make('redeemableQr')
                    ->label('Show QR')
                    ->icon('heroicon-o-qr-code')
                    ->color('warning')
                    ->visible(fn (Bond $record) => (bool) $record->plan?->is_redeem)
                    ->modalHeading('Redeemable Stock QRs')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function (Bond $record) {
                        $svc = app(\App\Services\Qr\RedeemableQrService::class);
                        $svc->forBond($record);   // guarantees the billing QR exists

                        // ALL of the bond's QRs — billing first, then every renewal QR
                        // (board 2026-08-10: renewal QRs were minted but never shown).
                        $qrs = \App\Models\RedeemableQr::where('bond_id', $record->id)
                            ->orderBy('id')
                            ->get()
                            ->values()
                            ->map(fn ($qr, $i) => [
                                'qr' => $qr,
                                'imageUrl' => $svc->imageUrl($qr),
                                // PLUS2-style plans have no billing QR — their one QR
                                // arrives with the first renewal.
                                'label' => match (true) {
                                    $record->plan?->rd_qr_on === 'first_renewal' => 'First-renewal QR — ' . $qr->created_at?->format('d M Y'),
                                    $i === 0 => 'Billing QR',
                                    default => "Renewal QR #{$i} — " . $qr->created_at?->format('d M Y'),
                                },
                            ]);

                        // Mode-A (gold/silver purchase) QRs redeem ONLY at the billing
                        // branch; savings (Mode-B) QRs redeem at any dealer.
                        $branchLocked = app(\App\Services\Redeem\RedemptionService::class)
                            ->isMetalPurchasePlan($record->plan);

                        return view('filament.redeemable-qr-list', [
                            'qrs' => $qrs,
                            'oldSystem' => $record->isFromOldSystem(),
                            'redeemNote' => $branchLocked
                                ? 'Redeemable ONLY at the billing branch — ' . ($record->branch?->name ?? 'the issuing branch')
                                    . '. An OTP to the registered mobile is required to complete redemption.'
                                : 'Scan to redeem at any Lord Jeweller dealer. An OTP to the registered mobile is required to complete redemption.',
                        ]);
                    }),
                // Board 2026-11-15: Send WhatsApp, Edit and bulk delete are removed from Contracts.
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
            'index' => Pages\ListBonds::route('/'),
            'edit' => Pages\EditBond::route('/{record}/edit'),
        ];
    }
}
