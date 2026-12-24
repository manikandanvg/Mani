<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ExpoDesk;
use App\Filament\Concerns\HqOnly;
use App\Filament\Concerns\TranslatesNavigation;
use App\Models\Branch;
use App\Models\Expo;
use App\Models\ExpoAttendance;
use App\Models\ExpoEntry;
use App\Models\ExpoParticipant;
use App\Services\ExpoPassService;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The gate of an expo: scan a Premium Pass, grant entry, and see who has come (Head Office). */
class ExpoAttendanceRegister extends Page implements HasTable
{
    use ExpoDesk, HqOnly, InteractsWithTable;
    use TranslatesNavigation;

    protected static ?string $slug = 'expo-attendance';

    protected static ?string $navigationIcon = 'heroicon-o-qr-code';

    protected static ?string $navigationGroup = 'Expo';

    protected static ?int $navigationSort = 9;

    protected static ?string $navigationLabel = 'Attendance';

    protected static ?string $title = 'Expo Attendance';

    protected static string $view = 'filament.pages.expo-attendance';

    public ?int $expoId = null;

    /** The last scan: tone, title and the holder. */
    public ?array $result = null;

    public function mount(): void
    {
        $this->expoId = $this->currentExpoId();
    }

    public function updatedExpoId(): void
    {
        $this->result = null;
        $this->resetTable();
    }

    public function scan(string $code): void
    {
        $expo = Expo::find($this->expoId);
        try {
            abort_unless($expo, 422, 'Pick the expo first.');
            $r = app(ExpoPassService::class)->enter($expo, $code);
        } catch (HttpException $e) {
            $this->result = ['tone' => '#dc2626', 'title' => $e->getMessage()];

            return;
        }
        $p = $r['pass'];
        $this->result = ['tone' => $r['again'] ? '#d97706' : '#16a34a',
            'title' => $r['again'] ? 'Already entered today at ' . $r['entered_at']->format('H:i') : 'Entry granted',
            'name' => $p->member?->name, 'code' => $p->member?->member_code, 'phone' => $p->member?->phone, 'pass' => $p->pass_no, 'branch' => $p->entry->branch?->name];
    }

    /** @return array{passes: int, today: int} */
    public function counts(): array
    {
        return ['passes' => $this->passes()->count(),
            'today' => ExpoAttendance::whereDate('day', now()->toDateString())->whereIn('expo_participant_id', $this->passes()->select('expo_participants.id'))->count()];
    }

    protected function passes(): Builder
    {
        return ExpoParticipant::query()->whereNotNull('pass_no')
            ->whereHas('entry', fn ($q) => $q->where('expo_id', (int) $this->expoId)->where('status', ExpoEntry::APPROVED));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->passes()->with('member', 'entry.branch', 'attendances')->withMax('attendances', 'entered_at'))
            ->defaultSort('attendances_max_entered_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('member.name')->label('Name')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('member.member_code')->label('User ID')->searchable(),
                Tables\Columns\TextColumn::make('member.phone')->label('Phone')->searchable(),
                Tables\Columns\TextColumn::make('pass_no')->label('Pass #')->searchable(),
                Tables\Columns\TextColumn::make('entry.branch.name')->label('Branch'),
                Tables\Columns\TextColumn::make('attendances_max_entered_at')->label('Last entry')->dateTime('d M Y H:i')->sortable()->placeholder('Not yet'),
                Tables\Columns\TextColumn::make('days')->label('Days attended')->alignCenter()->state(fn (ExpoParticipant $record) => $record->attendances->count()),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('entered')->label('Entered today')
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('attendances', fn ($a) => $a->whereDate('day', now()->toDateString())),
                        false: fn (Builder $q) => $q->whereDoesntHave('attendances', fn ($a) => $a->whereDate('day', now()->toDateString())),
                    ),
                Tables\Filters\SelectFilter::make('branch')->options(fn () => Branch::fullOptions())->searchable()
                    ->query(fn ($query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('entry', fn ($e) => $e->where('branch_id', $id)))),
            ])
            ->actions([
                // found by name, user ID or phone in the search box: entry without the pass in hand
                Tables\Actions\Action::make('enter')->label('Grant entry')->icon('heroicon-o-check-circle')->color('success')
                    ->action(function (ExpoParticipant $record) {
                        $this->scan((string) $record->pass_code);
                        $this->flushCachedTableRecords();
                    }),
            ])
            ->bulkActions([]);
    }
}
