<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Resources\MemberContractResource\Pages;
use App\Models\MemberContract;
use App\Support\Translatable;
use Filament\Resources\Resource;
use Filament\Forms;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only register of member CONTRACTS (created at billing for is_contract plans).
 * Exists chiefly so the settlement engine's outcomes are visible and actionable:
 * 'matured' contracts await the manual withdraw/renewal decision (dealerships check
 * opening stock by hand); 'closed' ones were settled automatically.
 */
class MemberContractResource extends BaseResource
{
    protected static ?string $model = MemberContract::class;

    protected static ?string $navigationGroup = 'Sales & Contracts';

    protected static ?string $navigationLabel = 'Settlements';

    protected static ?string $modelLabel = 'Settlement';

    protected static ?string $pluralModelLabel = 'Settlements';

    protected static ?string $navigationIcon = 'heroicon-o-document-duplicate';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    /** Matured contracts need a human decision — surface the count on the nav item. */
    public static function getNavigationBadge(): ?string
    {
        // a dealer counts its own branch's contracts only (user 2026-12-06)
        $n = static::getEloquentQuery()->where('status', 'matured')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Board / user 2026-11-25: a branch whose scheme has the Settlement switched off (Plans →
     * "Settlement access"; Reseller, Sub Dealer and Area Distributor to begin with) does not get
     * this page at all — neither in the menu nor by its address.
     */
    protected static function branchMayAccess(): bool
    {
        $user = auth()->user();
        if (! $user || ! method_exists($user, 'isDistributor') || ! $user->isDistributor() || ! $user->branch_id) {
            return true;
        }

        return (bool) \App\Models\Branch::find($user->branch_id)?->canAccessSettlement();
    }

    public static function canAccess(): bool
    {
        return static::branchMayAccess() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::branchMayAccess() && parent::shouldRegisterNavigation();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['member', 'plan', 'branch', 'bond', 'carriedInto', 'carriedFrom', 'settlements.qr.redemptionInvoices.branch',
            'rdSettlement.qr.redemptionInvoices.branch', 'closure']);

        // Branch scope: a distributor login sees only its own branch's contracts.
        $user = auth()->user();
        if ($user && method_exists($user, 'isDistributor') && $user->isDistributor() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            // User 2026-11-19: every contract, in sequence — earliest end date first, so the
            // expired ones lead and the next to expire follow.
            ->defaultSort(fn (Builder $query) => $query->orderBy('end_date')->orderBy('id'))
            ->columns([
                // Board 2026-12-09: the search box finds any detail of a contract — see WideSearch.
                Tables\Columns\TextColumn::make('contract_no')->label('Contract')->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => \App\Filament\Support\WideSearch::apply($query, $search, [
                        'member' => ['member_code', 'name', 'phone'], 'plan' => ['code', 'json:name'],
                        'branch' => ['name', 'city', 'phone', 'incharge'], 'closure' => ['member_code', 'member_name', 'member_phone'],
                    ])),
                // a force-closed contract of a DELETED member keeps the names on its closure row (user 2026-11-25)
                Tables\Columns\TextColumn::make('member.member_code')->label('User ID')->sortable()->placeholder('—')
                    ->state(fn (MemberContract $r) => $r->member?->member_code ?? $r->closure?->member_code)
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('member', fn ($m) => $m->where('member_code', 'like', "%{$search}%"))
                        ->orWhereHas('closure', fn ($c) => $c->where('member_code', 'like', "%{$search}%"))),
                Tables\Columns\TextColumn::make('member.name')->label('Distributor')
                    ->state(fn (MemberContract $r) => $r->member?->name ?? $r->closure?->member_name)
                    ->description(fn (MemberContract $r) => ! $r->member && $r->closure ? __('Member deleted') : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('member', fn ($m) => $m->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('closure', fn ($c) => $c->where('member_name', 'like', "%{$search}%"))),
                Tables\Columns\TextColumn::make('member.phone')->label('Phone')->placeholder('—')
                    ->state(fn (MemberContract $r) => $r->member?->phone ?? $r->closure?->member_phone)
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('member', fn ($m) => $m->where('phone', 'like', "%{$search}%"))
                        ->orWhereHas('closure', fn ($c) => $c->where('member_phone', 'like', "%{$search}%"))),
                Tables\Columns\TextColumn::make('plan.code')->label('Scheme')
                    ->description(fn (MemberContract $r) => Translatable::pick($r->plan?->name))
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount')->baseMoney()->sortable(),
                Tables\Columns\TextColumn::make('start_date')->label('Start')->date()->sortable(),
                Tables\Columns\TextColumn::make('end_date')->label('End')->date()->sortable(),
                // User 2026-12-17: the interim settlement of a 24-month contract (12 months + 1 month).
                Tables\Columns\TextColumn::make('interim_date')->label('Interim date')->date()->placeholder('—')
                    ->state(fn (MemberContract $r) => \App\Services\ContractSettlementService::interimDate($r))
                    ->sortable(query: function (Builder $query, string $direction) {
                        // contracts without an interim date stay at the bottom either way
                        $ids = static::interimPlans()->keys()->map(fn ($id) => (int) $id)->implode(',') ?: '0';

                        return $query->orderByRaw('CASE WHEN plan_id IN (' . $ids . ') THEN 0 ELSE 1 END')
                            ->orderBy('start_date', $direction === 'desc' ? 'desc' : 'asc');
                    }),
                // Board 2026-12-09: the end date — G11 Gold Saving one month after it.
                Tables\Columns\TextColumn::make('settlement_date')->label('Settlement date')->date()
                    ->state(fn (MemberContract $r) => $r->settlementDate())
                    ->sortable(query: function (Builder $query, string $direction) {
                        $rd = \App\Models\Plan::where('type', 'rd')->pluck('id')->map(fn ($id) => (int) $id)->implode(',') ?: '0';

                        return $query->orderByRaw('CASE WHEN plan_id IN (' . $rd . ') THEN DATE_ADD(end_date, INTERVAL '
                            . \App\Services\ContractSettlementService::GOLD_SAVING_SETTLEMENT_GAP_MONTHS . ' MONTH) ELSE end_date END '
                            . ($direction === 'desc' ? 'desc' : 'asc'));
                    }),
                Tables\Columns\TextColumn::make('settled_on')->label('Settled')->date()->sortable()
                    ->placeholder('—'),
                // User 2026-11-25: the page says what each contract is — running, expired, closed
                // or force closed — and since when.
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (?string $state, MemberContract $r) => static::stateLabel($r))
                    ->description(fn (MemberContract $r) => match (true) {
                        $r->status === 'force_closed' => 'on ' . ($r->force_closed_on?->format('d M Y') ?? '—'),
                        $r->isCarriedOver() => 'into ' . ($r->carriedInto?->contract_no ?? '—') . ' on ' . ($r->carried_on?->format('d M Y') ?? '—'),
                        $r->carriedFrom->isNotEmpty() => 'carries ' . $r->carriedFrom->pluck('contract_no')->implode(', '),
                        $r->status === 'closed' && $r->settled_on => 'on ' . \Illuminate\Support\Carbon::parse($r->settled_on)->format('d M Y'),
                        $r->status !== 'cancelled' && $r->isExpired() && $r->end_date => 'ended ' . $r->end_date->format('d M Y'),
                        default => null,
                    })
                    ->color(fn (?string $state, MemberContract $r) => match (true) {
                        $state === 'force_closed' => 'danger',
                        $state === 'active' && ! $r->isExpired() => 'success',
                        $state === 'matured', $state === 'active' => 'warning',
                        default => 'gray',
                    }),
                // Board phase 2 (2026-08-28): the admin-entered settlement credited to the wallet.
                Tables\Columns\TextColumn::make('settlement_amount')
                    ->label('Settlement')
                    ->state(fn (MemberContract $r) => ($r->settlements->sum('amount') + (float) ($r->rdSettlement?->worth ?? 0)
                        + (float) ($r->closure?->paid_amount ?? 0)) ?: null)
                    ->summarize(Tables\Columns\Summarizers\Summarizer::make()->label('Total settled')
                        ->using(fn (\Illuminate\Database\Query\Builder $query) => '₹' . \App\Support\Money::group(
                            (float) \Illuminate\Support\Facades\DB::table('contract_settlements')
                                ->whereIn('member_contract_id', $query->clone()->select('id'))->sum('amount')
                            + (float) \Illuminate\Support\Facades\DB::table('rd_settlements')
                                ->whereIn('member_contract_id', $query->clone()->select('id'))->sum('worth')
                            + (float) \Illuminate\Support\Facades\DB::table('closure_settlements')
                                ->whereIn('member_contract_id', $query->clone()->select('id'))->sum('paid_amount'))))
                    ->description(fn (MemberContract $r) => match (true) {
                        $r->closure?->status === 'paid' => 'Force closed · settled ' . ($r->closure->paid_on?->format('d M Y') ?? '')
                            . ($r->closure->paid_note ? ' · ' . $r->closure->paid_note : ''),
                        (bool) $r->rdSettlement => ($r->rdSettlement->mode === 'manual' ? 'Settled manually (no QR)' : ucfirst($r->rdSettlement->metal) . ' QR')
                            . ' · ' . $r->rdSettlement->dues_paid . '/' . $r->rdSettlement->dues_total . ' dues'
                            . ($r->rdSettlement->coins_missing ? ' · ' . $r->rdSettlement->coins_missing . ' coin(s) not returned' : ''),
                        $r->settlements->contains(fn ($s) => in_array($s->mode, ['gold_qr', 'manual'], true)) => $r->settlements
                            ->map(fn ($s) => ($s->mode === 'manual' ? 'Manual (no QR)' : 'Gold QR') . ' · ' . ($s->stage ?: 'settled'))->implode(' + '),
                        $r->settlements->isNotEmpty() => 'Cash wallet',
                        default => null,
                    })
                    ->formatStateUsing(fn ($state) => $state ? '₹' . \App\Support\Money::group((float) $state) : null)
                    ->placeholder(fn (MemberContract $r) => match (true) {
                        $r->isCarriedOver() => 'Carried over into ' . ($r->carriedInto?->contract_no ?? 'the follow-on contract'),
                        $r->status === 'force_closed' => __('Force closed — not settled'),
                        $r->isExpired() => __('Expired — not settled'),
                        default => '—',
                    })
                    ->color('success'),
                // User 2026-11-19: once the settlement QR is redeemed, its tax invoice shows here
                // (click = the invoice PDF), with the branch that redeemed it.
                Tables\Columns\TextColumn::make('redeemed_invoice')
                    ->label('Redeemed invoice')
                    ->state(function (MemberContract $r) {
                        $qrs = $r->settlements->pluck('qr')->push($r->rdSettlement?->qr)->filter();
                        $invoices = $qrs->flatMap->redemptionInvoices;
                        if ($invoices->isNotEmpty()) {
                            return $invoices->map(fn ($i) => '<a href="' . e(route('redemption.pdf', $i)) . '" target="_blank" class="text-primary-600 underline">'
                                . e($i->invoice_no) . '</a><div class="text-xs text-gray-500">' . e($i->branch?->name ?? '') . ' · '
                                . e(optional($i->created_at)->format('d M Y')) . '</div>')->implode('');
                        }

                        return $qrs->contains('status', 'pending') ? '<span class="text-xs text-gray-500">QR not redeemed yet</span>' : null;
                    })
                    ->html()
                    ->placeholder('—'),
                // Board 2026-12-02: what was returned on this contract (sales returns), with the date.
                Tables\Columns\TextColumn::make('sales_returns')
                    ->label('Sales returns')
                    ->state(fn (MemberContract $r) => static::salesReturnLines($r) ?: null)
                    ->listWithLineBreaks()
                    ->toggleable()
                    ->placeholder('—'),
            ])
            ->filters([
                // User 2026-11-19: the old system had no "settlement", so the page opens on ALL
                // contracts in sequence; the admin decides which to settle. (Was: closed / expired
                // only, board 2026-10-31.)
                Tables\Filters\SelectFilter::make('stage')
                    ->label('Show')
                    ->options([
                        'all' => 'All contracts',
                        'unsettled' => 'Expired — not settled here',
                        'closed' => 'Closed / expired contracts',
                        'upcoming' => 'Upcoming 30 days',
                        'due' => 'Settlement due (12th month / end)',
                        'matured' => 'Matured (needs decision)',
                        'active' => 'Running contracts',
                        'force_closed' => 'Force closed',
                        'force_unsettled' => 'Force closed — not settled',
                        'carried' => 'Carried over into a new contract',
                    ])
                    ->default('all')
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? 'all') {
                        // every scheme, Gold Saving included: ended, and no settlement made in this system
                        'unsettled' => $query->where('status', '!=', 'cancelled')
                            ->where(fn ($w) => $w->where('status', 'matured')->orWhereDate('end_date', '<', now()->toDateString()))
                            ->whereDoesntHave('settlements')->whereDoesntHave('rdSettlement')->whereNull('carried_into_id'),
                        'carried' => $query->whereNotNull('carried_into_id'),
                        'force_closed' => $query->where('status', 'force_closed'),
                        'force_unsettled' => $query->where('status', 'force_closed')->whereHas('closure', fn ($c) => $c->where('status', 'payable')),
                        'closed' => $query->where(fn ($w) => $w->whereIn('status', ['closed', 'matured', 'force_closed'])
                            ->orWhereDate('end_date', '<', now()->toDateString())),
                        'upcoming' => static::settlementUpcoming($query),
                        'due' => static::settlementDue($query),
                        'matured' => $query->where('status', 'matured'),
                        'active' => $query->where('status', 'active')->whereDate('end_date', '>=', now()->toDateString()),
                        default => $query,
                    }),
                Tables\Filters\Filter::make('expired')
                    ->label('Expired, awaiting settlement')
                    ->toggle()
                    ->query(fn (Builder $query) => $query
                        ->where(fn ($w) => $w->where('status', 'matured')
                            ->orWhere(fn ($x) => $x->where('status', '!=', 'closed')->whereDate('end_date', '<', now()->toDateString())))
                        ->whereDoesntHave('settlements')->whereNull('carried_into_id')),
                // Board 2026-11-15: the scheme by NAME (the code alone says nothing), and the branch
                // by its full name — searchable on name / in-charge / city / phone.
                Tables\Filters\SelectFilter::make('plan_id')
                    ->label('Scheme')
                    ->options(fn () => \App\Models\Plan::orderBy('code')->get()
                        ->mapWithKeys(fn ($p) => [$p->id => trim($p->code . ' — ' . (Translatable::pick($p->name) ?? ''))])->all())
                    ->searchable(),
                \App\Filament\Support\CommonFilters::branch('branch_id', false),
            ])
            ->actions([
                Tables\Actions\Action::make('pdf')
                    ->label('Contract PDF')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (MemberContract $record) => route('contract.pdf', $record->bond_id), shouldOpenInNewTab: true)
                    ->visible(fn (MemberContract $record) => $record->bond_id !== null),
                // Board phase 2 (2026-08-28): once a contract has EXPIRED, Head Office types the
                // settlement value; it goes straight to the distributor's cash wallet.
                Tables\Actions\Action::make('generate_settlement')
                    ->label('Generate settlement')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->modalHeading(fn (MemberContract $record) => 'Generate settlement — ' . $record->contract_no)
                    ->modalDescription(fn (MemberContract $record) => ($record->member?->name ?? 'Distributor')
                        . ' · ' . ($record->plan?->code ?? '') . ' · contract value ₹' . \App\Support\Money::group((float) $record->amount)
                        . ' · ended ' . ($record->end_date?->format('d M Y') ?? '—')
                        . '. The value entered below is credited to the distributor\'s cash wallet immediately.')
                    ->modalWidth('md')
                    ->form([
                        Forms\Components\TextInput::make('amount')
                            ->label('Settlement value (₹)')
                            ->numeric()->minValue(0.01)->required()
                            ->default(fn (MemberContract $record) => (float) $record->amount ?: null)
                            ->prefix('₹'),
                        Forms\Components\TextInput::make('note')->label('Note (optional)')->maxLength(255),
                    ])
                    ->visible(fn (MemberContract $record) => ! auth()->user()?->isDistributor()
                        && ! \App\Services\Rd\GoldSavingSettlementService::isGoldSaving($record)   // Gold Saving settles by QR, below
                        && ! \App\Services\ContractSettlementService::settlesByQr($record)          // Retailer / Wholesaler / Sub Dealer / G12: gold QR, below
                        && \App\Services\ContractSettlementService::canGenerate($record))
                    ->action(function (MemberContract $record, array $data) {
                        try {
                            $row = app(\App\Services\ContractSettlementService::class)
                                ->generate($record, (float) $data['amount'], $data['note'] ?? null, auth()->id());
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()
                                ->title('Could not generate settlement')->body($e->getMessage())->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title('Settlement credited')
                            ->body('₹' . \App\Support\Money::group((float) $row->amount) . ' added to '
                                . ($record->member?->name ?? 'the distributor') . "'s wallet.")
                            ->send();
                    }),
                // Lord's board 2026-11-15 — Retailer / Wholesaler / Sub Dealer / G12 Forward settle
                // with a REDEEMABLE GOLD QR worth bill × allocation % × settlement %.
                Tables\Actions\Action::make('settle_gold_qr')
                    ->label('Settle by Gold QR')
                    ->icon('heroicon-o-qr-code')
                    ->color('warning')
                    ->modalHeading(fn (MemberContract $record) => 'Settle by Gold QR — ' . $record->contract_no)
                    ->modalWidth('lg')
                    ->form(fn (MemberContract $record) => [
                        Forms\Components\Placeholder::make('summary')->label('')
                            ->content(fn () => self::qrSettlementSummary($record)),
                        // Board 2026-11-25: the popup names the branch — the dealer that billed the
                        // contract does the settlement; the QR is redeemed only there, or at Head Office.
                        Forms\Components\Placeholder::make('settling_branch')
                            ->label('Branch settling (redeems the QR)')
                            ->content(fn () => (\App\Models\Branch::whereKey(\App\Services\ContractSettlementService::homeBranchId($record))->value('name')
                                ?: 'Head Office') . ' — the settlement QR can be redeemed only there, or at Head Office.'),
                        // User 2026-11-15: the admin decides — interim or final — and when.
                        Forms\Components\Radio::make('stage')
                            ->label('Which settlement are you issuing?')
                            ->options(fn () => \App\Services\ContractSettlementService::stageOptions($record))
                            ->descriptions([
                                'interim' => 'The contract keeps running. The final settlement can be issued later — even the next day.',
                                'final' => 'Closes the contract and its bond. Nothing more can be settled on it afterwards.',
                            ])
                            ->default(fn () => \App\Services\ContractSettlementService::suggestedStage($record))
                            ->required(),
                        Forms\Components\TextInput::make('amount')
                            ->label('Approved settlement amount (₹)')
                            ->numeric()->minValue(0.01)->required()->prefix('₹')
                            ->default(fn () => \App\Services\ContractSettlementService::rule($record)['worth'] ?? null)
                            ->helperText('Pre-filled with the scheme rule. The gold QR is issued for the amount approved here, at the gold price of the day.'),
                        self::issueQrToggle($record),
                        Forms\Components\TextInput::make('note')->label('Note (optional)')->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Approve & issue Gold QR')
                    ->visible(fn (MemberContract $record) => ! auth()->user()?->isDistributor()
                        && ! \App\Services\Rd\GoldSavingSettlementService::isGoldSaving($record)
                        && \App\Services\ContractSettlementService::settlesByQr($record)
                        && \App\Services\ContractSettlementService::canGenerate($record))
                    ->action(function (MemberContract $record, array $data) {
                        try {
                            $row = app(\App\Services\ContractSettlementService::class)
                                ->generateQr($record, (float) $data['amount'], $data['note'] ?? null, auth()->id(), stage: $data['stage'] ?? null,
                                    issueQr: (bool) ($data['issue_qr'] ?? true));
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()
                                ->title('Could not settle')->body($e->getMessage())->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title($row->stage === 'final' ? 'Final settlement issued — contract closed' : 'Interim settlement issued')
                            ->body($row->mode === 'manual'
                                ? 'Recorded as settled manually for ₹' . \App\Support\Money::group((float) $row->amount) . ' — no QR issued.'
                                : 'Redeemable gold QR worth ₹' . \App\Support\Money::group((float) $row->amount)
                                    . ' issued to ' . ($record->member?->name ?? 'the distributor') . '.')
                            ->send();
                    }),
                // Board 2026-12-09 — G12 Forward: the old software "renewed" an ended contract by
                // opening a new one that carries the old amount plus a small top-up. The old contract
                // is closed without a settlement and linked to the new one, which is settled in full.
                Tables\Actions\Action::make('carry_over')
                    ->label('Carried over')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('gray')
                    ->modalHeading(fn (MemberContract $record) => 'Carried over into a new contract — ' . $record->contract_no)
                    ->modalDescription(fn (MemberContract $record) => ($record->member?->name ?? 'Distributor') . ' · ' . ($record->plan?->code ?? '')
                        . ' · ₹' . \App\Support\Money::group((float) ($record->bond?->epin_value ?: $record->amount))
                        . ' · ended ' . ($record->end_date?->format('d M Y') ?? '—')
                        . '. This contract is closed without a settlement; its amount is settled with the contract picked below.')
                    ->modalWidth('lg')
                    ->form(fn (MemberContract $record) => [
                        Forms\Components\Select::make('into_id')->label('New contract that carries this amount')
                            ->options(fn () => \App\Services\ContractSettlementService::carryTargets($record)->mapWithKeys(fn (MemberContract $c) => [
                                $c->id => $c->contract_no . ' — ' . $c->start_date?->format('d M Y') . ' to ' . $c->end_date?->format('d M Y')
                                    . ' — ₹' . \App\Support\Money::group((float) ($c->bond?->epin_value ?: $c->amount))])->all())
                            // the first contract taken after this one ended, else the nearest later one
                            ->default(fn () => ($t = \App\Services\ContractSettlementService::carryTargets($record))
                                ->first(fn (MemberContract $c) => $record->end_date && $c->start_date?->gte($record->end_date->copy()->subDays(31)))?->id ?? $t->first()?->id)
                            ->native(false)->required(),
                        Forms\Components\TextInput::make('note')->label('Note (optional)')->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Mark as carried over')
                    ->visible(fn (MemberContract $record) => ! auth()->user()?->isDistributor() && ! auth()->user()?->isSupport()
                        && in_array($record->plan?->code, \App\Services\ContractSettlementService::CARRY_OVER_PLAN_CODES, true)
                        && \App\Services\ContractSettlementService::canCarryOver($record))
                    ->action(function (MemberContract $record, array $data) {
                        try {
                            $done = app(\App\Services\ContractSettlementService::class)->carryOver($record, (int) $data['into_id'], $data['note'] ?? null, auth()->id());
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()->title('Not carried over')->body($e->getMessage())->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title($done->contract_no . ' carried over into ' . ($done->carriedInto?->contract_no ?? ''))->send();
                    }),
                Tables\Actions\Action::make('undo_carry_over')
                    ->label('Undo carried over')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(fn (MemberContract $record) => $record->contract_no . ' is no longer linked to '
                        . ($record->carriedInto?->contract_no ?? 'the new contract') . ' and waits for its own settlement again.')
                    ->visible(fn (MemberContract $record) => (bool) auth()->user()?->isSuperAdmin() && $record->isCarriedOver())
                    ->action(function (MemberContract $record) {
                        app(\App\Services\ContractSettlementService::class)->undoCarryOver($record);
                        \Filament\Notifications\Notification::make()->success()->title($record->contract_no . ' — carried-over mark removed')->send();
                    }),
                // Lord's board 2026-11-13 — Gold Saving: after the scheme date, the saver hands the
                // coins back and Head Office settles with a gold (or silver) QR.
                Tables\Actions\Action::make('settle_gold_saving')
                    ->label('Settle Gold Saving')
                    ->icon('heroicon-o-scale')
                    ->color('success')
                    ->modalHeading(fn (MemberContract $record) => 'Settle Gold Saving — ' . $record->contract_no)
                    ->modalWidth('lg')
                    ->form(fn (MemberContract $record) => [
                        Forms\Components\Placeholder::make('summary')->label('')
                            ->content(fn (Forms\Get $get) => self::goldSavingSummary($record, $get('coins_returned'))),
                        Forms\Components\TextInput::make('coins_returned')
                            ->label('100 mg coins handed back at the counter')
                            ->numeric()->integer()->minValue(0)->live(debounce: 500)
                            ->default(fn () => app(\App\Services\Rd\GoldSavingSettlementService::class)->quote($record)['coins_redeemed'])
                            ->maxValue(fn () => app(\App\Services\Rd\GoldSavingSettlementService::class)->quote($record)['coins_redeemed'])
                            ->visible(fn () => app(\App\Services\Rd\GoldSavingSettlementService::class)->quote($record)['coins_redeemed'] > 0)
                            ->helperText('Every coin not handed back is deducted at today\'s 100 mg price. QRs never redeemed are cancelled automatically.'),
                        \App\Filament\Support\CommonFilters::branchSelect(
                            // User 2026-11-19: the system names the branch — the contract's own. It takes
                            // the coins into its stock and is the only one (Head Office excepted) that
                            // may redeem the settlement QR. Open to choose only when the contract has none.
                            Forms\Components\Select::make('branch_id')
                                ->label('Branch settling (takes the coins into its stock, redeems the QR)')
                                ->default(fn () => \App\Services\ContractSettlementService::homeBranchId($record)
                                    ?: \App\Models\Branch::where('level', 'hq')->value('id'))
                                ->disabled(fn () => \App\Services\ContractSettlementService::homeBranchId($record) !== null)
                                ->dehydrated()
                                ->helperText('The dealer branch of this contract (where it was billed, or the dealer above a Reseller / Sub Dealer / Area Distributor). The settlement QR can be redeemed only there, or at Head Office.')
                                ->required(),
                            // board 2026-11-25: only dealers settle
                            fn ($q) => $q->where('is_active', true)->where(fn ($w) => $w->whereNull('level')->orWhereNotIn('level', \App\Models\Branch::noSettlementLevels()))),
                        // Board 2026-11-15: the QR is issued for the amount the admin APPROVES.
                        Forms\Components\TextInput::make('approved_worth')
                            ->label('Approved settlement amount (₹)')
                            ->numeric()->minValue(0.01)->prefix('₹')
                            ->placeholder(fn (Forms\Get $get) => (string) (self::goldSavingWorth($record, $get('coins_returned')) ?? ''))
                            ->helperText('Leave empty to approve the amount worked out above. The gold / silver QR is issued for the approved amount.'),
                        self::issueQrToggle($record),
                        Forms\Components\TextInput::make('note')->label('Note (optional)')->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Approve & issue QR')
                    ->visible(fn (MemberContract $record) => ! auth()->user()?->isDistributor()
                        && \App\Services\Rd\GoldSavingSettlementService::canSettle($record))
                    ->action(function (MemberContract $record, array $data) {
                        try {
                            $row = app(\App\Services\Rd\GoldSavingSettlementService::class)->settle(
                                $record,
                                // never trusted from the form when the contract has its own branch
                                \App\Services\ContractSettlementService::homeBranchId($record) ?: (int) $data['branch_id'],
                                isset($data['coins_returned']) && $data['coins_returned'] !== '' ? (int) $data['coins_returned'] : null,
                                $data['note'] ?? null, auth()->id(),
                                approvedWorth: filled($data['approved_worth'] ?? null) ? (float) $data['approved_worth'] : null,
                                issueQr: (bool) ($data['issue_qr'] ?? true));
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()
                                ->title('Could not settle')->body($e->getMessage())->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()
                            ->title('Gold Saving settled')
                            ->body($row->mode === 'manual'
                                ? 'Recorded as settled manually for ₹' . \App\Support\Money::group((float) $row->worth) . ' — no QR issued.'
                                : ucfirst($row->metal) . ' QR worth ₹' . \App\Support\Money::group((float) $row->worth)
                                    . ' issued to ' . ($record->member?->name ?? 'the distributor') . '.')
                            ->send();
                    }),
                // User 2026-11-25 — a FORCE-CLOSED contract is settled here, as its own step:
                // paid in + bonus due − already given to the member = balance; Head Office approves
                // the amount and records how it was paid. Nothing is moved in a wallet or in stock.
                Tables\Actions\Action::make('settle_force_closed')
                    ->label(fn (MemberContract $record) => $record->closure?->status === 'paid' ? 'Force-close settlement' : 'Settle force-closed contract')
                    ->icon('heroicon-o-calculator')
                    ->color(fn (MemberContract $record) => $record->closure?->status === 'paid' ? 'gray' : 'danger')
                    ->modalHeading(fn (MemberContract $record) => 'Force-closed contract — ' . $record->contract_no)
                    ->modalWidth('2xl')
                    ->visible(fn (MemberContract $record) => $record->status === 'force_closed' && $record->closure !== null)
                    ->form(fn (MemberContract $record) => array_merge([
                        Forms\Components\Placeholder::make('working')->label('')
                            ->content(fn () => self::closureWorking($record->closure)),
                    ], self::maySettleClosure($record) ? [
                        Forms\Components\TextInput::make('paid_amount')->label('Approved settlement amount (₹)')
                            ->numeric()->minValue(0)->required()->prefix('₹')
                            ->default((float) $record->closure->payable)
                            ->helperText('Pre-filled with the balance worked out above. Enter 0 when nothing is to be paid.'),
                        Forms\Components\DatePicker::make('paid_on')->label('Settled on')->default(now()->toDateString())->maxDate(now())->required(),
                        Forms\Components\TextInput::make('paid_note')->label('How it was paid (cash / bank reference / note)')->required()->maxLength(255),
                    ] : []))
                    ->modalSubmitActionLabel('Approve & record settlement')
                    ->modalSubmitAction(fn ($action, MemberContract $record) => self::maySettleClosure($record) ? $action : $action->hidden())
                    ->modalCancelActionLabel(fn (MemberContract $record) => self::maySettleClosure($record) ? __('Cancel') : __('Close'))
                    ->action(function (MemberContract $record, array $data) {
                        abort_unless(self::maySettleClosure($record), 403);
                        $closure = \App\Models\ClosureSettlement::whereKey($record->closure->id)->lockForUpdate()->first();
                        if (! $closure || $closure->status !== 'payable') {
                            \Filament\Notifications\Notification::make()->danger()->title('This contract was already settled.')->send();

                            return;
                        }
                        $closure->update([
                            'status' => 'paid', 'paid_amount' => round((float) $data['paid_amount'], 2), 'paid_on' => $data['paid_on'],
                            'paid_note' => $data['paid_note'], 'paid_by' => auth()->id(),
                        ]);
                        $record->update(['settled_on' => $data['paid_on']]);
                        \Filament\Notifications\Notification::make()->success()
                            ->title('Force-closed contract settled')
                            ->body('₹' . \App\Support\Money::group((float) $closure->paid_amount) . ' recorded for ' . $closure->member_code . ' ' . $closure->member_name . '.')
                            ->send();
                    }),
            ])
            ->bulkActions([]);
    }

    /** What the contract is today, in the page's words (user 2026-11-25). */
    public static function stateLabel(MemberContract $r): string
    {
        return match (true) {
            $r->status === 'force_closed' => 'Force closed',
            $r->isCarriedOver() => 'Carried over',
            $r->status === 'cancelled' => 'Cancelled',
            $r->status === 'closed' => 'Closed',
            $r->status === 'matured' => 'Matured',
            $r->isExpired() => 'Expired',
            $r->status === 'active' => 'Active',
            default => ucfirst((string) $r->status),
        };
    }

    /** Head Office settles a force-closed contract once; a branch login only reads the working. */
    protected static function maySettleClosure(MemberContract $record): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isDistributor() && ! $u->isSupport() && $record->closure?->status === 'payable';
    }

    /** Paid in + bonus due − already given = balance, with the lines behind each figure. */
    protected static function closureWorking(\App\Models\ClosureSettlement $c): \Illuminate\Support\HtmlString
    {
        $m = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
        $titles = ['contributed' => 'Paid in by the member', 'bonus' => 'Bonus due', 'given' => 'Already given to the member'];
        $html = '<div class="text-sm text-gray-500" style="margin-bottom:.5rem">' . e($c->member_code . ' ' . $c->member_name)
            . ' · ' . e(trim(($c->plan_code ? $c->plan_code . ' — ' : '') . ($c->plan_name ?? '')))
            . ' · force closed on ' . e($c->closed_on?->format('d M Y') ?? '—')
            . ($c->branch ? ' · billed by ' . e($c->branch->name) : '') . '</div><table class="w-full text-sm">';
        foreach ($titles as $side => $title) {
            $lines = array_values(array_filter((array) $c->detail, fn ($l) => ($l['side'] ?? null) === $side));
            $html .= '<tr><td class="py-1 font-semibold" colspan="2" style="padding-top:.6rem">' . e($title) . '</td></tr>';
            if (! $lines) {
                $html .= '<tr><td class="py-1 text-gray-500" colspan="2">nothing</td></tr>';
            }
            foreach ($lines as $l) {
                $html .= '<tr class="border-t border-gray-100 dark:border-white/10"><td class="py-1 pr-3">' . e($l['label'] ?? '')
                    . '<div class="text-xs text-gray-500">' . e($l['detail'] ?? '') . '</div></td><td class="py-1 text-right" style="white-space:nowrap">'
                    . e($m($l['amount'] ?? 0)) . '</td></tr>';
            }
        }
        $html .= '<tr class="border-t-2 border-gray-300 font-bold"><td class="py-2">' . e($m($c->contributed) . ' + ' . $m($c->bonus) . ' − ' . $m($c->given))
            . '</td><td class="py-2 text-right" style="white-space:nowrap">= ' . e(((float) $c->balance < 0 ? '− ' : '') . $m(abs((float) $c->balance))) . '</td></tr>'
            . '<tr class="font-bold"><td class="py-1">Balance payable to the member</td><td class="py-1 text-right" style="white-space:nowrap">'
            . e($m($c->payable)) . '</td></tr>';
        if ((float) $c->balance < 0) {
            $html .= '<tr><td class="py-1 text-xs text-danger-600" colspan="2">The member received ' . e($m(abs((float) $c->balance))) . ' more than was paid in.</td></tr>';
        }
        if ($c->status === 'paid') {
            $html .= '<tr class="border-t border-gray-300 font-bold"><td class="py-2">Settled on ' . e($c->paid_on?->format('d M Y') ?? '—')
                . ($c->paid_note ? ' · ' . e($c->paid_note) : '') . '</td><td class="py-2 text-right" style="white-space:nowrap">' . e($m($c->paid_amount)) . '</td></tr>';
        }
        $html .= '</table>';
        if ($c->reason) {
            $html .= '<div class="text-xs text-gray-500" style="margin-top:.6rem">Reason of the force close: ' . e($c->reason) . '</div>';
        }

        return new \Illuminate\Support\HtmlString($html);
    }

    /**
     * User 2026-11-19 — the admin decides whether the user gets a QR. On: a redeemable QR, good
     * only at the contract's own branch (or Head Office). Off: Head Office settled by hand and
     * paid outside the system — the settlement is recorded, no QR, nothing credited.
     */
    protected static function issueQrToggle(MemberContract $record): Forms\Components\Toggle
    {
        $branch = \App\Models\Branch::whereKey(\App\Services\ContractSettlementService::homeBranchId($record))->value('name');

        return Forms\Components\Toggle::make('issue_qr')
            ->label('Issue a redeemable QR to the user')
            ->default(true)
            ->helperText('On: the QR can be redeemed only at ' . ($branch ?: 'the contract\'s branch') . ' or at Head Office. '
                . 'Off: settled manually by Head Office (paid outside the system) — the settlement is recorded and no QR is issued.');
    }

    /** The schemes with an interim settlement date: plan id => months to it (24-month gold-QR schemes: 12 + 1). */
    protected static function interimPlans(): \Illuminate\Support\Collection
    {
        return \App\Models\Plan::whereNotNull('settlement_qr_pct')->whereNotNull('settlement_alloc_pct')->where('type', '!=', 'rd')
            ->where('settlement_cycle_months', '>', 0)->whereColumn('validity_months', '>', 'settlement_cycle_months')
            ->pluck('settlement_cycle_months', 'id')
            ->map(fn ($cycle) => (int) $cycle + \App\Services\ContractSettlementService::INTERIM_GAP_MONTHS);
    }

    /**
     * Not settled yet, and the "Settlement date" of the list falls within the next $days days (today
     * included) — or the "Interim date" does and no interim settlement was made (user 2026-12-17).
     */
    protected static function settlementUpcoming(Builder $query, int $days = 30): Builder
    {
        // the last end date whose settlement date is not after $on: a month less for Gold Saving, where
        // an end on the 31st settles on the last day of a shorter month (and the last start date, for the interim)
        $lastEnd = function (\Illuminate\Support\Carbon $on, int $gap) {
            $end = $on->copy()->subMonthsNoOverflow($gap);

            return ($gap > 0 && $on->isLastOfMonth() ? $end->endOfMonth() : $end)->toDateString();
        };
        $between = fn (Builder $q, int $gap) => $q->whereDate('end_date', '>', $lastEnd(today()->subDay(), $gap))
            ->whereDate('end_date', '<=', $lastEnd(today()->addDays($days), $gap));
        $goldSaving = \App\Models\Plan::where('type', 'rd')->pluck('id')->all();
        $interim = function (Builder $q) use ($lastEnd, $days) {
            $q->whereRaw('1 = 0');
            foreach (static::interimPlans() as $planId => $months) {
                $q->orWhere(fn (Builder $p) => $p->where('plan_id', $planId)->where('status', 'active')->doesntHave('settlements')
                    ->whereDate('start_date', '>', $lastEnd(today()->subDay(), $months))
                    ->whereDate('start_date', '<=', $lastEnd(today()->addDays($days), $months)));
            }
        };

        return $query->whereNotIn('status', ['cancelled', 'force_closed'])->whereNull('carried_into_id')
            ->whereDoesntHave('rdSettlement')
            ->whereDoesntHave('settlements', fn (Builder $s) => $s->where(fn ($w) => $w->whereNull('stage')->orWhere('stage', 'final')))
            ->where(fn (Builder $w) => $w
                ->where(fn (Builder $q) => $between($q->whereIn('plan_id', $goldSaving), \App\Services\ContractSettlementService::GOLD_SAVING_SETTLEMENT_GAP_MONTHS))
                ->orWhere(fn (Builder $q) => $between($q->where(fn ($p) => $p->whereNull('plan_id')->orWhereNotIn('plan_id', $goldSaving)), 0))
                ->orWhere($interim));
    }

    /**
     * Gold-QR contracts with a settlement waiting (user 2026-11-15): the interim one once the
     * scheme's cycle (12th month) has passed and nothing was settled, or the final one once the
     * contract has ended and fewer settlements exist than its settlement dates.
     */
    protected static function settlementDue(Builder $query): Builder
    {
        $today = now();
        $plans = \App\Models\Plan::whereNotNull('settlement_qr_pct')->whereNotNull('settlement_alloc_pct')->where('type', '!=', 'rd')->get();

        return $query->where('status', '!=', 'cancelled')->where(function (Builder $w) use ($plans, $today) {
            $w->whereRaw('1 = 0');
            foreach ($plans as $plan) {
                $cycle = (int) $plan->settlement_cycle_months;
                $w->orWhere(function (Builder $p) use ($plan, $cycle, $today) {
                    $p->where('plan_id', $plan->id)->where(function (Builder $d) use ($cycle, $today) {
                        // final: ended, and still short of a settlement (2 dates when the cycle is shorter than the contract)
                        $d->where(fn (Builder $f) => $f->whereDate('end_date', '<=', $today->toDateString())
                            ->whereDoesntHave('settlements', fn (Builder $s) => $s->where('stage', 'final')));
                        if ($cycle > 0) {
                            // interim: the cycle has passed, nothing settled yet
                            $d->orWhere(fn (Builder $i) => $i->whereDate('start_date', '<=', $today->copy()
                                ->subMonthsNoOverflow($cycle + \App\Services\ContractSettlementService::INTERIM_GAP_MONTHS)->toDateString())
                                ->doesntHave('settlements'));
                        }
                    });
                });
            }
        });
    }

    /** The settlement worked out for the modal: dues, coins, deduction, and what is given. */
    protected static function goldSavingSummary(MemberContract $record, $coinsReturned): \Illuminate\Support\HtmlString
    {
        try {
            $q = app(\App\Services\Rd\GoldSavingSettlementService::class)
                ->quote($record, $coinsReturned === null || $coinsReturned === '' ? null : (int) $coinsReturned);
        } catch (\Throwable $e) {
            return new \Illuminate\Support\HtmlString('<span class="text-sm text-danger-600">' . e($e->getMessage()) . '</span>');
        }
        $m = fn (float $v) => '₹' . \App\Support\Money::group($v);
        $rows = [
            ['Dues paid', $q['dues_paid'] . ' of ' . $q['dues_total']],
            ['Paid in total', $m($q['paid_total'])],
            ['Bonus', $q['bonus'] > 0 ? $q['bonus_months'] . ' × first month ' . $m($q['first_due']) . ' = ' . $m($q['bonus']) : 'none (' . ($q['dues_paid'] < $q['dues_total'] ? 'not all dues paid' : 'scheme has no bonus') . ')'],
            ['100 mg coins given', $q['coins_given'] . ' (' . $q['coins_cancelled'] . ' never redeemed — QR will be cancelled; ' . $q['coins_redeemed'] . ' to hand back'
                . (($q['coins_old_system'] ?? 0) > 0 ? ', ' . $q['coins_old_system'] . ' of them redeemed in the old system' : '') . ')'],
            ['Coins not returned', $q['coins_missing'] . ($q['coins_missing'] ? ' × ' . $m($q['coin_price']) . ' = − ' . $m($q['deduction']) : '')],
            ['Settlement', strtoupper($q['metal']) . ' QR worth ' . $m($q['worth'])],
        ];
        $html = '<div class="grid grid-cols-2 gap-2 text-sm">';
        foreach ($rows as [$k, $v]) {
            $html .= '<div class="text-gray-500">' . e($k) . '</div><div class="font-semibold">' . e($v) . '</div>';
        }
        $html .= '</div>';

        // Board 2026-11-15: every due paid, with the sum.
        $dues = app(\App\Services\Rd\GoldSavingSettlementService::class)->dues($record);
        $html .= '<div class="mt-4 text-sm font-semibold">Dues paid</div>'
            . '<div class="icl-scroll-x" style="max-height:15rem;overflow-y:auto"><table class="w-full text-sm" style="margin-top:.25rem">'
            . '<thead><tr class="text-left text-gray-500"><th class="py-1 pr-3">#</th><th class="py-1 pr-3">Paid on</th><th class="py-1 pr-3">Branch</th><th class="py-1 text-right">Amount</th></tr></thead><tbody>';
        foreach ($dues as $i => $d) {
            $html .= '<tr class="border-t border-gray-100 dark:border-white/10"><td class="py-1 pr-3">' . ($i + 1) . '</td><td class="py-1 pr-3">' . e($d['date'] ?? '—')
                . '</td><td class="py-1 pr-3">' . e($d['branch'] ?? '—') . '</td><td class="py-1 text-right">' . e($m((float) $d['amount'])) . '</td></tr>';
        }
        $html .= '</tbody><tfoot><tr class="border-t-2 border-gray-300 font-bold"><td class="py-1 pr-3" colspan="3">Sum of ' . count($dues) . ' due(s) paid</td>'
            . '<td class="py-1 text-right">' . e($m((float) array_sum(array_column($dues, 'amount')))) . '</td></tr></tfoot></table></div>';

        return new \Illuminate\Support\HtmlString($html);
    }

    /** The rule amount for the "approved amount" box placeholder. */
    protected static function goldSavingWorth(MemberContract $record, $coinsReturned): ?float
    {
        try {
            return (float) app(\App\Services\Rd\GoldSavingSettlementService::class)
                ->quote($record, $coinsReturned === null || $coinsReturned === '' ? null : (int) $coinsReturned)['worth'];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Bill → allocation → settlement %, as the board wrote it (2026-11-15). */
    protected static function qrSettlementSummary(MemberContract $record): \Illuminate\Support\HtmlString
    {
        $r = \App\Services\ContractSettlementService::rule($record);
        if (! $r) {
            return new \Illuminate\Support\HtmlString('<span class="text-sm text-danger-600">This scheme has no gold-QR settlement rule.</span>');
        }
        $m = fn (float $v) => '₹' . \App\Support\Money::group($v);
        $p = fn (float $v) => rtrim(rtrim(number_format($v, 3), '0'), '.') . ' %';
        $rows = [
            ['Distributor', ($record->member?->name ?? '—') . ' · ' . ($record->member?->member_code ?? '')],
            ['Scheme', trim(($record->plan?->code ?? '') . ' — ' . (Translatable::pick($record->plan?->name) ?? ''))],
            ['Contract / bill value', $m($r['bill'])],
            ['Allocation', $p($r['alloc_pct']) . ' = ' . $m($r['allocation'])],
            ['Settlement', $p($r['qr_pct']) . ' of the allocation = ' . $m($r['worth'])],
            ['Given as', 'GOLD QR (redeemable) worth ' . $m($r['worth'])],
            ['Usual settlement dates (guide)', collect(\App\Services\ContractSettlementService::milestones($record))->map->format('d M Y')->implode('  ·  ')],
            ['Already settled', $record->settlements->isEmpty() ? 'nothing yet'
                : $record->settlements->map(fn ($s) => ucfirst((string) ($s->stage ?: 'settlement')) . ' ₹' . \App\Support\Money::group((float) $s->amount)
                    . ' on ' . $s->paid_on?->format('d M Y'))->implode(', ')],
        ];
        // board 2026-12-09: the earlier contracts whose amount this one carries
        if ($record->carriedFrom->isNotEmpty()) {
            $rows[] = ['Carries the amount of', $record->carriedFrom->map(fn (MemberContract $c) => $c->contract_no . ' (ended '
                . ($c->end_date?->format('d M Y') ?? '—') . ')')->implode(', ')];
        }
        if ($returns = static::salesReturnLines($record)) {
            $rows[] = ['Sales returns on this contract', implode('  ·  ', $returns)];
        }
        $html = '<div class="grid grid-cols-2 gap-2 text-sm">';
        foreach ($rows as [$k, $v]) {
            $html .= '<div class="text-gray-500">' . e($k) . '</div><div class="font-semibold">' . e($v) . '</div>';
        }

        return new \Illuminate\Support\HtmlString($html . '</div>');
    }

    /**
     * Board 2026-12-02: the sales returns made on a contract, one line each —
     * "12 Nov 2026 · SR-000012 · 3 × GC-100MG · ₹2,400".
     *
     * @return array<int, string>
     */
    public static function salesReturnLines(MemberContract $record): array
    {
        return \App\Services\SalesReturnService::forBond($record->bond_id)
            ->map(fn (\App\Models\SalesReturn $s) => ($s->collected_at ?? $s->created_at)?->format('d M Y') . ' · ' . $s->return_no . ' · '
                . rtrim(rtrim(number_format((float) $s->quantity, 4, '.', ''), '0'), '.') . ' × ' . ($s->catalogProduct?->code ?? 'item')
                . ' · ₹' . \App\Support\Money::group((float) ($s->total_value ?? $s->credit_value))
                . ($s->status === \App\Models\SalesReturn::STATUS_COLLECTED || $s->status === \App\Models\SalesReturn::STATUS_RELAYED ? '' : ' (' . $s->status . ')'))
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMemberContracts::route('/'),
        ];
    }
}
