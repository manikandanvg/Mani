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
        return $memberId ? $this->rows($expo, fn ($q) => $q->whereIn('member_id', $this->sameHolder($memberId))) : [collect(), []];
    }

    // ───────────── one bill for several distributors of a branch (user 2026-12-27) ─────────────
    // Small QRs (a 100 mg coin each) of different customers buy nothing alone: the counter picks the
    // branch, ticks the rows of its cart that pay, picks the ONE distributor billed — and every
    // owner of a ticked row agrees with their own code.

    /** The branches at this expo. [id => name] */
    public function branches(Expo $expo): array
    {
        return \App\Models\Branch::whereIn('id', ExpoEntry::where(self::served($expo))->select('branch_id'))->orderBy('name')->get()
            ->mapWithKeys(fn (\App\Models\Branch $b) => [$b->id => trim($b->name . ($b->city ? ' · ' . $b->city : '') . ($b->incharge ? ' · ' . $b->incharge : ''))])->all();
    }

    /** Every usable row of a branch's cart, whoever it belongs to — as cart() gives one distributor's. */
    public function branchCart(Expo $expo, ?int $branchId, bool $fresh = true): array
    {
        return $branchId ? $this->rows($expo, fn ($q) => $q->whereHas('entry', fn ($e) => $e->where('branch_id', $branchId)), $fresh) : [collect(), []];
    }

    /** Who a branch's joint bill may be made out to: its cart distributors and its participants. [id => label] */
    public function branchBuyers(Expo $expo, ?int $branchId): array
    {
        if (! $branchId) {
            return [];
        }
        $here = fn ($q) => $q->where(self::served($expo))->where('branch_id', $branchId);
        $ids = Item::whereHas('entry', $here)->pluck('member_id')->merge(ExpoParticipant::whereHas('entry', $here)->pluck('member_id'))->unique();

        return Member::whereIn('id', $ids)->orderBy('name')->get()->mapWithKeys(fn (Member $m) => [$m->id => "{$m->name} ({$m->member_code}) {$m->phone}"])->all();
    }

    /** The branch of a joint bill, checked — null = the ordinary checkout of one distributor. */
    protected function pool(Expo $expo, array $data): ?int
    {
        $branchId = (int) ($data['branch_id'] ?? 0);
        if (($data['mode'] ?? ($branchId ? 'branch' : 'member')) !== 'branch') {
            return null;
        }
        abort_unless($branchId && ExpoEntry::where(self::served($expo))->where('branch_id', $branchId)->exists(), 422, 'Pick the branch.');

        return $branchId;
    }

    /**
     * Who must give a code on a joint bill: the owner of every ticked row — and the buyer, when the
     * buyer's cash wallet pays a part of the balance. @return array<int, int> member ids
     */
    public function signers(Collection $items, int $buyerId, float $wallet = 0.0): array
    {
        return $items->pluck('member_id')->when($wallet > 0, fn ($ids) => $ids->push($buyerId))->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** What the screen may show of a row not frozen yet without pricing it again — the checkout itself always prices afresh. */
    public const SCREEN_CACHE_SECONDS = 60;

    /**
     * @param  bool  $fresh  false = the screen: a draft cart of 30 rows takes seconds to price, and the list is
     *   read again on every click — a row priced within the last minute is shown as it was
     * @return array{0: Collection<int, Item>, 1: array<int, string>}
     */
    protected function rows(Expo $expo, \Closure $whose, bool $fresh = true): array
    {
        $expos = app(ExpoService::class);
        $refused = [];
        $price = function (Item $i, ?string &$why) use ($expos, $fresh, $expo): bool {
            // the stamp changes with every checkout and undo at this expo: what was billed is never shown from memory
            $key = 'expo-row-priced:' . $i->id . ':' . ($i->updated_at?->timestamp ?? 0) . ':' . Cache::get(self::stampKey($expo), 0);
            if (! $fresh && is_array($known = Cache::get($key))) {
                $why = $known['why'] ?? null;

                return $why === null && (bool) $i->fill($known['row']);
            }
            $ok = $expos->priced($i, $why) !== null;
            Cache::put($key, $ok ? ['row' => $i->only(['redeemable_qr_id', 'invoice_no', 'reference', 'metal', 'lines', 'pieces', 'gold_grams', 'silver_grams', 'amount'])] : ['why' => $why],
                self::SCREEN_CACHE_SECONDS);

            return $ok;
        };
        $items = Item::whereNull('expo_sale_id')->with('entry.branch', 'member')->where($whose)
            ->whereHas('entry', self::served($expo))
            ->where(fn ($q) => $q->whereNotNull('held_at')->orWhereHas('entry', fn ($e) => $e->where('status', '!=', ExpoEntry::APPROVED)))
            ->orderBy('id')->get()
            ->filter(function (Item $i) use ($price, &$refused) {
                $why = null;
                if ($i->held_at !== null || $price($i, $why)) {
                    return true;
                }
                $refused[] = ExpoService::rowName($i) . ' — ' . $why;

                return false;
            })->values();

        // user 2026-12-27: a QR once billed must not appear again — also when it was redeemed somewhere else a moment ago
        if (! $fresh && ($qrIds = $items->pluck('redeemable_qr_id')->filter()->unique())->isNotEmpty()) {
            $pending = RedeemableQr::whereIn('id', $qrIds)->where('status', 'pending')->pluck('id')->flip();
            [$items, $gone] = $items->partition(fn (Item $i) => ! $i->redeemable_qr_id || isset($pending[$i->redeemable_qr_id]));
            $items = $items->values();
            foreach ($gone as $i) {
                $refused[] = ExpoService::rowName($i) . ' — already redeemed.';
            }
        }

        return [$items, $refused];
    }

    protected static function stampKey(Expo $expo): string
    {
        return 'expo-rows-stamp:' . $expo->id;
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

        return $this->deliver($member, $text);
    }

    /** App inbox + push, and WhatsApp to the registered number. @return string 'both' · 'app' · 'whatsapp' · 'inbox' */
    protected function deliver(Member $member, string $text): string
    {
        Notifier::to($member, 'system', 'Expo checkout code', $text, route: '/inbox', data: ['sensitive' => true]);
        $app = $member->deviceTokens()->exists();
        $whatsapp = filled($member->phone) && (app(\App\Services\Whatsapp\WhatsappSender::class)->sendText((string) $member->phone, 'LORDICL expo checkout — ' . $text, sensitive: true, direct: true)['ok'] ?? false);

        return $app ? ($whatsapp ? 'both' : 'app') : ($whatsapp ? 'whatsapp' : 'inbox');
    }

    /**
     * A joint bill, read and checked without saving anything — what sendCodes() and the screen work from.
     *
     * @return array{branch: \App\Models\Branch, buyer: Member, lines: array, ids: array<int, int>, items: Collection<int, Item>, s: array,
     *   payments: array, wallet: float, stock: float, signers: array<int, int>, subject: string}
     */
    protected function joint(Expo $expo, array $data, bool $lock = false): array
    {
        $branchId = $this->pool($expo, $data);
        abort_unless($branchId, 422, 'Pick the branch.');
        $branch = \App\Models\Branch::findOrFail($branchId);
        $buyer = Member::find((int) ($data['member_id'] ?? 0));
        abort_unless($buyer && isset($this->branchBuyers($expo, $branchId)[$buyer->id]), 422, 'Pick the distributor the bill is made out to.');
        $lines = $this->lines($data);
        $ids = $this->itemIds($data);
        abort_if($ids === [], 422, 'Tick what pays this bill.');
        if ($lock) {   // as a submission: the same QR may lie in another branch's cart
            Member::whereIn('id', Item::whereIn('id', $ids)->pluck('member_id')->push($buyer->id)->unique())->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $items = $this->branchCart($expo, $branchId)[0]->whereIn('id', $ids)->values();
        abort_unless($items->count() === count($ids), 422, 'A bill, QR or wallet amount was already used or released — open the branch again.');
        $s = $this->settle(array_sum(array_column($lines, 'amount')), $items);
        abort_if($s['idle'] !== null, 422, ($s['idle'] ? ExpoService::rowName($s['idle']) : '') . ' is not needed for this amount — untick it.');
        $payments = $s['balance'] > 0 ? $this->payments($data) : [];
        $wallet = self::walletPart($payments);
        $stock = self::stockPart($payments);
        abort_if($wallet > $s['balance'] + 0.005, 422, 'The cash wallet amount is more than the balance of ₹' . Money::group($s['balance']) . '.');
        $held = app(ExpoService::class)->balance($buyer->id, Item::CASH_WALLET);
        abort_if($wallet > $held + 0.005, 422, 'The cash wallet of ' . $buyer->name . ' holds ₹' . Money::group($held) . ' — ₹' . Money::group($wallet) . ' entered.');
        if ($stock > 0) {
            $this->assertStock($branch, $stock, round($s['balance'] - $wallet, 2), $lock);
        }

        return ['branch' => $branch, 'buyer' => $buyer, 'lines' => $lines, 'ids' => $ids, 'items' => $items, 's' => $s, 'payments' => $payments, 'wallet' => $wallet,
            'stock' => $stock, 'signers' => $this->signers($items, $buyer->id, $wallet), 'subject' => self::codeSubject($lines, $ids, $wallet, $stock, [$branchId, $buyer->id])];
    }

    /**
     * A joint bill (user 2026-12-27): every owner of a ticked row gets their OWN code — 9 distributors, 9 codes.
     * Each code agrees to the same bill: this jewellery, these rows, this buyer.
     *
     * @param  int|null  $only  send again to this one distributor; the codes of the others stay good
     * @return array<int, string>  member id => how it went (as sendCode)
     */
    public function sendCodes(Expo $expo, array $data, ?User $by = null, ?int $only = null): array
    {
        $this->headOffice($by);
        $j = $this->joint($expo, $data);
        abort_if($only !== null && ! in_array($only, $j['signers'], true), 422, 'No code is needed from this distributor.');
        $members = Member::whereIn('id', $j['signers'])->get()->keyBy('id');
        $sent = [];
        foreach ($only !== null ? [$only] : $j['signers'] as $id) {
            $mine = $j['items']->where('member_id', $id);
            $back = round((float) $mine->reject(fn (Item $i) => in_array($i->type, [Item::DIGI_WALLET, Item::SPOT_BOOKER], true))->sum(fn (Item $i) => $j['s']['left'][$i->id]), 2);
            $code = (string) random_int(100000, 999999);
            Cache::put(self::codeKey($expo, $id), ['hash' => Hash::make($code), 'for' => $j['subject'], 'attempts' => 0], now()->addMinutes(self::CODE_TTL_MINUTES));
            $text = 'Joint bill at ' . $expo->name . ' through ' . $j['branch']->name . ': jewellery of ₹' . Money::group($j['s']['total']) . ' billed to '
                . $j['buyer']->name . ' (' . $j['buyer']->member_code . ').'
                . ($mine->isEmpty() ? '' : ' YOUR ' . $mine->map(fn (Item $i) => Item::TYPES[$i->type] . ($i->reference ? ' ' . $i->reference : '') . ' ₹' . Money::group((float) $i->amount))->implode(', ')
                    . ' pays ₹' . Money::group((float) $mine->sum(fn (Item $i) => $j['s']['used'][$i->id])) . ' of it'
                    . ($back > 0 ? ' — ₹' . Money::group($back) . ' not needed returns to your cash wallet' : '') . '.')
                . ($id === (int) $j['buyer']->id && $j['wallet'] > 0 ? ' ₹' . Money::group($j['wallet']) . ' is taken from YOUR cash wallet.' : '')
                . ' Give the code ' . $code . ' at the counter only if you agree. Valid for ' . self::CODE_TTL_MINUTES . ' minutes.';
            $sent[$id] = $this->deliver($members[$id], $text);
        }

        return $sent;
    }

    /**
     * Every code of a joint bill, checked before anything is spent. None is used up here: they are
     * forgotten only when the checkout is saved, so a refusal further on does not cost nine new codes.
     *
     * @param  array<int, string>  $codes  member id => code
     * @return array<int, string>  the cache keys to forget
     */
    protected function checkCodes(Expo $expo, array $memberIds, string $subject, array $codes): array
    {
        $members = Member::whereIn('id', $memberIds)->get()->keyBy('id');
        $problems = $keys = [];
        foreach ($memberIds as $id) {
            $keys[] = $key = self::codeKey($expo, $id);
            $sent = Cache::get($key);
            $code = trim((string) ($codes[$id] ?? ''));
            $why = match (true) {
                $code === '' => 'enter the code',
                ! is_array($sent) => 'no code is waiting — send it again',
                $sent['attempts'] >= self::CODE_MAX_ATTEMPTS => 'too many wrong tries — send a new code',
                $sent['for'] !== $subject => 'the bill changed after the code was sent — send a new code',
                ! Hash::check($code, $sent['hash']) => 'wrong code',
                default => null,
            };
            if ($why === 'wrong code') {
                $sent['attempts']++;
                Cache::put($key, $sent, now()->addMinutes(self::CODE_TTL_MINUTES));
            }
            if ($why !== null) {
                $problems[] = ($members[$id]->name ?? 'Distributor') . ' (' . ($members[$id]->member_code ?? $id) . '): ' . $why;
            }
        }
        abort_if($problems !== [], 422, implode(' · ', $problems));

        return $keys;
    }

    protected static function codeKey(Expo $expo, int $memberId): string
    {
        return 'expo-checkout-code:' . $expo->id . ':' . $memberId;
    }

    /**
     * The code agrees to the jewellery, to what pays it and to the amounts leaving the cash wallet and the branch cash stock.
     * $joint = [branch, buyer] of a joint bill: its codes are good for that bill only.
     */
    protected static function codeSubject(array $lines, array $itemIds, float $wallet = 0.0, float $stock = 0.0, array $joint = []): string
    {
        sort($itemIds);

        return hash('sha256', json_encode(array_merge([$lines, $itemIds, number_format($wallet, 2, '.', ''), number_format($stock, 2, '.', '')], $joint === [] ? [] : [$joint])));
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

        $used = [];   // the codes of a joint bill, forgotten once it is saved
        $sale = DB::transaction(function () use ($expo, $data, $lines, $payments, $by, &$used) {
            $expo = Expo::whereKey($expo->id)->lockForUpdate()->firstOrFail();
            abort_if($expo->status === 'cancelled', 422, 'This expo is cancelled.');
            // on the developer's machine (APP_ENV=local) the desks may be tried before the opening day (user 2026-12-24)
            abort_if(! app()->environment('local') && now()->lt($expo->starts_at->copy()->startOfDay()), 422, 'The expo starts on ' . $expo->starts_at->format('d M Y') . '.');
            $memberId = (int) ($data['member_id'] ?? 0);
            // user 2026-12-27: one bill paid with the rows of several distributors of a branch, each agreeing with their own code
            $joint = $this->pool($expo, $data) !== null ? $this->joint($expo, $data, true) : null;
            abort_unless($joint || isset($this->buyers($expo)[$memberId]), 422, 'Pick the distributor who is buying.');

            $ids = $this->itemIds($data);
            if ($joint) {
                $items = $joint['items'];
                $used = $this->checkCodes($expo, $joint['signers'], $joint['subject'], (array) ($data['codes'] ?? []));
            } else {
                // as a submission: the same QR may lie in another branch's cart — and under another ID of the same phone
                Member::whereIn('id', $this->sameHolder($memberId))->orderBy('id')->lockForUpdate()->pluck('id');
                $items = $this->available($expo, $memberId)->whereIn('id', $ids)->values();
                abort_unless($items->count() === count($ids), 422, 'A bill, QR or wallet amount was already used or released — open the distributor again.');
            }
            // a row of a cart not approved yet is frozen here and now, as its Submit would (user 2026-12-26)
            $items->whereNull('held_at')->each(fn (Item $i) => app(ExpoService::class)->hold($i));
            $s = $this->settle(array_sum(array_column($lines, 'amount')), $items);
            abort_if($s['idle'] !== null, 422, ($s['idle'] ? Item::TYPES[$s['idle']->type] . ' ' . $s['idle']->reference : '') . ' is not needed for this amount — untick it.');
            $collected = round(array_sum(array_column($payments, 'amount')), 2);
            abort_if(abs($collected - $s['balance']) >= 0.005, 422, 'The balance to collect is ₹' . Money::group($s['balance']) . ' — ₹' . Money::group($collected) . ' entered.');
            $wallet = self::walletPart($payments);
            $stock = self::stockPart($payments);
            if (! $joint) {
                $this->checkCode($expo, $memberId, self::codeSubject($lines, $ids, $wallet, $stock), (string) ($data['otp_code'] ?? ''));
            }
            if ($wallet > 0) {   // the buyer's own money, agreed with the code
                $purse = MemberWallet::lockForUpdate()->find($memberId);
                $held = max(0.0, (float) ($purse?->cash_balance ?? 0));
                abort_if($held + 0.005 < $wallet, 422, 'The cash wallet holds ₹' . Money::group($held) . ' — ₹' . Money::group($wallet) . ' entered.');
                $purse->decrement('cash_balance', $wallet);
            }

            // the branch whose cash stock may pay is the one the screen named (branchOf), read before anything is spent
            $payer = $stock > 0 ? $this->assertStock($joint ? $joint['branch'] : $this->branchOf($expo, $memberId), $stock, round($s['balance'] - $wallet, 2), true) : null;
            $branchId = (int) ($joint ? $joint['branch']->id : ($payer?->id ?: $items->first()?->entry->branch_id ?: $this->branchOf($expo, $memberId)?->id));
            // what a bill / QR / cash-wallet row is worth over the jewellery goes to a cash wallet: the buyer's — on a joint bill the row owner's
            $backTo = fn (Item $i) => in_array($i->type, [Item::DIGI_WALLET, Item::SPOT_BOOKER], true) ? null : ($joint ? (int) $i->member_id : $memberId);
            $sale = ExpoSale::create(['expo_id' => $expo->id, 'branch_id' => $branchId, 'member_id' => $memberId, 'total' => $s['total'], 'credit_used' => $s['credit'],
                'collected' => $collected, 'payments' => $payments, 'otp_verified_at' => now(), 'created_by' => $by->id,
                'paid_with' => $items->map(fn (Item $i) => ['label' => Item::TYPES[$i->type] . ' ' . ($i->reference ?: ucfirst((string) $i->metal)), 'amount' => $s['used'][$i->id]]
                    // a joint bill names the owner of every row, and what went back to that owner's cash wallet — the undo reads it
                    + ($joint ? ['of' => $i->member?->name . ' (' . $i->member?->member_code . ')', 'member_id' => (int) $i->member_id,
                        'back' => $backTo($i) ? $s['left'][$i->id] : 0.0] : []))->all()]);
            $sale->lines()->createMany($lines);
            if ($payer) {   // the dealer collects this money from the distributor on its own
                abort_unless(CashStockService::adjust((int) $payer->id, -$stock, self::MOVEMENT_REF, $sale->id, $expo->expo_no . ' ' . $expo->name . ' — '
                    . $sale->sale_no . ': jewellery of ' . $sale->member?->name . ' (' . $sale->member?->member_code . ') paid from the cash stock', $by->id),
                    422, 'No cash stock item is set up in the catalogue.');
            }

            $back = [];   // member id => rupees for the cash wallet
            foreach ($items as $item) {
                $left = $s['left'][$item->id];
                match ($item->type) {
                    Item::BILL => $this->takeCoins($item, $sale, $by),
                    Item::DIGI_WALLET => $this->returnMetal($item, $left, $sale),
                    Item::CASH_WALLET => null,
                    Item::SPOT_BOOKER => app(ExpoService::class)->moveSpot($item, $item->entry, $left, 'not spent (' . $sale->sale_no . ')', $by->id),
                    default => $this->useQr($item, $sale, $by),
                };
                if (($to = $backTo($item)) !== null && $left >= 0.005) {
                    $back[$to] = round(($back[$to] ?? 0) + $left, 2);
                }
                $item->update(['expo_sale_id' => $sale->id, 'used_amount' => $s['used'][$item->id]]);
            }
            ksort($back);
            foreach ($back as $to => $cash) {
                MemberWallet::firstOrCreate(['member_id' => $to]);
                MemberWallet::lockForUpdate()->find($to)->increment('cash_balance', $cash);
            }
            if ($back !== []) {
                $sale->update(['cash_returned' => round(array_sum($back), 2)]);
            }
            app(RedemptionService::class)->invoiceExpoSale($sale->load('lines', 'member'));

            return $sale->fresh(['lines', 'items.member', 'member', 'branch', 'expo', 'invoice']);
        });
        array_map(fn (string $key) => Cache::forget($key), $used);   // one code, one checkout
        Cache::put(self::stampKey($expo), (string) microtime(true), now()->addDay());   // every list is read afresh

        // a joint bill: every other owner hears what their rows paid, and for whom
        $own = $sale->backs();
        foreach (collect($sale->paid_with)->whereNotNull('member_id')->where('member_id', '!=', $sale->member_id)->groupBy('member_id') as $id => $rows) {
            Notifier::to(Member::find($id), 'invoice', 'Used at ' . $sale->expo->name,
                'Your ' . $rows->pluck('label')->implode(', ') . ' paid ₹' . Money::group((float) $rows->sum('amount')) . ' of the jewellery of ' . $sale->member?->name
                    . ' (' . $sale->member?->member_code . ') — ' . $sale->sale_no . ', through ' . $sale->branch?->name . '.'
                    . (($own[$id] ?? 0) > 0 ? ' ₹' . Money::group($own[$id]) . ' not needed was added to your cash wallet.' : ''), route: '/inbox');
        }

        Notifier::to($sale->member, 'invoice', 'Jewellery bought at ' . $sale->expo->name,
            $sale->invoice->invoice_no . ': ₹' . Money::group((float) $sale->total) . ' — ₹' . Money::group((float) $sale->credit_used) . ' from what was set aside, ₹'
                . Money::group((float) $sale->collected) . ' paid at the counter'
                . ($sale->walletPaid() > 0 ? ' (₹' . Money::group($sale->walletPaid()) . ' of it from your cash wallet).' : '.')
                . ($sale->stockPaid() > 0 ? ' ₹' . Money::group($sale->stockPaid()) . ' was paid by ' . $sale->branch?->name . ' from its cash stock — pay it to the branch.' : '')
                . (($own[$sale->member_id] ?? 0) > 0 ? ' ₹' . Money::group($own[$sale->member_id]) . ' was added to your cash wallet.' : '')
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

            // what the checkout gave back to the wallets is needed again — on a joint bill, from every owner it went to
            $backs = $sale->backs();
            $metal = DigiGoldTxn::where('source', 'expo_return')->where('reference', $sale->sale_no)->get();
            $wallets = [];
            foreach (collect(array_keys($backs))->push((int) $sale->member_id)->merge($metal->pluck('member_id'))->map(fn ($id) => (int) $id)->unique()->sort() as $id) {
                MemberWallet::firstOrCreate(['member_id' => $id]);
                $wallets[$id] = MemberWallet::lockForUpdate()->find($id);
            }
            foreach ($backs as $id => $cash) {
                abort_if($cash > (float) $wallets[$id]->cash_balance + 0.005, 422, '₹' . Money::group($cash) . ' went to the cash wallet'
                    . ((int) $id === (int) $sale->member_id ? '' : ' of ' . Member::find($id)?->name) . ' at this checkout and was already spent — it cannot be undone.');
            }
            foreach ($wallets as $id => $wallet) {   // what the wallet paid comes back, what it was given leaves
                if (abs($move = round(($id === (int) $sale->member_id ? $sale->walletPaid() : 0.0) - ($backs[$id] ?? 0.0), 2)) > 0) {
                    $wallet->increment('cash_balance', $move);
                }
            }
            foreach ($metal as $txn) {
                $wallet = $wallets[(int) $txn->member_id];
                $column = app(DigiMarketService::class)->gramsColumn((string) $txn->metal);
                abort_if((float) $txn->grams > (float) $wallet->fresh()->{$column} + 0.00001, 422, 'The Digi wallet grams returned at this checkout were already used — it cannot be undone.');
                $wallet->decrement($column, (float) $txn->grams);
                DigiGoldTxn::create(['member_id' => $txn->member_id, 'metal' => $txn->metal, 'type' => 'debit', 'grams' => $txn->grams, 'rate' => $txn->rate,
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
        Cache::put(self::stampKey($sale->expo), (string) microtime(true), now()->addDay());   // every list is read afresh

        Notifier::to($sale->member, 'invoice', 'Expo checkout undone', 'The checkout of ₹' . Money::group((float) $sale->total) . ' at ' . $sale->expo->name
            . ' was undone by Head Office. What it was paid with is set aside for this expo again.', route: '/business/documents');

        return $sale;
    }

    /**
     * The counter at a glance (user 2026-12-27): bills, QRs handled, taxable value, GST, what paid them.
     * Undone checkouts are left out of every figure.
     *
     * @return array<string, string|array{value: string, color?: string}>  for filament.expo.tiles
     */
    public function dashboard(Expo $expo): array
    {
        $sales = ExpoSale::where('expo_id', $expo->id)->whereNull('cancelled_at')
            ->get(['id', 'member_id', 'branch_id', 'total', 'credit_used', 'collected', 'cash_returned', 'payments', 'paid_with', 'created_at']);
        $undone = ExpoSale::where('expo_id', $expo->id)->whereNotNull('cancelled_at')->count();
        $ids = $sales->pluck('id');
        $lines = DB::table('expo_sale_lines')->whereIn('expo_sale_id', $ids)
            ->selectRaw('metal, SUM(net_weight) AS grams, SUM(value + making + wastage) AS taxable, SUM(gst) AS gst')->groupBy('metal')->get()->keyBy('metal');
        $used = Item::whereIn('expo_sale_id', $ids)->selectRaw('type, COUNT(*) AS n, SUM(used_amount) AS amount')->groupBy('type')->get()->keyBy('type');
        $waiting = Item::whereNull('expo_sale_id')->whereIn('type', [Item::BILL_QR, Item::SETTLEMENT_QR])->whereHas('entry', self::served($expo))->count();
        $paid = [];
        foreach ($sales as $sale) {
            foreach ($sale->payments ?? [] as $p) {
                $paid[$p['mode']] = ($paid[$p['mode']] ?? 0) + (float) $p['amount'];
            }
        }
        $money = fn ($v) => '₹' . Money::group(round((float) $v, 2));
        $count = fn (string ...$types) => (int) collect($types)->sum(fn ($t) => (int) ($used[$t]->n ?? 0));
        $worth = fn (string ...$types) => (float) collect($types)->sum(fn ($t) => (float) ($used[$t]->amount ?? 0));
        $today = $sales->filter(fn (ExpoSale $s) => $s->created_at?->isToday());
        $taxable = (float) $lines->sum('taxable');
        $gst = (float) $lines->sum('gst');

        $tiles = [
            'Bills' => $sales->count() . ($undone ? ' (+' . $undone . ' undone)' : ''),
            'Joint bills' => (string) $sales->filter->joint()->count(),
            'Today' => $today->count() . ' · ' . $money($today->sum('total')),
            'Buyers' => (string) $sales->pluck('member_id')->unique()->count(),
            'Branches served' => (string) $sales->pluck('branch_id')->unique()->count(),
            'QRs handled' => $count(Item::BILL_QR, Item::SETTLEMENT_QR) . ' · ' . $money($worth(Item::BILL_QR, Item::SETTLEMENT_QR)),
            'QRs waiting in carts' => ['value' => (string) $waiting, 'color' => $waiting ? '#b45309' : ''],
            'Invoices (coins) taken in' => $count(Item::BILL) . ' · ' . $money($worth(Item::BILL)),
            'Wallets / Spot Booker used' => $money($worth(Item::CASH_WALLET, Item::DIGI_WALLET, Item::SPOT_BOOKER)),
            'Gold sold' => ExpoService::grams((float) ($lines['gold']->grams ?? 0)) . ' g',
            'Silver sold' => ExpoService::grams((float) ($lines['silver']->grams ?? 0)) . ' g',
            'Taxable value' => $money($taxable),
            'GST' => $money($gst),
            'Total billed' => ['value' => $money($sales->sum('total')), 'color' => '#ab222f'],
            'Paid by QR / invoice / wallet' => $money($sales->sum('credit_used')),
            'Collected at the counter' => ['value' => $money($sales->sum('collected')), 'color' => '#16a34a'],
        ];
        foreach (ExpoSale::MODES as $mode => $label) {
            if (($paid[$mode] ?? 0) > 0) {
                $tiles['— ' . $label] = $money($paid[$mode]);
            }
        }
        $tiles['Returned to cash wallets'] = $money($sales->sum('cash_returned'));

        return $tiles;
    }

    public function receipt(ExpoSale $sale)
    {
        $sale->loadMissing('lines', 'invoice', 'member', 'branch', 'expo', 'createdBy');

        return Pdf::setOptions(['isFontSubsettingEnabled' => true, 'defaultFont' => 'DejaVu Sans'])->loadView('pdf.expo-sale', ['sale' => $sale])
            ->setPaper('a5')->stream($sale->sale_no . '.pdf');
    }
}
