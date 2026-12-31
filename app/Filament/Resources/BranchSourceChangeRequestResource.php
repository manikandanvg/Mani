<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Concerns\BranchScoped;
use App\Filament\Resources\BranchSourceChangeRequestResource\Pages;
use App\Models\Branch;
use App\Models\BranchSourceChangeRequest;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/**
 * "Order Source" setting. A distributor requests (one-time) to change the branch they order
 * stock from — choosing only from branches ABOVE them in the chain (plus Head Office). Head
 * Office approves, which re-points the branch's source_branch_id, and the Order Form then
 * orders from the new supplier. Branch-scoped: a distributor sees only their own requests.
 */
class BranchSourceChangeRequestResource extends BaseResource
{
    use BranchScoped;

    protected static ?string $model = BranchSourceChangeRequest::class;

    protected static ?string $navigationLabel = 'Order Source Request';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $navigationGroup = 'System';

    public static function getNavigationBadge(): ?string
    {
        // scoped by BranchScoped: HQ sees all pending, a distributor sees only their own
        $count = static::getEloquentQuery()->where('status', 'pending')->count();

        return $count > 0 ? (string) $count : null;
    }

    /** User 2026-11-11: while every branch orders from Head Office only, no new request can be raised. */
    public static function canCreate(): bool
    {
        return ! \App\Models\Branch::hqOnlySourcing() && parent::canCreate();
    }

    /** Only Head Office (non-distributor staff) may approve/reject. */
    protected static function isApprover(): bool
    {
        $u = auth()->user();

        return $u && (! method_exists($u, 'isDistributor') || ! $u->isDistributor());
    }

    public static function form(Form $form): Form
    {
        $isDistributor = (bool) auth()->user()?->isDistributor();

        return $form->schema([
            Forms\Components\Select::make('branch_id')
                ->label('Branch')
                ->options(fn () => Branch::fullOptions())
                ->default(fn () => auth()->user()?->branch_id)
                ->disabled($isDistributor)       // a distributor can only request for their own branch
                ->dehydrated()                   // …but still submit the value
                ->required()
                ->searchable()
                ->live(),
            // User 2027-01-01: the nearest up-dealers for the branch's PINCODE are suggested
            // (same pincode → taluka → district); Head Office is always offered. A dealer picks
            // from the suggestions only; Head Office staff may pick any allowed branch.
            Forms\Components\Select::make('requested_source_branch_id')
                ->label('New supplier (order source)')
                ->helperText(function (Get $get) {
                    $branch = Branch::find($get('branch_id') ?? auth()->user()?->branch_id);
                    if (! $branch) {
                        return 'Pick your branch first.';
                    }

                    return blank($branch->pincode)
                        ? 'This branch has no pincode — enter it on the branch to get nearby suppliers.'
                        : 'Nearest suppliers for pincode ' . $branch->pincode . '.';
                })
                ->options(fn (Get $get) => static::sourceOptions(Branch::find($get('branch_id') ?? auth()->user()?->branch_id)))
                ->searchable()->required()->live()
                ->different('branch_id'),
            Forms\Components\Placeholder::make('source_stock')
                ->label('Stock held by this supplier')
                ->visible(fn (Get $get) => filled($get('requested_source_branch_id')))
                ->content(fn (Get $get) => static::stockTable((int) $get('requested_source_branch_id')))
                ->columnSpanFull(),
            Forms\Components\Textarea::make('note')->label('Reason (optional)')->maxLength(255)->columnSpanFull(),
        ]);
    }

    /**
     * Suppliers offered on the request: the pincode suggestions (nearest first) and Head Office.
     * Head Office staff also get every other allowed branch, after the suggestions.
     *
     * @return array<int, string>
     */
    public static function sourceOptions(?Branch $branch): array
    {
        if (! $branch) {
            return [];
        }
        $out = [];
        foreach (app(\App\Services\Geo\HierarchyMapper::class)->suggest($branch) as $s) {
            $b = $s['branch'];
            $out[$b->id] = $b->name . ' · ' . Branch::levelLabel($b->level)
                . ($b->city ? ' · ' . $b->city : '') . ($b->pincode ? ' ' . $b->pincode : '')
                . ' · ' . $s['reason'] . ($s['km'] !== null ? ' · ' . $s['km'] . ' km' : '');
        }
        $hq = Branch::where('level', 'hq')->orderBy('id')->first();
        if ($hq && (int) $hq->id !== (int) $branch->id) {
            $out[$hq->id] = $hq->name . ' · Head Office';
        }
        if (static::isApprover()) {
            foreach ($branch->sourceCandidates()->get() as $b) {
                $out[$b->id] ??= $b->name . ' · ' . Branch::levelLabel($b->level) . ($b->city ? ' · ' . $b->city : '') . ($b->pincode ? ' ' . $b->pincode : '');
            }
        }

        return $out;
    }

