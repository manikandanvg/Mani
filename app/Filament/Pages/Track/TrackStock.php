<?php

namespace App\Filament\Pages\Track;

use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Support\Translatable;
use Filament\Forms;
use Filament\Forms\Form;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Track Stock — a branch's current holdings and its recent movement ledger
 * (purchases in, sales out, transfers, returns). Dealers are pinned to their branch.
 *
 * Board 2026-12-16: movements are listed in the order they were RECORDED — the order the balance
 * ran in. Sorted by bill date (as before), a correction posted later with an old date was buried
 * between old rows and the moment a stock went below zero could not be found.
 */
class TrackStock extends TrackPage
{
    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'Track Stock';

    protected static ?string $title = 'Track Stock';

    /** The newest movements shown. */
    public const LIMIT = 500;

    /** How the note of a posted correction starts (stock:fix-piece-counts, legacy:audit-approved-orders). */
    public const CORRECTION = 'Correction — ';

    /** stock_movements.ref_type => what happened, in words. */
    protected const WHAT = [
        'rd_entry' => 'Gold Saving renewal', 'rd_settlement' => 'Gold Saving settlement', 'sale' => 'Sales bill',
        'sale_cancel' => 'Sales bill cancelled', 'redemption' => 'QR redeemed', 'redemption_excess' => 'Redemption over the QR worth',
        'redemption_cancel' => 'Redemption cancelled', 'qr_cash_return' => 'QR taken back', 'branch_order' => 'Order request',
        'branch_order_undo' => 'Order request undone', 'stock_return' => 'Stock return', 'sales_return' => 'Sales return',
        'purchase' => 'Purchase', 'opening' => 'Opening stock', 'area_opening' => 'Area Distributor stock', 'hq_adjustment' => 'Head Office adjustment',
        'force_close' => 'Force close', 'force_delete' => 'Force delete', 'branch_merge' => 'Branch merge',
        'expo' => 'Expo Mela participation',
        'expo_sale' => 'Expo checkout',
        'legacy_split' => 'Branch split', 'legacy_split_activity' => 'Branch split',
    ];

