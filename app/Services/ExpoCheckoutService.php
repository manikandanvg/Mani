<?php

namespace App\Services;

use App\Models\DigiGoldTxn;
use App\Models\Expo;
use App\Models\ExpoEntry;
use App\Models\ExpoEntryItem as Item;
use App\Models\ExpoParticipant;
use App\Models\ExpoSale;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\RedeemableQr;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Charges\ChargeResolver;
use App\Services\Push\Notifier;
use App\Services\Redeem\RedemptionService;
use App\Services\Wallet\DigiMarketService;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Checkout at an expo (board 2026-12-16): the jewellery a distributor picked is paid with what was
 * frozen for it — at the value frozen on submission — and the balance is collected on the spot.
 *
 *   order     bills and QRs first (they are used whole), then the wallets, the dealer's cash stock last
 *   too much  the unused part of a wallet returns to that wallet, of a Spot Booker's money to the branch
 *             cash stock; what a bill / QR is worth over
 *             the jewellery goes to the cash wallet, as a Sales Return pays it
 *   QR        marked redeemed          bill   its coins are taken in to Head Office stock
 *   balance   cash / UPI / card / bank, and the buyer's cash wallet for all or a part of it (user 2026-12-24);
 *             the cash stock of the buyer's branch too — the dealer collects that money itself (board 2026-12-25)
 *   code      the distributor confirms with the code sent to the app (user 2026-12-16)
 *   invoice   Head Office bills the jewellery: a tax invoice in the GST registers, no stock moves
 *   undo      cancel() puts all of it back as it was before the checkout
 */
class ExpoCheckoutService
{
    /** stock_movements.ref_type; ref_id = the sale. */
    public const MOVEMENT_REF = 'expo_sale';

    public const CODE_TTL_MINUTES = 10;

    public const CODE_MAX_ATTEMPTS = 5;

    public const METALS = ['gold' => 'Gold', 'silver' => 'Silver'];

    public const GST_PCT = 3.0;

    /** Today's rate per gram. */
    public function rate(string $metal): float
    {
        return (float) (LiveRate::where('country', 'IN')->latest('effective_at')->first()?->{$metal === 'silver' ? 'silver' : 'gold'} ?? 0);
    }

    /** MC / WC % of the Charge Bracket for this weight, as billing uses. @return array{making_pct: ?float, wastage_pct: ?float} */
    public function charges(string $metal, float $grams): array
    {
        $slab = $grams > 0 ? app(ChargeResolver::class)->forWeight($metal, $grams) : [];

        return empty($slab['bracket_id']) ? ['making_pct' => null, 'wastage_pct' => null]
            : ['making_pct' => (float) $slab['making_pct'], 'wastage_pct' => (float) $slab['wastage_pct']];
    }

    /**
     * One jewellery row priced like the sales cart: weight × rate + making + wastage, then GST on top.
     *
     * @return array{value: float, making: float, wastage: float, gst: float, amount: float}
     */
    public static function price(array $l): array
    {
        $value = round((float) ($l['net_weight'] ?? 0) * (float) ($l['rate'] ?? 0), 2);
        $making = round($value * (float) ($l['making_pct'] ?? 0) / 100, 2);
        $wastage = round($value * (float) ($l['wastage_pct'] ?? 0) / 100, 2);
        $gst = round(($value + $making + $wastage) * self::GST_PCT / 100, 2);

        return ['value' => $value, 'making' => $making, 'wastage' => $wastage, 'gst' => $gst, 'amount' => round($value + $making + $wastage + $gst, 2)];
    }

    /**
     * The applications the counter serves (user 2026-12-26: they stand at the counter): whatever the status,
     * a draft too — only a rejected one is refused.
     */
    protected static function served(Expo $expo): \Closure
    {
        return fn ($q) => $q->where('expo_id', $expo->id)->where('status', '!=', ExpoEntry::REJECTED);
    }

