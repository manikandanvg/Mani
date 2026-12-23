<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\DigiAutopayResource\Pages;
use App\Models\DigiAutopay;
use App\Models\DigiAutopayCharge;
use App\Services\Payment\DigiAutopayService;
use App\Support\Money;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * L-BOX → Daily AutoPay (board 2026-12-04): every Digi Market AutoPay plan and its daily debits,
 * with the state of the timer that raises them. Read-only apart from "Cancel plan".
 */
class DigiAutopayResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = DigiAutopay::class;

    protected static ?string $navigationGroup = 'L-BOX';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $navigationLabel = 'Daily AutoPay';

    protected static ?string $modelLabel = 'AutoPay plan';

    protected static ?string $pluralModelLabel = 'Daily AutoPay';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'daily-autopay';

    public const STATUS = [
        DigiAutopay::STATUS_CREATED => 'Not approved',
        DigiAutopay::STATUS_PENDING => 'Waiting for the bank',
        DigiAutopay::STATUS_ACTIVE => 'Active',
        DigiAutopay::STATUS_PAUSED => 'Paused by the customer',
        DigiAutopay::STATUS_CANCELLED => 'Cancelled',
        DigiAutopay::STATUS_REJECTED => 'Rejected',
    ];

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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['member', 'charges.purchase']))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Started')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('member.member_code')->label('Distributor')->searchable()
                    ->description(fn (DigiAutopay $r) => $r->member?->name),
                Tables\Columns\TextColumn::make('metal')->badge()->formatStateUsing(fn ($state) => ucfirst((string) $state))
                    ->color(fn ($state) => $state === 'gold' ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('amount')->label('Per day')->formatStateUsing(fn ($state) => Money::inr((float) $state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => static::STATUS[$state] ?? ucfirst((string) $state))
                    ->color(fn ($state) => match ($state) {
                        DigiAutopay::STATUS_ACTIVE => 'success',
                        DigiAutopay::STATUS_PENDING, DigiAutopay::STATUS_PAUSED => 'warning',
                        DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (DigiAutopay $r) => $r->ended_reason),
                Tables\Columns\TextColumn::make('last_raised_on')->label('Last debit raised')->date('d M Y')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('debits')->label('Debits')
                    // a plan the saver never approved has no debit at all — its unpaid first order is not "on the way"
                    ->state(fn (DigiAutopay $r) => $r->status === DigiAutopay::STATUS_CREATED ? 'Approval not completed'
                        : $r->charges->where('status', DigiAutopayCharge::STATUS_CAPTURED)->count() . ' received · '
                        . $r->charges->where('status', DigiAutopayCharge::STATUS_RAISED)->count() . ' on the way · '
                        . $r->charges->where('status', DigiAutopayCharge::STATUS_FAILED)->count() . ' failed'),
                Tables\Columns\TextColumn::make('invested')->label('Received')->alignEnd()
                    ->state(fn (DigiAutopay $r) => (float) $r->charges->where('status', DigiAutopayCharge::STATUS_CAPTURED)->sum('amount'))
                    ->formatStateUsing(fn ($state) => Money::inr((float) $state)),
                Tables\Columns\TextColumn::make('grams')->label('Metal bought')->alignEnd()
                    ->state(fn (DigiAutopay $r) => number_format((float) $r->charges->sum(fn ($c) => (float) ($c->purchase?->grams ?? 0)), 4) . ' g'),
                Tables\Columns\TextColumn::make('razorpay_token_id')->label('Mandate')->copyable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(static::STATUS),
                Tables\Filters\SelectFilter::make('metal')->options(['gold' => 'Gold', 'silver' => 'Silver']),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->modalWidth('3xl'),
                Tables\Actions\Action::make('sync')->label('Check with Razorpay')->icon('heroicon-o-arrow-path')->color('gray')
                    ->visible(fn (DigiAutopay $r) => ! in_array($r->status, [DigiAutopay::STATUS_CANCELLED, DigiAutopay::STATUS_REJECTED], true))
                    ->action(function (DigiAutopay $r) {
                        $res = app(DigiAutopayService::class)->sync($r);
                        Notification::make()->success()
                            ->title('Razorpay says: mandate ' . ($res['mandate'] ?: 'not found'))
                            ->body($res['settled'] . ' debit(s) brought up to date. Plan is now: ' . (static::STATUS[$r->fresh()->status] ?? $r->fresh()->status) . '.')
                            ->send();
                    }),
                Tables\Actions\Action::make('remind')->label('Send approval reminder')->icon('heroicon-o-bell-alert')->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(fn (DigiAutopay $r) => 'Reminders sent so far: ' . (int) $r->approval_reminders
                        . ($r->approval_reminded_at ? ' (last ' . \Illuminate\Support\Carbon::parse($r->approval_reminded_at)->format('d M Y H:i') . ')' : '') . '.')
                    ->visible(fn (DigiAutopay $r) => $r->status === DigiAutopay::STATUS_CREATED)
                    ->action(function (DigiAutopay $r) {
                        $sent = app(DigiAutopayService::class)->remind($r);
                        $sent
                            ? Notification::make()->success()->title('Reminder sent to ' . ($r->member?->member_code ?? 'the distributor'))->send()
                            : Notification::make()->warning()->title('No reminder sent')
                                ->body('Plan is now: ' . (static::STATUS[$r->fresh()->status] ?? $r->fresh()->status) . ', or the distributor already runs an AutoPay for this metal.')->send();
                    }),
                Tables\Actions\Action::make('cancel')->label('Cancel plan')->icon('heroicon-o-x-circle')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The mandate is cancelled at the bank and no further amount is debited. Metal already bought stays with the distributor.')
                    ->visible(fn (DigiAutopay $r) => in_array($r->status, DigiAutopay::LIVE, true))
                    ->action(function (DigiAutopay $r) {
                        app(DigiAutopayService::class)->cancel($r, 'Cancelled by Head Office');
                        Notification::make()->warning()->title('AutoPay plan cancelled')->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('remind')->label('Send approval reminder')->icon('heroicon-o-bell-alert')->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Only the plans that are "Not approved" get a reminder.')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (\Illuminate\Support\Collection $records) {
                        $service = app(DigiAutopayService::class);
                        $sent = $records->filter(fn (DigiAutopay $r) => $service->remind($r))->count();
                        Notification::make()->success()->title($sent . ' reminder(s) sent')
                            ->body(($records->count() - $sent) . ' skipped (approved, ended, or an AutoPay for that metal already runs).')->send();
                    }),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('AutoPay plan')->columns(3)->schema([
                Infolists\Components\TextEntry::make('member.member_code')->label('Distributor')
                    ->formatStateUsing(fn ($state, DigiAutopay $r) => $state . ' — ' . ($r->member?->name ?? '')),
                Infolists\Components\TextEntry::make('metal')->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                Infolists\Components\TextEntry::make('amount')->label('Per day')->formatStateUsing(fn ($state) => Money::inr((float) $state)),
                Infolists\Components\TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => static::STATUS[$state] ?? $state),
                Infolists\Components\TextEntry::make('activated_at')->label('Mandate confirmed')->dateTime('d M Y H:i')->placeholder('Not yet'),
                Infolists\Components\TextEntry::make('ended_at')->label('Ended')->dateTime('d M Y H:i')->placeholder('—'),
                Infolists\Components\TextEntry::make('razorpay_token_id')->label('Mandate (token)')->copyable()->placeholder('—'),
                Infolists\Components\TextEntry::make('razorpay_customer_id')->label('Razorpay customer')->copyable()->placeholder('—'),
                Infolists\Components\TextEntry::make('ended_reason')->label('Reason')->placeholder('—'),
            ]),
            Infolists\Components\Section::make('Debits')->schema([
                Infolists\Components\RepeatableEntry::make('charges')->label('')->columns(5)->schema([
                    Infolists\Components\TextEntry::make('raised_on')->label('Raised on')->date('d M Y'),
                    Infolists\Components\TextEntry::make('amount')->formatStateUsing(fn ($state) => Money::inr((float) $state)),
                    Infolists\Components\TextEntry::make('status')->badge()
                        ->formatStateUsing(fn ($state) => match ($state) {
                            DigiAutopayCharge::STATUS_CAPTURED => 'Received', DigiAutopayCharge::STATUS_FAILED => 'Failed', default => 'On the way',
                        })
                        ->color(fn ($state) => match ($state) {
                            DigiAutopayCharge::STATUS_CAPTURED => 'success', DigiAutopayCharge::STATUS_FAILED => 'danger', default => 'warning',
                        }),
                    Infolists\Components\TextEntry::make('purchase.grams')->label('Metal bought')->numeric(decimalPlaces: 4)->suffix(' g')->placeholder('—'),
                    Infolists\Components\TextEntry::make('failure_reason')->label('Note')->placeholder(fn (DigiAutopayCharge $c) => $c->razorpay_payment_id ?: '—'),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDigiAutopays::route('/'),
        ];
    }
}
