<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ShowcaseOrderResource;
use App\Models\Branch;
use App\Models\ShowcaseOrder;
use App\Models\ShowcaseProduct;
use App\Services\ShowcaseService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Dealer Showcase (New Year announcement 2027, point 8; user 2027-01-01): the dealer's shop for
 * brochures, brand materials, jewellery shop kits, calendars, diaries, L-BOX, B-BOX … The dealer
 * fills a cart and places the order; nothing is paid until Head Office adds the transport charge
 * and approves it — the total is then taken from the branch's Digi cash or cash stock.
 *
 * Dealer login only. Head Office staff may open it to place an order on a branch's behalf.
 */
class Showcase extends Page
{
    use \App\Filament\Concerns\TranslatesNavigation;

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    protected static ?string $navigationGroup = 'Showcase';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Dealer Showcase';

    protected static ?string $title = 'Dealer Showcase';

    protected static string $view = 'filament.pages.showcase';

    /** @var array<int|string, int|string|null> product id => pieces in the cart */
    public array $qty = [];

    public ?string $category = null;

    public ?string $search = null;

    public string $payFrom = ShowcaseOrder::PAY_DIGI;

    public ?string $address = null;

    public ?string $note = null;

    public ?int $branchId = null;

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return (bool) $u && ! ($u->isSupport() ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function isHq(): bool
    {
        return ! auth()->user()?->isDistributor();
    }

    public function mount(): void
    {
        $u = auth()->user();
        $this->branchId = $u?->isDistributor() ? (int) $u->branch_id : null;
        $this->address = $this->branchAddress();
    }

    public function updatedBranchId(): void
    {
        $this->address = $this->branchAddress();
    }

    protected function branch(): ?Branch
    {
        $u = auth()->user();
        // a dealer orders for its own branch only — whatever the page state says
        $id = $u?->isDistributor() ? (int) $u->branch_id : (int) $this->branchId;

        return $id ? Branch::find($id) : null;
    }

    protected function branchAddress(): ?string
    {
        $b = $this->branch();

        return $b ? (trim(implode(', ', array_filter([$b->name, $b->address, $b->city, $b->pincode]))) ?: null) : null;
    }

    /** @return array<int, string> */
    public function branchOptions(): array
    {
        return $this->isHq() ? Branch::fullOptions(true) : [];
    }

    /** @return array<int, string> */
    public function categories(): array
    {
        return ShowcaseProduct::active()->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->pluck('category')->all();
    }

    public function products()
    {
        return ShowcaseProduct::active()
            ->when(filled($this->category), fn ($q) => $q->where('category', $this->category))
            ->when(filled($this->search), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%' . trim((string) $this->search) . '%')
                ->orWhere('description', 'like', '%' . trim((string) $this->search) . '%')))
            ->orderBy('sort')->orderBy('name')->get();
    }

    public function add(int $productId, int $by = 1): void
    {
        $this->qty[$productId] = max(0, min(10000, (int) ($this->qty[$productId] ?? 0) + $by));
        if ($this->qty[$productId] === 0) {
            unset($this->qty[$productId]);
        }
    }

    /** @return array{lines: array<int, array{product:ShowcaseProduct, qty:int, total:float}>, count:int, total:float} */
    public function cart(): array
    {
        $ids = array_keys(array_filter($this->qty, fn ($q) => (int) $q > 0));
        $lines = [];
        $total = 0.0;
        $count = 0;
        foreach (ShowcaseProduct::active()->whereIn('id', $ids ?: [0])->orderBy('sort')->orderBy('name')->get() as $p) {
            $q = max(0, min(10000, (int) $this->qty[$p->id]));
            if ($q < 1) {
                continue;
            }
            $line = round((float) $p->selling_price * $q, 2);
            $lines[] = ['product' => $p, 'qty' => $q, 'total' => $line];
            $total += $line;
            $count += $q;
        }

        return ['lines' => $lines, 'count' => $count, 'total' => round($total, 2)];
    }

    /** @return array<string, float> */
    public function balances(): array
    {
        return ShowcaseService::balances($this->branch()?->id);
    }

    public function ordersUrl(): string
    {
        return ShowcaseOrderResource::getUrl('index');
    }

    public function placeOrder(): void
    {
        $branch = $this->branch();
        if (! $branch) {
            Notification::make()->warning()->title(__('Select the branch this order is for.'))->send();

            return;
        }
        $cart = $this->cart();
        if (! $cart['lines']) {
            Notification::make()->warning()->title(__('Add at least one item to the order.'))->send();

            return;
        }

        try {
            $order = app(ShowcaseService::class)->place(
                $branch, auth()->user(),
                array_map(fn ($l) => ['product_id' => $l['product']->id, 'qty' => $l['qty']], $cart['lines']),
                $this->payFrom, $this->address, $this->note);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            Notification::make()->danger()->title(__('Order not placed'))->body($e->getMessage())->persistent()->send();

            return;
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->danger()->title(__('Order not placed'))->body(__('Something went wrong — nothing was saved. Please try again.'))->send();

            return;
        }

        $this->qty = [];
        $this->note = null;
        Notification::make()->success()
            ->title(__('Order placed') . ' — ' . $order->order_no)
            ->body(__('Head Office will add the transport charge and approve it. The amount is deducted only then.'))
            ->send();
    }
}