    /** Who can buy: every distributor of a cart and every participant of those applications. [id => label] */
    public function buyers(Expo $expo): array
    {
        $here = self::served($expo);
        $ids = Item::whereHas('entry', $here)->pluck('member_id')
            ->merge(ExpoParticipant::whereHas('entry', $here)->pluck('member_id'))->unique();

        return Member::whereIn('id', $ids)->orderBy('name')->get()->mapWithKeys(fn (Member $m) => [$m->id => "{$m->name} ({$m->member_code}) {$m->phone}"])->all();
    }

    /**
     * One person, several distributor IDs under one phone number (user 2026-12-26): the buyer pays with the
     * cart rows of all of them in one checkout, with one code. @return array<int, int>  the buyer's own ID included
     */
    public function sameHolder(int $memberId): array
    {
        $phone = trim((string) Member::whereKey($memberId)->value('phone'));

        return $phone === '' ? [$memberId] : Member::where('phone', $phone)->pluck('id')->push($memberId)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** What the buyer may pay with. */
    public function available(Expo $expo, ?int $memberId): Collection
    {
        return $this->cart($expo, $memberId)[0];
    }

    /**
     * What the buyer may pay with, and the rows that cannot be used (with the reason). A frozen row counts
     * as it was frozen; a row of a cart not approved yet is not frozen — it is priced as of now and frozen
     * by the checkout itself. On an approved cart a row not frozen is one Head Office released: left out.
     *
     * @return array{0: Collection<int, Item>, 1: array<int, string>}
     */
    public function cart(Expo $expo, ?int $memberId): array
    {
        if (! $memberId) {
            return [collect(), []];
        }
        $expos = app(ExpoService::class);
        $refused = [];
        $items = Item::whereNull('expo_sale_id')->with('entry.branch', 'member')->whereIn('member_id', $this->sameHolder($memberId))
            ->whereHas('entry', self::served($expo))
            ->where(fn ($q) => $q->whereNotNull('held_at')->orWhereHas('entry', fn ($e) => $e->where('status', '!=', ExpoEntry::APPROVED)))
            ->orderBy('id')->get()
            ->filter(function (Item $i) use ($expos, &$refused) {
                $why = null;
                if ($i->held_at !== null || $expos->priced($i, $why)) {
                    return true;
                }
                $refused[] = ExpoService::rowName($i) . ' — ' . $why;

                return false;
            })->values();

        return [$items, $refused];
    }

    /**
     * How the total is settled, without saving anything.
     *
     * @return array{total: float, credit: float, used: array<int, float>, left: array<int, float>, balance: float, idle: ?Item}
     *   used / left = by item id; idle = something ticked that the total does not need
     */
    public function settle(float $total, Collection $items): array
    {
        $remaining = round($total, 2);
        $used = $left = [];
        $idle = null;
        foreach ($items->sortBy(fn (Item $i) => [$i->type === Item::SPOT_BOOKER ? 2 : (in_array($i->type, Item::WALLETS, true) ? 1 : 0), $i->id]) as $item) {
            $take = min((float) $item->amount, $remaining);
            $idle ??= $take < 0.005 ? $item : null;
            $used[$item->id] = round($take, 2);
            $left[$item->id] = round((float) $item->amount - $take, 2);
            $remaining = round($remaining - $take, 2);
        }

        // the balance is collected in whole rupees (user 2026-12-26: paise are awkward to type at the counter);
        // the jewellery total and its GST stay exact — the paise are a round-off on the receipt
        return ['total' => round($total, 2), 'credit' => round(array_sum($used), 2), 'used' => $used, 'left' => $left, 'balance' => (float) round(max(0.0, $remaining)), 'idle' => $idle];
    }

    /**
     * Send the buyer the code that confirms the checkout. It is good for exactly this expo, these
     * frozen things and this jewellery.
     *
     * The code always goes both ways (user 2026-12-24): app inbox + push, and WhatsApp to the registered number —
     * a buyer without the app arranges a WhatsApp number for the day.
     *
     * @return string  'both' · 'app' = WhatsApp did not go through · 'whatsapp' = the app is on no phone ·
     *   'inbox' = neither reached a phone, the code waits in the app inbox only
     */
    public function sendCode(Expo $expo, array $data, ?User $by = null): string
    {
        $this->headOffice($by);
        $member = Member::find((int) ($data['member_id'] ?? 0));
        abort_unless($member && isset($this->buyers($expo)[$member->id]), 422, 'Pick the distributor who is buying.');
        $lines = $this->lines($data);
        $ids = $this->itemIds($data);
        $s = $this->settle(array_sum(array_column($lines, 'amount')), $this->available($expo, $member->id)->whereIn('id', $ids));
        $payments = $s['balance'] > 0 ? $this->payments($data) : [];
        $wallet = self::walletPart($payments);
        $stock = self::stockPart($payments);
        abort_if($wallet > $s['balance'] + 0.005, 422, 'The cash wallet amount is more than the balance of ₹' . Money::group($s['balance']) . '.');
        $held = app(ExpoService::class)->balance($member->id, Item::CASH_WALLET);
        abort_if($wallet > $held + 0.005, 422, 'The cash wallet holds ₹' . Money::group($held) . ' — ₹' . Money::group($wallet) . ' entered.');
        $branch = $stock > 0 ? $this->assertStock($this->branchOf($expo, $member->id), $stock, round($s['balance'] - $wallet, 2)) : null;
        $code = (string) random_int(100000, 999999);
        Cache::put(self::codeKey($expo, $member->id), ['hash' => Hash::make($code), 'for' => self::codeSubject($lines, $ids, $wallet, $stock), 'attempts' => 0],
            now()->addMinutes(self::CODE_TTL_MINUTES));
        $text = 'Jewellery of ₹' . Money::group($s['total']) . ' at ' . $expo->name . ': ₹' . Money::group($s['credit'])
            . ' from what was set aside, ₹' . Money::group($s['balance']) . ' to pay at the counter'
            . ($wallet > 0 ? ' — ₹' . Money::group($wallet) . ' of it from YOUR cash wallet' : '')
            . ($stock > 0 ? ' — ₹' . Money::group($stock) . ' of it paid by ' . $branch->name . ' from its cash stock, which you pay to the branch' : '') . '. Give the code ' . $code
            . ' at the counter only if you agree. Valid for ' . self::CODE_TTL_MINUTES . ' minutes.';
        Notifier::to($member, 'system', 'Expo checkout code', $text, route: '/inbox', data: ['sensitive' => true]);
        $app = $member->deviceTokens()->exists();
        $whatsapp = filled($member->phone) && (app(\App\Services\Whatsapp\WhatsappSender::class)->sendText((string) $member->phone, 'LORDICL expo checkout — ' . $text, sensitive: true, direct: true)['ok'] ?? false);

        return $app ? ($whatsapp ? 'both' : 'app') : ($whatsapp ? 'whatsapp' : 'inbox');
    }

    protected static function codeKey(Expo $expo, int $memberId): string
    {
        return 'expo-checkout-code:' . $expo->id . ':' . $memberId;
    }

    /** The code agrees to the jewellery, to what pays it and to the amounts leaving the cash wallet and the branch cash stock. */
    protected static function codeSubject(array $lines, array $itemIds, float $wallet = 0.0, float $stock = 0.0): string
    {
        sort($itemIds);

        return hash('sha256', json_encode([$lines, $itemIds, number_format($wallet, 2, '.', ''), number_format($stock, 2, '.', '')]));
    }

    protected function checkCode(Expo $expo, int $memberId, string $subject, string $code): void
    {
        $key = self::codeKey($expo, $memberId);
        $sent = Cache::get($key);
        abort_if(blank($code), 422, 'Enter the code sent to the distributor\'s app.');
        abort_unless(is_array($sent), 422, 'No code is waiting for this distributor — send the code first (it is valid for ' . self::CODE_TTL_MINUTES . ' minutes).');
        abort_if($sent['attempts'] >= self::CODE_MAX_ATTEMPTS, 422, 'Too many wrong tries — send a new code.');
        abort_unless($sent['for'] === $subject, 422, 'The jewellery or what it is paid with changed after the code was sent — send a new code.');
        if (! Hash::check(trim($code), $sent['hash'])) {
            $sent['attempts']++;
            Cache::put($key, $sent, now()->addMinutes(self::CODE_TTL_MINUTES));
            abort(422, 'Wrong code.');
        }
        Cache::forget($key);   // one code, one checkout
    }

    /** Head Office staff — expo desk staff ("expo_user") sell at the counter too; only $strict work (the undo) is refused to them. */
    protected function headOffice(?User $by, bool $strict = false): User
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport() || ($strict && $by->isExpoUser()), 403, 'Head Office only.');

