<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TaskAssignmentResource;
use App\Models\Member;
use App\Services\Tasks\TaskEngine;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/**
 * Duty Chart (New Year announcement 2027, point 10; user 2027-01-01: "a separate page").
 *
 * One page of its own — not inside any other menu — that shows a distributor / dealer the
 * duties of the month (the TBP tasks measured by the Monthly Tasks engine), how far each one
 * is, the month's score and the rank held. A dealer sees their own chart; Head Office picks
 * any distributor. January 2027 is the trial: the chart is monitored only, no payout is
 * scaled by it (config features.duty_chart_trial_until, TaskScore::factorFor).
 */
class DutyChart extends Page implements HasForms
{
    use \App\Filament\Concerns\TranslatesNavigation;
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Duty Chart';

    protected static ?int $navigationSort = -1;

    protected static ?string $title = 'Duty Chart';

    protected static string $view = 'filament.pages.duty-chart';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return (bool) $u && ! ($u->isSupport() ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return \App\Support\Features::monthlyTasks() && static::canAccess();
    }

    protected static function isDealer(): bool
    {
        return (bool) auth()->user()?->isDistributor();
    }

    public function mount(): void
    {
        $u = auth()->user();
        $this->form->fill([
            'member_id' => filled($u?->member_code) ? Member::where('member_code', $u->member_code)->value('id') : null,
            'month' => Carbon::now()->format('Y-m'),
        ]);
    }

    public function form(Forms\Form $form): Forms\Form
    {
        return $form->statePath('data')->columns(3)->schema([
            Forms\Components\Select::make('member_id')->label('Distributor')
                ->visible(fn () => ! static::isDealer())
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => Member::query()
                    ->where(fn ($q) => $q->where('member_code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->limit(30)->get()->mapWithKeys(fn (Member $m) => [$m->id => $m->member_code . ' — ' . $m->name])->all())
                ->getOptionLabelUsing(fn ($value) => ($m = Member::find($value)) ? $m->member_code . ' — ' . $m->name : null)
                ->live()->columnSpan(2),
            Forms\Components\Select::make('month')->options(TaskAssignmentResource::monthOptions())->native(false)->live(),
        ]);
    }

    /** The member whose chart is shown — a dealer can only ever see their own. */
    protected function member(): ?Member
    {
        $u = auth()->user();
        if (static::isDealer()) {
            return filled($u?->member_code) ? Member::with('rank')->where('member_code', $u->member_code)->first() : null;
        }
        $id = $this->data['member_id'] ?? null;

        return $id ? Member::with('rank')->find($id) : null;
    }

    /** @return array{member:?Member, rank:?string, trial:bool, summary:?array} */
    public function chart(): array
    {
        $member = $this->member();
        $month = Carbon::createFromFormat('Y-m-d', (($this->data['month'] ?? null) ?: Carbon::now()->format('Y-m')) . '-01')->startOfMonth();
        $trialUntil = (string) config('features.duty_chart_trial_until', '');

        return [
            'member' => $member,
            'rank' => $member?->rank ? (\App\Support\Translatable::pick($member->rank->name) ?: null) : null,
            'trial' => $trialUntil !== '' && $month->toDateString() <= $trialUntil,
            'summary' => $member ? app(TaskEngine::class)->summary($member, $month) : null,
        ];
    }
}
