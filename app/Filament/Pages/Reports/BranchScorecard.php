<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Concerns\HqOnly;
use App\Models\Branch;
use App\Support\Money;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Report → Branch Scorecard (board 2026-12-02). Every branch side by side for one month:
 * what it billed (contract bills are part of that figure and shown beside it), what it collected on Gold Saving, how many QRs it redeemed, how many new
 * distributors it brought in — and its returns and tickets. Sort any column to rank; the
 * month is a filter; export through the table toolbar.
 */
class BranchScorecard extends Page implements HasTable
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use HqOnly;
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationGroup = 'Report';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Branch Scorecard';

    protected static ?string $title = 'Branch Scorecard';

    protected static ?string $slug = 'branch-scorecard';

    protected static string $view = 'filament.pages.returned-coins';   // a bare table page

    /** [from, to] of the month picked in the filter ('YYYY-MM'), this month when none. */
    protected function period(): array
    {
        $month = (string) ($this->tableFilters['month']['month'] ?? '');
        $start = preg_match('/^\d{4}-\d{2}$/', $month) ? Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfDay() : Carbon::today()->startOfMonth();

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /**
     * Did the branch do any business in the month — a bill, a contract, a Gold Saving collection?
     * Plain WHERE conditions (board 2026-12-15): Filament applies a filter inside a nested where(),
     * which drops a HAVING, so the old filter listed every branch whatever was picked.
     */
    protected function withBusiness(Builder $query, bool $any): Builder
    {
        $b = $this->period();
        $tests = [
            "exists (select 1 from sales_invoices s where s.branch_id = branches.id and s.date between ? and ? and s.grand_total > 0
                and s.cancelled_at is null and (s.status is null or s.status <> 'cancelled'))",
            "exists (select 1 from bonds bo where bo.branch_id = branches.id and bo.bond_date between ? and ? and bo.status <> 'cancelled'
                and coalesce(nullif(bo.epin_value, 0), bo.value) > 0)",
            'exists (select 1 from rd_entries r where r.branch_id = branches.id and r.paid_on between ? and ? and r.value > 0)',
        ];

        return $query->whereRaw(($any ? '' : 'not ') . '(' . implode(' or ', $tests) . ')', [...$b, ...$b, ...$b]);
    }

    /** The month list offered: this month and the 23 before it. */
    public static function monthOptions(): array
    {
        $out = [];
        for ($i = 0; $i < 24; $i++) {
            $m = Carbon::today()->startOfMonth()->subMonths($i);
            $out[$m->format('Y-m')] = $m->format('F Y');
        }

        return $out;
    }

    public function table(Table $table): Table
    {
        $money = fn ($state) => Money::inr((float) $state);
        $sumMoney = fn () => Tables\Columns\Summarizers\Sum::make()->label('')->formatStateUsing(fn ($state) => Money::inr((float) $state));
        $sum = fn () => Tables\Columns\Summarizers\Sum::make()->label('');

        return $table
            ->query(function (): Builder {
                [$from, $to] = $this->period();
                $b = [$from, $to];

                return Branch::query()->select('branches.*')
                    ->selectRaw("(select coalesce(sum(s.grand_total), 0) from sales_invoices s where s.branch_id = branches.id and s.date between ? and ?
                        and s.cancelled_at is null and (s.status is null or s.status <> 'cancelled')) as sales_value", $b)
                    ->selectRaw("(select count(*) from sales_invoices s where s.branch_id = branches.id and s.date between ? and ?
                        and s.cancelled_at is null and (s.status is null or s.status <> 'cancelled')) as sales_bills", $b)
                    ->selectRaw("(select coalesce(sum(coalesce(nullif(bo.epin_value, 0), bo.value)), 0) from bonds bo where bo.branch_id = branches.id
                        and bo.bond_date between ? and ? and bo.status <> 'cancelled') as contract_value", $b)
                    ->selectRaw("(select count(*) from bonds bo where bo.branch_id = branches.id and bo.bond_date between ? and ? and bo.status <> 'cancelled') as contracts", $b)
                    ->selectRaw('(select coalesce(sum(r.value), 0) from rd_entries r where r.branch_id = branches.id and r.paid_on between ? and ?) as renewals_value', $b)
                    ->selectRaw('(select count(*) from redemption_invoices ri where ri.branch_id = branches.id and ri.invoice_date between ? and ? and ri.deleted_at is null) as redemptions', $b)
                    ->selectRaw('(select count(*) from members m where m.branch_id = branches.id and m.joined_on between ? and ? and m.deleted_at is null) as new_members', $b)
                    ->selectRaw("(select count(*) from sales_returns sr where sr.branch_id = branches.id and date(sr.created_at) between ? and ? and sr.status <> 'cancelled') as returns_count", $b)
                    ->selectRaw('(select count(*) from support_tickets t where t.branch_id = branches.id and date(t.created_at) between ? and ?) as tickets', $b)
                    ->where('branches.is_active', true);
            })
            ->defaultSort('sales_value', 'desc')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->columns([
                Tables\Columns\TextColumn::make('position')->label('#')->rowIndex(),
                Tables\Columns\TextColumn::make('name')->label('Branch')->searchable(['branches.name', 'branches.city', 'branches.incharge'])->sortable()
                    ->description(fn (Branch $r) => trim(($r->city ?? '') . ($r->incharge ? ' · ' . $r->incharge : '')) ?: null),
                Tables\Columns\TextColumn::make('level')->label('Level')->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => ucfirst(str_replace('_', ' ', (string) $state)))->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('sales_value')->label('Billed')->formatStateUsing($money)->alignEnd()->sortable()->summarize($sumMoney())
                    ->description(fn (Branch $r) => (int) $r->sales_bills . ' bill(s)'),
                Tables\Columns\TextColumn::make('contract_value')->label('Of which contracts')->formatStateUsing($money)->alignEnd()->sortable()->summarize($sumMoney())
                    ->description(fn (Branch $r) => (int) $r->contracts . ' contract(s)'),
                Tables\Columns\TextColumn::make('renewals_value')->label('Gold Saving collected')->formatStateUsing($money)->alignEnd()->sortable()->summarize($sumMoney()),
                Tables\Columns\TextColumn::make('redemptions')->label('QRs redeemed')->numeric()->alignCenter()->sortable()->summarize($sum()),
                Tables\Columns\TextColumn::make('new_members')->label('New distributors')->numeric()->alignCenter()->sortable()->summarize($sum()),
                Tables\Columns\TextColumn::make('returns_count')->label('Sales returns')->numeric()->alignCenter()->sortable()->summarize($sum())
                    ->color(fn ($state) => (int) $state > 0 ? 'warning' : null),
                Tables\Columns\TextColumn::make('tickets')->label('Tickets')->numeric()->alignCenter()->sortable()->summarize($sum())
                    ->color(fn ($state) => (int) $state > 0 ? 'warning' : null),
            ])
            ->filters([
                Tables\Filters\Filter::make('month')
                    ->form([
                        Forms\Components\Select::make('month')->label('Month')->options(static::monthOptions())
                            ->default(Carbon::today()->format('Y-m'))->selectablePlaceholder(false)->native(false),
                    ])
                    ->query(fn (Builder $query) => $query)   // the month is read by the sub-selects
                    ->indicateUsing(fn (array $data) => static::monthOptions()[$data['month'] ?? ''] ?? null),
                Tables\Filters\SelectFilter::make('level')->label('Level')
                    ->options(fn () => Branch::query()->where('is_active', true)->whereNotNull('level')->distinct()->orderBy('level')->pluck('level', 'level')
                        ->map(fn ($l) => ucfirst(str_replace('_', ' ', (string) $l)))->all()),
                Tables\Filters\TernaryFilter::make('billed')->label('Activity')->placeholder('All branches')
                    ->trueLabel('With business this month')->falseLabel('No business this month')
                    ->queries(
                        true: fn (Builder $q) => $this->withBusiness($q, true),
                        false: fn (Builder $q) => $this->withBusiness($q, false),
                    ),
            ], layout: Tables\Enums\FiltersLayout::AboveContent)
            ->actions([])
            ->bulkActions([]);
    }
}