    public function form(Form $form): Form
    {
        $dealerBranch = static::dealerBranchId();

        return $form->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\Select::make('branch_id')
                    ->label('Branch')
                    // full list, searchable; "NAME (city / in-charge / contact no)" tells same-named branches apart
                    ->options(fn () => Branch::orderBy('name')->orderBy('city')->get(['id', 'name', 'city', 'incharge', 'phone'])
                        ->mapWithKeys(function (Branch $b) {
                            $parts = array_filter([trim((string) $b->city), trim((string) $b->incharge), trim((string) $b->phone)]);

                            return [$b->id => trim((string) $b->name).($parts ? ' ('.implode(' / ', $parts).')' : '')];
                        })->all())
                    ->searchable()
                    ->optionsLimit(5000)
                    ->default($dealerBranch ?? 1)
                    ->disabled($dealerBranch !== null)
                    ->required()
                    ->native(false),
                Forms\Components\TextInput::make('product')
                    ->label('Product filter (optional)')
                    ->placeholder(__('e.g. coin, chain')),
                Forms\Components\DatePicker::make('from')->label('Recorded from')->native(false),
                Forms\Components\DatePicker::make('to')->label('Recorded to')->native(false)->afterOrEqual('from'),
            ]),
        ])->statePath('data');
    }

    public function lookup(): void
    {
        $d = $this->form->getState();
        // disabled inputs don't submit — a dealer's branch always comes from the login
        $branchId = static::dealerBranchId() ?? (int) ($d['branch_id'] ?? 0);
        $filter = trim((string) ($d['product'] ?? ''));
        $this->sections = [];
        $this->searched = true;

        if (! $branchId) {
            return;
        }

        $name = fn ($cp) => $cp ? Translatable::pick($cp->name) : '—';

        $stock = Stock::with('catalogProduct')
            ->where('branch_id', $branchId)
            ->get()
            ->when($filter !== '', fn ($c) => $c->filter(
                fn ($s) => stripos((string) $name($s->catalogProduct), $filter) !== false
            ))->values();
        // stock.quantity = pieces; show the gram equivalent beside it
        $this->sections[] = ['heading' => __('Current stock'),
            'columns' => [__('Product'), __('Purity'), __('Pieces / ₹'), __('Weight (g)'), __('Last rate')],
            'rows' => $stock->map(fn ($s) => [
                $name($s->catalogProduct), $s->purity, number_format((float) $s->quantity, 4),
                $s->catalogProduct && $s->catalogProduct->material !== 'cash'
                    ? number_format($s->catalogProduct->gramsFromPieces((float) $s->quantity), 3)
                    : '—',
                $this->money($s->last_rate),
            ])->all(),
            'marks' => $stock->map(fn ($s) => (float) $s->quantity < 0)->filter()->all()];

        // what is below zero now, and the one movement that took it there
        $below = $stock->filter(fn ($s) => (float) $s->quantity < 0);
        if ($below->isNotEmpty()) {
            $crossed = $below->map(fn ($s) => StockMovement::with(['catalogProduct', 'createdBy'])->where('branch_id', $branchId)
                ->where('catalog_product_id', $s->catalog_product_id)->where('balance_after', '<', 0)
                ->whereRaw('balance_after - qty_change >= 0')->latest('id')->first())->filter()->values();
            if ($crossed->isNotEmpty()) {
                $this->sections[] = ['heading' => __('Where the stock went below zero')] + $this->movementTable($crossed, $name);
            }
        }

        $from = $d['from'] ?? null;
        $to = $d['to'] ?? null;
        $moves = StockMovement::with(['catalogProduct', 'createdBy'])
            ->where('branch_id', $branchId)
            // filtered BEFORE the limit: it used to search the newest 40 movements only
            ->when($filter !== '', fn ($q) => $q->whereIn('catalog_product_id', CatalogProduct::withTrashed()->get(['id', 'name'])
                ->filter(fn ($cp) => stripos((string) $name($cp), $filter) !== false)->pluck('id')))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->latest('id')->limit(self::LIMIT)->get();
        $this->sections[] = ['heading' => __('Recent movements')] + $this->movementTable($moves, $name);
    }

    /** One row per movement: when, what, which bill, in / out, balance before and after, who. */
    protected function movementTable(Collection $moves, callable $name): array
    {
        $refs = $this->references($moves);
        // with its unit: cash stock is held in rupees, everything else in pieces (a bare "1" was read as ₹1)
        $num = fn (StockMovement $m, float $v) => $m->catalogProduct?->material === 'cash'
            ? ($v < 0 ? '-' : '') . '₹' . $this->money(abs($v))
            : rtrim(rtrim(number_format($v, 4), '0'), '.') . ' ' . (abs($v) == 1.0 ? __('pc') : __('pcs'));
        $rows = [];
        $marks = [];
        foreach ($moves->values() as $i => $m) {
            $change = (float) $m->qty_change;
            $after = (float) $m->balance_after;
            $before = round($after - $change, 4);
            if ($after < 0) {
                $marks[$i] = true;
            }
            // a correction stands against the same bill / order as the wrong entry: say so, with the reason
            // (user 2026-12-17 — it read as a second "Sales bill cancelled")
            $correction = str_starts_with((string) $m->note, self::CORRECTION) ? mb_substr($m->note, mb_strlen(self::CORRECTION)) : null;
            $rows[] = [
                $m->created_at?->format('d M Y H:i') ?? '—',
                $this->dmy($m->moved_on),
                $name($m->catalogProduct),
                $correction !== null ? __('Correction') : __(self::WHAT[$m->ref_type] ?? ucfirst(str_replace('_', ' ', (string) ($m->ref_type ?: $m->type)))),
                $correction ?? $refs[$m->ref_type . '|' . $m->ref_id] ?? ($m->note ?: ($m->ref_id ? '#' . $m->ref_id : '—')),
                $change > 0 ? $num($m, $change) : '',
                $change < 0 ? $num($m, -$change) : '',
                $num($m, $before),
                $num($m, $after),
                $m->createdBy?->name ?? __('System'),
                match (true) {
                    $after >= 0 => '',
                    $before >= 0 => __('Went below zero'),
                    default => __('Below zero'),
                },
            ];
        }

        return ['columns' => [__('Recorded'), __('Bill date'), __('Product'), __('What'), __('Reference'), __('In'), __('Out'),
            __('Balance before'), __('Balance after'), __('Entered by'), __('Check')],
            'rows' => $rows, 'marks' => $marks, 'no_totals' => true];
    }

    /** "ref_type|ref_id" => the bill / order number and whose it is. */
    protected function references(Collection $moves): array
    {
        $of = fn (string $table) => DB::table($table . ' as t');
        $sources = [
            'rd_entry' => fn () => $of('rd_entries')->leftJoin('bonds as b', 'b.id', '=', 't.bond_id')
                ->leftJoin('members as m', 'm.id', '=', 't.member_id')->select('t.id', 'b.invoice_no as no', 'm.name as who', 'm.member_code as code', 't.due_count as due'),
            'sales_invoices' => fn () => $of('sales_invoices')->leftJoin('members as m', 'm.id', '=', 't.customer_member_id')
                ->select('t.id', 't.invoice_no as no', 't.customer_name as who', 'm.member_code as code'),
            'redemption_invoices' => fn () => $of('redemption_invoices')->leftJoin('members as m', 'm.id', '=', 't.member_id')
                ->select('t.id', 't.invoice_no as no', 'm.name as who', 'm.member_code as code'),
            'branch_order_requests' => fn () => $of('branch_order_requests')->leftJoin('branches as m', 'm.id', '=', 't.branch_id')
                ->select('t.id', 't.request_no as no', 'm.name as who'),
            'stock_returns' => fn () => $of('stock_returns')->leftJoin('branches as m', 'm.id', '=', 't.branch_id')
                ->select('t.id', 't.return_no as no', 'm.name as who'),
            'sales_returns' => fn () => $of('sales_returns')->leftJoin('members as m', 'm.id', '=', 't.member_id')
                ->select('t.id', 't.return_no as no', 'm.name as who', 'm.member_code as code'),
            'purchases' => fn () => $of('purchases')->select('t.id', 't.ref_no as no'),
        ];
        $table = ['rd_entry' => 'rd_entry', 'sale' => 'sales_invoices', 'sale_cancel' => 'sales_invoices', 'area_opening' => 'sales_invoices',
            'redemption' => 'redemption_invoices', 'redemption_excess' => 'redemption_invoices', 'redemption_cancel' => 'redemption_invoices',
            'qr_cash_return' => 'redemption_invoices', 'branch_order' => 'branch_order_requests', 'branch_order_undo' => 'branch_order_requests',
            'stock_return' => 'stock_returns', 'sales_return' => 'sales_returns', 'purchase' => 'purchases'];
        $out = [];
        foreach ($moves->whereNotNull('ref_id')->groupBy('ref_type') as $type => $group) {
            if (! isset($table[$type])) {
                continue;
            }
            foreach ($sources[$table[$type]]()->whereIn('t.id', $group->pluck('ref_id')->unique()->all())->get() as $r) {
                $out[$type . '|' . $r->id] = implode(' · ', array_filter([
                    $r->no,
                    trim(($r->who ?? '') . (! empty($r->code) ? ' (' . $r->code . ')' : '')),
                    ! empty($r->due) ? __('Due') . ' #' . $r->due : null,
                ])) ?: '#' . $r->id;
            }
        }

        return $out;
    }
}
