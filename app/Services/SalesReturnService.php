<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Support\CustomizeOrderPricing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer sales returns (board 2026-08-26). A distributor takes back a customer's
 * coins / metal — typically the accumulated RD 100 mg gold coins — values them at the
 * live metal rate, and (when raised from the Customize Order Form) applies that value
 * as `coin_credit` on the order. The coins are collected at the agreed date & time
 * (→ branch stock), then relayed to the supplier when the order is approved (→ out
 * of the branch's inventory).
 */
class SalesReturnService
{
    /**
     * @param array $data keys: branch_id, member_id?, catalog_product_id?, material?,
     *                    quantity (pieces), collect_on?, notes?, created_by?
     */
    public function create(array $data): SalesReturn
    {
        $branchId = (int) $data['branch_id'];
        $cp = ! empty($data['catalog_product_id']) ? CatalogProduct::find($data['catalog_product_id']) : CustomizeOrderPricing::coinProduct();
        abort_if(! $cp, 422, 'No coin product is configured — set the Gold Saving coin catalog item under Commission Setup → Customize Order pricing.');

        $qty = (float) ($data['quantity'] ?? 0);
        abort_if($qty <= 0, 422, 'Enter how many coins / pieces the customer is returning.');

        $material = in_array($cp->material, ['gold', 'silver'], true) ? $cp->material : ($data['material'] ?? 'gold');
        $grams = round($cp->gramsFromPieces($qty), 4);
        abort_if($grams <= 0, 422, 'The selected item has no per-piece weight — pick a coin / bar product.');

        $rate = LiveRate::latestFor('IN') ?? LiveRate::query()->latest('id')->first();
        $perGram = CustomizeOrderPricing::liveRate($material, $rate);
        abort_if($perGram <= 0, 422, 'No live ' . $material . ' rate configured — set it before valuing returned coins.');

        // A return typed by hand names its bill (board 2026-11-27); the one the Customize Order
        // Form raises for a customer's Gold Saving coins carries none.
        $billNo = filled($data['bill_no'] ?? null) ? trim((string) $data['bill_no']) : null;
        if ($billNo !== null || ! empty($data['require_bill'])) {
            $check = $this->checkBill($billNo, ! empty($data['member_id']) ? (int) $data['member_id'] : null, $branchId);
            abort_unless($check['ok'], 422, $check['message']);
        }

        // A return against a bill takes back only what that bill sold (never the cash stock),
        // and a gold coin carries the PCR amount — "Potential cost-reduction amount", once called the
        // convenience charge (board 2026-11-27, renamed 2026-12-02).
        $coinValue = CustomizeOrderPricing::metalValue($material, $grams, $rate);
        $charge = 0.0;
        if ($billNo !== null) {
            $item = $this->billItems($billNo, ! empty($data['member_id']) ? (int) $data['member_id'] : null, $branchId)[$cp->id] ?? null;
            abort_if(! $item, 422, 'This item is not on bill ' . $billNo . ' — pick one of the billed items.');
            abort_if($qty > $item['left'] + 0.0001, 422, 'Bill ' . $billNo . ' has ' . self::num($item['left']) . ' piece(s) of this item left to return ('
                . self::num($item['billed']) . ' billed, ' . self::num($item['returned']) . ' already returned).');
            $charge = self::convenienceCharge($material, $grams);
        }

        // Board 2026-12-02: a return typed at the branch is SAVED only with the distributor's
        // knowledge — the code sent to their app inbox is checked here, before anything is
        // written. Nothing waits in the table for a code.
        $needsCode = ! empty($data['require_otp']) && ! empty($data['member_id']);
        if ($needsCode) {
            $this->checkCode($branchId, (int) $data['member_id'], (string) $billNo, (int) $cp->id, $qty, (string) ($data['otp_code'] ?? ''));
        }

        return SalesReturn::create([
            'convenience_charge' => $charge,
            'total_value' => round($coinValue + $charge, 2),
            'return_no' => $this->nextReturnNo(),
            'branch_id' => $branchId,
            'bill_no' => $billNo,
            'member_id' => $data['member_id'] ?? null,
            'catalog_product_id' => $cp->id,
            'material' => $material,
            'quantity' => $qty,
            'grams' => $grams,
            'rate' => round($perGram, 2),
            'credit_value' => $coinValue,
            'collect_on' => ! empty($data['collect_on']) ? Carbon::parse($data['collect_on']) : null,
            'status' => SalesReturn::STATUS_PENDING,
            'otp_verified_at' => $needsCode || ! empty($data['otp_verified']) ? Carbon::now() : null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $data['created_by'] ?? auth()->id(),
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // A bill return of SEVERAL items at once (board 2026-12-06): the bill's items are listed, the
    // counter types how many pieces of each come back (100 mg × 2 and 1 g × 3 …), each is valued
    // with its PCR amount, and one code from the distributor covers the lot. One row per item.
    // ------------------------------------------------------------------------------------------

    /** The lines that carry pieces, one per item, in a fixed order: [{catalog_product_id, quantity}]. */
    public static function billLines(?array $lines): array
    {
        $sum = [];
        foreach ($lines ?? [] as $l) {
            $id = (int) ($l['catalog_product_id'] ?? 0);
            $qty = (float) ($l['quantity'] ?? 0);
            if ($id > 0 && $qty > 0) {
                $sum[$id] = ($sum[$id] ?? 0) + $qty;
            }
        }
        ksort($sum);

        return array_map(fn ($id, $qty) => ['catalog_product_id' => $id, 'quantity' => $qty], array_keys($sum), array_values($sum));
    }

    protected static function billSubject(?string $billNo, array $lines): string
    {
        return trim((string) $billNo) . '|' . implode(',', array_map(fn ($l) => $l['catalog_product_id'] . '|' . self::num($l['quantity']), $lines));
    }

    /** The form rows of a bill: every item it sold that still has pieces to return, nothing typed yet. */
    public function billRows(?string $billNo, ?int $memberId, ?int $branchId): array
    {
        $rows = [];
        foreach ($this->billItems($billNo, $memberId, $branchId) as $id => $item) {
            if ($item['left'] > 0) {
                $rows[] = ['catalog_product_id' => $id, 'left' => self::num($item['left']), 'quantity' => null];
            }
        }

        return $rows;
    }

    /** What the pieces typed come to — each line and the total, PCR amount included. */
    public function quoteBill(?array $lines): array
    {
        $out = ['lines' => [], 'pieces' => 0.0, 'grams' => 0.0, 'value' => 0.0, 'charge' => 0.0, 'total' => 0.0];
        foreach (self::billLines($lines) as $l) {
            $q = $this->quote($l['catalog_product_id'], $l['quantity'], true);
            $cp = CatalogProduct::find($l['catalog_product_id']);
            $out['lines'][] = $q + ['catalog_product_id' => $l['catalog_product_id'], 'quantity' => $l['quantity'],
                'name' => ($cp?->code ?? '') . ' — ' . \App\Support\Translatable::pick($cp?->name)];
            $out['pieces'] += $l['quantity'];
            $out['grams'] = round($out['grams'] + $q['grams'], 4);
            foreach (['value', 'charge', 'total'] as $k) {
                $out[$k] = round($out[$k] + $q[$k], 2);
            }
        }

        return $out;
    }

    /** Every line must be on the bill and within what is left to return. */
    protected function assertBillLines(?string $billNo, int $memberId, int $branchId, array $lines): void
    {
        abort_if(blank($billNo), 422, 'Pick the bill first.');
        abort_if($lines === [], 422, 'Enter how many pieces are returned against at least one item.');
        $items = $this->billItems($billNo, $memberId, $branchId);
        foreach ($lines as $l) {
            $item = $items[$l['catalog_product_id']] ?? null;
            abort_if(! $item, 422, 'An item is not on bill ' . $billNo . ' — pick the bill again.');
            abort_if($l['quantity'] > $item['left'] + 0.0001, 422, 'Bill ' . $billNo . ' has ' . self::num($item['left'])
                . ' piece(s) left to return of ' . strtok($item['label'], '(') . '— ' . self::num($l['quantity']) . ' entered.');
        }
    }

    public function sendBillCode(int $branchId, int $memberId, ?string $billNo, ?array $lines): void
    {
        $member = \App\Models\Member::find($memberId);
        abort_unless($member, 422, 'Pick the distributor first.');
        $lines = self::billLines($lines);
        $this->assertBillLines($billNo, $memberId, $branchId, $lines);
        $quote = $this->quoteBill($lines);

        $code = (string) random_int(100000, 999999);
        \Illuminate\Support\Facades\Cache::put(self::codeKey($branchId, $memberId), [
            'hash' => \Illuminate\Support\Facades\Hash::make($code), 'for' => self::billSubject($billNo, $lines), 'attempts' => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        \App\Services\Push\Notifier::to(
            $member,
            'system',
            'Sales return code',
            (Branch::find($branchId)?->name ?? 'Your branch') . ' is taking back on bill ' . $billNo . ': '
                . implode(', ', array_map(fn ($l) => self::num($l['quantity']) . ' × ' . $l['name'], $quote['lines']))
                . ' (₹' . \App\Support\Money::group($quote['total']) . '). Give the code ' . $code
                . ' at the counter only if you are returning them. Valid for ' . self::CODE_TTL_MINUTES . ' minutes.',
            route: '/inbox',
            data: ['sensitive' => true],
        );
    }

    /**
     * @param  array  $data  branch_id, member_id, bill_no, lines[{catalog_product_id, quantity}], otp_code, collect_on?, notes?, created_by?
     * @return array<int, SalesReturn>  one return per item
     */
    public function createForBill(array $data): array
    {
        $branchId = (int) $data['branch_id'];
        $memberId = (int) ($data['member_id'] ?? 0);
        $billNo = filled($data['bill_no'] ?? null) ? trim((string) $data['bill_no']) : null;
        abort_unless($memberId, 422, 'Pick the distributor first.');
        $lines = self::billLines($data['lines'] ?? []);
        // everything is checked before the code is spent — one code, one return
        $this->assertBillLines($billNo, $memberId, $branchId, $lines);
        $this->checkCodeFor($branchId, $memberId, self::billSubject($billNo, $lines), (string) ($data['otp_code'] ?? ''));

        return DB::transaction(fn () => array_map(fn ($l) => $this->create([
            'branch_id' => $branchId, 'member_id' => $memberId, 'bill_no' => $billNo, 'require_bill' => true, 'otp_verified' => true,
            'catalog_product_id' => $l['catalog_product_id'], 'quantity' => $l['quantity'],
            'collect_on' => $data['collect_on'] ?? null, 'notes' => $data['notes'] ?? null,
            'created_by' => $data['created_by'] ?? auth()->id(),
        ]), $lines));
    }

    public const CODE_TTL_MINUTES = 10;

    public const CODE_MAX_ATTEMPTS = 5;

    protected static function codeKey(int $branchId, int $memberId): string
    {
        return 'sales-return-code:' . $branchId . ':' . $memberId;
    }

    /**
     * Send the confirmation code to the distributor's app inbox, from the create form. The code
     * belongs to exactly this return — branch, distributor, bill, item and pieces.
     */
    public function sendCode(int $branchId, int $memberId, ?string $billNo, ?int $catalogProductId, float $qty): void
    {
        $member = \App\Models\Member::find($memberId);
        abort_unless($member, 422, 'Pick the distributor first.');
        abort_if(blank($billNo) || ! $catalogProductId || $qty <= 0, 422, 'Pick the bill, the item and the number of pieces first.');
        $item = $this->billItems($billNo, $memberId, $branchId)[$catalogProductId] ?? null;
        abort_if(! $item, 422, 'This item is not on bill ' . $billNo . '.');
        abort_if($qty > $item['left'] + 0.0001, 422, 'Only ' . self::num($item['left']) . ' piece(s) of this item are left to return on this bill.');

        $code = (string) random_int(100000, 999999);
        \Illuminate\Support\Facades\Cache::put(self::codeKey($branchId, $memberId), [
            'hash' => \Illuminate\Support\Facades\Hash::make($code),
            'for' => self::codeSubject($billNo, $catalogProductId, $qty),
            'attempts' => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        \App\Services\Push\Notifier::to(
            $member,
            'system',
            'Sales return code',
            (Branch::find($branchId)?->name ?? 'Your branch') . ' is taking back ' . self::num($qty) . ' piece(s) on bill ' . $billNo
                . '. Give the code ' . $code . ' at the counter only if you are returning them. Valid for '
                . self::CODE_TTL_MINUTES . ' minutes.',
            route: '/inbox',
            data: ['sensitive' => true],
        );
    }

    protected static function codeSubject(?string $billNo, ?int $catalogProductId, float $qty): string
    {
        return trim((string) $billNo) . '|' . (int) $catalogProductId . '|' . self::num($qty);
    }

    /** The code typed on the create form. Passes silently, or stops the save with the reason. */
    public function checkCode(int $branchId, int $memberId, string $billNo, int $catalogProductId, float $qty, string $code): void
    {
        $this->checkCodeFor($branchId, $memberId, self::codeSubject($billNo, $catalogProductId, $qty), $code);
    }

    /** One code, one subject: the code is good only for exactly what it was sent for. */
    protected function checkCodeFor(int $branchId, int $memberId, string $subject, string $code): void
    {
        $key = self::codeKey($branchId, $memberId);
        $sent = \Illuminate\Support\Facades\Cache::get($key);
        abort_if(blank($code), 422, 'Enter the code sent to the distributor\'s app inbox.');
        abort_unless(is_array($sent), 422, 'No code is waiting for this distributor — send the code first (it is valid for ' . self::CODE_TTL_MINUTES . ' minutes).');
        abort_if(($sent['attempts'] ?? 0) >= self::CODE_MAX_ATTEMPTS, 422, 'Too many wrong tries — send a new code.');
        abort_unless($sent['for'] === $subject, 422,
            'The bill, item or pieces changed after the code was sent — send a new code.');

        if (! \Illuminate\Support\Facades\Hash::check(trim($code), $sent['hash'])) {
            $sent['attempts'] = ($sent['attempts'] ?? 0) + 1;
            \Illuminate\Support\Facades\Cache::put($key, $sent, now()->addMinutes(self::CODE_TTL_MINUTES));
            abort(422, 'Wrong code.');
        }
        \Illuminate\Support\Facades\Cache::forget($key);   // one code, one return
    }

    // ------------------------------------------------------------------------------------------
    // Pending QR taken back for cash stock (board 2026-12-05)
    //
    // Production is behind and the coins (100 mg, 1 g …) are short. A distributor's PENDING QR —
    // of a bill or of a settlement — is offered under "Branch bill number". Picking it works like
    // Redeem QR: the coins the QR would buy are added, whether or not the branch holds them, and
    // a redemption invoice is raised and at once CANCELLED (every transaction must be on record).
    // The QR is used up; the invoice value LESS making, wastage and GST goes to the branch's cash
    // stock (bill 12,850 − 1,580 − 780 = 10,490). Priced at the frozen rate: the bill date for a
    // bill QR, the settlement's closing date for a settlement QR. Needs the distributor's code.
    // No PCR amount — that belongs to a return on a bill number only.
    // ------------------------------------------------------------------------------------------

    /** "Branch bill number" value of a pending QR: QR:{redeemable_qrs.id}. */
    public const QR_PREFIX = 'QR:';

    public const QR_MOVEMENT_REF = 'qr_cash_return';

    /**
     * Gold coins of the auto cart of a QR take-back (board 2026-12-07, second ruling): the MAIN
     * coins are 1 g … 8 g, biggest first — their making / wastage is the low one. The coins below
     * 1 g (500 / 300 / 100 mg, dearer making / wastage) only finish the cart, when that costs less
     * than one more main coin. Never a bar.
     */
    public const QR_GOLD_MAIN_MIN_G = 1.0;

    public const QR_GOLD_MAX_G = 8.0;

    /** The QR id behind a "Branch bill number" value — null when the value is an ordinary bill number. */
    public static function qrIdFromBill($billNo): ?int
    {
        $billNo = trim((string) $billNo);
        $id = str_starts_with($billNo, self::QR_PREFIX) ? substr($billNo, strlen(self::QR_PREFIX)) : '';

        return $id !== '' && ctype_digit($id) ? (int) $id : null;
    }

    /**
     * The distributor's pending QRs this branch may take back — the ones Redeem QR itself would
     * accept here (a settlement QR at its own branch or Head Office only). A QR of a gold / silver
     * purchase bill is left out: its coins are on the bill, the return goes on the bill number.
     *
     * @return array<string, string> "QR:{id}" => label
     */
    public function pendingQrOptions(?int $memberId, ?int $branchId): array
    {
        if (! $memberId) {
            return [];
        }
        $redeem = app(\App\Services\Redeem\RedemptionService::class);
        $out = [];
        foreach (\App\Models\RedeemableQr::where('member_id', $memberId)->where('status', 'pending')->where('cash_worth', '>', 0)
            ->orderByDesc('id')->limit(200)->get() as $qr) {
            if ($redeem->awaitingSalesReturn($qr) !== null) {
                continue;   // already here, awaiting Head Office approval (board 2026-12-09)
            }
            try {
                if ($redeem->lookup($qr->qr_code, $branchId, true)['mode'] !== 'B') {
                    continue;
                }
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                continue;   // not redeemable at this branch (or redeemed before)
            }
            $kind = match (true) {
                $qr->kind === 'settlement' => 'Settlement QR',
                $qr->kind === 'renewal' => 'Gold Saving QR',
                $qr->source === \App\Models\RedeemableQr::SOURCE_LEGACY => 'Pending QR (old system)',
                default => 'Bill QR',
            };
            $date = $qr->kind === 'settlement' ? $qr->created_at : ($qr->priced_on ?: $qr->created_at);
            $out[self::QR_PREFIX . $qr->id] = 'QR ' . $qr->qr_code . ' — ' . $kind
                . (filled($qr->invoice_no) ? ' — bill ' . $qr->invoice_no : '')
                . ($date ? ' — ' . Carbon::parse($date)->format('d M Y') : '')
                . ' — ₹' . \App\Support\Money::group((float) $qr->cash_worth);
        }

        return $out;
    }

    /** The coins a QR may be taken back for: every active gold / silver coin of the catalogue, in stock or not. */
    public function qrCoinOptions(): array
    {
        return CatalogProduct::where('is_active', true)->whereIn('material', \App\Services\Redeem\RedemptionService::REDEEMABLE_MATERIALS)
            ->where('default_weight', '>', 0)->orderBy('material')->orderBy('default_weight')->get()
            ->reject(fn (CatalogProduct $cp) => (bool) $cp->is_custom_order)
            ->mapWithKeys(fn (CatalogProduct $cp) => [$cp->id => $cp->code . ' — ' . \App\Support\Translatable::pick($cp->name)
                . ' (' . strtoupper((string) $cp->material) . ' · ' . self::num((float) $cp->default_weight) . ' g/pc)'])->all();
    }

    /**
     * Auto cart (user 2026-12-05): the coins that cover a QR's worth, the biggest coins of the QR's
     * metal first. Gold (board 2026-12-16): what is left is finished with the coins that cost the
     * least making + wastage + GST — 500 / 300 / 100 mg, or ONE MORE main coin when that is cheaper
     * (₹25,000 at ₹12,025/g is 2 × 1 g, not 1 × 1 g + 7 × 100 mg). The part over the worth costs the
     * customer nothing: credit = worth − making − wastage − GST.
     *
     * @return array<int, array{catalog_product_id: int, quantity: int}>
     */
    public function autoCart(?int $qrId, ?int $branchId): array
    {
        $qr = $qrId ? \App\Models\RedeemableQr::find($qrId) : null;
        if (! $qr) {
            return [];
        }
        $branch = $branchId ? Branch::find($branchId) : null;
        $redeem = app(\App\Services\Redeem\RedemptionService::class);
        $rate = $redeem->rateForCashReturn($qr, $branch?->country ?: 'IN');
        $metal = $qr->qr_mode === 'silver' ? 'silver' : 'gold';
        try {
            $fx = $branch?->fxRateToBase() ?? 1.0;
        } catch (\RuntimeException) {
            $fx = 1.0;
        }
        $left = round((float) $qr->cash_worth / ($fx ?: 1.0), 2);

        // one piece of every coin of that metal, at the price the invoice will carry (charges + tax)
        $coins = [];
        foreach (CatalogProduct::whereIn('id', array_keys($this->qrCoinOptions()))->where('material', $metal)->get() as $cp) {
            // gold: never a bar (above the 8 g coin)
            if ($metal === 'gold' && (float) $cp->default_weight > self::QR_GOLD_MAX_G + 0.0001) {
                continue;
            }
            try {
                $line = $redeem->priceLine($cp, (float) $cp->default_weight, 1, $rate);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                continue;   // no making / wastage set for it — cannot be billed
            }
            $price = $branch ? round((float) $line['taxable'] + (float) $branch->taxOn((float) $line['taxable'], (float) $line['gst'])['total'], 2) : (float) $line['line_total'];
            if ($price > 0) {
                $coins[] = ['id' => (int) $cp->id, 'price' => $price, 'cost' => round($price - (float) $line['amount'], 2), 'grams' => (float) $cp->default_weight];
            }
        }
        if ($coins === [] || $left <= 0) {
            return [];
        }
        usort($coins, fn ($a, $b) => $b['price'] <=> $a['price']);
        // gold: the coins below 1 g only finish the cart; silver has no such split
        $small = $metal === 'gold'
            ? array_values(array_filter($coins, fn ($c) => $c['grams'] < self::QR_GOLD_MAIN_MIN_G - 0.0001)) : [];
        $main = $small === [] ? $coins : array_values(array_filter($coins, fn ($c) => $c['grams'] >= self::QR_GOLD_MAIN_MIN_G - 0.0001));
        if ($main === []) {          // no 1 g … 8 g coin can be billed: the small coins are all there is
            [$main, $small] = [$small, []];
        }
        $smallest = $small !== [] ? end($small) : array_pop($main);
        $rows = [];
        foreach ($main as $coin) {
            $n = (int) floor(($left + 0.005) / $coin['price']);
            if ($n > 0) {
                $rows[$coin['id']] = $n;
                $left = round($left - $n * $coin['price'], 2);
            }
        }
        if ($left > 0.01 && $small !== []) {
            // what is left is less than the smallest main coin: small coins, or one more of that coin
            $finish = $main !== [] ? [end($main), ...$small] : $small;
            foreach (self::cheapestCover($finish, $left - 0.01) as $id => $n) {
                $rows[$id] = ($rows[$id] ?? 0) + $n;
            }
        } elseif ($left > 0.01) {
            $rows[$smallest['id']] = ($rows[$smallest['id']] ?? 0) + (int) ceil(($left - 0.01) / $smallest['price']);
        }
        $out = fn () => collect($rows)->map(fn ($n, $id) => ['catalog_product_id' => $id, 'quantity' => $n])->values()->all();
        // per-line rounding can leave the invoice a few paise short of the worth: one more small coin
        for ($i = 0; $i < 3 && ! $this->quoteQr($qr->id, $branchId, $out())['ok']; $i++) {
            $rows[$smallest['id']] = ($rows[$smallest['id']] ?? 0) + 1;
        }

        return $out();
    }

    /**
     * The pieces of these coins that come to at least `$amount` with the least making + wastage +
     * GST (`cost`) — on a tie the least over the amount, then the fewer pieces. A handful
     * of small coins and an amount below one main coin, so every combination is simply tried.
     *
     * @param  array<int, array{id: int, price: float, cost: float}>  $coins
     * @return array<int, int>  coin id => pieces
     */
    protected static function cheapestCover(array $coins, float $amount): array
    {
        $best = null;
        $try = function (int $i, float $total, float $cost, int $pieces, array $picked) use (&$try, &$best, $coins, $amount) {
            if ($total >= $amount) {
                $rank = [round($cost, 2), round($total, 2), $pieces];
                if ($best === null || $rank < $best['rank']) {
                    $best = ['rank' => $rank, 'picked' => $picked];
                }

                return;
            }
            if ($i >= count($coins)) {
                return;
            }
            $max = (int) ceil(($amount - $total) / $coins[$i]['price']);
            for ($n = $max; $n >= 0; $n--) {
                $try($i + 1, round($total + $n * $coins[$i]['price'], 2), $cost + $n * $coins[$i]['cost'], $pieces + $n, $n > 0 ? $picked + [$coins[$i]['id'] => $n] : $picked);
            }
        };
        $try(0, 0.0, 0.0, 0, []);

        return $best['picked'] ?? [];
    }

    /** Form rows → [{catalog_product_id, unit_weight, quantity}], one row per coin, whole pieces. */
    protected static function qrLines(array $rows): array
    {
        $pieces = [];
        foreach ($rows as $row) {
            $id = (int) ($row['catalog_product_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            if ($id > 0 && $qty > 0) {
                $pieces[$id] = ($pieces[$id] ?? 0) + $qty;
            }
        }
        ksort($pieces);
        $weights = CatalogProduct::whereIn('id', array_keys($pieces))->pluck('default_weight', 'id');

        return collect($pieces)->map(fn ($qty, $id) => ['catalog_product_id' => $id, 'unit_weight' => (float) ($weights[$id] ?? 0), 'quantity' => $qty])->values()->all();
    }

    protected static function qrSubject(int $qrId, array $lines): string
    {
        return self::QR_PREFIX . $qrId . '|' . collect($lines)->map(fn ($l) => $l['catalog_product_id'] . 'x' . $l['quantity'])->implode(',');
    }

    /**
     * What taking a QR back for these coins comes to, without saving anything.
     *
     * `credit` = metal value − what the bill is over the QR worth: coins do not divide a QR evenly,
     * and the part above its worth is nobody's money (at Redeem QR that part is collected from the
     * customer and deducted from the cash stock).
     *
     * @return array{ok: bool, message: ?string, lines: array, pieces: float, grams: float, metal: float, charges: float, gst: float, grand: float, worth: float, excess: float, credit: float, gold_rate: float, silver_rate: float, date: ?string}
     */
    public function quoteQr(?int $qrId, ?int $branchId, array $rows): array
    {
        $out = ['ok' => false, 'message' => null, 'lines' => [], 'pieces' => 0.0, 'grams' => 0.0, 'metal' => 0.0, 'charges' => 0.0, 'gst' => 0.0,
            'grand' => 0.0, 'worth' => 0.0, 'excess' => 0.0, 'credit' => 0.0, 'gold_rate' => 0.0, 'silver_rate' => 0.0, 'date' => null, 'frozen' => true];
        $qr = $qrId ? \App\Models\RedeemableQr::find($qrId) : null;
        if (! $qr) {
            return ['message' => 'Pick the QR first.'] + $out;
        }
        $branch = $branchId ? Branch::find($branchId) : null;
        $redeem = app(\App\Services\Redeem\RedemptionService::class);
        $rate = $redeem->rateForCashReturn($qr, $branch?->country ?: 'IN');
        try {
            $fx = $branch?->fxRateToBase() ?? 1.0;
        } catch (\RuntimeException) {
            $fx = 1.0;
        }
        $out['worth'] = round((float) $qr->cash_worth / ($fx ?: 1.0), 2);
        $out['gold_rate'] = (float) ($rate->gold ?? 0);
        $out['silver_rate'] = (float) ($rate->silver ?? 0);
        $billed = $redeem->billedRates($qr, $rate);
        $out['date'] = $redeem->cashReturnDay($qr)?->toDateString() ?? $billed['date'];
        // no price of its own day on record (a QR with no bill) → today's live price is what it gets
        $out['frozen'] = $billed['gold'] > 0 || $billed['silver'] > 0;

        $taxable = 0.0;
        $gst = 0.0;
        foreach (self::qrLines($rows) as $row) {
            $cp = CatalogProduct::find($row['catalog_product_id']);
            if (! $cp) {
                continue;
            }
            try {
                $line = $redeem->priceLine($cp, $row['unit_weight'], (float) $row['quantity'], $rate);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                return ['message' => $e->getMessage()] + $out;
            }
            $out['lines'][] = $line;
            $out['pieces'] += (float) $row['quantity'];
            $out['grams'] += (float) $row['quantity'] * (float) $row['unit_weight'];
            $out['metal'] += (float) $line['amount'];
            $out['charges'] += (float) $line['making'] + (float) $line['wastage'];
            $taxable += (float) $line['taxable'];
            $gst += (float) $line['gst'];
        }
        if ($out['lines'] === []) {
            return ['message' => 'Add the coins this QR is taken back for.'] + $out;
        }
        $out['gst'] = round($branch ? (float) $branch->taxOn(round($taxable, 2), round($gst, 2))['total'] : $gst, 2);
        $out['grand'] = round($taxable + $out['gst'], 2);
        $out['metal'] = round($out['metal'], 2);
        $out['charges'] = round($out['charges'], 2);
        $out['grams'] = round($out['grams'], 4);
        $out['excess'] = max(0.0, round($out['grand'] - $out['worth'], 2));
        $out['credit'] = max(0.0, round($out['metal'] - $out['excess'], 2));
        if ($out['grand'] + 0.01 < $out['worth']) {
            return ['message' => 'The coins come to ₹' . \App\Support\Money::group($out['grand']) . ' — below the QR worth of ₹'
                . \App\Support\Money::group($out['worth']) . '. Add more.'] + $out;
        }

        return ['ok' => true] + $out;
    }

    /** Send the distributor's code for a QR taken back — good for exactly this QR and these coins. */
    public function sendQrCode(int $branchId, int $memberId, ?int $qrId, array $rows): void
    {
        $member = \App\Models\Member::find($memberId);
        abort_unless($member, 422, 'Pick the distributor first.');
        $qr = $qrId ? \App\Models\RedeemableQr::find($qrId) : null;
        abort_unless($qr && (int) $qr->member_id === $memberId && $qr->status === 'pending', 422, 'Pick one of the distributor\'s pending QRs first.');
        $quote = $this->quoteQr($qrId, $branchId, $rows);
        abort_unless($quote['ok'], 422, (string) $quote['message']);

        $code = (string) random_int(100000, 999999);
        \Illuminate\Support\Facades\Cache::put(self::codeKey($branchId, $memberId), [
            'hash' => \Illuminate\Support\Facades\Hash::make($code),
            'for' => self::qrSubject($qrId, self::qrLines($rows)),
            'attempts' => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        \App\Services\Push\Notifier::to(
            $member,
            'system',
            'Sales return code',
            (Branch::find($branchId)?->name ?? 'Your branch') . ' is taking back your QR ' . $qr->qr_code . ' (₹'
                . \App\Support\Money::group((float) $qr->cash_worth) . ') without handing over coins. Give the code ' . $code
                . ' at the counter only if you agree. Valid for ' . self::CODE_TTL_MINUTES . ' minutes.',
            route: '/inbox',
            data: ['sensitive' => true],
        );
    }

    /**
     * Who gets the value of a QR taken back (2026-12-06):
     *  - the QR's holder RUNS this branch (a dealer's own QR)  → the branch cash stock;
     *  - anyone else's QR                                       → straight into that distributor's
     *    cash wallet. The branch then neither gains cash stock nor has to pay anybody — a dealer
     *    cannot keep the value and leave the distributor unpaid.
     */
    public static function qrGoesToCashStock(int $branchId, ?\App\Models\Member $member): bool
    {
        return $member !== null && filled($member->member_code)
            && \App\Models\User::where('branch_id', $branchId)->where('member_code', $member->member_code)->exists();
    }

    /**
     * Take a pending QR back without coins.
     *
     * Typed by HEAD OFFICE staff it is settled at once. Typed by a DEALER login it only waits —
     * "Awaiting Head Office approval": nothing is invoiced, the QR stays pending and no value moves
     * until Head Office approves (approveQr). Without that step a dealer could turn any pending QR
     * into cash stock on his own word (₹10 crore of pending QRs, 4,900 of them from the old system).
     *
     * @param  array  $data  keys: branch_id, member_id, qr_id, lines[{catalog_product_id, quantity}], otp_code, notes?, created_by?
     */
    public function createFromQr(array $data): SalesReturn
    {
        $branchId = (int) $data['branch_id'];
        $memberId = (int) ($data['member_id'] ?? 0);
        $userId = $data['created_by'] ?? auth()->id();
        $qr = \App\Models\RedeemableQr::find((int) ($data['qr_id'] ?? 0));
        abort_unless($qr && $memberId && (int) $qr->member_id === $memberId, 422, 'This QR does not belong to the distributor picked.');
        abort_unless($qr->status === 'pending', 422, 'This QR is ' . $qr->status . ' — only a pending QR can be taken back.');
        $waiting = SalesReturn::where('redeemable_qr_id', $qr->id)->where('status', SalesReturn::STATUS_QR_APPROVAL)->first();
        abort_if($waiting !== null, 422, 'This QR is already on sales return ' . $waiting?->return_no . ', awaiting Head Office approval.');

        // the cart is always the auto cart — never what a form sent (user 2026-12-05)
        $lines = self::qrLines($this->autoCart($qr->id, $branchId));
        $quote = $this->quoteQr($qr->id, $branchId, $lines);
        abort_unless($quote['ok'], 422, (string) $quote['message']);
        // everything else is checked before the code is spent — a code is good for one return
        app(\App\Services\Redeem\RedemptionService::class)->lookup($qr->qr_code, $branchId, true);
        $this->checkCodeFor($branchId, $memberId, self::qrSubject($qr->id, $lines), (string) ($data['otp_code'] ?? ''));

        $actor = $userId ? \App\Models\User::find($userId) : null;
        if (! $actor || $actor->isDistributor()) {
            $first = $quote['lines'][0] ?? null;
            $return = SalesReturn::create([
                'return_no' => $this->nextReturnNo(),
                'branch_id' => $branchId,
                'bill_no' => 'QR ' . $qr->qr_code,
                'member_id' => $memberId,
                'catalog_product_id' => count($lines) === 1 ? $lines[0]['catalog_product_id'] : null,
                'material' => $first['material'] ?? 'gold',
                'quantity' => $quote['pieces'],
                'grams' => $quote['grams'],
                'rate' => ($first['material'] ?? 'gold') === 'silver' ? $quote['silver_rate'] : $quote['gold_rate'],
                'credit_value' => $quote['credit'],
                'convenience_charge' => 0,
                'total_value' => $quote['credit'],
                'status' => SalesReturn::STATUS_QR_APPROVAL,
                'redeemable_qr_id' => $qr->id,
                'otp_verified_at' => Carbon::now(),
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);
            \App\Services\Activity\ActivityLogger::log('redemption', 'qr_cash_return_requested',
                sprintf('QR %s put on sales return %s by branch #%d — awaiting Head Office approval', $qr->qr_code, $return->return_no, $branchId),
                ['subject' => $return, 'details' => ['qr' => $qr->qr_code, 'qr_worth' => $quote['worth'], 'value' => $quote['credit']]]);

            return $return;
        }

        return $this->settleQr($qr, $branchId, $memberId, $userId, null, $data['notes'] ?? null);
    }

    /** Head Office approves a dealer's QR take-back: only now is it invoiced, the QR used and the value moved. */
    public function approveQr(SalesReturn $return, ?int $userId = null): SalesReturn
    {
        $userId ??= auth()->id();
        $actor = $userId ? \App\Models\User::find($userId) : null;
        abort_if(! $actor || $actor->isDistributor(), 403, 'Only Head Office can approve a QR taken back.');
        abort_unless($return->status === SalesReturn::STATUS_QR_APPROVAL && $return->redeemable_qr_id, 422, 'This return is not awaiting approval.');
        $qr = \App\Models\RedeemableQr::find($return->redeemable_qr_id);
        abort_unless($qr && $qr->status === 'pending', 422, 'The QR is no longer pending (' . ($qr->status ?? 'missing') . ') — reject this return.');

        return $this->settleQr($qr, (int) $return->branch_id, (int) $return->member_id, $userId, $return, $return->notes);
    }

    /** Head Office refuses it: nothing was moved, the QR stays pending and can be redeemed as usual. */
    public function rejectQr(SalesReturn $return, ?int $userId = null, ?string $reason = null): void
    {
        $userId ??= auth()->id();
        $actor = $userId ? \App\Models\User::find($userId) : null;
        abort_if(! $actor || $actor->isDistributor(), 403, 'Only Head Office can reject a QR taken back.');
        abort_unless($return->status === SalesReturn::STATUS_QR_APPROVAL, 422, 'This return is not awaiting approval.');
        $return->update(['status' => SalesReturn::STATUS_CANCELLED,
            'notes' => mb_substr(trim(($return->notes ? $return->notes . ' | ' : '') . 'Rejected by Head Office' . ($reason ? ': ' . $reason : '')), 0, 255)]);
        if (! app()->runningUnitTests()) {
            \App\Services\Push\Notifier::to($return->member, 'redeem', 'QR take-back not approved — ' . $return->return_no,
                'Head Office did not approve taking back your ' . $return->bill_no . ($reason ? ' — ' . $reason : '') . '. The QR is still yours and can be redeemed.',
                route: '/documents');
        }
    }

    /**
     * The take-back itself: redemption invoice raised and cancelled, QR used, value to the branch
     * cash stock (the dealer's own QR) or to the distributor's cash wallet (anyone else's).
     */
    protected function settleQr(\App\Models\RedeemableQr $qr, int $branchId, int $memberId, ?int $userId, ?SalesReturn $existing, ?string $notes): SalesReturn
    {
        $return = DB::transaction(function () use ($qr, $branchId, $memberId, $userId, $existing, $notes) {
            if ($existing) {
                $existing = SalesReturn::whereKey($existing->id)->lockForUpdate()->firstOrFail();
                abort_unless($existing->status === SalesReturn::STATUS_QR_APPROVAL, 422, 'This return is not awaiting approval.');
            }
            $lines = self::qrLines($this->autoCart($qr->id, $branchId));
            // 1) the redemption invoice — on record, no stock out, no margin (re-checks the QR)
            $invoice = app(\App\Services\Redeem\RedemptionService::class)->redeem([
                'qr_code' => $qr->qr_code, 'branch_id' => $branchId, 'lines' => $lines,
                'cash_return' => true, 'created_by' => $userId,
            ]);
            $metal = round((float) $invoice->lines->sum('amount'), 2);
            $charges = round((float) $invoice->lines->sum('making') + (float) $invoice->lines->sum('wastage'), 2);
            $grand = round((float) $invoice->grand_total, 2);
            $worth = round((float) $qr->cash_worth / (float) ($invoice->fx_rate ?: 1), 2);
            $excess = max(0.0, round($grand - $worth, 2));
            $credit = max(0.0, round($metal - $excess, 2));
            $returnNo = $existing?->return_no ?? $this->nextReturnNo();
            $member = \App\Models\Member::find($memberId);
            $toStock = self::qrGoesToCashStock($branchId, $member);

            // 2) … cancelled at once; the QR stays USED
            if ($day = app(\App\Services\Redeem\RedemptionService::class)->cashReturnDay($qr)) {
                $invoice->forceFill(['frozen_on' => $day->toDateString()]);   // the day the contract ended
            }
            $invoice->forceFill([
                'cancelled_by' => $userId,
                'cancel_reason' => 'Coins not available — QR taken back on sales return ' . $returnNo . '; value added to '
                    . ($toStock ? 'the branch cash stock' : 'the distributor\'s cash wallet'),
            ])->save();
            $invoice->delete();

            // 3) the value, less making, wastage and GST
            if ($toStock) {
                $moved = CashStockService::adjust($branchId, $credit, self::QR_MOVEMENT_REF, $invoice->id,
                    'QR ' . $qr->qr_code . ' taken back (' . $returnNo . ', invoice ' . $invoice->invoice_no . ' cancelled) — value less making, wastage and GST',
                    $userId);
                abort_if($credit > 0 && ! $moved, 422, 'No cash stock item is set up in the catalogue — the value cannot be added to the cash stock.');
            } elseif ($credit > 0) {
                \App\Models\MemberWallet::firstOrCreate(['member_id' => $memberId])->increment('cash_balance', $credit);
            }

            $first = $invoice->lines->first();
            $fields = [
                'return_no' => $returnNo,
                'branch_id' => $branchId,
                'bill_no' => $invoice->invoice_no,
                'member_id' => $memberId,
                'catalog_product_id' => $invoice->lines->count() === 1 ? $first?->catalog_product_id : null,
                'material' => $first?->material ?: 'gold',
                'quantity' => (float) $invoice->lines->sum('quantity'),
                'grams' => round((float) $invoice->lines->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_weight), 4),
                'rate' => (float) ($first?->material === 'silver' ? $invoice->frozen_silver_rate : $invoice->frozen_gold_rate),
                'credit_value' => $credit,
                'convenience_charge' => 0,
                'total_value' => $credit,
                'status' => SalesReturn::STATUS_CASH_STOCK,
                'redeemable_qr_id' => $qr->id,
                'redemption_invoice_id' => $invoice->id,
                'cash_stock_credit' => $toStock ? $credit : null,
                'disbursed_amount' => $toStock ? null : $credit,
                'disbursed_at' => $toStock ? null : Carbon::now(),
                'disbursed_by' => $toStock ? null : $userId,
                'notes' => $notes,
            ];
            if ($existing) {
                $existing->update($fields);
                $return = $existing;
            } else {
                $return = SalesReturn::create($fields + ['otp_verified_at' => Carbon::now(), 'created_by' => $userId]);
            }

            \App\Services\Activity\ActivityLogger::log('redemption', 'qr_cash_return',
                sprintf('QR %s taken back on sales return %s — invoice %s raised and cancelled; ₹%s added to %s',
                    $qr->qr_code, $returnNo, $invoice->invoice_no, \App\Support\Money::group($credit),
                    $toStock ? 'the cash stock of branch #' . $branchId : 'the cash wallet of ' . ($member?->member_code ?? 'the distributor')),
                ['subject' => $return, 'details' => ['qr' => $qr->qr_code, 'invoice' => $invoice->invoice_no, 'grand_total' => $grand,
                    'metal' => $metal, 'making_wastage' => $charges, 'tax' => (float) $invoice->tax_total, 'qr_worth' => $worth,
                    'over_worth' => $excess, 'value' => $credit, 'to' => $toStock ? 'cash_stock' : 'wallet', 'approved' => (bool) $existing]]);

            return $return;
        });

        if (! app()->runningUnitTests()) {
            \App\Services\Push\Notifier::to(
                $return->member,
                'redeem',
                'QR taken back — ' . $return->return_no,
                'Your QR ' . $qr->qr_code . ' was taken back at ' . ($return->branch?->name ?? 'the branch')
                    . ' without coins (invoice ' . $return->bill_no . ', cancelled). The QR is now used.'
                    . ($return->disbursed_at ? ' ₹' . \App\Support\Money::group((float) $return->disbursed_amount) . ' was added to your cash wallet.' : ''),
                route: '/documents',
            );
        }

        return $return;
    }

    /**
     * What the distributor is still to be paid on this return — 0 when nothing, or already paid.
     * A bill return: its value, before or after the coins are collected (user 2026-12-17). A QR
     * taken back for cash stock (user 2026-12-05): the value that went to the branch cash stock.
     */
    public static function payable(SalesReturn $return): float
    {
        if ($return->disbursed_at !== null || $return->member_id === null) {
            return 0.0;
        }
        if ($return->redeemable_qr_id !== null) {
            // a dealer's OWN QR went to his cash stock and that is all he gets — never the wallet as well
            return $return->status === SalesReturn::STATUS_CASH_STOCK
                && ! self::qrGoesToCashStock((int) $return->branch_id, $return->member)
                ? round((float) $return->cash_stock_credit, 2) : 0.0;
        }

        if (self::paidAhead($return)) {
            return round((float) ($return->total_value ?? $return->credit_value), 2);
        }
        if ($return->settled_at === null) {
            return 0.0;
        }

        // Head Office does not credit itself on the collection: its own returns carry no settled amount
        return round((float) ((int) $return->branch_id === self::HQ_BRANCH_ID
            ? ($return->total_value ?? $return->credit_value) : $return->settled_amount), 2);
    }

    /**
     * A return on a bill whose coins are still to be collected: Head Office may pay the distributor
     * now and collect the coins later (user 2026-12-17).
     */
    public static function paidAhead(SalesReturn $return): bool
    {
        return $return->status === SalesReturn::STATUS_PENDING && self::settlesWithHq($return);
    }

    /** Not yet paid to the distributor. */
    public static function awaitsDisbursal(SalesReturn $return): bool
    {
        return self::payable($return) > 0;
    }

    /**
     * The branch passes the amount Head Office paid it on to the distributor (board 2026-12-02):
     * out of the branch Digi cash, into the distributor's cash wallet. Before the coins are
     * collected Head Office pays it itself; the collection then credits the branch nothing.
     */
    public function disburse(SalesReturn $return, ?int $userId = null): float
    {
        $amount = 0.0;
        DB::transaction(function () use ($return, $userId, &$amount) {
            $return = SalesReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::awaitsDisbursal($return), 422, 'Nothing to pay on this return.');
            $amount = self::payable($return);
            $ahead = self::paidAhead($return);
            abort_if($ahead && auth()->user()?->isDistributor(), 403, 'Head Office pays a return whose coins are not collected yet.');

            // Head Office does not pay itself: a return taken at Head Office goes straight to the wallet
            $branch = Branch::whereKey($return->branch_id)->lockForUpdate()->firstOrFail();
            if (! $ahead && $branch->level !== 'hq') {
                abort_if((float) $branch->digi_cash_balance + 0.005 < $amount, 422,
                    'The branch Digi cash holds ₹' . \App\Support\Money::group((float) $branch->digi_cash_balance)
                    . ' — ₹' . \App\Support\Money::group($amount) . ' is needed to pay this return.');
                $branch->decrement('digi_cash_balance', $amount);
            }

            $wallet = \App\Models\MemberWallet::firstOrCreate(['member_id' => $return->member_id]);
            $wallet->increment('cash_balance', $amount);

            $return->update(['disbursed_amount' => $amount, 'disbursed_at' => Carbon::now(), 'disbursed_by' => $userId ?? auth()->id()]);
        });

        \App\Services\Push\Notifier::to(
            $return->member,
            'wallet',
            'Sales return paid — ₹' . \App\Support\Money::group($amount),
            '₹' . \App\Support\Money::group($amount) . ' for your returned item (' . $return->return_no . ', bill ' . $return->bill_no
                . ') was added to your cash wallet. See My Incentives → Sales Return Item.',
            route: '/business/earnings',
        );

        return $amount;
    }

    /**
     * The sales returns made on a contract — on its bill or on the redemption invoice of its
     * QR — for the Settlements page.
     */
    public static function forBond(?int $bondId): \Illuminate\Support\Collection
    {
        if (! $bondId) {
            return collect();
        }
        $numbers = DB::table('bonds')->where('id', $bondId)->pluck('invoice_no')
            ->merge(DB::table('redemption_invoices')->where('bond_id', $bondId)->whereNull('deleted_at')->pluck('invoice_no'))
            ->filter()->unique();
        if ($numbers->isEmpty()) {
            return collect();
        }

        return SalesReturn::whereIn('bill_no', $numbers)->where('status', '!=', SalesReturn::STATUS_CANCELLED)
            ->with('catalogProduct')->orderBy('created_at')->get();
    }

    /**
     * Board 2026-11-27: a sales return names the bill the distributor bought on. The bill must
     * exist, be a bill of THIS branch and be billed to THIS distributor — a branch takes back
     * only what it sold, from the person it sold it to.
     *
     * @return array{ok: bool, message: string, bill?: array{no: string, kind: string, date: ?string, amount: float}}
     */
    public function checkBill(?string $billNo, ?int $memberId, ?int $branchId): array
    {
        $billNo = trim((string) $billNo);
        if ($billNo === '') {
            return ['ok' => false, 'message' => 'Enter the branch bill number.'];
        }
        if (! $memberId) {
            return ['ok' => false, 'message' => 'Pick the distributor the bill was made for.'];
        }

        // the three kinds of bill a distributor holds: the sale, its contract, the redemption
        $found = collect();
        foreach (DB::table('sales_invoices')->where('invoice_no', $billNo)->get() as $b) {
            $found->push(['kind' => 'Sales bill', 'member' => $b->customer_member_id, 'branch' => $b->branch_id, 'date' => $b->date,
                'amount' => (float) $b->grand_total, 'dead' => $b->status === 'cancelled' || $b->cancelled_at !== null]);
        }
        foreach (DB::table('bonds')->where('invoice_no', $billNo)->get() as $b) {
            $found->push(['kind' => 'Contract bill', 'member' => $b->member_id, 'branch' => $b->branch_id, 'date' => $b->bond_date,
                'amount' => (float) ($b->epin_value ?: $b->value), 'dead' => false]);
        }
        foreach (DB::table('redemption_invoices')->where('invoice_no', $billNo)->get() as $b) {
            $found->push(['kind' => 'Redemption invoice', 'member' => $b->member_id, 'branch' => $b->branch_id, 'date' => $b->invoice_date,
                'amount' => (float) $b->grand_total, 'dead' => $b->deleted_at !== null]);
        }

        if ($found->isEmpty()) {
            return ['ok' => false, 'message' => 'Bill ' . $billNo . ' was not found.'];
        }
        $live = $found->where('dead', false);
        if ($live->isEmpty()) {
            return ['ok' => false, 'message' => 'Bill ' . $billNo . ' is cancelled.'];
        }
        $ofMember = $live->filter(fn ($b) => (int) $b['member'] === (int) $memberId);
        if ($ofMember->isEmpty()) {
            return ['ok' => false, 'message' => 'Bill ' . $billNo . ' was not billed to this distributor.'];
        }
        $bill = $branchId ? $ofMember->first(fn ($b) => (int) $b['branch'] === (int) $branchId) : $ofMember->first();
        if (! $bill) {
            return ['ok' => false, 'message' => 'Bill ' . $billNo . ' is not a bill of this branch — the return is taken by the branch that billed it.'];
        }

        // Expo Mela (board 2026-12-16): a bill on a submitted application is kept for jewellery
        if (($held = \App\Models\ExpoEntryItem::holdOnBill($billNo)) !== null) {
            return ['ok' => false, 'message' => $held];
        }

        return ['ok' => true, 'message' => $bill['kind'] . ' ' . $billNo . ' — ' . Carbon::parse($bill['date'])->format('d M Y')
            . ' — ₹' . \App\Support\Money::group($bill['amount']),
            'bill' => ['no' => $billNo, 'kind' => $bill['kind'], 'date' => $bill['date'], 'amount' => $bill['amount']]];
    }

    /**
     * Convenience charge on a returned GOLD coin, in ₹ a gram, until the admin sets another on
     * Commission Setup → Sales Return. Head Office adds it to the coin value: taking the coin
     * back saves it the voucher re-printing and packing cost (user 2026-11-28).
     */
    public const CONVENIENCE_PER_GRAM = 50;

    public const SETTING_GROUP = 'sales_return';

    public static function convenienceRate(): float
    {
        $v = \App\Models\Setting::where('group', self::SETTING_GROUP)->where('key', 'convenience_per_g')->value('value');

        return $v === null || $v === '' ? (float) self::CONVENIENCE_PER_GRAM : max(0.0, (float) $v);
    }

    public static function saveConvenienceRate(float $perGram): void
    {
        \App\Models\Setting::updateOrCreate(
            ['group' => self::SETTING_GROUP, 'key' => 'convenience_per_g'],
            ['value' => (string) max(0.0, $perGram), 'type' => 'float'],
        );
    }

    /** At ₹50 a gram: 1 g gold → 50, 100 mg → 5, 10 g → 500; silver carries none. */
    public static function convenienceCharge(?string $material, float $grams): float
    {
        return $material === 'gold' ? round($grams * self::convenienceRate(), 2) : 0.0;
    }

    /**
     * The gold / silver items a bill sold, in pieces, less what was already returned on it — the
     * only things a return against that bill may take back. Cash stock on the bill is left out.
     * Empty when the bill does not pass checkBill().
     *
     * @return array<int, array{label: string, material: string, billed: float, returned: float, left: float}>
     */
    public function billItems(?string $billNo, ?int $memberId, ?int $branchId): array
    {
        $billNo = trim((string) $billNo);
        if (! $this->checkBill($billNo, $memberId, $branchId)['ok']) {
            return [];
        }

        $billed = [];   // catalog_product_id => pieces
        $sale = DB::table('sale_lines')->join('sales_invoices', 'sales_invoices.id', '=', 'sale_lines.invoice_id')
            ->where('sales_invoices.invoice_no', $billNo)->where('sales_invoices.customer_member_id', $memberId)
            ->when($branchId, fn ($q) => $q->where('sales_invoices.branch_id', $branchId))
            ->where(fn ($q) => $q->whereNull('sales_invoices.status')->orWhere('sales_invoices.status', '!=', 'cancelled'))
            ->whereNull('sales_invoices.cancelled_at')
            ->whereNotNull('sale_lines.catalog_product_id')
            ->get(['sale_lines.catalog_product_id', 'sale_lines.qty']);
        $redeemed = DB::table('redemption_lines')->join('redemption_invoices', 'redemption_invoices.id', '=', 'redemption_lines.redemption_invoice_id')
            ->where('redemption_invoices.invoice_no', $billNo)->where('redemption_invoices.member_id', $memberId)
            ->when($branchId, fn ($q) => $q->where('redemption_invoices.branch_id', $branchId))
            ->whereNull('redemption_invoices.deleted_at')->whereNotNull('redemption_lines.catalog_product_id')
            ->get(['redemption_lines.catalog_product_id', 'redemption_lines.quantity']);

        $products = CatalogProduct::whereIn('id', $sale->pluck('catalog_product_id')->merge($redeemed->pluck('catalog_product_id'))->unique())
            ->whereIn('material', ['gold', 'silver'])->get()->keyBy('id');
        // A bill made in this system ("INV-…") holds the WEIGHT in grams on its lines; a bill
        // carried over from the old system (its own number) holds the number of PIECES.
        $inGrams = \App\Models\SalesInvoice::holdsGrams($billNo);
        foreach ($sale as $l) {
            if ($cp = $products[$l->catalog_product_id] ?? null) {
                $billed[$cp->id] = ($billed[$cp->id] ?? 0) + ($inGrams ? $cp->piecesFromWeight((float) $l->qty) : (float) $l->qty);
            }
        }
        foreach ($redeemed as $l) {   // a redemption line holds pieces
            if (isset($products[$l->catalog_product_id])) {
                $billed[$l->catalog_product_id] = ($billed[$l->catalog_product_id] ?? 0) + (float) $l->quantity;
            }
        }

        // A sales bill and the redemption invoice of its contract name the SAME coins: a coin
        // returned on one number counts as returned on the other too.
        $bondIds = DB::table('bonds')->where('invoice_no', $billNo)->pluck('id')
            ->merge(DB::table('redemption_invoices')->where('invoice_no', $billNo)->whereNotNull('bond_id')->pluck('bond_id'))->unique();
        $numbers = collect([$billNo])
            ->merge(DB::table('bonds')->whereIn('id', $bondIds)->pluck('invoice_no'))
            ->merge(DB::table('redemption_invoices')->whereIn('bond_id', $bondIds)->whereNull('deleted_at')->pluck('invoice_no'))
            ->filter()->unique()->values();

        $returned = SalesReturn::whereIn('bill_no', $numbers)->where('status', '!=', SalesReturn::STATUS_CANCELLED)
            ->selectRaw('catalog_product_id, SUM(quantity) AS n')->groupBy('catalog_product_id')->pluck('n', 'catalog_product_id');

        $out = [];
        foreach ($billed as $id => $pieces) {
            $cp = $products[$id];
            if ($cp->unitWeight() <= 0 || $pieces <= 0) {
                continue;
            }
            $done = (float) ($returned[$id] ?? 0);
            $out[$id] = [
                'label' => $cp->code . ' — ' . \App\Support\Translatable::pick($cp->name) . ' (' . strtoupper($cp->material) . ' · '
                    . self::num($cp->unitWeight()) . ' g/pc) — billed ' . self::num($pieces) . ($done > 0 ? ', returned ' . self::num($done) : ''),
                'material' => $cp->material,
                'billed' => round($pieces, 4),
                'returned' => $done,
                'left' => max(0.0, round($pieces - $done, 4)),
            ];
        }

        return $out;
    }

    /**
     * Every number the coins of a bill go by: a sales bill and the redemption invoice(s) of its
     * contract name the same coins. Two redemption invoices of one contract (Gold Saving) do not.
     *
     * @return array<int, string>
     */
    public static function sameCoins(string $billNo): array
    {
        $billNo = trim($billNo);
        $sale = DB::table('redemption_invoices')->join('bonds', 'bonds.id', '=', 'redemption_invoices.bond_id')
            ->where('redemption_invoices.invoice_no', $billNo)->pluck('bonds.invoice_no');
        $redeemed = DB::table('redemption_invoices')->join('bonds', 'bonds.id', '=', 'redemption_invoices.bond_id')
            ->where('bonds.invoice_no', $billNo)->whereNull('redemption_invoices.deleted_at')->pluck('redemption_invoices.invoice_no');

        return collect([$billNo])->merge($sale)->merge($redeemed)->filter()->map(fn ($n) => (string) $n)->unique()->values()->all();
    }

    /**
     * The distributor's live bills at this branch that sold a gold / silver item — the choice
     * offered for "Branch bill number", newest first.
     *
     * @return array<string, string> bill number => label
     */
    public function billOptions(?int $memberId, ?int $branchId): array
    {
        if (! $memberId) {
            return [];
        }
        $sales = DB::table('sales_invoices')->join('sale_lines', 'sale_lines.invoice_id', '=', 'sales_invoices.id')
            ->join('catalog_products', 'catalog_products.id', '=', 'sale_lines.catalog_product_id')
            ->whereIn('catalog_products.material', ['gold', 'silver'])
            ->where('sales_invoices.customer_member_id', $memberId)
            ->when($branchId, fn ($q) => $q->where('sales_invoices.branch_id', $branchId))
            ->where(fn ($q) => $q->whereNull('sales_invoices.status')->orWhere('sales_invoices.status', '!=', 'cancelled'))
            ->whereNull('sales_invoices.cancelled_at')
            ->distinct()->get(['sales_invoices.invoice_no', 'sales_invoices.date', 'sales_invoices.grand_total'])
            ->map(fn ($b) => ['no' => $b->invoice_no, 'kind' => 'Sales bill', 'date' => (string) $b->date, 'amount' => (float) $b->grand_total]);
        $redeemed = DB::table('redemption_invoices')->join('redemption_lines', 'redemption_lines.redemption_invoice_id', '=', 'redemption_invoices.id')
            ->join('catalog_products', 'catalog_products.id', '=', 'redemption_lines.catalog_product_id')
            ->whereIn('catalog_products.material', ['gold', 'silver'])
            ->where('redemption_invoices.member_id', $memberId)
            ->when($branchId, fn ($q) => $q->where('redemption_invoices.branch_id', $branchId))
            ->whereNull('redemption_invoices.deleted_at')
            ->leftJoin('bonds', 'bonds.id', '=', 'redemption_invoices.bond_id')
            ->distinct()->get(['redemption_invoices.invoice_no', 'redemption_invoices.invoice_date', 'redemption_invoices.grand_total', 'bonds.invoice_no as sale_no'])
            // one purchase, one line: the redemption invoice of a sales bill already listed
            // names the same coins, so only the sales bill is offered
            ->reject(fn ($b) => filled($b->sale_no) && $sales->contains('no', $b->sale_no))
            ->map(fn ($b) => ['no' => $b->invoice_no, 'kind' => 'Redemption invoice', 'date' => (string) $b->invoice_date, 'amount' => (float) $b->grand_total]);

        return $sales->concat($redeemed)->filter(fn ($b) => filled($b['no']))->sortByDesc('date')
            ->mapWithKeys(fn ($b) => [(string) $b['no'] => $b['no'] . ' — ' . $b['kind'] . ' — ' . Carbon::parse($b['date'])->format('d M Y')
                . ' — ₹' . \App\Support\Money::group($b['amount'])])->all();
    }

    /**
     * The distributors a branch has billed a gold / silver item to (a live sales bill or a
     * redemption invoice) — exactly those billOptions() has a bill for. A distributor whose
     * bills here are cash stock only has nothing to return and is not offered.
     */
    public function billedMembers(?int $branchId): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Member::query()->where(fn ($w) => $w
            ->whereIn('id', DB::table('sales_invoices')->select('sales_invoices.customer_member_id')
                ->join('sale_lines', 'sale_lines.invoice_id', '=', 'sales_invoices.id')
                ->join('catalog_products', 'catalog_products.id', '=', 'sale_lines.catalog_product_id')
                ->whereIn('catalog_products.material', ['gold', 'silver'])
                ->whereNotNull('sales_invoices.customer_member_id')
                ->when($branchId, fn ($q) => $q->where('sales_invoices.branch_id', $branchId))
                ->where(fn ($q) => $q->whereNull('sales_invoices.status')->orWhere('sales_invoices.status', '!=', 'cancelled'))
                ->whereNull('sales_invoices.cancelled_at'))
            ->orWhereIn('id', DB::table('redemption_invoices')->select('redemption_invoices.member_id')
                ->join('redemption_lines', 'redemption_lines.redemption_invoice_id', '=', 'redemption_invoices.id')
                ->join('catalog_products', 'catalog_products.id', '=', 'redemption_lines.catalog_product_id')
                ->whereIn('catalog_products.material', ['gold', 'silver'])
                ->whereNotNull('redemption_invoices.member_id')
                ->when($branchId, fn ($q) => $q->where('redemption_invoices.branch_id', $branchId))
                ->whereNull('redemption_invoices.deleted_at'))
            // board 2026-12-05: … or who holds a pending QR that can be taken back for cash stock
            ->orWhereIn('id', DB::table('redeemable_qrs')->select('member_id')->whereNotNull('member_id')
                ->where('status', 'pending')->where('cash_worth', '>', 0)));
    }

    protected static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.');
    }

    /**
     * Preview the value a coin return would carry, without persisting. `charge` (and so `total`)
     * is filled only when $withCharge — a return typed against a bill.
     */
    public function quote(?int $catalogProductId, float $qty, bool $withCharge = false): array
    {
        $cp = $catalogProductId ? CatalogProduct::find($catalogProductId) : CustomizeOrderPricing::coinProduct();
        if (! $cp || $qty <= 0) {
            return ['grams' => 0.0, 'rate' => 0.0, 'value' => 0.0, 'charge' => 0.0, 'total' => 0.0, 'material' => $cp?->material ?? 'gold'];
        }
        $material = in_array($cp->material, ['gold', 'silver'], true) ? $cp->material : 'gold';
        $grams = round($cp->gramsFromPieces($qty), 4);
        $value = CustomizeOrderPricing::metalValue($material, $grams);
        $charge = $withCharge ? self::convenienceCharge($material, $grams) : 0.0;

        return [
            'material' => $material,
            'grams' => $grams,
            'rate' => CustomizeOrderPricing::liveRate($material),
            'value' => $value,
            'charge' => $charge,
            'total' => round($value + $charge, 2),
        ];
    }

    public const HQ_BRANCH_ID = 1;

    /**
     * A return typed against a bill settles with Head Office the moment the admin confirms the
     * coins (user 2026-11-28); one raised by the Customize Order Form waits for its order.
     */
    public static function settlesWithHq(SalesReturn $return): bool
    {
        return filled($return->bill_no) && ! $return->orderRequest;
    }

    /**
     * The coins were received. A return against a bill: the coins go to HEAD OFFICE stock and
     * its value (coin value + convenience charge) is credited to the branch's Digi cash, like
     * an approved stock return. A Customize Order return: the coins wait in the branch's stock
     * until the order is approved (relay()).
     */
    public function markCollected(SalesReturn $return, ?int $userId = null): void
    {
        $settled = 0.0;
        DB::transaction(function () use ($return, $userId, &$settled) {
            $return = SalesReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            abort_unless($return->status === SalesReturn::STATUS_PENDING, 422, 'Only pending returns can be marked collected.');

            if (self::settlesWithHq($return)) {
                if ($return->catalog_product_id) {
                    $hq = Stock::firstOrCreate(
                        ['branch_id' => self::HQ_BRANCH_ID, 'catalog_product_id' => $return->catalog_product_id, 'order_line_id' => 0],
                        ['quantity' => 0],
                    );
                    $hq->increment('quantity', (float) $return->quantity);
                    StockMovement::create([
                        'branch_id' => self::HQ_BRANCH_ID,
                        'catalog_product_id' => $return->catalog_product_id,
                        'type' => 'sales_return',
                        'qty_change' => (float) $return->quantity,
                        'balance_after' => $hq->fresh()->quantity,
                        'ref_type' => 'sales_return',
                        'ref_id' => $return->id,
                        'note' => 'Returned coins received from ' . ($return->branch?->name ?? 'branch') . ' (' . $return->return_no . ', bill ' . $return->bill_no . ')',
                        'moved_on' => Carbon::now()->toDateString(),
                        'created_by' => $userId ?? auth()->id(),
                    ]);
                }
                // Head Office does not pay itself, nor a branch for what it has already paid the distributor
                if ((int) $return->branch_id !== self::HQ_BRANCH_ID && $return->disbursed_at === null) {
                    $settled = round((float) ($return->total_value ?? $return->credit_value), 2);
                    Branch::where('id', $return->branch_id)->increment('digi_cash_balance', $settled);
                }
                $return->update([
                    'status' => SalesReturn::STATUS_COLLECTED,
                    'collected_at' => Carbon::now(),
                    'settled_amount' => $settled,
                    'settled_at' => Carbon::now(),
                ]);

                return;
            }

            if ($return->catalog_product_id) {
                $stock = Stock::firstOrCreate(
                    ['branch_id' => $return->branch_id, 'catalog_product_id' => $return->catalog_product_id],
                    ['quantity' => 0],
                );
                $stock->increment('quantity', (float) $return->quantity);
                StockMovement::create([
                    'branch_id' => $return->branch_id,
                    'catalog_product_id' => $return->catalog_product_id,
                    'type' => 'sales_return',
                    'qty_change' => (float) $return->quantity,
                    'balance_after' => $stock->fresh()->quantity,
                    'ref_type' => 'sales_return',
                    'ref_id' => $return->id,
                    'note' => 'Customer coins collected (' . $return->return_no . ')',
                    'moved_on' => Carbon::now()->toDateString(),
                    'created_by' => $userId ?? auth()->id(),
                ]);
            }

            $return->update([
                'status' => SalesReturn::STATUS_COLLECTED,
                'collected_at' => Carbon::now(),
            ]);
        });

        if ($settled > 0) {
            \App\Services\Push\Notifier::to(
                Branch::find($return->branch_id)?->distributorUser?->memberAccount,
                'wallet',
                'Sales return settled — ' . $return->return_no,
                \App\Support\Money::inr($settled) . ' has been credited to your branch Digi cash wallet.',
                route: '/wallet',
            );
        }
    }

    /**
     * Pass the collected coins on to the supplier (order approved): out of the
     * distributor's stock, into the seller's when the seller is a branch (HQ or a
     * dealer); a missing seller means the coins simply leave the branch.
     */
    public function relay(SalesReturn $return, ?Branch $seller, ?int $userId = null): void
    {
        DB::transaction(function () use ($return, $seller, $userId) {
            $return = SalesReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            abort_unless($return->status === SalesReturn::STATUS_COLLECTED, 422,
                'Coins on ' . $return->return_no . ' have not been collected yet — mark them collected on Sales Returns first.');

            if ($return->catalog_product_id) {
                $today = Carbon::now()->toDateString();
                $pieces = (float) $return->quantity;
                $stock = Stock::firstOrCreate(
                    ['branch_id' => $return->branch_id, 'catalog_product_id' => $return->catalog_product_id],
                    ['quantity' => 0],
                );
                $stock->decrement('quantity', $pieces);
                StockMovement::create([
                    'branch_id' => $return->branch_id,
                    'catalog_product_id' => $return->catalog_product_id,
                    'type' => 'transfer',
                    'qty_change' => -$pieces,
                    'balance_after' => $stock->fresh()->quantity,
                    'ref_type' => 'sales_return',
                    'ref_id' => $return->id,
                    'note' => 'Coins relayed to supplier (' . $return->return_no . ')',
                    'moved_on' => $today,
                    'created_by' => $userId ?? auth()->id(),
                ]);

                if ($seller) {
                    $in = Stock::firstOrCreate(
                        ['branch_id' => $seller->id, 'catalog_product_id' => $return->catalog_product_id],
                        ['quantity' => 0],
                    );
                    $in->increment('quantity', $pieces);
                    StockMovement::create([
                        'branch_id' => $seller->id,
                        'catalog_product_id' => $return->catalog_product_id,
                        'type' => 'transfer',
                        'qty_change' => $pieces,
                        'balance_after' => $in->fresh()->quantity,
                        'ref_type' => 'sales_return',
                        'ref_id' => $return->id,
                        'note' => 'Customer coins received from ' . ($return->branch?->name ?? 'branch') . ' (' . $return->return_no . ')',
                        'moved_on' => $today,
                        'created_by' => $userId ?? auth()->id(),
                    ]);
                }
            }

            $return->update([
                'status' => SalesReturn::STATUS_RELAYED,
                'relayed_at' => Carbon::now(),
            ]);
        });
    }

    public function cancel(SalesReturn $return): void
    {
        abort_unless($return->status === SalesReturn::STATUS_PENDING, 422, 'Only pending returns can be cancelled.');
        abort_if($return->disbursed_at !== null, 422, 'The distributor was already paid for this return — it can no longer be cancelled.');
        $return->update(['status' => SalesReturn::STATUS_CANCELLED]);
    }

    protected function nextReturnNo(): string
    {
        $n = (int) SalesReturn::max('id') + 1;

        return 'SR-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
