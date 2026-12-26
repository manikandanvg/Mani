<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\DigiGoldTxn;
use App\Models\Expo;
use App\Models\ExpoEntry;
use App\Models\ExpoEntryItem as Item;
use App\Models\ExpoParticipant;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\RedeemableQr;
use App\Models\Stock;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Services\Redeem\RedemptionService;
use App\Services\Wallet\DigiMarketService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Expo Mela (board 2026-12-16, second ruling). One application per branch and expo:
 *
 *   draft       the dealer fills the cart (any number of its distributors) and names the people it
 *               brings. Nothing is frozen, nothing is charged.
 *   submitted   everything in the cart is FROZEN — QRs and bills are blocked, wallet money leaves
 *               the wallet — and the participant fees leave the branch cash stock.
 *   correcting  the dealer took it back before the approval. What was frozen stays frozen until it
 *               is removed from the cart; a person removed gets their fee back to the cash stock.
 *   approved    final.
 *   rejected    everything is released and the fees go back; the dealer may correct and submit again.
 *
 * Values follow Sales Returns: a bill is worth its items at the live rate + the PCR amount, a QR
 * the metal value of its auto cart (making, wastage and GST taken off).
 */
class ExpoService
{
    /** stock_movements.ref_type; ref_id = the application. */
    public const MOVEMENT_REF = 'expo';

    /** People a branch may bring (user 2026-12-24: up to 10). */
    public const MAX_PEOPLE = 10;

    // ───────────────────────────── what can be put in the cart ─────────────────────────────

    /** A branch's distributors: registered at it, billed by it, holding a pending QR issued at it — and the dealer. */
    public function membersFor(?int $branchId): Builder
    {
        $query = Member::query();
        if (! $branchId || Branch::whereKey($branchId)->value('level') === 'hq') {
            return $query;
        }

        return $query->where(fn ($w) => $w->where('branch_id', $branchId)
            ->orWhereIn('id', DB::table('sales_invoices')->select('customer_member_id')->where('branch_id', $branchId)->whereNotNull('customer_member_id'))
            ->orWhereIn('id', DB::table('redeemable_qrs')->select('member_id')->where('branch_id', $branchId)->where('status', 'pending')->whereNotNull('member_id'))
            ->orWhereIn('member_code', User::where('branch_id', $branchId)->whereNotNull('member_code')->pluck('member_code')));
    }

    /** May this distributor go into the branch's cart under this type? A Spot Booker may be of any branch (user 2026-12-23). */
    public function mayAdd(int $branchId, int $memberId, ?string $type): bool
    {
        return $memberId > 0 && ($type === Item::SPOT_BOOKER ? Member::whereKey($memberId)->exists() : $this->membersFor($branchId)->whereKey($memberId)->exists());
    }