    /** What the picked supplier holds today — shown before the request is raised and to the approver. */
    public static function stockTable(int $branchId): \Illuminate\Support\HtmlString
    {
        $rows = \App\Models\Stock::with('catalogProduct')
            ->where('branch_id', $branchId)->where('quantity', '>', 0)->get()
            ->filter(fn ($s) => $s->catalogProduct && $s->catalogProduct->material !== 'cash')
            ->groupBy('catalog_product_id')
            ->map(fn ($g) => ['cp' => $g->first()->catalogProduct, 'qty' => (float) $g->sum('quantity')])
            ->sortBy(fn ($r) => $r['cp']->code)->values();
        if ($rows->isEmpty()) {
            return new \Illuminate\Support\HtmlString('<span class="text-sm text-gray-500">' . e(__('No gold or silver stock held today.')) . '</span>');
        }
        $html = '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left text-gray-500">'
            . '<th class="py-1 pr-4">' . e(__('Item')) . '</th><th class="py-1 pr-4">' . e(__('Metal')) . '</th><th class="py-1 text-right">' . e(__('Pieces')) . '</th><th class="py-1 pl-4 text-right">' . e(__('Grams')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $cp = $r['cp'];
            $html .= '<tr class="border-t border-gray-200 dark:border-white/10"><td class="py-1 pr-4">' . e($cp->code . ' — ' . \App\Support\Translatable::pick($cp->name))
                . '</td><td class="py-1 pr-4">' . e(strtoupper((string) $cp->material)) . '</td><td class="py-1 text-right">' . e(rtrim(rtrim(number_format($r['qty'], 4), '0'), '.'))
                . '</td><td class="py-1 pl-4 text-right">' . e(rtrim(rtrim(number_format($cp->gramsFromPieces($r['qty']), 4), '0'), '.')) . '</td></tr>';
        }

        return new \Illuminate\Support\HtmlString($html . '</tbody></table></div>');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->searchable(),
                Tables\Columns\TextColumn::make('currentSource.name')->label('Current source')->placeholder('—'),
                Tables\Columns\TextColumn::make('requestedSource.name')->label('Requested source'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn ($state) => match ($state) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('requester.name')->label('By')->placeholder('—'),
                Tables\Columns\TextColumn::make('decided_at')->dateTime()->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected']),
            ])
            ->actions([
                Tables\Actions\Action::make('stock')
                    ->label('Supplier stock')->icon('heroicon-o-cube')->color('gray')
                    ->modalHeading(fn (BranchSourceChangeRequest $r) => $r->requestedSource?->name)
                    ->modalContent(fn (BranchSourceChangeRequest $r) => static::stockTable((int) $r->requested_source_branch_id))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close'),
                Tables\Actions\Action::make('approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (BranchSourceChangeRequest $r) => $r->status === 'pending' && static::isApprover()
                        && ! \App\Models\Branch::hqOnlySourcing())
                    ->action(fn (BranchSourceChangeRequest $r) => static::decide($r, 'approved')),
                Tables\Actions\Action::make('reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (BranchSourceChangeRequest $r) => $r->status === 'pending' && static::isApprover())
                    ->action(fn (BranchSourceChangeRequest $r) => static::decide($r, 'rejected')),
            ]);
    }

    /** Approve (re-point the branch source) or reject, stamping who/when. */
    protected static function decide(BranchSourceChangeRequest $request, string $status): void
    {
        DB::transaction(function () use ($request, $status) {
            if ($status === 'approved') {
                $request->branch->update(['source_branch_id' => $request->requested_source_branch_id]);
            }
            $request->update([
                'status' => $status,
                'decided_by' => auth()->id(),
                'decided_at' => now(),
            ]);
        });
        Branch::forgetSourceApprovals();

        // Decision acknowledgement to the requesting dealer (board 2026-08-11).
        \App\Services\Push\Notifier::to(
            $request->branch?->distributorUser?->memberAccount,
            'order',
            'Supplier change ' . $status,
            $status === 'approved'
                ? 'Your stock-source change was approved — future orders route to the new supplier.'
                : 'Your stock-source change request was rejected. Your current supplier stays unchanged.',
            route: '/stock-orders',
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBranchSourceChangeRequests::route('/'),
            'create' => Pages\CreateBranchSourceChangeRequest::route('/create'),
        ];
    }
}
