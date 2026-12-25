<?php

namespace App\Livewire;

use App\Filament\Resources\ExpoResource;
use App\Models\Expo;
use App\Models\ExpoEntry;
use App\Models\ExpoEntryItem as Item;
use App\Models\Member;
use App\Services\ExpoService;
use App\Services\RdCollectionService;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The dealer's side of an expo (board 2026-12-16): distributor → type → bill / QR / wallet → cart,
 * then the people the branch brings, then Submit. All rules live in ExpoService.
 */
class ExpoCart extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;

    #[Locked]
    public int $expoId;

    public ?array $data = [];

    public ?array $person = [];

    /** The drop-down after "Type": read once, when the distributor or the type changes. */
    #[Locked]
    public array $sources = [];

    /** The row as it would go into the cart … */
    #[Locked]
    public ?array $preview = null;

    /** … or why it cannot. */
    #[Locked]
    public ?string $problem = null;

    public function mount(int $expoId): void
    {
        $this->expoId = $expoId;
        $this->branchId();
        $this->cartForm->fill();
        $this->personForm->fill();
    }

    protected function branchId(): int
    {
        $id = (int) ExpoResource::ownBranchId();
        abort_unless($id && auth()->user()?->isDistributor(), 403);

        return $id;
    }

    protected function expo(): Expo
    {
        return Expo::findOrFail($this->expoId);
    }

    protected function entry(): ?ExpoEntry
    {
        return ExpoEntry::with('items.member', 'people.member')->where('expo_id', $this->expoId)->where('branch_id', $this->branchId())->first();
    }

    protected function getForms(): array
    {
        return ['cartForm', 'personForm'];
    }

    /** @param  bool  $anyBranch  a Spot Booker or a participant may be of another branch, found by the full distributor ID or phone */
    protected function memberSelect(string $label, bool $anyBranch = false): Forms\Components\Select
    {
        $own = fn () => app(ExpoService::class)->membersFor($this->branchId());

        return Forms\Components\Select::make('member_id')->label($label)->searchable()->required()
            ->searchPrompt('Type a name, distributor ID or phone')
            ->getSearchResultsUsing(fn (string $search) => ($anyBranch ? app(ExpoService::class)->cartMembers($this->branchId(), $search)
                : $own()->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('member_code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
                ->limit(50)->get()->mapWithKeys(fn (Member $m) => [$m->id => "{$m->name} ({$m->member_code})"])->all())
            // the id comes from the browser
            ->getOptionLabelUsing(fn ($value) => ($m = ($anyBranch ? Member::query() : $own())->whereKey($value)->first())
                ? "{$m->name} ({$m->member_code})" : null);
    }

    public function cartForm(Form $form): Form
    {
        return $form->statePath('data')->columns(['default' => 1, 'md' => 2, 'xl' => 4])->schema([
            $this->memberSelect('Distributor', true)->live()->afterStateUpdated(fn (Set $set, Get $get) => $this->loadSources($set, $get)),
            Forms\Components\Select::make('type')->options(Item::TYPES)->required()->live()->native(false)
                ->afterStateUpdated(fn (Set $set, Get $get) => $this->loadSources($set, $get)),
            Forms\Components\Select::make('source')->label(fn (Get $get) => Item::TYPES[$get('type')] ?? 'Invoice / QR / Wallet')
                ->options(fn () => $this->sources)->required()->live()->native(false)->searchable()
                ->disabled(fn (Get $get) => blank($get('member_id')) || blank($get('type')))
                ->placeholder(fn (Get $get) => match (true) {
                    blank($get('member_id')) => 'Pick the distributor first',
                    blank($get('type')) => 'Pick the type first',
                    $this->sources === [] => 'Nothing available',
                    default => 'Select',
                })
                ->afterStateUpdated(fn (Set $set, Get $get) => $this->pickSource($set, $get)),
            Forms\Components\TextInput::make('quantity')->numeric()->minValue(0)->required()->live(onBlur: true)
                ->label(fn (Get $get) => $get('type') === Item::DIGI_WALLET ? 'Weight (g)' : 'Amount (₹)')
                ->visible(fn (Get $get) => in_array($get('type'), Item::WALLETS, true) && filled($get('source')))
                ->afterStateUpdated(fn () => $this->look()),
            // Board 2026-12-21: how many coins the Spot Booker holds; the jewellery the customer wants to buy.
            Forms\Components\TextInput::make('coins')->label('Coins held')->numeric()->integer()->minValue(0)->maxValue(100000)->required()
                ->visible(fn (Get $get) => $get('type') === Item::SPOT_BOOKER),
            Forms\Components\TextInput::make('description')->label('Jewellery to buy')->required()->maxLength(200)
                ->columnSpan(['default' => 1, 'md' => 2]),
        ]);
    }

    public function personForm(Form $form): Form
    {
        return $form->statePath('person')->schema([$this->memberSelect('Distributor ID', true)]);
    }

    protected function loadSources(Set $set, Get $get): void
    {
        $memberId = (int) $get('member_id');
        $service = app(ExpoService::class);
        $this->sources = $get('type') && $service->mayAdd($this->branchId(), $memberId, $get('type'))
            ? $service->sources($this->branchId(), $memberId, $get('type'), $this->spotLeft()) : [];
        $set('source', count($this->sources) === 1 ? (string) array_key_first($this->sources) : null);
        $this->pickSource($set, $get);
    }

    /** A wallet is offered in full and the dealer lowers the amount; a Spot Booker's amount is typed. */
    protected function pickSource(Set $set, Get $get): void
    {
        $set('quantity', in_array($get('type'), [Item::DIGI_WALLET, Item::CASH_WALLET], true) && isset($this->sources[$get('source') ?? ''])
            ? (app(ExpoService::class)->balance((int) $get('member_id'), $get('type'), $get('source')) ?: null) : null);
        $this->look();
    }

    protected function spotLeft(): ?float
    {
        return app(ExpoService::class)->spotLeft($this->branchId(), $this->entry(), $this->expo());
    }

    /** The cart or the people changed: the cash stock left for a Spot Booker being typed changed with them. */
    protected function refreshSpot(): void
    {
        if (($this->data['type'] ?? null) === Item::SPOT_BOOKER && filled($this->data['member_id'] ?? null)) {
            $this->sources = app(ExpoService::class)->sources($this->branchId(), (int) $this->data['member_id'], Item::SPOT_BOOKER, $this->spotLeft());
            $this->data['source'] = $this->sources === [] ? null : 'cash';
            $this->look();
        }
    }

    protected function look(): void
    {
        $get = fn (string $key) => $this->data[$key] ?? null;
        $this->preview = $this->problem = null;
        // only what the drop-down offered is looked up
        if (blank($get('source')) || ! isset($this->sources[$get('source')]) || ($get('type') === Item::SPOT_BOOKER && blank($get('quantity')))) {
            return;
        }
        try {
            $this->preview = app(ExpoService::class)->line($this->branchId(), (int) $get('member_id'), (string) $get('type'), (string) $get('source'),
                filled($get('quantity')) ? (float) $get('quantity') : null, $this->spotLeft());
        } catch (HttpException $e) {
            $this->problem = $e->getMessage();
        }
    }

    public function add(): void
    {
        $data = $this->cartForm->getState();
        if (! $this->attempt(fn () => app(ExpoService::class)->addItem($this->expo(), $data))) {
            return;
        }
        Notification::make()->success()->title('Added to the cart')->send();
        // the same distributor may have more to add: only what was just added is cleared
        $this->sources = [];
        $this->preview = $this->problem = null;
        $this->cartForm->fill(['member_id' => $data['member_id'], 'description' => $data['description'] ?? null]);
    }

    public function addPerson(): void
    {
        $data = $this->personForm->getState();
        if ($this->attempt(fn () => app(ExpoService::class)->addPerson($this->expo(), (int) $data['member_id']))) {
            $this->personForm->fill();
            $this->refreshSpot();
        }
    }

    protected function attempt(\Closure $do): bool
    {
        try {
            $do();

            return true;
        } catch (HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return false;
        }
    }

    // Board 2026-12-22: no remove for a cart row here — Head Office removes it at the branch's request.

    public function removePersonAction(): Action
    {
        return Action::make('removePerson')->label('Remove')->icon('heroicon-m-trash')->color('danger')->link()->size('sm')->requiresConfirmation()
            ->action(fn (array $arguments) => $this->attempt(fn () => app(ExpoService::class)->removePerson($this->expo(), (int) ($arguments['id'] ?? 0))) && $this->refreshSpot());
    }

    public function submitAction(): Action
    {
        return Action::make('submit')->label('Submit')->icon('heroicon-o-paper-airplane')->size('lg')->requiresConfirmation()
            ->modalHeading('Submit to Head Office')
            ->modalDescription(fn () => 'The invoices, QRs and amounts in the cart are frozen. Taken from the branch cash stock: ₹'
                . Money::group($this->feesDue($entry = $this->entry(), $this->expo())) . ' participant fees'
                . (($spot = $this->spotDue($entry)) > 0 ? ' and ₹' . Money::group($spot) . ' for Spot Bookers' : '') . '.')
            ->action(function () {
                // what can no longer be used (a QR redeemed since, a blocked QR …) is taken out first; the dealer looks at the cart again
                $gone = app(ExpoService::class)->removeUnusable($this->expo());
                if ($gone->isNotEmpty()) {
                    Notification::make()->warning()->persistent()->title('Removed from the cart — cannot be used')
                        ->body(new \Illuminate\Support\HtmlString($gone->map(fn (Item $i) => e(ExpoService::rowName($i) . ' — ' . $i->reason))->implode('<br>')
                            . '<br><b>' . e(__('Check the cart and press Submit again.')) . '</b>'))->send();

                    return;
                }
                if ($this->attempt(fn () => app(ExpoService::class)->submit($this->expo()))) {
                    Notification::make()->success()->title('Submitted — waiting for Head Office approval')->send();
                }
            });
    }

    public function correctAction(): Action
    {
        return Action::make('correct')->label('Correct')->icon('heroicon-o-pencil-square')->color('gray')->requiresConfirmation()
            ->visible(fn () => ExpoService::correctable($this->expo(), $this->entry()))
            ->modalDescription('The application must be submitted again after the correction.')
            ->action(fn () => $this->attempt(fn () => app(ExpoService::class)->correct($this->expo())));
    }

    /** Fees the next submission takes: those not paid yet, at the expo's fee of now. */
    protected function feesDue(?ExpoEntry $entry, Expo $expo): float
    {
        return round(($entry?->people->whereNull('charged_at')->count() ?? 0) * (float) $expo->participant_fee, 2);
    }

    /** Spot Booker money the next submission takes: rows not frozen yet. */
    protected function spotDue(?ExpoEntry $entry): float
    {
        return round((float) $entry?->items->where('type', Item::SPOT_BOOKER)->whereNull('held_at')->sum(fn (Item $i) => (float) $i->amount), 2);
    }

    public function render()
    {
        $expo = $this->expo();
        $entry = $this->entry();
        $items = $entry?->items ?? collect();

        return view('livewire.expo-cart', [
            'expo' => $expo, 'entry' => $entry, 'items' => $items, 'people' => $entry?->people ?? collect(),
            'totals' => ExpoService::totals($items),
            'editable' => ExpoService::editable($expo, $entry), 'addable' => ExpoService::addable($expo, $entry), 'correctable' => ExpoService::correctable($expo, $entry),
            'feesDue' => $this->feesDue($entry, $expo), 'spotDue' => $this->spotDue($entry),
            'cashStock' => (float) (RdCollectionService::branchCashStock($this->branchId(), false)?->quantity ?? 0),
        ]);
    }
}
