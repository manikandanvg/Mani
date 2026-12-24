<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ExpoDesk;
use App\Filament\Concerns\HqOnly;
use App\Filament\Concerns\TranslatesNavigation;
use App\Models\Branch;
use App\Models\ExpoEntry;
use App\Models\ExpoParticipant;
use App\Services\ExpoPassService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Every Premium Pass issued (Head Office). */
class ExpoPasses extends Page implements HasTable
{
    use ExpoDesk, HqOnly, InteractsWithTable;
    use TranslatesNavigation;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    protected static ?string $navigationGroup = 'Expo';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'Premium Passes';

    protected static ?string $title = 'Premium Passes';

    protected static string $view = 'filament.pages.table-only';

    protected static function shareable(ExpoParticipant $p): bool
    {
        return $p->entry->status === ExpoEntry::APPROVED && $p->entry->expo->ends_at->copy()->endOfDay()->isFuture();
    }

    /** Digits for wa.me; a 10-digit number is Indian. */
    protected static function whatsappNumber(?string $phone): string
    {
        $digits = ltrim((string) preg_replace('/\D+/', '', (string) $phone), '0');

        return strlen($digits) === 10 ? '91' . $digits : $digits;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ExpoParticipant::query()->with('member', 'entry.expo', 'entry.branch')->withCount('attendances')->whereNotNull('pass_no'))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('pass_no')->label('Pass #')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('member.name')->label('Name')->searchable(),
                Tables\Columns\TextColumn::make('member.member_code')->label('User ID')->searchable(),
                Tables\Columns\TextColumn::make('member.phone')->label('Phone')->searchable(),
                Tables\Columns\TextColumn::make('entry.expo.name')->label('Expo')->description(fn (ExpoParticipant $record) => $record->entry->expo->starts_at->format('d M Y')),
                Tables\Columns\TextColumn::make('entry.branch.name')->label('Branch'),
                Tables\Columns\TextColumn::make('pass_issued_at')->label('Issued')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('attendances_count')->label('Entry')->badge()
                    ->formatStateUsing(fn ($state, ExpoParticipant $record) => match (true) {
                        $record->entry->status !== ExpoEntry::APPROVED => 'Cancelled',
                        $state > 0 => 'Entered',
                        default => 'Not yet',
                    })
                    ->color(fn ($state, ExpoParticipant $record) => $record->entry->status !== ExpoEntry::APPROVED ? 'danger' : ($state > 0 ? 'success' : 'gray')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('expo')->options(fn () => $this->expoOptions())
                    ->query(fn ($query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('entry', fn ($e) => $e->where('expo_id', $id)))),
                Tables\Filters\SelectFilter::make('branch')->options(fn () => Branch::fullOptions())->searchable()
                    ->query(fn ($query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('entry', fn ($e) => $e->where('branch_id', $id)))),
            ])
            ->actions([
                Tables\Actions\Action::make('pass')->label('View pass')->icon('heroicon-o-ticket')
                    ->visible(fn (ExpoParticipant $record) => $record->entry->status === ExpoEntry::APPROVED)
                    ->url(fn (ExpoParticipant $record) => route('expo.pass', $record), shouldOpenInNewTab: true),
                Tables\Actions\Action::make('share')->label('Share pass')->icon('heroicon-o-share')->color('success')
                    ->visible(fn (ExpoParticipant $record) => self::shareable($record))
                    ->modalHeading(fn (ExpoParticipant $record) => $record->pass_no . ' — ' . $record->member?->name)
                    ->form(fn (ExpoParticipant $record) => [
                        Forms\Components\TextInput::make('link')->label('Browser link')->default(app(ExpoPassService::class)->link($record))->readOnly()->dehydrated(false)
                            ->extraInputAttributes(['onclick' => 'this.select()']),
                    ])
                    ->modalSubmitActionLabel('Send to the app')
                    ->extraModalFooterActions(fn (ExpoParticipant $record) => [
                        Tables\Actions\Action::make('whatsapp')->label('WhatsApp')->color('success')->icon('heroicon-o-chat-bubble-left-right')
                            ->url('https://wa.me/' . self::whatsappNumber($record->member?->phone) . '?text=' . rawurlencode('Your Premium Pass ' . $record->pass_no . ' for '
                                . $record->entry->expo->name . ': ' . app(ExpoPassService::class)->link($record)), shouldOpenInNewTab: true),
                    ])
                    ->action(function (ExpoParticipant $record) {
                        $registered = $this->attempt(fn () => app(ExpoPassService::class)->share($record));
                        if ($registered !== null) {
                            $registered ? Notification::make()->success()->title('Pass sent to the distributor\'s app')->send()
                                : Notification::make()->warning()->title('No phone is registered — the pass is in the app inbox')->body('Share the browser link instead.')->persistent()->send();
                        }
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('shareAll')->label('Send to the app')->icon('heroicon-o-share')->requiresConfirmation()->deselectRecordsAfterCompletion()
                    ->action(function ($records) {
                        $sent = $records->filter(fn (ExpoParticipant $r) => self::shareable($r))->each(fn (ExpoParticipant $r) => app(ExpoPassService::class)->share($r))->count();
                        Notification::make()->success()->title($sent . ' passes sent')->send();
                    }),
            ]);
    }
}