    /** The cart's distributor search: the branch's own by name, ID or phone; a distributor of another branch by the full ID or phone only. */
    public function cartMembers(int $branchId, string $search): Builder
    {
        $search = trim($search);
        $own = $this->membersFor($branchId)->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('member_code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));

        return Member::query()->where(fn ($w) => $w->whereIn('id', $own->select('id'))->orWhere('member_code', $search)->orWhere('phone', $search));
    }

    /**
     * What the distributor has of one type, for the drop-down after "Type".
     *
     * @param  float|null  $cashLeft  Spot Booker: what the cart leaves of the cash stock (spotLeft)
     * @return array<int|string, string>  bill number / QR id / metal / "cash" => label
     */
    public function sources(int $branchId, ?int $memberId, ?string $type, ?float $cashLeft = null): array
    {
        if (! $memberId) {
            return [];
        }

        return match ($type) {
            Item::BILL => $this->bills($branchId, $memberId),
            Item::BILL_QR, Item::SETTLEMENT_QR => $this->qrs($branchId, $memberId, $type),
            Item::DIGI_WALLET => collect(DigiMarketService::METALS)->filter(fn ($m) => $this->balance($memberId, $type, $m) > 0)
                ->mapWithKeys(fn ($m) => [$m => 'Digi ' . ucfirst($m) . ' — ' . self::grams($this->balance($memberId, $type, $m)) . ' g'])->all(),
            Item::CASH_WALLET => ($held = $this->balance($memberId, $type)) > 0 ? ['cash' => 'Cash Wallet — ₹' . Money::group($held)] : [],
            Item::SPOT_BOOKER => ($held = $cashLeft ?? $this->cashStock($branchId)) > 0
                ? ['cash' => 'Branch cash stock — ₹' . Money::group($held) . ($cashLeft === null ? '' : ' left')] : [],
            default => [],
        };
    }

    /** Wallet balance: grams of a Digi metal, rupees of the cash wallet. */
    public function balance(?int $memberId, string $type, ?string $metal = null): float
    {
        $column = $type === Item::CASH_WALLET ? 'cash_balance' : ($metal === 'silver' ? 'digi_silver_grams' : 'digi_gold_grams');

        return $memberId ? max(0.0, (float) (MemberWallet::where('member_id', $memberId)->value($column) ?? 0)) : 0.0;
    }

    /** What the branch cash stock holds — never below 0. */
    public function cashStock(int $branchId, bool $lock = false): float
    {
        $stock = RdCollectionService::branchCashStock($branchId, false);

        return $stock ? max(0.0, (float) ($lock ? Stock::whereKey($stock->id)->lockForUpdate()->value('quantity') : $stock->quantity)) : 0.0;
    }

    /** What a cart not submitted yet takes from the branch cash stock: Spot Bookers and participant fees not paid so far. */
    public static function cashDue(?ExpoEntry $entry, Expo $expo): float
    {
        return $entry ? round((float) $entry->items->where('type', Item::SPOT_BOOKER)->whereNull('held_at')->sum(fn (Item $i) => (float) $i->amount)
            + $entry->people->whereNull('charged_at')->count() * (float) $expo->participant_fee, 2) : 0.0;
    }

    /** The cash stock still free for one more Spot Booker. Null = the cart takes nothing of it yet. */
    public function spotLeft(int $branchId, ?ExpoEntry $entry, Expo $expo): ?float
    {
        $due = self::cashDue($entry, $expo);

        return $due > 0 ? max(0.0, round($this->cashStock($branchId) - $due, 2)) : null;
    }

    /** Bills whose coins are in the distributor's hands; one whose QR is still pending is offered as a Bill QR. */
    protected function bills(int $branchId, int $memberId): array
    {
        $redeem = app(RedemptionService::class);
        $pending = Item::billingQr(RedeemableQr::with('bond')->where('member_id', $memberId)->where('status', 'pending'))->get()
            ->filter(fn (RedeemableQr $qr) => $redeem->redeemedBefore($qr) === null)
            ->flatMap(fn (RedeemableQr $qr) => [$qr->invoice_no, $qr->bond?->invoice_no])->filter()->map(fn ($n) => (string) $n)->all();

        return collect(app(SalesReturnService::class)->billOptions($memberId, $branchId))
            ->reject(fn ($label, $no) => in_array((string) $no, $pending, true) || Item::holdOnBill((string) $no) !== null)->all();
    }

    /** Pending QRs this branch may take, as on Sales Returns, plus those of its own gold / silver purchase bills. */
    protected function qrs(int $branchId, int $memberId, string $type): array
    {
        $out = [];
        foreach (app(SalesReturnService::class)->pendingQrOptions($memberId, $branchId) as $key => $label) {
            $out[(int) SalesReturnService::qrIdFromBill($key)] = $label;
        }
        $redeem = app(RedemptionService::class);
        $purchases = RedeemableQr::where('member_id', $memberId)->where('status', 'pending')
            ->whereHas('bond', fn ($q) => $q->where('branch_id', $branchId)->whereHas('plan', fn ($p) => $p->whereIn('type', ['gold', 'silver'])))
            ->whereNotIn('id', array_keys($out))->with('bond')->latest('id')->limit(200)->get();
        foreach ($purchases as $qr) {
            try {
                $redeem->lookup($qr->qr_code, $branchId);
            } catch (HttpException) {
                continue;
            }
            $out[$qr->id] = 'QR ' . $qr->qr_code . ' — Bill QR — bill ' . $qr->bond->invoice_no . ' — ₹' . Money::group((float) $qr->cash_worth);
        }
        $settlement = RedeemableQr::whereIn('id', array_keys($out))->where('kind', 'settlement')->pluck('id')->all();

        return array_filter($out, fn ($id) => in_array($id, $settlement) === ($type === Item::SETTLEMENT_QR), ARRAY_FILTER_USE_KEY);
    }

    /**
     * One cart row, priced from the records — never from what the form sent.
     *
     * @param  string  $source  bill number / QR id / metal / "cash"
     * @param  float|null  $quantity  wallets only: grams (Digi) or rupees (cash)
     * @param  float|null  $cashLeft  Spot Booker: what the cart leaves of the cash stock (spotLeft)
     * @return array  ExpoEntryItem attributes
     */
    public function line(int $branchId, int $memberId, string $type, string $source, ?float $quantity = null, ?float $cashLeft = null): array
    {
        abort_unless(isset(Item::TYPES[$type]), 422, 'Pick the type.');
        abort_if($source === '', 422, 'Pick the ' . Item::TYPES[$type] . '.');
        $row = ['member_id' => $memberId, 'type' => $type, 'redeemable_qr_id' => null, 'invoice_no' => null, 'reference' => null, 'metal' => null,
            'lines' => [], 'pieces' => 0.0, 'gold_grams' => 0.0, 'silver_grams' => 0.0, 'amount' => 0.0];

        if ($type === Item::BILL) {
            return $this->billLine($source, $memberId, $branchId) + $row;
        }
        if (! in_array($type, Item::WALLETS, true)) {
            return $this->qrLine((int) $source, $memberId, $branchId, $type) + $row;
        }

        $spot = $type === Item::SPOT_BOOKER;
        $cash = $spot || $type === Item::CASH_WALLET;
        abort_unless($cash ? $source === 'cash' : in_array($source, DigiMarketService::METALS, true), 422, 'Pick the wallet.');
        $quantity = round((float) $quantity, $cash ? 2 : 4);
        $held = $spot ? $this->cashStock($branchId) : $this->balance($memberId, $type, $source);
        $name = $spot ? 'Branch cash stock' : ($cash ? 'Cash Wallet' : 'Digi ' . ucfirst($source));
        abort_if($quantity <= 0, 422, $cash ? 'Enter the amount to take from the ' . lcfirst($name) . '.' : 'Enter the weight to take from ' . $name . '.');
        abort_if($spot && $cashLeft !== null && $quantity > $cashLeft + 0.00001, 422, $name . ' has only ₹' . Money::group((float) $cashLeft)
            . ' left: it holds ₹' . Money::group($held) . ', and this application already takes the rest (Spot Bookers and participant fees).');
        abort_if($quantity > $held + 0.00001, 422, $name . ' holds only ' . ($cash ? '₹' . Money::group($held) : self::grams($held) . ' g') . '.');
        if ($cash) {
            return ['lines' => [['name' => $name]], 'amount' => $quantity] + $row;
        }
        try {
            $amount = round($quantity * app(DigiMarketService::class)->rate($source), 2);   // as a withdrawal pays
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return ['metal' => $source, 'lines' => [['name' => $name, 'grams' => $quantity]], $source . '_grams' => $quantity, 'amount' => $amount] + $row;
    }

    /** A bill goes in whole: every piece of every gold / silver item not returned yet. */
    protected function billLine(string $billNo, int $memberId, int $branchId): array
    {
        $returns = app(SalesReturnService::class);
        $check = $returns->checkBill($billNo, $memberId, $branchId);
        abort_unless($check['ok'], 422, $check['message']);
        $rows = array_map(fn ($r) => ['quantity' => $r['left']] + $r, $returns->billRows($billNo, $memberId, $branchId));
        $quote = $returns->quoteBill($rows);
        abort_if($quote['lines'] === [], 422, 'Every item of bill ' . $billNo . ' was already returned.');
        $products = CatalogProduct::withTrashed()->whereIn('id', array_column($quote['lines'], 'catalog_product_id'))->get()->keyBy('id');

        return $this->metal(array_map(fn ($l) => ['name' => RedemptionService::lineLabel($products[$l['catalog_product_id']]),
            'pieces' => (float) $l['quantity'], 'grams' => (float) $l['grams'], 'material' => $l['material'],
            'product_id' => (int) $l['catalog_product_id']], $quote['lines']))   // product_id: real coins, handed over at the checkout
            + ['invoice_no' => $billNo, 'reference' => $billNo, 'amount' => $quote['total']];
    }

    /** A QR: the coins of its auto cart; a gold / silver purchase bill's QR: the items of that bill. */
    protected function qrLine(int $qrId, int $memberId, int $branchId, string $type): array
    {
        $qr = RedeemableQr::with('bond.plan')->find($qrId);
        abort_unless($qr && (int) $qr->member_id === $memberId && ($qr->kind === 'settlement') === ($type === Item::SETTLEMENT_QR), 422,
            'This QR does not belong to the distributor picked.');
        // pending, not redeemed, not on a sales return, not frozen, allowed at this branch
        $redeem = app(RedemptionService::class);
        abort_if(($waiting = $redeem->awaitingSalesReturn($qr)) !== null, 422, 'QR ' . $qr->qr_code . ' is on sales return ' . $waiting . ', awaiting Head Office approval.');
        $mode = $redeem->lookup($qr->qr_code, $branchId, true)['mode'];
        $fields = ['redeemable_qr_id' => $qr->id, 'reference' => $qr->qr_code, 'invoice_no' => $qr->bond?->invoice_no ?: $qr->invoice_no];
        if ($mode === 'A') {
            return $fields + $this->billLine((string) $fields['invoice_no'], $memberId, $branchId);
        }
        $returns = app(SalesReturnService::class);
        $quote = $returns->quoteQr($qr->id, $branchId, $returns->autoCart($qr->id, $branchId));
        abort_unless($quote['ok'], 422, 'QR ' . $qr->qr_code . ': ' . $quote['message']);

        return $fields + $this->metal(array_map(fn ($l) => ['name' => $l['description'], 'pieces' => (float) $l['quantity'],
            'grams' => round((float) $l['quantity'] * (float) $l['unit_weight'], 4), 'material' => $l['material']], $quote['lines'])) + ['amount' => $quote['credit']];
    }

    /** @param  array<int, array{name: string, pieces: float, grams: float, material: string}>  $lines */
    protected function metal(array $lines): array
    {
        $sum = fn (string $m) => round(array_sum(array_map(fn ($l) => $l['material'] === $m ? $l['grams'] : 0.0, $lines)), 4);

        return ['lines' => $lines, 'pieces' => array_sum(array_column($lines, 'pieces')), 'gold_grams' => $sum('gold'), 'silver_grams' => $sum('silver')];
    }

    public static function grams(float $g): string
    {
        return rtrim(rtrim(number_format($g, 4), '0'), '.') ?: '0';
    }

    /** "3.5 g Gold · 10 g Silver", or — for cash. */
    public static function weight(float $gold, float $silver): string
    {
        return implode(' · ', array_filter([$gold > 0 ? self::grams($gold) . ' g Gold' : null, $silver > 0 ? self::grams($silver) . ' g Silver' : null])) ?: '—';
    }

    /** @return array{distributors: int, pieces: float, gold: float, silver: float, amount: float} */
    public static function totals(iterable $items): array
    {
        $items = collect($items);

        return ['distributors' => $items->pluck('member_id')->unique()->count(), 'pieces' => (float) $items->sum(fn ($i) => (float) $i['pieces']),
            'gold' => round((float) $items->sum(fn ($i) => (float) $i['gold_grams']), 4), 'silver' => round((float) $items->sum(fn ($i) => (float) $i['silver_grams']), 4),
            'amount' => round((float) $items->sum(fn ($i) => (float) $i['amount']), 2)];
    }

    // ───────────────────────────── the dealer's side ─────────────────────────────

    /** May this branch fill in its application now? One already submitted may be corrected until the expo ends. */
    public static function editable(Expo $expo, ?ExpoEntry $entry): bool
    {
        return ($entry === null || in_array($entry->status, ExpoEntry::EDITABLE, true))
            && ($expo->isOpen() || ($entry?->submitted_at !== null && self::running($expo)));
    }

    /** Board 2026-12-21: after the approval the dealer still ADDS rows and participants — nothing is removed any more. */
    public static function addable(Expo $expo, ?ExpoEntry $entry): bool
    {
        return self::editable($expo, $entry) || ($entry?->status === ExpoEntry::APPROVED && self::running($expo));
    }

    public static function correctable(Expo $expo, ?ExpoEntry $entry): bool
    {
        return $entry?->status === ExpoEntry::SUBMITTED && self::running($expo);
    }

    protected static function running(Expo $expo): bool
    {
        return $expo->status !== 'cancelled' && now()->lte($expo->ends_at);
    }

    /**
     * On an approved application the row is frozen at once (board 2026-12-21) — there is no second approval.
     *
     * @param  array  $data  member_id, type, source, quantity?, description? (the jewellery wanted), coins? (Spot Booker: coins held)
     */
    public function addItem(Expo $expo, array $data, ?User $by = null): Item
    {
        $item = $this->edit($expo, $by, function (ExpoEntry $entry) use ($data, $expo) {
            $memberId = (int) ($data['member_id'] ?? 0);
            abort_unless($this->mayAdd((int) $entry->branch_id, $memberId, (string) ($data['type'] ?? '')), 422, 'Pick a distributor of this branch.');
            $approved = $entry->status === ExpoEntry::APPROVED;
            if ($approved) {
                Member::whereKey($memberId)->lockForUpdate()->value('id');   // as a submission: the same QR may lie in another branch's cart
            }
            $row = $this->line((int) $entry->branch_id, $memberId, (string) ($data['type'] ?? ''), (string) ($data['source'] ?? ''),
                isset($data['quantity']) ? (float) $data['quantity'] : null, $this->spotLeft((int) $entry->branch_id, $entry, $expo));
            // a Spot Booker may be added any number of times (board 2026-12-21)
            $twice = $row['type'] === Item::SPOT_BOOKER ? null : $entry->items->first(fn (Item $i) => match (true) {
                $row['redeemable_qr_id'] !== null => (int) $i->redeemable_qr_id === (int) $row['redeemable_qr_id'],
                $row['type'] === Item::BILL => $i->type === Item::BILL && in_array($i->invoice_no, SalesReturnService::sameCoins($row['invoice_no']), true),
                default => $i->type === $row['type'] && (int) $i->member_id === $memberId && $i->metal === $row['metal'],
            });
            abort_if($twice !== null, 422, ($row['reference'] ?? $row['lines'][0]['name']) . ' is already in the cart'
                . '.');

            $jewellery = trim((string) ($data['description'] ?? ''));
            $item = $entry->items()->create($row + [
                'description' => $jewellery === '' ? null : mb_substr($jewellery, 0, 200),
                'coins_held' => $row['type'] === Item::SPOT_BOOKER && filled($data['coins'] ?? null) ? max(0, (int) $data['coins']) : null,
            ]);
            if ($approved) {
                $this->moveWallet($item, $entry, -1);
                $item->update(['held_at' => now()]);
            }

            return $item;
        }, true);

        if ($item->held_at !== null) {
            $entry = $item->entry()->with('branch')->first();
            $this->tellMembers($entry, $expo, [$item->load('member')]);
            Notifier::admins('Expo application — ' . ($entry->branch?->name ?? ''), $expo->expo_no . ' ' . $expo->name . ': added after the approval — '
                . Item::TYPES[$item->type] . ($item->reference ? ' ' . $item->reference : '') . ' ₹' . Money::group((float) $item->amount)
                . ' for ' . $item->member?->name . '.', url: '/admin/expos/' . $expo->id, category: 'order');
        }

        return $item;
    }

    /**
     * Board 2026-12-22: what is in a cart is never removed by the dealer — Head Office removes it, at the
     * branch's request, whatever the status of the application. What was frozen goes back.
     */
    public function removeItem(int $itemId, ?User $by = null): Item
    {
        $this->headOffice($by);
        [$entry, $item] = DB::transaction(function () use ($itemId) {
            $found = ExpoEntry::find((int) Item::whereKey($itemId)->value('expo_entry_id'));
            abort_unless($found, 422, 'This row is no longer in the cart.');
            [, $entry] = $this->lock($found);
            $item = $entry->items()->with('member')->lockForUpdate()->find($itemId);
            abort_unless($item, 422, 'This row is no longer in the cart.');
            abort_if($item->expo_sale_id !== null, 422, 'This was already used at the expo checkout — undo the checkout first.');
            $this->release($item, $entry);
            $item->delete();

            return [$entry, $item];
        });
        $this->tellDealer($entry, 'changed', 'Head Office removed from the cart: ' . Item::TYPES[$item->type] . ($item->reference ? ' ' . $item->reference : '')
            . ' ₹' . Money::group((float) $item->amount) . ' of ' . $item->member?->name . '.');

        return $item;
    }

    /** The drop-down value a cart row was added with — what line() prices it from. */
    protected static function sourceOf(Item $item): string
    {
        return match ($item->type) {
            Item::BILL => (string) $item->invoice_no,
            Item::DIGI_WALLET => (string) $item->metal,
            Item::CASH_WALLET, Item::SPOT_BOOKER => 'cash',
            default => (string) $item->redeemable_qr_id,
        };
    }

    /** The grams (Digi) or rupees (cash, Spot Booker) a wallet row takes. */
    protected static function quantityOf(Item $item): float
    {
        return in_array($item->type, [Item::CASH_WALLET, Item::SPOT_BOOKER], true) ? (float) $item->amount : (float) $item->gold_grams + (float) $item->silver_grams;
    }

    /**
     * Rows not frozen yet that the Submit would refuse — a QR redeemed since, an old-system QR that is
     * blocked, a QR frozen in another cart, a bill returned, a wallet that no longer holds the amount.
     * Each row carries `reason`. A Spot Booker is left out: that is the branch's own cash stock to top up.
     *
     * @return \Illuminate\Support\Collection<int, Item>
     */
    public function unusableRows(Expo $expo, ?int $branchId = null, bool $lock = false): \Illuminate\Support\Collection
    {
        return Item::query()->whereNull('held_at')->whereNull('expo_sale_id')->where('type', '!=', Item::SPOT_BOOKER)
            ->whereHas('entry', fn ($q) => $q->where('expo_id', $expo->id)->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
            ->with('member', 'entry.branch.distributorUser.memberAccount', 'entry.expo')->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id')->get()
            ->filter(function (Item $item) {
                try {
                    $this->line((int) $item->entry->branch_id, (int) $item->member_id, $item->type, self::sourceOf($item), self::quantityOf($item));

                    return false;
                } catch (HttpException $e) {
                    $item->reason = $e->getMessage();

                    return true;
                }
            })->values();
    }

    /**
     * Board 2026-12-25: a row the Submit refuses blocked the whole application, and the dealer cannot
     * remove a row. Such rows are taken out without asking the dealer — of the dealer's own cart
     * (before its Submit), or of every cart of the expo (Head Office) — so only what can really be
     * used stays. Nothing was frozen for them, so nothing moves.
     *
     * @return \Illuminate\Support\Collection<int, Item>  the rows removed, each with its `reason`
     */
    public function removeUnusable(Expo $expo, ?User $by = null): \Illuminate\Support\Collection
    {
        $by ??= auth()->user();
        $own = $by?->isDistributor() ? (int) $this->dealer($by)->branch_id : null;
        if ($own === null) {
            $this->headOffice($by);
        }
        $removed = DB::transaction(function () use ($expo, $own) {
            Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            $rows = $this->unusableRows($expo, $own, true);
            foreach ($rows as $row) {
                $reason = $row->reason;
                unset($row->reason);   // not a column
                $row->delete();
                $row->reason = $reason;
            }

            return $rows;
        });
        if ($own === null) {   // the dealer who pressed Submit is told on the screen
            foreach ($removed->groupBy('expo_entry_id') as $rows) {
                $this->tellDealer($rows->first()->entry, 'changed', 'Head Office removed from the cart what cannot be used: '
                    . $rows->map(fn (Item $i) => self::rowName($i) . ' — ' . $i->reason)->implode(' · '));
            }
        }

        return $removed;
    }

    /**
     * User 2026-12-26: the checkout also takes a row of a cart that is not approved (a draft even).
     * The row as it stands now, priced afresh in memory only — null and $why when the Submit would refuse it.
     */
    public function priced(Item $item, ?string &$why = null): ?Item
    {
        try {
            return $item->fill($this->line((int) $item->entry->branch_id, (int) $item->member_id, $item->type, self::sourceOf($item), self::quantityOf($item)));
        } catch (HttpException $e) {
            $why = $e->getMessage();

            return null;
        }
    }

    /** Freeze one such row at the checkout, as the Submit does: checked and priced again, wallet money out. Inside the checkout's transaction. */
    public function hold(Item $item): void
    {
        $entry = $item->entry;
        $item->fill($this->line((int) $entry->branch_id, (int) $item->member_id, $item->type, self::sourceOf($item), self::quantityOf($item)));
        $this->moveWallet($item, $entry, -1);
        $item->held_at = now();
        $item->save();
    }

    /** "Bill QR ABC123 of Person" — a cart row in a sentence. */
    public static function rowName(Item $item): string
    {
        return Item::TYPES[$item->type] . ($item->reference ? ' ' . $item->reference : '') . ' of ' . $item->member?->name;
    }

    /**
     * A person the branch brings — only a distributor can be added, of any branch (user 2026-12-24).
     * On an approved application the fee is taken and the Premium Pass issued at once (board 2026-12-21).
     */
    public function addPerson(Expo $expo, int $memberId, ?User $by = null): ExpoParticipant
    {
        $person = $this->edit($expo, $by, function (ExpoEntry $entry, User $by) use ($memberId, $expo) {
            abort_unless($memberId && Member::whereKey($memberId)->exists(), 422, 'Enter the distributor ID of the participant.');
            abort_if($entry->people->contains('member_id', $memberId), 422, 'This participant is already on the list.');
            abort_if($entry->people->count() >= self::MAX_PEOPLE, 422, 'A branch can bring up to ' . self::MAX_PEOPLE . ' participants.');
            $approved = $entry->status === ExpoEntry::APPROVED;
            if ($approved) {
                Member::whereKey($memberId)->lockForUpdate()->value('id');
            }
            $this->assertNotElsewhere($entry, [$memberId]);

            $person = $entry->people()->create(['member_id' => $memberId, 'fee' => $expo->participant_fee]);
            if ($approved) {
                $this->moveFees($entry, (float) $expo->participant_fee, $by);
                $person->update(['charged_at' => now()]);
                app(ExpoPassService::class)->issue($entry);
            }

            return $person->fresh();
        }, true);

        if ($person->pass_no) {
            if ($expo->ends_at->copy()->endOfDay()->isFuture()) {
                app(ExpoPassService::class)->share($person);
            }
            $person->loadMissing('member', 'entry.branch');
            Notifier::admins('Expo application — ' . ($person->entry->branch?->name ?? ''), $expo->expo_no . ' ' . $expo->name . ': participant added after the approval — '
                . $person->member?->name . ' (' . $person->member?->member_code . '), pass ' . $person->pass_no . '.', url: '/admin/expos/' . $expo->id, category: 'order');
        }

        return $person;
    }

    public function removePerson(Expo $expo, int $personId, ?User $by = null): void
    {
        $this->edit($expo, $by, function (ExpoEntry $entry, User $by) use ($personId) {
            $person = $entry->people()->lockForUpdate()->find($personId);
            abort_unless($person, 422, 'This participant is no longer on the list.');
            if ($person->charged_at !== null) {
                $this->moveFees($entry, -(float) $person->fee, $by);
            }
            $person->delete();
        });
    }

    /** Freeze the cart, take the participant fees from the branch cash stock and send it to Head Office. */
    public function submit(Expo $expo, ?User $by = null): ExpoEntry
    {
        $entry = $this->edit($expo, $by, function (ExpoEntry $entry, User $by) use ($expo) {
            abort_if($entry->items->isEmpty(), 422, 'Add at least one invoice, QR or amount to the cart.');
            abort_if($entry->people->isEmpty(), 422, 'Add the participants you are bringing.');
            // one submission at a time for a distributor: the same QR may lie in another branch's cart
            Member::whereIn('id', $entry->items->pluck('member_id')->merge($entry->people->pluck('member_id'))->unique()->values())
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $this->assertNotElsewhere($entry, $entry->people->pluck('member_id')->all());

            foreach ($entry->items->whereNull('held_at') as $item) {
                // checked and priced again: a draft may be days old
                $item->fill($this->line((int) $entry->branch_id, (int) $item->member_id, $item->type, self::sourceOf($item), self::quantityOf($item)));
                $this->moveWallet($item, $entry, -1);
                $item->held_at = now();
                $item->save();
            }

            $new = $entry->people->whereNull('charged_at');
            $new->each(fn (ExpoParticipant $p) => $p->update(['fee' => $expo->participant_fee, 'charged_at' => now()]));
            $this->moveFees($entry, round($new->count() * (float) $expo->participant_fee, 2), $by);

            $entry->update(['status' => ExpoEntry::SUBMITTED, 'submitted_at' => now(), 'submitted_by' => $by->id, 'revision' => $entry->revision + 1,
                'decided_at' => null, 'decided_by' => null, 'reject_reason' => null]);

            return $entry->fresh(['items.member', 'branch']);
        });

        $this->tellMembers($entry, $expo, $entry->items);
        Notifier::admins('Expo application — ' . ($entry->branch?->name ?? ''), $expo->expo_no . ' ' . $expo->name . ': waiting for approval.',
            url: '/admin/expos/' . $expo->id, category: 'order');

        return $entry;
    }

    /** Before the approval the dealer may take it back; what is frozen stays frozen. */
    public function correct(Expo $expo, ?User $by = null): ExpoEntry
    {
        $by = $this->dealer($by);

        return DB::transaction(function () use ($expo, $by) {
            $expo = Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            $entry = ExpoEntry::where('expo_id', $expo->id)->where('branch_id', $by->branch_id)->lockForUpdate()->first();
            abort_if($entry?->status === ExpoEntry::APPROVED, 422, 'Head Office has approved this application — it can no longer be changed.');
            abort_unless(self::correctable($expo, $entry), 422, 'This application cannot be corrected.');
            $entry->update(['status' => ExpoEntry::CORRECTING]);

            return $entry;
        });
    }

    // ───────────────────────────── Head Office ─────────────────────────────

    /** $revision = the submission the admin was looking at; a corrected one must be reviewed again. */
    public function approve(ExpoEntry $entry, ?int $revision = null, ?User $by = null): ExpoEntry
    {
        $by = $this->headOffice($by);
        $entry = DB::transaction(function () use ($entry, $revision, $by) {
            [$expo, $entry] = $this->lock($entry);
            abort_if($expo->status === 'cancelled', 422, 'This expo is cancelled.');
            abort_unless($entry->status === ExpoEntry::SUBMITTED, 422, 'This application is not waiting for approval.');
            abort_if($revision !== null && $revision !== $entry->revision, 422, 'The dealer has corrected this application — open it again.');
            $entry->update(['status' => ExpoEntry::APPROVED, 'decided_at' => now(), 'decided_by' => $by->id]);
            app(ExpoPassService::class)->issue($entry);

            return $entry;
        });
        foreach ($entry->people()->with('member')->get() as $person) {
            if ($entry->expo->ends_at->copy()->endOfDay()->isFuture()) {
                app(ExpoPassService::class)->share($person);
            }
        }
        $this->tellDealer($entry, 'approved', 'Your application was approved.');

        return $entry;
    }

    /** Everything is released and the fees go back; the dealer may correct it and submit again. */
    public function reject(ExpoEntry $entry, string $reason, ?User $by = null): ExpoEntry
    {
        $by = $this->headOffice($by);
        abort_if(blank($reason), 422, 'Enter the reason.');
        $entry = DB::transaction(function () use ($entry, $reason, $by) {
            [, $entry] = $this->lock($entry);
            abort_unless(in_array($entry->status, [ExpoEntry::SUBMITTED, ExpoEntry::CORRECTING], true), 422, 'This application is not waiting for approval.');
            $this->undo($entry, $by);
            $entry->update(['status' => ExpoEntry::REJECTED, 'decided_at' => now(), 'decided_by' => $by->id, 'reject_reason' => mb_substr($reason, 0, 255)]);

            return $entry;
        });
        $this->tellDealer($entry, 'rejected', 'Reason: ' . $reason);

        return $entry;
    }

    /** Head Office cancels the expo: every application is released, approved ones too, and the fees go back. */
    public function cancel(Expo $expo, string $reason, ?User $by = null): int
    {
        $by = $this->headOffice($by);

        return DB::transaction(function () use ($expo, $reason, $by) {
            $expo = Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            abort_if($expo->status === 'cancelled', 422, 'This expo is already cancelled.');
            abort_if(\App\Models\ExpoSale::where('expo_id', $expo->id)->whereNull('cancelled_at')->exists(), 422, 'Jewellery was already sold at this expo — it can no longer be cancelled.');
            $entries = $expo->entries()->lockForUpdate()->get();
            foreach ($entries as $entry) {
                $this->undo($entry, $by);
                $entry->update(['status' => ExpoEntry::CANCELLED]);
            }
            $expo->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $entries->whereNotNull('submitted_at')->count();
        });
    }

    /**
     * The expo at a glance for Head Office — applications submitted and not rejected.
     *
     * @return array{branches: int, waiting: int, approved: int, people: int, fees: float, distributors: int, pieces: float, gold: float, silver: float, amount: float}
     */
    public function summary(Expo $expo): array
    {
        $entries = $expo->entries()->whereIn('status', ExpoEntry::COUNTED)->with('items', 'people')->get();
        $people = $entries->flatMap->people;

        return ['branches' => $entries->count(), 'waiting' => $entries->where('status', ExpoEntry::SUBMITTED)->count(),
            'approved' => $entries->where('status', ExpoEntry::APPROVED)->count(),
            'people' => $people->count(), 'fees' => (float) $people->sum('fee')] + self::totals($entries->flatMap->items);
    }

    // ───────────────────────────── inside ─────────────────────────────

    protected function dealer(?User $by): User
    {
        $by ??= auth()->user();
        abort_unless($by && $by->isDistributor() && $by->branch_id, 403, 'The branch files its own application.');

        return $by;
    }

    protected function headOffice(?User $by): User
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport() || $by->isExpoUser(), 403, 'Head Office only.');

        return $by;
    }

    /** @return array{0: Expo, 1: ExpoEntry}  the expo row first, always: one order of locks */
    protected function lock(ExpoEntry $entry): array
    {
        return [Expo::whereKey($entry->expo_id)->lockForUpdate()->firstOrFail(), ExpoEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail()];
    }

    /**
     * Run a change on the dealer's own application — created on its first use, refused once it is frozen.
     * $adding: a row or a participant is added, which an approved application still takes until the expo ends.
     */
    protected function edit(Expo $expo, ?User $by, \Closure $do, bool $adding = false): mixed
    {
        $by = $this->dealer($by);

        return DB::transaction(function () use ($expo, $by, $do, $adding) {
            $locked = Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            $expo->setRawAttributes($locked->getAttributes(), true);   // today's fee and status, not the page's
            $entry = ExpoEntry::where('expo_id', $expo->id)->where('branch_id', $by->branch_id)->lockForUpdate()->first();
            $approved = $entry?->status === ExpoEntry::APPROVED;
            abort_if($approved && ! $adding, 422, 'Head Office has approved this application — what is on it can no longer be changed or removed. You can still add to it.');
            abort_if($entry?->status === ExpoEntry::SUBMITTED, 422, 'This application is submitted and frozen — press "Correct" first.');
            abort_unless($approved ? self::running($expo) : self::editable($expo, $entry), 422, 'Bookings for this expo are closed.');
            $entry ??= ExpoEntry::create(['expo_id' => $expo->id, 'branch_id' => $by->branch_id, 'created_by' => $by->id]);

            return $do($entry->load('items', 'people'), $by);
        });
    }

    /** One person comes with one branch. */
    protected function assertNotElsewhere(ExpoEntry $entry, array $memberIds): void
    {
        $there = ExpoParticipant::with('member', 'entry.branch')->whereIn('member_id', $memberIds)
            ->whereHas('entry', fn ($q) => $q->where('expo_id', $entry->expo_id)->whereKeyNot($entry->id)->whereIn('status', ExpoEntry::COUNTED))->first();
        abort_if($there !== null, 422, $there?->member?->name . ' is already coming with ' . ($there?->entry?->branch?->name ?? 'another branch') . '.');
    }

    /** After the expo: something frozen and not spent goes back to the distributor (Head Office). */
    public function releaseUnused(int $itemId, ?User $by = null): Item
    {
        $this->headOffice($by);

        return DB::transaction(function () use ($itemId) {
            $item = Item::with('entry.expo', 'member')->lockForUpdate()->findOrFail($itemId);
            abort_unless($item->entry->status === ExpoEntry::APPROVED && $item->held_at !== null && $item->expo_sale_id === null, 422, 'This is not frozen any more.');
            $this->release($item, $item->entry);

            return $item;
        });
    }

    protected function release(Item $item, ExpoEntry $entry): void
    {
        if ($item->held_at !== null) {
            $this->moveWallet($item, $entry, 1);
            $item->update(['held_at' => null]);
        }
    }

    /** Wallet money out (−1) when frozen, the same grams / rupees back (+1) when released. */
    protected function moveWallet(Item $item, ExpoEntry $entry, int $sign): void
    {
        if (! in_array($item->type, Item::WALLETS, true)) {
            return;
        }
        if ($item->type === Item::SPOT_BOOKER) {
            $this->moveSpot($item, $entry, $sign * (float) $item->amount, $sign < 0 ? 'set aside' : 'released');

            return;
        }
        $digi = $item->type === Item::DIGI_WALLET;
        $column = $digi ? app(DigiMarketService::class)->gramsColumn((string) $item->metal) : 'cash_balance';
        $quantity = $digi ? (float) $item->{$item->metal . '_grams'} : (float) $item->amount;
        $wallet = MemberWallet::lockForUpdate()->find($item->member_id) ?? MemberWallet::create(['member_id' => $item->member_id]);
        abort_if($sign < 0 && (float) $wallet->{$column} + 0.00001 < $quantity, 422, $item->member?->name . ': the wallet no longer holds that much.');
        $sign < 0 ? $wallet->decrement($column, $quantity) : $wallet->increment($column, $quantity);
        if ($digi) {
            DigiGoldTxn::create(['member_id' => $item->member_id, 'metal' => $item->metal, 'type' => $sign < 0 ? 'debit' : 'credit', 'grams' => $quantity,
                'rate' => round((float) $item->amount / $quantity, 2), 'value' => $item->amount, 'source' => $sign < 0 ? 'expo' : 'expo_return',
                'reference' => $entry->expo?->expo_no, 'balance_after' => (float) $wallet->fresh()->{$column}]);
        }
    }

    /** Spot Booker: the branch cash stock gives the money (−, refused when it does not hold it) or gets it back (+). */
    public function moveSpot(Item $item, ExpoEntry $entry, float $amount, string $what, ?int $userId = null): void
    {
        if (abs($amount) < 0.005) {
            return;
        }
        if ($amount < 0) {
            $held = $this->cashStock((int) $entry->branch_id, true);
            abort_if($held + 0.005 < -$amount, 422, 'Not enough cash stock at this branch: Spot Booker ' . $item->member?->name . ' needs ₹' . Money::group(-$amount)
                . ', available ₹' . Money::group($held) . '.');
        }
        $moved = CashStockService::adjust((int) $entry->branch_id, $amount, self::MOVEMENT_REF, $entry->id,
            $entry->expo->expo_no . ' ' . $entry->expo->name . ' — Spot Booker ' . $item->member?->name . ' (' . $item->member?->member_code . ') ' . $what, $userId);
        abort_unless($moved, 422, 'No cash stock item is set up in the catalogue.');
    }

    /** Release the cart and give the fees back. */
    protected function undo(ExpoEntry $entry, User $by): void
    {
        $entry->items()->unused()->get()->each(fn (Item $i) => $this->release($i, $entry));
        $charged = $entry->people()->whereNotNull('charged_at')->get();
        $this->moveFees($entry, -(float) $charged->sum('fee'), $by);
        $charged->each(fn (ExpoParticipant $p) => $p->update(['charged_at' => null]));
    }

    /** + takes participant fees from the branch cash stock (refused when it does not hold them), − gives them back. */
    protected function moveFees(ExpoEntry $entry, float $amount, User $by): void
    {
        if (abs($amount) < 0.005) {
            return;
        }
        $branchId = (int) $entry->branch_id;
        if ($amount > 0) {
            $held = $this->cashStock($branchId, true);
            abort_if($held + 0.005 < $amount, 422, 'Not enough cash stock at this branch: the participant fees are ₹' . Money::group($amount)
                . ', available ₹' . Money::group($held) . '. Raise an order request for cash stock first.');
        }
        $moved = CashStockService::adjust($branchId, -$amount, self::MOVEMENT_REF, $entry->id,
            $entry->expo->expo_no . ' ' . $entry->expo->name . ' — participant fees' . ($amount < 0 ? ' returned' : ''), $by->id);
        abort_unless($moved, 422, 'No cash stock item is set up in the catalogue.');
    }

    /** Each distributor hears what was set aside in their name. */
    protected function tellMembers(ExpoEntry $entry, Expo $expo, iterable $items): void
    {
        foreach (collect($items)->groupBy('member_id') as $rows) {
            Notifier::to($rows->first()->member, 'wallet', 'Set aside for ' . $expo->name,
                ($entry->branch?->name ?? 'Your branch') . ' has set aside for jewellery at the expo: '
                    . $rows->map(fn (Item $i) => Item::TYPES[$i->type] . ($i->reference ? ' ' . $i->reference : '') . ' ₹' . Money::group((float) $i->amount))->implode(', ')
                    . '. It cannot be redeemed or withdrawn meanwhile. Tell Head Office if you did not agree to this.', route: '/inbox');
        }
    }

    protected function tellDealer(ExpoEntry $entry, string $what, string $body): void
    {
        Notifier::to($entry->branch?->distributorUser?->memberAccount, 'order', 'Expo application ' . $what . ' — ' . $entry->expo?->name, $body, route: '/inbox');
    }
}
