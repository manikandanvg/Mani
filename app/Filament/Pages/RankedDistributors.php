<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\RankChangeResource;
use App\Models\Member;
use App\Models\Rank;
use App\Support\Money;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * System → Ranked Distributor (user 2026-11-04): every distributor holding a TBP stage, with the
 * date the CURRENT stage was reached (the latest promotion into it on the rank_changes register —
 * billing, cut-off or the calibration from bond history). Filter by achievement date interval and
 * by rank; export through the table toolbar.
 */
class RankedDistributors extends Page implements HasTable
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use HqOnly;
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $navigationGroup = 'System';

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Ranked Distributor';

    protected static ?string $title = 'Ranked Distributor';

    protected static ?string $slug = 'ranked-distributors';

    protected static string $view = 'filament.pages.ranked-distributors';

    /** Latest promotion INTO the member's current rank — one row per member, as a sub-select. */
    protected function achievedAtSql(): string
    {
        return '(select max(rc.changed_at) from rank_changes rc where rc.member_id = members.id and rc.to_rank_id = members.rank_id)';
    }

    public function table(Table $table): Table
    {
        $achieved = $this->achievedAtSql();

        return $table
            ->query(Member::query()
                ->select('members.*')
                ->selectRaw($achieved . ' as achieved_at')
                ->with(['rank', 'branch', 'tbpAwards'])
                ->whereHas('rank', fn ($q) => $q->where('depth', '>=', 1)))
            ->defaultSort('achieved_at', 'desc')
            ->paginated([25, 50, 100, 200])
            ->columns([
                Tables\Columns\TextColumn::make('member_code')->label('Distributor ID')->searchable()->sortable()->copyable(),
                Tables\Columns\TextColumn::make('name')->label('Name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('phone')->label('Phone')->searchable()->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('city')->label('City')->searchable()->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('rank.code')->label('Rank')->badge()->color('success')
                    ->formatStateUsing(fn ($state, Member $r) => RankChangeResource::rankLabel($r->rank))
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy(
                        Rank::select('depth')->whereColumn('ranks.id', 'members.rank_id'), $direction)),
                Tables\Columns\TextColumn::make('achieved_at')->label('Achieved on')->dateTime('d M Y')->sortable()->placeholder('—')
                    ->description(fn (Member $r) => $this->achievedVia($r)),
                Tables\Columns\TextColumn::make('award')->label('Award')->badge()
                    ->state(fn (Member $r) => ($a = $r->tbpAwards->firstWhere('rank_id', $r->rank_id))
                        ? ($a->already_given ? 'Already given' : '₹' . Money::group((float) $a->amount) . ' · ' . $a->given_on->format('d M Y'))
                        : 'Pending')
                    ->color(fn (string $state) => $state === 'Pending' ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('unpure_bv')->label('Own BV')->formatStateUsing(fn ($state) => Money::inr((float) $state))->alignEnd()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('unpure_gbv')->label('Group BV')->formatStateUsing(fn ($state) => Money::inr((float) $state))->alignEnd()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('joined_on')->label('Joined')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\Filter::make('achieved')->label('Achieved between')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('From'),
                        Forms\Components\DatePicker::make('to')->label('To'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereRaw('DATE(' . $achieved . ') >= ?', [$d]))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->whereRaw('DATE(' . $achieved . ') <= ?', [$d])))
                    ->indicateUsing(fn (array $data) => array_filter([
                        ($data['from'] ?? null) ? 'Achieved from ' . $data['from'] : null,
                        ($data['to'] ?? null) ? 'Achieved to ' . $data['to'] : null,
                    ])),
                Tables\Filters\SelectFilter::make('rank_id')->label('Rank')->multiple()
                    ->options(fn () => Rank::where('depth', '>=', 1)->orderBy('depth')->get()
                        ->mapWithKeys(fn (Rank $r) => [$r->id => RankChangeResource::rankLabel($r)])->all()),
                Tables\Filters\TernaryFilter::make('award')->label('Award')
                    ->placeholder('All')->trueLabel('Pending')->falseLabel('Settled')
                    ->queries(
                        true: fn (Builder $q) => $q->whereRaw('not exists (select 1 from tbp_awards a where a.member_id = members.id and a.rank_id = members.rank_id)'),
                        false: fn (Builder $q) => $q->whereRaw('exists (select 1 from tbp_awards a where a.member_id = members.id and a.rank_id = members.rank_id)'),
                    ),
                Tables\Filters\SelectFilter::make('branch_id')->label('Branch')
                    ->options(fn () => \App\Models\Branch::fullOptions())
                    ->searchable(),
            ])
            ->actions([
                // Board 2026-12-02: the real settlement of the stage award. Ticked "already given"
                // it is only recorded; otherwise the amount goes to the distributor's cash wallet.
                Tables\Actions\Action::make('give_award')->label('Give Award')->icon('heroicon-o-gift')->color('warning')
                    ->modalHeading(fn (Member $r) => 'Give Award — ' . $r->name . ' (' . $r->member_code . ')')
                    ->modalWidth('lg')
                    ->modalSubmitActionLabel('Give Award')
                    ->visible(fn (Member $r) => \App\Services\TbpAwardService::pending($r)->isNotEmpty())
                    ->form(fn (Member $r) => array_merge(
                        \App\Services\TbpAwardService::pending($r)->map(fn ($s) => Forms\Components\Fieldset::make(
                            \App\Services\TbpAwardService::label($s['rank'])
                                . (($t = \App\Services\TbpAwardService::title($s['rank'])) ? ' — ' . $t : ''))
                            ->columns(2)
                            ->schema([
                                Forms\Components\TextInput::make('awards.' . $s['rank']->id . '.amount')
                                    ->label('TBP reward amount (₹)')->numeric()->minValue(0)->prefix('₹')
                                    ->default((float) $s['rank']->reward_amount ?: null),
                                Forms\Components\Checkbox::make('awards.' . $s['rank']->id . '.already_given')
                                    ->label('Already given')->inline(false)
                                    // an award of an earlier stage was handed over long ago
                                    ->default((int) $s['rank']->id !== (int) $r->rank_id),
                            ]))->all(),
                        [Forms\Components\TextInput::make('note')->label('Note (optional)')->maxLength(255)],
                    ))
                    ->action(function (Member $r, array $data) {
                        try {
                            $res = app(\App\Services\TbpAwardService::class)->give($r, (array) ($data['awards'] ?? []), $data['note'] ?? null, auth()->id());
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                            \Filament\Notifications\Notification::make()->danger()->title('Could not give the award')->body($e->getMessage())->send();

                            return;
                        }
                        \Filament\Notifications\Notification::make()->success()->title('Award settled')
                            ->body($res['credited'] > 0
                                ? '₹' . Money::group($res['credited']) . ' added to the cash wallet of ' . $r->name . '.'
                                : 'Recorded as already given — nothing was credited.')
                            ->send();
                    }),
                Tables\Actions\Action::make('history')->label('History')->icon('heroicon-o-clock')
                    ->url(fn (Member $r) => RankChangeResource::getUrl('index', ['tableSearch' => $r->member_code])),
            ])
            ->bulkActions([]);
    }

    protected function achievedVia(Member $r): ?string
    {
        $row = DB::table('rank_changes')->where('member_id', $r->id)->where('to_rank_id', $r->rank_id)
            ->orderByDesc('changed_at')->first(['source', 'from_rank_id']);
        if (! $row) {
            return null;
        }
        $from = $row->from_rank_id ? Rank::find($row->from_rank_id) : null;

        return ($from ? 'from ' . RankChangeResource::rankLabel($from) . ' · ' : '') . (\App\Models\RankChange::SOURCES[$row->source] ?? $row->source);
    }
}