        return $by;
    }

    /** How the balance is paid, checked: [{mode, amount, reference}] — rows without an amount are left out. */
    protected function payments(array $data): array
    {
        $payments = [];
        foreach ((array) ($data['payments'] ?? []) as $p) {
            $amount = round((float) ($p['amount'] ?? 0), 2);
            if ($amount == 0.0) {
                continue;
            }
            abort_if($amount < 0 || ! isset(ExpoSale::MODES[$p['mode'] ?? '']), 422, 'Pick how the balance is paid.');
            $payments[] = ['mode' => $p['mode'], 'amount' => $amount, 'reference' => filled($p['reference'] ?? null) ? mb_substr((string) $p['reference'], 0, 100) : null];
        }

        return $payments;
    }

    /** The part of the balance the buyer's cash wallet pays. */
    protected static function walletPart(array $payments): float
    {
        return round((float) collect($payments)->where('mode', ExpoSale::WALLET)->sum('amount'), 2);
    }

    /** The part of the balance the cash stock of the buyer's branch pays. */
    protected static function stockPart(array $payments): float
    {
        return round((float) collect($payments)->where('mode', ExpoSale::STOCK)->sum('amount'), 2);
    }

    /**
     * The branch a buyer belongs to at this expo: the one whose cart holds something for them,
     * else the one that brings them as a participant.
     */
    public function branchOf(Expo $expo, ?int $memberId): ?\App\Models\Branch
    {
        if (! $memberId) {
            return null;
        }
        // an approved application first, then any other (user 2026-12-26: a draft counts at the counter)
        $entries = fn () => ExpoEntry::where(self::served($expo))->orderByRaw('status = ? desc', [ExpoEntry::APPROVED])->orderBy('id');
        $entry = $entries()->whereHas('items', fn ($q) => $q->where('member_id', $memberId)->whereNotNull('held_at'))->first()
            ?? $entries()->whereHas('items', fn ($q) => $q->where('member_id', $memberId)->whereNull('expo_sale_id'))->first()
            ?? $entries()->whereHas('people', fn ($q) => $q->where('member_id', $memberId))->first();

        return $entry?->branch;
    }

    /** The branch cash stock can pay this much of what is left of the balance. */
    protected function assertStock(?\App\Models\Branch $branch, float $stock, float $due, bool $lock = false): \App\Models\Branch
    {
        abort_unless($branch, 422, 'This distributor came with no branch — the balance cannot be paid from a branch cash stock.');
        abort_if($stock > $due + 0.005, 422, 'The cash stock amount is more than the balance of ₹' . Money::group($due) . '.');
        $held = app(ExpoService::class)->cashStock((int) $branch->id, $lock);
        abort_if($stock > $held + 0.005, 422, $branch->name . ' cash stock holds ₹' . Money::group($held) . ' — ₹' . Money::group($stock) . ' entered.');

        return $branch;
    }

    /** @return array<int, int> */
    protected function itemIds(array $data): array
    {
        return array_values(array_unique(array_map('intval', (array) ($data['item_ids'] ?? []))));
    }

    /** The jewellery rows, checked: the tax invoice needs a description, a weight and a price on each. */
    protected function lines(array $data): array
    {
        $lines = [];
        foreach ((array) ($data['lines'] ?? []) as $l) {
            $row = ['net_weight' => round((float) ($l['net_weight'] ?? 0), 4), 'rate' => round((float) ($l['rate'] ?? 0), 2),
                'making_pct' => round((float) ($l['making_pct'] ?? 0), 3), 'wastage_pct' => round((float) ($l['wastage_pct'] ?? 0), 3)];
            abort_if(blank($l['description'] ?? null) || $row['net_weight'] <= 0 || $row['rate'] <= 0, 422, 'Enter the item, its net weight and the rate per gram on every jewellery row.');
            abort_if(blank($l['making_pct'] ?? null) || blank($l['wastage_pct'] ?? null) || min($row['making_pct'], $row['wastage_pct']) < 0, 422, 'Enter MC % and WC % on every jewellery row.');
            $metal = (string) ($l['metal'] ?? 'gold');
            abort_unless(isset(self::METALS[$metal]), 422, 'Pick gold or silver on every jewellery row.');
            $lines[] = ['store' => filled($l['store'] ?? null) ? mb_substr((string) $l['store'], 0, 150) : null, 'description' => mb_substr(trim((string) $l['description']), 0, 200),
                'metal' => $metal] + $row + self::price($row);
        }
        abort_if($lines === [], 422, 'Add the jewellery selected.');

        return $lines;
    }

    /**
     * @param  array  $data  member_id, item_ids[], lines[{store?, description, metal?, net_weight, rate, making_pct, wastage_pct}],
     *   payments[{mode, amount, reference?}], otp_code
     */
    public function checkout(Expo $expo, array $data, ?User $by = null): ExpoSale
    {
        $by = $this->headOffice($by);
        $lines = $this->lines($data);
        $payments = $this->payments($data);

        $sale = DB::transaction(function () use ($expo, $data, $lines, $payments, $by) {
            $expo = Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            abort_if($expo->status === 'cancelled', 422, 'This expo is cancelled.');
            // on the developer's machine (APP_ENV=local) the desks may be tried before the opening day (user 2026-12-24)
            abort_if(! app()->environment('local') && now()->lt($expo->starts_at->copy()->startOfDay()), 422, 'The expo starts on ' . $expo->starts_at->format('d M Y') . '.');
            $memberId = (int) ($data['member_id'] ?? 0);
            abort_unless(isset($this->buyers($expo)[$memberId]), 422, 'Pick the distributor who is buying.');

            $ids = $this->itemIds($data);
            // as a submission: the same QR may lie in another branch's cart — and under another ID of the same phone
            Member::whereIn('id', $this->sameHolder($memberId))->orderBy('id')->lockForUpdate()->pluck('id');
            $items = $this->available($expo, $memberId)->whereIn('id', $ids)->values();
            abort_unless($items->count() === count($ids), 422, 'A bill, QR or wallet amount was already used or released — open the distributor again.');
            // a row of a cart not approved yet is frozen here and now, as its Submit would (user 2026-12-26)
            $items->whereNull('held_at')->each(fn (Item $i) => app(ExpoService::class)->hold($i));
            $s = $this->settle(array_sum(array_column($lines, 'amount')), $items);
            abort_if($s['idle'] !== null, 422, ($s['idle'] ? Item::TYPES[$s['idle']->type] . ' ' . $s['idle']->reference : '') . ' is not needed for this amount — untick it.');
            $collected = round(array_sum(array_column($payments, 'amount')), 2);
            abort_if(abs($collected - $s['balance']) >= 0.005, 422, 'The balance to collect is ₹' . Money::group($s['balance']) . ' — ₹' . Money::group($collected) . ' entered.');
            $wallet = self::walletPart($payments);
            $stock = self::stockPart($payments);
            $this->checkCode($expo, $memberId, self::codeSubject($lines, $ids, $wallet, $stock), (string) ($data['otp_code'] ?? ''));
            if ($wallet > 0) {   // the buyer's own money, agreed with the code
                $purse = MemberWallet::lockForUpdate()->find($memberId);
                $held = max(0.0, (float) ($purse?->cash_balance ?? 0));
                abort_if($held + 0.005 < $wallet, 422, 'The cash wallet holds ₹' . Money::group($held) . ' — ₹' . Money::group($wallet) . ' entered.');
                $purse->decrement('cash_balance', $wallet);
            }

            // the branch whose cash stock may pay is the one the screen named (branchOf), read before anything is spent
            $payer = $stock > 0 ? $this->assertStock($this->branchOf($expo, $memberId), $stock, round($s['balance'] - $wallet, 2), true) : null;
            $branchId = (int) ($payer?->id ?: $items->first()?->entry->branch_id ?: $this->branchOf($expo, $memberId)?->id);
            $sale = ExpoSale::create(['expo_id' => $expo->id, 'branch_id' => $branchId, 'member_id' => $memberId, 'total' => $s['total'], 'credit_used' => $s['credit'],
                'collected' => $collected, 'payments' => $payments, 'otp_verified_at' => now(), 'created_by' => $by->id,
                'paid_with' => $items->map(fn (Item $i) => ['label' => Item::TYPES[$i->type] . ' ' . ($i->reference ?: ucfirst((string) $i->metal)), 'amount' => $s['used'][$i->id]])->all()]);
            $sale->lines()->createMany($lines);
            if ($payer) {   // the dealer collects this money from the distributor on its own
                abort_unless(CashStockService::adjust((int) $payer->id, -$stock, self::MOVEMENT_REF, $sale->id, $expo->expo_no . ' ' . $expo->name . ' — '
                    . $sale->sale_no . ': jewellery of ' . $sale->member?->name . ' (' . $sale->member?->member_code . ') paid from the cash stock', $by->id),
                    422, 'No cash stock item is set up in the catalogue.');
            }

            $cash = 0.0;
            foreach ($items as $item) {
                $left = $s['left'][$item->id];
                match ($item->type) {
                    Item::BILL => $this->takeCoins($item, $sale, $by),
                    Item::DIGI_WALLET => $this->returnMetal($item, $left, $sale),
                    Item::CASH_WALLET => null,
                    Item::SPOT_BOOKER => app(ExpoService::class)->moveSpot($item, $item->entry, $left, 'not spent (' . $sale->sale_no . ')', $by->id),
                    default => $this->useQr($item, $sale, $by),
                };
                $cash += in_array($item->type, [Item::DIGI_WALLET, Item::SPOT_BOOKER], true) ? 0.0 : $left;
                $item->update(['expo_sale_id' => $sale->id, 'used_amount' => $s['used'][$item->id]]);
            }
            if (round($cash, 2) > 0) {
                MemberWallet::firstOrCreate(['member_id' => $memberId]);
                MemberWallet::lockForUpdate()->find($memberId)->increment('cash_balance', round($cash, 2));
                $sale->update(['cash_returned' => round($cash, 2)]);
            }
            app(RedemptionService::class)->invoiceExpoSale($sale->load('lines', 'member'));

            return $sale->fresh(['lines', 'items', 'member', 'branch', 'expo', 'invoice']);
        });

        Notifier::to($sale->member, 'invoice', 'Jewellery bought at ' . $sale->expo->name,
            $sale->invoice->invoice_no . ': ₹' . Money::group((float) $sale->total) . ' — ₹' . Money::group((float) $sale->credit_used) . ' from what was set aside, ₹'
                . Money::group((float) $sale->collected) . ' paid at the counter'
                . ($sale->walletPaid() > 0 ? ' (₹' . Money::group($sale->walletPaid()) . ' of it from your cash wallet).' : '.')
                . ($sale->stockPaid() > 0 ? ' ₹' . Money::group($sale->stockPaid()) . ' was paid by ' . $sale->branch?->name . ' from its cash stock — pay it to the branch.' : '')
                . ((float) $sale->cash_returned > 0 ? ' ₹' . Money::group((float) $sale->cash_returned) . ' was added to your cash wallet.' : '')
                . ' The tax invoice is in My Documents.', route: '/business/documents');
        if ($sale->stockPaid() > 0) {   // the dealer hears what left its cash stock, and for whom
            Notifier::to($sale->branch?->distributorUser?->memberAccount, 'order', 'Expo checkout paid from your cash stock',
                $sale->sale_no . ' at ' . $sale->expo->name . ': ₹' . Money::group($sale->stockPaid()) . ' was taken from the branch cash stock for the jewellery of '
                    . $sale->member?->name . ' (' . $sale->member?->member_code . '). Collect it from the distributor.', route: '/inbox');
        }

        return $sale;
    }

    /** The QR is spent: nobody can redeem it any more. */
    protected function useQr(Item $item, ExpoSale $sale, User $by): void
    {
        $qr = RedeemableQr::whereKey($item->redeemable_qr_id)->lockForUpdate()->first();
        abort_unless($qr && $qr->status === 'pending', 422, 'QR ' . $item->reference . ' is no longer pending.');
        $qr->update(['status' => 'redeemed', 'redeemed_at' => now(), 'redeem_branch_id' => SalesReturnService::HQ_BRANCH_ID, 'otp' => null, 'otp_sent_at' => null]);
        $this->takeCoins($item, $sale, $by);   // the QR of a gold / silver purchase bill stands for that bill's coins
    }

    /** Real coins of a bill come in to Head Office stock, as on a Sales Return. */
    protected function takeCoins(Item $item, ExpoSale $sale, User $by): void
    {
        foreach ($item->lines ?? [] as $l) {
            if (empty($l['product_id']) || (float) $l['pieces'] <= 0) {
                continue;
            }
            $hq = Stock::firstOrCreate(['branch_id' => SalesReturnService::HQ_BRANCH_ID, 'catalog_product_id' => $l['product_id'], 'order_line_id' => 0], ['quantity' => 0]);
            $hq->increment('quantity', (float) $l['pieces']);
            StockMovement::create(['branch_id' => SalesReturnService::HQ_BRANCH_ID, 'catalog_product_id' => $l['product_id'], 'type' => 'sales_return',
                'qty_change' => (float) $l['pieces'], 'balance_after' => $hq->fresh()->quantity, 'ref_type' => self::MOVEMENT_REF, 'ref_id' => $sale->id,
                'note' => 'Coins of bill ' . $item->invoice_no . ' taken in at expo checkout ' . $sale->sale_no, 'moved_on' => now()->toDateString(), 'created_by' => $by->id]);
        }
    }

    /** The grams of a Digi wallet the jewellery did not need. */
    protected function returnMetal(Item $item, float $left, ExpoSale $sale): void
    {
        if ($left < 0.005) {
            return;
        }
        $column = app(DigiMarketService::class)->gramsColumn((string) $item->metal);
        $grams = round((float) $item->{$item->metal . '_grams'} * $left / (float) $item->amount, 4);
        MemberWallet::firstOrCreate(['member_id' => $item->member_id]);
        $wallet = MemberWallet::lockForUpdate()->find($item->member_id);
        $wallet->increment($column, $grams);
        DigiGoldTxn::create(['member_id' => $item->member_id, 'metal' => $item->metal, 'type' => 'credit', 'grams' => $grams,
            'rate' => round((float) $item->amount / (float) $item->{$item->metal . '_grams'}, 2), 'value' => $left, 'source' => 'expo_return',
            'reference' => $sale->sale_no, 'balance_after' => (float) $wallet->fresh()->{$column}]);
    }

    /**
     * Undo a checkout (Head Office): the tax invoice is cancelled and everything used is frozen for
     * this expo again — spend it afresh or release it. Money collected is handed back at the counter,
     * what the cash wallet paid returns to the wallet.
     */
    public function cancel(ExpoSale $sale, string $reason, ?User $by = null): ExpoSale
    {
        $by = $this->headOffice($by, true);
        abort_if(blank($reason), 422, 'Give the reason.');

        $sale = DB::transaction(function () use ($sale, $reason, $by) {
            $sale = ExpoSale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            abort_if($sale->cancelled_at !== null, 422, 'This checkout is already undone.');

            // what the checkout gave back to the wallets is needed again
            MemberWallet::firstOrCreate(['member_id' => $sale->member_id]);
            $wallet = MemberWallet::lockForUpdate()->find($sale->member_id);
            $cash = (float) $sale->cash_returned;
            abort_if($cash > (float) $wallet->cash_balance + 0.005, 422, '₹' . Money::group($cash) . ' went to the cash wallet at this checkout and was already spent — it cannot be undone.');
            if (abs($move = round($sale->walletPaid() - $cash, 2)) > 0) {   // what the wallet paid comes back, what it was given leaves
                $wallet->increment('cash_balance', $move);
            }
            foreach (DigiGoldTxn::where('member_id', $sale->member_id)->where('source', 'expo_return')->where('reference', $sale->sale_no)->get() as $txn) {
                $column = app(DigiMarketService::class)->gramsColumn((string) $txn->metal);
                abort_if((float) $txn->grams > (float) $wallet->{$column} + 0.00001, 422, 'The Digi wallet grams returned at this checkout were already used — it cannot be undone.');
                $wallet->decrement($column, (float) $txn->grams);
                DigiGoldTxn::create(['member_id' => $sale->member_id, 'metal' => $txn->metal, 'type' => 'debit', 'grams' => $txn->grams, 'rate' => $txn->rate,
                    'value' => $txn->value, 'source' => 'expo', 'reference' => $sale->sale_no, 'balance_after' => (float) $wallet->fresh()->{$column}]);
            }

            // what the branch cash stock paid returns to it
            if (($stock = $sale->stockPaid()) > 0) {
                CashStockService::adjust((int) $sale->branch_id, $stock, self::MOVEMENT_REF . '_undo', $sale->id, 'Expo checkout ' . $sale->sale_no . ' undone — returned to the cash stock', $by->id);
            }

            // the coins of a bill leave Head Office stock again (the cash stock rows above carry their own ref)
            foreach (StockMovement::where('ref_type', self::MOVEMENT_REF)->where('ref_id', $sale->id)->where('type', 'sales_return')->get()->groupBy('catalog_product_id') as $productId => $rows) {
                $pieces = (float) $rows->sum('qty_change');
                $hq = Stock::where('branch_id', SalesReturnService::HQ_BRANCH_ID)->where('catalog_product_id', $productId)->where('order_line_id', 0)->lockForUpdate()->first();
                abort_if(! $hq || (float) $hq->quantity + 1e-6 < $pieces, 422, 'Head Office no longer holds the coins taken in at this checkout — it cannot be undone.');
                $hq->decrement('quantity', $pieces);
                StockMovement::create(['branch_id' => SalesReturnService::HQ_BRANCH_ID, 'catalog_product_id' => $productId, 'type' => 'adjustment', 'qty_change' => -$pieces,
                    'balance_after' => $hq->fresh()->quantity, 'ref_type' => self::MOVEMENT_REF, 'ref_id' => $sale->id, 'note' => 'Expo checkout ' . $sale->sale_no . ' undone',
                    'moved_on' => now()->toDateString(), 'created_by' => $by->id]);
            }

            foreach ($sale->items()->lockForUpdate()->get() as $item) {
                if ($item->redeemable_qr_id) {
                    RedeemableQr::whereKey($item->redeemable_qr_id)->lockForUpdate()->first()?->update(['status' => 'pending', 'redeemed_at' => null, 'redeem_branch_id' => null]);
                }
                if ($item->type === Item::SPOT_BOOKER) {   // what went back to the branch cash stock is set aside again
                    app(ExpoService::class)->moveSpot($item, $item->entry, round((float) $item->used_amount - (float) $item->amount, 2), 'set aside again (' . $sale->sale_no . ' undone)', $by->id);
                }
                $item->update(['expo_sale_id' => null, 'used_amount' => null]);
            }

            $reason = mb_substr($reason, 0, 255);
            if (($invoice = $sale->invoice) && ! $invoice->trashed()) {
                $invoice->forceFill(['cancelled_by' => $by->id, 'cancel_reason' => $reason])->save();
                $invoice->delete();   // soft delete = CANCELLED, out of the GST registers
            }
            $sale->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => $reason]);

            return $sale->fresh(['member', 'expo', 'invoice']);
        });

        Notifier::to($sale->member, 'invoice', 'Expo checkout undone', 'The checkout of ₹' . Money::group((float) $sale->total) . ' at ' . $sale->expo->name
            . ' was undone by Head Office. What it was paid with is set aside for this expo again.', route: '/business/documents');

        return $sale;
    }

    public function receipt(ExpoSale $sale)
    {
        $sale->loadMissing('lines', 'invoice', 'member', 'branch', 'expo', 'createdBy');

        return Pdf::setOptions(['isFontSubsettingEnabled' => true, 'defaultFont' => 'DejaVu Sans'])->loadView('pdf.expo-sale', ['sale' => $sale])
            ->setPaper('a5')->stream($sale->sale_no . '.pdf');
    }
}
