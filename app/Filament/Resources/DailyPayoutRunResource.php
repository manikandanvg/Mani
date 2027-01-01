<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\DailyPayoutRunResource\Pages;
use App\Filament\Resources\DailyPayoutRunResource\RelationManagers\LedgerRowsRelationManager;
use App\Filament\Resources\DailyPayoutRunResource\RelationManagers\MarginRowsRelationManager;
use App\Models\DailyPayoutRun;
use App\Support\Money;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * Commissions → Daily Payouts (user 2027-01-02): one row per nightly `commission:daily-payout`
 * run — totals, the figures per income, the entries it settled and the log file.
 */
class DailyPayoutRunResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = DailyPayoutRun::class;

    protected static ?string $navigationGroup = 'Commissions';

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Daily Payouts';

    protected static ?string $modelLabel = 'Daily Payout';

    protected static ?string $pluralModelLabel = 'Daily Payouts';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function statusColor(?string $state): string
    {
        return match ($state) { 'done' => 'success', 'partial' => 'warning', 'failed' => 'danger', default => 'gray' };
    }

    public static function table(Table $table): Table
    {
        $money = fn ($state) => Money::inr((float) $state);

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('started_at')->label('Run at')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('settled_upto')->label('Earned up to')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn (?string $state) => static::statusColor($state)),
                Tables\Columns\TextColumn::make('entries')->numeric(),
                Tables\Columns\TextColumn::make('beneficiaries')->numeric(),
                Tables\Columns\TextColumn::make('gross')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('tds')->label('TDS')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('service_charge')->label('Service charge')->formatStateUsing($money),
                Tables\Columns\TextColumn::make('net')->label('Net to wallets')->formatStateUsing($money),
                ...collect(\App\Console\Commands\CommissionDailyPayout::STREAMS)->map(fn (string $type) => Tables\Columns\TextColumn::make('stream_' . $type)
                    ->label(\App\Services\CommissionApprovalService::label($type) . ' (net)')
                    ->state(fn (DailyPayoutRun $r) => Money::inr((float) ($r->streams[$type]['net'] ?? 0)))
                    ->toggleable(isToggledHiddenByDefault: true))->all(),
                Tables\Columns\TextColumn::make('finished_at')->label('Finished')->dateTime('d M Y H:i:s')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(['done' => 'Done', 'partial' => 'Partial', 'failed' => 'Failed', 'running' => 'Running']),
            ])
            ->actions([
                // No 'view' page registered (house pattern, board 2026-08-26) — View opens the run
                // as a popup: what was paid, per income and per beneficiary, and the log.
                Tables\Actions\ViewAction::make()->modalWidth('7xl')
                    ->modalHeading(fn (DailyPayoutRun $record) => 'Daily payout ' . $record->label()),
                Tables\Actions\Action::make('entries')
                    ->label('Entries')->icon('heroicon-o-list-bullet')->color('gray')
                    ->url(fn (DailyPayoutRun $record) => static::getUrl('entries', ['record' => $record])),
                Tables\Actions\Action::make('downloadLog')
                    ->label('Log')->icon('heroicon-o-document-text')->color('gray')
                    ->visible(fn (DailyPayoutRun $record) => static::hasLog($record))
                    ->action(fn (DailyPayoutRun $record) => response()->download(Storage::disk('local')->path($record->log_path))),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Run')->columns(4)->schema([
                Infolists\Components\TextEntry::make('started_at')->label('Run at')->dateTime('d M Y H:i:s'),
                Infolists\Components\TextEntry::make('finished_at')->label('Finished')->dateTime('d M Y H:i:s')->placeholder('—'),
                Infolists\Components\TextEntry::make('window')->label('Entries earned')
                    ->state(fn (DailyPayoutRun $r) => $r->from_date?->format('d M Y') . ' → ' . $r->settled_upto?->format('d M Y')),
                Infolists\Components\TextEntry::make('status')->badge()->color(fn (?string $state) => static::statusColor($state)),
            ]),
            Infolists\Components\Section::make('Incomes')->schema([
                Infolists\Components\TextEntry::make('streams_table')->hiddenLabel()
                    ->state(fn (DailyPayoutRun $r) => new HtmlString(static::streamsHtml($r))),
            ]),
            Infolists\Components\Section::make('Paid')->schema([
                Infolists\Components\TextEntry::make('paid_table')->hiddenLabel()
                    ->state(fn (DailyPayoutRun $r) => new HtmlString(static::paidHtml($r))),
            ]),
            Infolists\Components\Section::make('Log')->schema([
                Infolists\Components\TextEntry::make('log_path')->label('File')->placeholder('—')->copyable(),
                Infolists\Components\TextEntry::make('log_text')->hiddenLabel()
                    ->state(fn (DailyPayoutRun $r) => new HtmlString('<pre style="white-space:pre-wrap;font-size:.75rem;max-height:28rem;overflow:auto;background:#f8f7f4;border:1px solid #e7e5e4;border-radius:.5rem;padding:.75rem">' . e(static::logText($r)) . '</pre>')),
            ])->collapsible(),
        ]);
    }

    public static function getRelations(): array
    {
        return [LedgerRowsRelationManager::class, MarginRowsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDailyPayoutRuns::route('/'),
            // the entry tables (with export) — deliberately NOT named 'view', so View stays a popup
            'entries' => Pages\ViewDailyPayoutRun::route('/{record}'),
        ];
    }

    // ------------------------------------------------------------------ helpers

    public static function hasLog(DailyPayoutRun $run): bool
    {
        return $run->log_path && Storage::disk('local')->exists($run->log_path);
    }

    /** One line per income + the run total. */
    public static function streamsHtml(DailyPayoutRun $run): string
    {
        $td = fn (string $v, bool $right = true, bool $bold = false) => '<td style="padding:.35rem .5rem' . ($right ? ';text-align:right' : '') . ($bold ? ';font-weight:600' : '') . '">' . $v . '</td>';
        $html = '<div style="overflow:auto"><table class="w-full text-sm" style="border-collapse:collapse"><thead><tr style="border-bottom:1px solid #e7e5e4">';
        foreach (['Income' => false, 'Entries' => true, 'Beneficiaries' => true, 'Gross' => true, 'TDS' => true, 'Service charge' => true, 'Net' => true, 'Paid, no member wallet' => true, 'Seconds' => true, 'Result' => false] as $h => $right) {
            $html .= '<th style="padding:.35rem .5rem;text-align:' . ($right ? 'right' : 'left') . '">' . e($h) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ((array) $run->streams as $s) {
            $html .= '<tr style="border-bottom:1px solid #f1efe9">' . $td(e((string) ($s['label'] ?? '')), false)
                . $td(number_format((int) ($s['rows'] ?? 0))) . $td(number_format((int) ($s['beneficiaries'] ?? 0)))
                . $td(e(Money::group((float) ($s['gross'] ?? 0)))) . $td(e(Money::group((float) ($s['tds'] ?? 0)))) . $td(e(Money::group((float) ($s['service'] ?? 0))))
                . $td(e(Money::group((float) ($s['net'] ?? 0))), true, true) . $td(e(Money::group((float) ($s['no_wallet'] ?? 0))))
                . $td((string) (int) ($s['seconds'] ?? 0))
                . $td(filled($s['error'] ?? null) ? '<span style="color:#b91c1c">Failed: ' . e((string) $s['error']) . '</span>' : 'OK', false) . '</tr>';
        }
        $html .= '</tbody><tfoot><tr style="font-weight:700;border-top:2px solid #e7e5e4">' . $td('Total', false)
            . $td(number_format((int) $run->entries)) . $td(number_format((int) $run->beneficiaries))
            . $td(e(Money::group((float) $run->gross))) . $td(e(Money::group((float) $run->tds))) . $td(e(Money::group((float) $run->service_charge)))
            . $td(e(Money::group((float) $run->net))) . $td(e(Money::group((float) $run->no_wallet))) . $td('') . $td('', false) . '</tr></tfoot></table></div>';

        return $html;
    }

    /**
     * What the run paid: one line per beneficiary per income — Sales Incentive per member, the
     * margins per branch with the distributor whose wallet was credited.
     */
    public static function paidHtml(DailyPayoutRun $run): string
    {
        $lines = [];
        $ic = $run->ledgerRows()->reorder()
            ->selectRaw('member_id, COUNT(*) AS n, SUM(amount / COALESCE(NULLIF(fx_rate, 0), 1)) AS gross, SUM(tds) AS tds, SUM(service_charge) AS service, SUM(net_amount) AS net')
            ->groupBy('member_id')->with('member:id,member_code,name')->get();
        foreach ($ic as $r) {
            $lines[] = [(string) ($r->member?->member_code ?? '#' . $r->member_id), (string) ($r->member?->name ?? ''), \App\Services\CommissionApprovalService::label('IC'), '', (int) $r->n, (float) $r->gross, (float) $r->tds, (float) $r->service, (float) $r->net];
        }
        $margins = $run->marginRows()->reorder()
            ->selectRaw('branch_id, com_type_id, COUNT(*) AS n, SUM(com_value / COALESCE(NULLIF(fx_rate, 0), 1)) AS gross, SUM(tds) AS tds, SUM(service_charge) AS service, SUM(net_amount) AS net')
            ->groupBy('branch_id', 'com_type_id')->with('branch.distributorUser.memberAccount')->get();
        foreach ($margins as $r) {
            $payee = $r->branch?->distributorUser?->memberAccount;
            $lines[] = [(string) ($payee?->member_code ?? 'No member wallet'), (string) ($payee?->name ?? ''),
                DailyPayoutRunResource\RelationManagers\MarginRowsRelationManager::TYPES[(int) $r->com_type_id] ?? (string) $r->com_type_id,
                (string) ($r->branch?->name ?? '#' . $r->branch_id), (int) $r->n, (float) $r->gross, (float) $r->tds, (float) $r->service, (float) $r->net];
        }
        if (! $lines) {
            return '<p class="text-sm text-gray-500">Nothing was paid in this run.</p>';
        }
        usort($lines, fn ($a, $b) => [$a[0], $a[2], $a[3]] <=> [$b[0], $b[2], $b[3]]);

        $html = '<div style="max-height:28rem;overflow:auto"><table class="w-full text-sm" style="border-collapse:collapse"><thead><tr style="border-bottom:1px solid #e7e5e4">';
        foreach (['Paid to' => false, 'Name' => false, 'Income' => false, 'Branch' => false, 'Entries' => true, 'Gross' => true, 'TDS' => true, 'Service charge' => true, 'Net' => true] as $h => $right) {
            $html .= '<th style="padding:.3rem .5rem;text-align:' . ($right ? 'right' : 'left') . '">' . e($h) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($lines as $l) {
            $html .= '<tr style="border-bottom:1px solid #f1efe9">';
            foreach ($l as $i => $v) {
                $html .= '<td style="padding:.3rem .5rem' . ($i >= 4 ? ';text-align:right' : '') . ($i === 8 ? ';font-weight:600' : '') . '">'
                    . e($i > 4 ? Money::group((float) $v) : ($i === 4 ? number_format((int) $v) : (string) $v)) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /** The log as written (the first part of a very long one — the whole file is the download). */
    public static function logText(DailyPayoutRun $run, int $lines = 400): string
    {
        if (! static::hasLog($run)) {
            return '(no log file)';
        }
        $all = preg_split('/\r?\n/', rtrim((string) Storage::disk('local')->get($run->log_path)));
        if (count($all) <= $lines) {
            return implode("\n", $all);
        }

        return implode("\n", array_slice($all, 0, $lines - 6)) . "\n…\n" . implode("\n", array_slice($all, -5));
    }
}
