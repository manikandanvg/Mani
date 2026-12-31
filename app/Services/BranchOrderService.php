<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchOrderLine;
use App\Models\BranchOrderRequest;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\RedemptionInvoice;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockTransferService;
use App\Support\CustomizeOrderPricing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Distributor "Order Form" → HQ approval → stock transfer (legacy generatebranchorderrequest
 * + approveOrderRequest). Pricing is recomputed server-side from the catalog product and the
 * live rate — the cart is never trusted for money.
 */
class BranchOrderService
{
    /** Upper bound for a single line's weight/value — fits decimal(15,4) used across stock tables. */
    public const MAX_LINE_QTY = 9_999_999_999;

    /** Smallest stock order a distributor may place from the Order Form, ₹ incl. GST (user 2026-11-13). */
    public const MIN_ORDER_VALUE = 15000;

    /** Where a request originated. Order-Form is the normal path; Redemption is a restock. */
    public const SOURCE_ORDER_FORM = 'order_form';

    public const SOURCE_REDEMPTION = 'redemption';

    /** Bespoke gold/silver pieces built on the Customize Order Form (board 2026-08-26). */
    public const SOURCE_CUSTOMIZE = 'customize';

    /** Pending dealer orders carried over from the legacy system at the Oct-2026 cut-over (LEG-<transid>). */
    public const SOURCE_LEGACY = 'legacy';

    /**
     * "Branch Sales" (old system admin/trade/branchsales, asked back 2026-11-22): Head Office
     * allocates stock straight to a branch — the order is written and approved in one step.
     */
    public const SOURCE_BRANCH_SALES = 'branch_sales';

    public static function sourceLabel(?string $source): string
    {
        return match ($source) {
            self::SOURCE_REDEMPTION => 'Redemption',
            self::SOURCE_CUSTOMIZE => 'Customize order',
            self::SOURCE_LEGACY => 'Legacy (pre cut-over)',
            self::SOURCE_BRANCH_SALES => 'Branch Sales (HQ)',
            default => 'Order form',
        };
    }

    /**
     * Raise a restock order from a redemption invoice: the branch redeemed (gave out) stock,
     * so it requests the same items back from its supplier (HQ). The request enters the normal
     * pending queue and, once approved, replenishes the branch's stock like any other order.
     *
     * Unlike the Order Form this is NOT subject to the order limit or the ordering window —
     * it only restores stock the branch already parted with. Idempotent per invoice.
     */
    /**
     * Price the items a redemption restock would order — without persisting anything. Used by
     * the confirmation preview and by createFromRedemption (same pricing, single source of truth).
     *
     * @return array{lines: array<int, array{code:?string, description:string, material:?string, weight:float, line_total:float}>, cross: float, gst: float, grand: float, count: int}
     */
    public function previewFromRedemption(RedemptionInvoice $invoice): array
    {
        [$priced, $cross, $gst] = $this->priceRedemptionLines($invoice);

        return [
            'lines' => array_map(fn ($r) => [
                'code' => $r['cp']->code,
                'description' => $r['description'] ?: strtoupper((string) $r['cp']->material),
                'material' => $r['cp']->material,
                'weight' => $r['weight'],
                // "4 g × 3" on the popup (board 2026-11-27): the coin and how many of it
                'unit_weight' => $r['unit_weight'],
                'pieces' => $r['pieces'],
                'line_total' => $r['p']['line_total'],
            ], $priced),
            'cross' => round($cross, 2),
            'gst' => round($gst, 2),
            'grand' => round($cross + $gst, 2),
            'count' => count($priced),
        ];
    }

    /** Build + price the restock lines from a redemption invoice. @return array{0: array, 1: float, 2: float} */
    protected function priceRedemptionLines(RedemptionInvoice $invoice): array
    {
        $invoice->loadMissing('lines', 'bond', 'qr');
        // a cart copied from an OLD-system bill counts pieces, not grams (2026-12-17)
        $billNo = $invoice->bond?->invoice_no ?? $invoice->qr?->invoice_no;
        $cartInPieces = $billNo !== null && ! \App\Models\SalesInvoice::holdsGrams($billNo);
        $rate = LiveRate::latestFor('IN') ?? LiveRate::query()->latest('id')->first();

        $priced = [];
        $cross = 0.0;
        $gst = 0.0;
        foreach ($invoice->lines as $line) {
            $cp = $line->catalog_product_id ? CatalogProduct::find($line->catalog_product_id) : null;
            if (! $cp) {
                continue;
            }
            // Quantity to restock, taken from the redemption line as-is: pieces for vessels,
            // else grams (qty × unit weight) — falling back to the line quantity when the
            // unit weight is not recorded (e.g. Mode-A lines rebuilt from the original sale).
            $qtyWeight = (float) $line->quantity * (float) $line->unit_weight;
            $weight = $cp->material === 'vessel'
                ? (float) $line->quantity
                : ($qtyWeight > 0 ? $qtyWeight
                    : ($cartInPieces ? $cp->gramsFromPieces((float) $line->quantity) : (float) $line->quantity));
            if ($weight <= 0) {
                continue;
            }
            $p = $this->priceLine($cp, $weight, $rate);
            // the coin size and the number of coins: from the redemption line when it recorded the
            // unit weight, else from the catalog item (grams ÷ its piece weight)
            $unit = $cp->material === 'vessel' ? 0.0 : ((float) $line->unit_weight > 0 ? (float) $line->unit_weight : $cp->unitWeight());
            $pieces = $cp->material === 'vessel' || $qtyWeight > 0
                ? (float) $line->quantity
                : ($unit > 0 ? round($weight / $unit, 4) : 0.0);
            $priced[] = ['cp' => $cp, 'weight' => $weight, 'unit_weight' => $unit, 'pieces' => $pieces, 'description' => $line->description, 'p' => $p];
            $cross += $p['subtotal'];
            $gst += $p['gst'];
        }

        return [$priced, $cross, $gst];
    }

    /** Board 2026-12-05: share of its order limit a branch must have BILLED before it may restock a redemption. */
    public const RESTOCK_MIN_BILLED_PCT = 40;   // board 2026-12-07: 40 % (30 % on 05-12, 20 % on 06-12)

    public const RESTOCK_RULE_FROM = '2026-12-05';

    /**
     * User 2026-12-27: the 40 % check is RELEASED until told otherwise — every branch may raise its
     * restock. Set to true to bring the rule back (nothing else changes).
     */
    public static bool $restockRule = false;

    /** @var array<int, ?array> per-request memo of restockHold() */
    protected static array $restockHolds = [];

    /**
     * Board 2026-12-05: branches were opened through Redeem QR and asked Head Office for the
     * coins back the same day, having billed nothing. "Raise restock order" stays shut on EVERY
     * redemption invoice of a branch until its own billing reaches 20 % (first 30 %) of its order limit
     * (limit ₹1,50,000 → ₹45,000 billed); from then on it is open.
     *
     * Limit = the branch's order limit (User::orderLimit: the one Head Office set, else
     * max(BV, invested)). Billed = the branch's live sales bills. Head Office, and a branch with
     * no limit on record, are never held.
     *
     * @return array{limit: float, need: float, billed: float, short: float, message: string}|null null = free to restock
     */
    public static function restockHold(?int $branchId): ?array
    {
        $branchId = (int) $branchId;
        if ($branchId <= 0 || ! self::$restockRule) {
            return null;
        }
        if (array_key_exists($branchId, self::$restockHolds)) {
            return self::$restockHolds[$branchId];
        }
        $branch = \App\Models\Branch::find($branchId);
        if (! $branch || $branch->level === 'hq') {
            return self::$restockHolds[$branchId] = null;
        }
        $login = $branch->distributorUser
            ?? User::where('branch_id', $branchId)->whereNotNull('member_code')->orderByRaw("status = 'active' desc")->orderBy('id')->first();
        $limit = $login ? (float) $login->orderLimit() : (float) ($branch->order_limit ?? 0);
        if ($limit <= 0) {
            return self::$restockHolds[$branchId] = null;
        }
        $need = round($limit * self::RESTOCK_MIN_BILLED_PCT / 100, 2);
        $billed = round((float) \App\Models\SalesInvoice::where('branch_id', $branchId)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->whereNull('cancelled_at')
            ->selectRaw('COALESCE(SUM(grand_total * COALESCE(fx_rate, 1)), 0) AS billed')->value('billed'), 2);
        if ($billed + 0.004 >= $need) {
            return self::$restockHolds[$branchId] = null;
        }

        return self::$restockHolds[$branchId] = [
            'limit' => $limit, 'need' => $need, 'billed' => $billed, 'short' => round($need - $billed, 2),
            'message' => sprintf('Restock opens once this branch has billed ₹%s (%d%% of its limit of ₹%s) — billed so far ₹%s.',
                \App\Support\Money::group($need), self::RESTOCK_MIN_BILLED_PCT, \App\Support\Money::group($limit), \App\Support\Money::group($billed)),
        ];
    }

    /** Tests and long-lived workers: forget the memo. */
    public static function forgetRestockHolds(): void
    {
        self::$restockHolds = [];
    }

    /**
     * What the branch gets when it asks for its Digi cash instead of the stock (board 2026-12-27):
     * the amount of the redemption invoice. Head Office holds no Digi cash — 0 for it.
     */
    public static function digiCreditFor(RedemptionInvoice $invoice): float
    {
        return (int) $invoice->branch_id === SalesService::HQ_BRANCH_ID ? 0.0 : round(max(0.0, (float) $invoice->grand_total), 2);
    }

    /**
     * $asDigiCash (board 2026-12-27): "I need the branch Digi wallet" — the same request, but its
     * approval credits the invoice amount to the branch Digi cash and adds NO stock.
     */
    public function createFromRedemption(RedemptionInvoice $invoice, ?int $userId = null, bool $asDigiCash = false): BranchOrderRequest
    {
        // user 2026-12-16: a settlement QR redeemed for coins is restocked like any other; a QR taken
        // back on Sales Returns (its invoice is raised and cancelled) never is
        abort_if($invoice->trashed(), 422, RedemptionInvoice::NO_STOCK_GIVEN);
        abort_if($invoice->expo_sale_id !== null, 422, 'An expo invoice is billed by Head Office — no stock left a branch, so there is nothing to restock.');
        self::forgetRestockHolds();
        abort_if(($hold = self::restockHold($invoice->branch_id)) !== null, 422, (string) ($hold['message'] ?? ''));
        $digi = $asDigiCash ? self::digiCreditFor($invoice) : null;
        abort_if($asDigiCash && $digi <= 0, 422, (int) $invoice->branch_id === SalesService::HQ_BRANCH_ID
            ? 'Head Office holds no Digi cash — raise the stock instead.' : 'This invoice has no amount to pay into the Digi cash.');

        return DB::transaction(function () use ($invoice, $userId, $digi) {
            // one restock order per invoice — a new-system one or an old-system LEG- order
            $existing = BranchOrderRequest::where('redemption_invoice_id', $invoice->id)
                ->orWhere(fn ($q) => $q->where('source', self::SOURCE_REDEMPTION)->where('source_ref', $invoice->id))->first();
            abort_if($existing !== null, 422, 'A restock order (' . $existing?->request_no . ') was already raised for this redemption.');
            $this->assertNotRedeemedBefore($invoice);

            [$priced, $cross, $gst] = $this->priceRedemptionLines($invoice);
            abort_if(empty($priced), 422, 'This redemption has no stock items to restock.');

            $request = BranchOrderRequest::create([
                'request_no' => $this->nextRequestNo(),
                'source' => self::SOURCE_REDEMPTION,
                'source_ref' => $invoice->id,
                'redemption_invoice_id' => $invoice->id,
                'branch_id' => $invoice->branch_id,
                'requested_by' => $userId ?? auth()->id(),
                'no_of_items' => count($priced),
                'cross_total' => round($cross, 2),
                'gst_total' => round($gst, 2),
                'grand_total' => round($cross + $gst, 2),
                'digi_credit' => $digi,
                'payment_type' => 'cash',
                'payment_remarks' => ($digi !== null ? 'Branch Digi cash instead of the stock, for redemption invoice ' : 'Restock for redemption invoice ') . $invoice->invoice_no,
                'status' => 'pending',
            ]);

            foreach ($priced as $row) {
                BranchOrderLine::create([
                    'order_request_id' => $request->id,
                    'catalog_product_id' => $row['cp']->id,
                    'material' => $row['cp']->material,
                    'description' => $row['description'],
                    'weight' => $row['weight'],
                    'rate' => $row['p']['rate'],
                    'making_charge_pct' => $row['p']['making_charge_pct'],
                    'wastage_charge_pct' => $row['p']['wastage_charge_pct'],
                    'hallmark_charge' => $row['p']['hallmark_charge'],
                    'gst_pct' => $row['p']['gst_pct'],
                    'line_total' => $row['p']['line_total'],
                ]);
            }

            // User 2026-12-27: a Digi-cash request waits for Head Office like any restock — "admin approval must need".
            return $request->fresh('lines');
        });
    }

    /** URN as stored and compared: trimmed, inner spaces collapsed, upper case (null when blank). */
    public static function normalizeUrn(?string $urn): ?string
    {
        $urn = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $urn)));

        return $urn === '' ? null : mb_substr($urn, 0, 60);
    }

    /**
     * What two URNs are COMPARED by (user 2026-12-21): letters and numbers only, upper case,
     * leading zeros dropped — "633564917808", "0633564917808" and "6335-6491 7808" are one payment.
     * Stored beside the URN as typed (urn_key).
     */
    public static function urnKey(?string $urn): ?string
    {
        $key = ltrim((string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $urn)), '0');

        return $key === '' ? null : mb_substr($key, 0, 60);
    }

    /** Why this text is no bank reference, or null: letters and numbers only (spaces / hyphens are ignored), with a number in it. */
    public static function urnFormatProblem(?string $urn): ?string
    {
        $urn = static::normalizeUrn($urn);
        if ($urn === null) {
            return null;
        }
        if (! preg_match('/^[A-Z0-9 \-]+$/', $urn)) {
            return 'URN number: use only letters and numbers.';
        }
        if (static::urnKey($urn) === null || ! preg_match('/\d/', $urn)) {
            return 'URN number ' . $urn . ' is not a bank reference number — enter the number of the payment.';
        }

        return null;
    }

    /** Rounding slack (₹) when orders are measured against the amount paid on a URN. */
    public const URN_TOLERANCE = 1.0;

    /** Standing (not rejected / cancelled) orders that carry this URN. A rejected order frees its share. */
    public static function urnOrders(?string $urn, bool $lock = false)
    {
        $key = static::urnKey($urn);
        if ($key === null) {
            return collect();
        }
        $q = BranchOrderRequest::where('urn_key', $key)->whereNotIn('status', ['rejected', 'cancelled'])->orderBy('id');

        return $lock ? $q->lockForUpdate()->get() : $q->get();
    }

    /**
     * Why this URN cannot pay for a (further) order, or null when it can (user 2026-11-11).
     * One URN = one payment: it belongs to ONE branch, carries ONE paid amount, and the orders
     * placed on it — a branch may split a payment over several orders because of its order
     * limit — can never add up to more than that amount. $orderTotal null = check only the
     * ownership / amount (the form, before the order is priced).
     */
    public static function urnProblem(?string $urn, int $branchId, ?float $paid, ?float $orderTotal = null, bool $lock = false): ?string
    {
        $urn = static::normalizeUrn($urn);
        if ($urn === null) {
            return null;
        }
        if ($why = static::urnFormatProblem($urn)) {
            return $why;
        }
        $orders = static::urnOrders($urn, $lock);
        $first = $orders->first();
        if ($first && (int) $first->branch_id !== $branchId) {
            return 'URN number ' . $urn . ' was already used by another branch (order ' . $first->request_no . ') — it cannot be requested again.';
        }
        if ($first && $first->urn_amount === null) {
            return 'URN number ' . $urn . ' was already used for order ' . $first->request_no . ' — it cannot be requested again.';
        }
        if ($first && $paid !== null && abs((float) $first->urn_amount - $paid) > 0.004) {
            return 'URN number ' . $urn . ' was entered on order ' . $first->request_no . ' as a payment of ₹'
                . \App\Support\Money::group((float) $first->urn_amount) . ' — enter the same amount paid.';
        }
        if ($paid !== null && $orderTotal !== null) {
            $used = (float) $orders->sum('grand_total');
            if ($used + $orderTotal > $paid + self::URN_TOLERANCE) {
                return $first
                    ? sprintf('URN number %s: ₹%s was paid and ₹%s is already ordered on it (%s) — only ₹%s is left, this order is ₹%s.',
                        $urn, \App\Support\Money::group($paid), \App\Support\Money::group($used), $orders->pluck('request_no')->implode(', '),
                        \App\Support\Money::group(max(0, $paid - $used)), \App\Support\Money::group($orderTotal))
                    : sprintf('The amount paid on URN %s (₹%s) does not cover this order of ₹%s.',
                        $urn, \App\Support\Money::group($paid), \App\Support\Money::group($orderTotal));
            }
        }

        return null;
    }

    /** Submit a distributor's order to HQ as a PENDING request. */
    public function submit(array $data): BranchOrderRequest
    {
        $request = DB::transaction(function () use ($data) {
            $branchId = (int) $data['branch_id'];
            $userId = $data['requested_by'] ?? auth()->id();

            // URN of the payment — mandatory from the Order Form (not for a Digi Cash wallet
            // payment, which has no bank reference) and never reusable.
            $urn = static::normalizeUrn($data['urn_no'] ?? null);
            $urnPaid = isset($data['urn_amount']) && $data['urn_amount'] !== '' ? round((float) $data['urn_amount'], 2) : null;
            if (($data['payment_type'] ?? null) === 'digi_cash') {
                $urn = $urnPaid = null;
            } elseif (! empty($data['urn_required'])) {
                abort_if($urn === null, 422, 'Enter the URN number of the payment.');
                abort_if($urnPaid === null || $urnPaid <= 0, 422, 'Enter the amount paid on URN ' . $urn . '.');
            }
            $rate = LiveRate::latestFor('IN') ?? LiveRate::query()->latest('id')->first();

            $lines = collect($data['lines'] ?? [])
                ->filter(fn ($l) => ! empty($l['catalog_product_id']) && (float) ($l['weight'] ?? 0) > 0)
                ->values();
            abort_if($lines->isEmpty(), 422, 'Add at least one item to the order.');

            // Price every line first (server-side) so we can check the branch limit before persisting.
            $priced = [];
            $cross = 0.0;
            $gst = 0.0;
            foreach ($lines as $l) {
                $cp = CatalogProduct::find($l['catalog_product_id']);
                if (! $cp) {
                    continue;
                }
                $weight = (float) $l['weight'];
                abort_if($weight > self::MAX_LINE_QTY, 422, 'Quantity / amount on a line is too large.');
                $p = $this->priceLine($cp, $weight, $rate);
                $priced[] = ['cp' => $cp, 'weight' => $weight, 'description' => $l['description'] ?? null, 'p' => $p];
                $cross += $p['subtotal'];
                $gst += $p['gst'];
            }
            abort_if(empty($priced), 422, 'Add at least one item to the order.');
            $grand = round($cross + $gst, 2);
            // User 2026-12-27: the branch Digi cash buys materials only — never cash stock.
            abort_if(($data['payment_type'] ?? null) === 'digi_cash' && collect($priced)->contains(fn ($r) => $r['cp']->material === 'cash'), 422,
                'Digi cash pays for stock items only — cash stock cannot be ordered with it. Take the cash item out of this order, or pay it another way.');

            $orderer = $userId ? User::find($userId) : null;
            $this->assertWithinOrderLimit($orderer, $branchId, $grand);
            $this->assertMeetsOrderMinimum($orderer, $grand);

            // One payment can be split over several orders of the SAME branch (order limit),
            // but the orders on a URN never exceed the amount paid on it.
            if ($urn !== null && ($why = static::urnProblem($urn, $branchId, $urnPaid, $urnPaid !== null ? $grand : null, lock: true))) {
                abort(422, $why);
            }

            // Digi cash payment: the wallet (credited by approved stock returns) is
            // charged at submission; a later rejection refunds it.
            if (($data['payment_type'] ?? null) === 'digi_cash') {
                $branch = Branch::whereKey($branchId)->lockForUpdate()->first();
                abort_if(! $branch || (float) $branch->digi_cash_balance + 0.01 < $grand, 422,
                    'Insufficient Digi cash: wallet holds ₹' . \App\Support\Money::group((float) ($branch->digi_cash_balance ?? 0))
                    . ', order needs ₹' . \App\Support\Money::group($grand) . '.');
                $branch->decrement('digi_cash_balance', $grand);
            }

            $request = BranchOrderRequest::create([
                'request_no' => $this->nextRequestNo(),
                'source' => $data['source'] ?? self::SOURCE_ORDER_FORM,
                'branch_id' => $branchId,
                'requested_by' => $userId,
                'no_of_items' => count($priced),
                'cross_total' => round($cross, 2),
                'gst_total' => round($gst, 2),
                'grand_total' => $grand,
                'payment_type' => $data['payment_type'] ?? 'cash',
                'payment_remarks' => $data['payment_remarks'] ?? null,
                'urn_no' => $urn,
                'urn_amount' => $urn !== null ? $urnPaid : null,
                'status' => 'pending',
            ]);

            foreach ($priced as $row) {
                BranchOrderLine::create([
                    'order_request_id' => $request->id,
                    'catalog_product_id' => $row['cp']->id,
                    'material' => $row['cp']->material,
                    'description' => $row['description'],
                    'weight' => $row['weight'],
                    'rate' => $row['p']['rate'],
                    'making_charge_pct' => $row['p']['making_charge_pct'],
                    'wastage_charge_pct' => $row['p']['wastage_charge_pct'],
                    'hallmark_charge' => $row['p']['hallmark_charge'],
                    'gst_pct' => $row['p']['gst_pct'],
                    'line_total' => $row['p']['line_total'],
                ]);
            }

            $this->recordAttachments($request, $data, $userId);

            return $request->fresh('lines');
        });

        if (($data['source'] ?? null) === self::SOURCE_BRANCH_SALES) {
            return $request;   // approved in the same step (allocate) — nothing awaits anybody
        }

        // HQ bell: a dealer order awaits approval (board 2026-08-11).
        \App\Services\Push\Notifier::admins(
            'Stock order ' . $request->request_no . ' awaiting approval',
            ($request->branch?->name ?? 'A branch') . ' ordered ₹' . \App\Support\Money::group((float) $request->grand_total)
                . ' (' . $request->no_of_items . ' item(s), ' . strtoupper((string) $request->payment_type) . ').',
            url: '/admin/branch-orders',
            category: 'order',
        );

        return $request;
    }

    /**
     * Submit a CUSTOMISED order (board 2026-08-26, corrected the same day): bespoke
     * gold/silver pieces described by the distributor. Price per gram = live rate + HQ
     * margin; making + wastage % come from the CHARGE BRACKET slab the weight falls in;
     * GST on top; net = the lot. The customer is either an EXISTING member (whose RD
     * 100 mg coins may be applied — a sales return is raised and its live metal value
     * becomes `coin_credit`) or a NEW customer whose details are kept on the order only
     * (never written to members). Payment is SPLIT: an amount from the branch's cash
     * stock + an amount from the branch wallet; with the coin credit they must cover the
     * total IN FULL — only then does the order proceed to the supplier (pending). Both
     * balances are charged now and refunded on rejection.
     *
     * @param array $data keys: branch_id, requested_by?, lines[[material, description, grams]],
     *                    customer_mode ('existing'|'new'), member_id?, customer{name,phone,email,address,city,pincode}?,
     *                    coin_qty?, coin_product_id?, coin_collect_on?, pay_cash?, pay_wallet?,
     *                    payment_remarks?, attachments?, attachment_names?
     */
    public function submitCustomize(array $data): BranchOrderRequest
    {
        $request = DB::transaction(function () use ($data) {
            $branchId = (int) $data['branch_id'];
            $userId = $data['requested_by'] ?? auth()->id();
            $rate = LiveRate::latestFor('IN') ?? LiveRate::query()->latest('id')->first();

            $lines = collect($data['lines'] ?? [])
                ->filter(fn ($l) => (float) ($l['grams'] ?? 0) > 0)
                ->values();
            abort_if($lines->isEmpty(), 422, 'Add at least one item to the order.');

            $priced = [];
            $cross = 0.0;
            $gst = 0.0;
            foreach ($lines as $l) {
                $material = ($l['material'] ?? 'gold') === 'silver' ? 'silver' : 'gold';
                $grams = (float) $l['grams'];
                abort_if($grams > self::MAX_LINE_QTY, 422, 'Quantity on a line is too large.');
                abort_if(CustomizeOrderPricing::liveRate($material, $rate) <= 0, 422,
                    'No live ' . $material . ' rate configured — set it before ordering.');
                $p = CustomizeOrderPricing::priceLine($material, $grams, $rate);
                $priced[] = [
                    'material' => $material,
                    'grams' => $grams,
                    'description' => trim((string) ($l['description'] ?? '')) ?: ucfirst($material) . ' item',
                    'p' => $p,
                ];
                $cross += $p['net'];
                $gst += $p['gst'];
            }
            $grand = round($cross + $gst, 2);

            // Customer: existing member, or a new customer captured on the order only.
            $memberId = null;
            $customer = null;
            if (($data['customer_mode'] ?? 'existing') === 'new') {
                $c = (array) ($data['customer'] ?? []);
                $customer = [];
                foreach (['name', 'phone', 'email', 'address', 'city', 'pincode'] as $k) {
                    $v = trim((string) ($c[$k] ?? ''));
                    if ($v !== '') {
                        $customer[$k] = mb_substr($v, 0, 200);
                    }
                }
                abort_if(empty($customer['name']) || empty($customer['phone']), 422, "Enter the new customer's name and phone.");
            } else {
                $memberId = ! empty($data['member_id']) ? (int) $data['member_id'] : null;
                abort_if(! $memberId || ! Member::whereKey($memberId)->exists(), 422,
                    'Select the existing customer (distributor) this order is for, or switch to "New customer".');
            }

            // Customer coins applied as payment → sales return (collected later, relayed on approval).
            $salesReturn = null;
            $coinCredit = 0.0;
            $coinQty = (float) ($data['coin_qty'] ?? 0);
            abort_if($coinQty > 0 && ! $memberId, 422, 'Coins can be applied only for an existing customer.');
            if ($coinQty > 0) {
                $salesReturn = app(SalesReturnService::class)->create([
                    'branch_id' => $branchId,
                    'member_id' => $memberId,
                    'catalog_product_id' => $data['coin_product_id'] ?? null,
                    'quantity' => $coinQty,
                    'collect_on' => $data['coin_collect_on'] ?? null,
                    'notes' => 'Applied to a customised order',
                    'created_by' => $userId,
                ]);
                $coinCredit = (float) $salesReturn->credit_value;
                abort_if($coinCredit > $grand + 0.004, 422, sprintf(
                    'Coin value (₹%s) exceeds the order total (₹%s) — reduce the number of coins.',
                    \App\Support\Money::group($coinCredit), \App\Support\Money::group($grand)
                ));
            }
            $due = round($grand - $coinCredit, 2);

            // Split payment — the order proceeds only when it is paid IN FULL.
            $payCash = round(max(0.0, (float) ($data['pay_cash'] ?? 0)), 2);
            $payWallet = round(max(0.0, (float) ($data['pay_wallet'] ?? 0)), 2);
            $paid = round($payCash + $payWallet, 2);
            abort_if(abs($paid - $due) > 0.009, 422, sprintf(
                'Payment must cover the order in full: cash stock ₹%s + branch wallet ₹%s = ₹%s, but ₹%s is due (order ₹%s − coins ₹%s).',
                \App\Support\Money::group($payCash), \App\Support\Money::group($payWallet), \App\Support\Money::group($paid),
                \App\Support\Money::group($due), \App\Support\Money::group($grand), \App\Support\Money::group($coinCredit)
            ));

            $this->assertWithinOrderLimit($userId ? User::find($userId) : null, $branchId, $grand);

            $request = BranchOrderRequest::create([
                'request_no' => $this->nextRequestNo(),
                'source' => self::SOURCE_CUSTOMIZE,
                'branch_id' => $branchId,
                // Travel (board 2026-08-27): starts with the requestor's supplier (HQ when none).
                'current_branch_id' => app(CustomizeOrderService::class)->firstStop(Branch::findOrFail($branchId)),
                'member_id' => $memberId,
                'customer_details' => $customer,
                'requested_by' => $userId,
                'no_of_items' => count($priced),
                'cross_total' => round($cross, 2),
                'gst_total' => round($gst, 2),
                'grand_total' => $grand,
                'coin_credit' => round($coinCredit, 2),
                'pay_cash' => $payCash,
                'pay_wallet' => $payWallet,
                'paid_amount' => $paid,
                'sales_return_id' => $salesReturn?->id,
                'payment_type' => $payCash > 0 && $payWallet > 0 ? 'split' : ($payWallet > 0 ? 'digi_cash' : 'cash'),
                'payment_remarks' => $data['payment_remarks'] ?? null,
                'status' => 'pending',
            ]);

            // Charge the two balances now (refunded by reject()).
            if ($payCash > 0) {
                $this->debitCashStock($branchId, $payCash, $request->id, $userId);
            }
            if ($payWallet > 0) {
                $branch = Branch::whereKey($branchId)->lockForUpdate()->first();
                abort_if(! $branch || (float) $branch->digi_cash_balance + 0.01 < $payWallet, 422,
                    'Insufficient branch wallet: it holds ₹' . \App\Support\Money::group((float) ($branch->digi_cash_balance ?? 0))
                    . ', you entered ₹' . \App\Support\Money::group($payWallet) . '.');
                $branch->decrement('digi_cash_balance', $payWallet);
            }

            foreach ($priced as $row) {
                BranchOrderLine::create([
                    'order_request_id' => $request->id,
                    'catalog_product_id' => null,
                    'material' => $row['material'],
                    'description' => mb_substr($row['description'], 0, 200),
                    'weight' => $row['grams'],
                    'rate' => $row['p']['rate'],
                    'margin_per_g' => $row['p']['margin_per_g'],
                    'cost_per_g' => 0,
                    'unit_price' => $row['p']['unit_price'],
                    'making_charge_pct' => $row['p']['making_pct'],
                    'wastage_charge_pct' => $row['p']['wastage_pct'],
                    'hallmark_charge' => 0,
                    'gst_pct' => $row['p']['gst_pct'],
                    'line_total' => $row['p']['line_total'],
                ]);
            }

            $this->recordAttachments($request, $data, $userId);
            app(CustomizeOrderService::class)->log($request, \App\Models\BranchOrderEvent::SUBMITTED, $branchId, (int) $request->current_branch_id, null, [], $userId);

            return $request->fresh('lines');
        });

        $seller = $request->branch?->orderSupplier();
        $body = ($request->branch?->name ?? 'A branch') . ' sent a customised order of ₹'
            . \App\Support\Money::group((float) $request->grand_total)
            . ' for ' . $request->customerName()
            . ' (' . $request->no_of_items . ' item(s), ' . BranchOrderRequest::paymentLabel($request->payment_type)
            . ((float) $request->coin_credit > 0 ? ', coins ₹' . \App\Support\Money::group((float) $request->coin_credit) : '') . ').';
        \App\Services\Push\Notifier::admins(
            'Customize order ' . $request->request_no . ' awaiting approval', $body,
            url: '/admin/branch-orders', category: 'order',
        );
        // The supplier may itself be a dealer — tell that login too.
        if ($seller && $seller->level !== 'hq') {
            \App\Services\Push\Notifier::to(
                $seller->distributorUser?->memberAccount, 'order',
                'Customize order ' . $request->request_no . ' received', $body,
                route: '/stock-orders/' . $request->id,
            );
        }

        return $request;
    }

    /** Branch cash stock (₹ held as `cash` catalog items) — what a customised order can be paid from. */
    public static function cashStockBalance(int $branchId): float
    {
        return (float) Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->sum('quantity');
    }

    /** Take a customised-order payment out of the branch's cash stock (largest pot first). */
    protected function debitCashStock(int $branchId, float $amount, int $orderId, ?int $userId): void
    {
        $rows = Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->where('quantity', '>', 0)->lockForUpdate()->orderByDesc('quantity')->get();
        $held = (float) $rows->sum('quantity');
        abort_if($held + 0.01 < $amount, 422,
            'Insufficient cash stock: your branch holds ₹' . \App\Support\Money::group($held)
            . ', you entered ₹' . \App\Support\Money::group($amount) . '.');

        $left = $amount;
        foreach ($rows as $stock) {
            if ($left <= 0) {
                break;
            }
            $take = round(min($left, (float) $stock->quantity), 2);
            $stock->decrement('quantity', $take);
            StockMovement::create([
                'branch_id' => $branchId,
                'catalog_product_id' => $stock->catalog_product_id,
                'type' => 'adjustment',
                'qty_change' => -$take,
                'balance_after' => $stock->fresh()->quantity,
                'ref_type' => 'branch_order',
                'ref_id' => $orderId,
                'note' => 'Paid towards customised order from cash stock',
                'moved_on' => Carbon::now()->toDateString(),
                'created_by' => $userId,
            ]);
            $left = round($left - $take, 2);
        }
    }

    /** Put a rejected customised order's cash-stock payment back. */
    protected function creditCashStock(int $branchId, float $amount, int $orderId, ?int $userId): void
    {
        $stock = Stock::where('branch_id', $branchId)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->orderByDesc('quantity')->first();
        if (! $stock) {
            $cp = CatalogProduct::where('material', 'cash')->where('is_active', true)->orderBy('id')->first();
            if (! $cp) {
                return;   // no cash catalog item at all — nothing to credit back into
            }
            $stock = Stock::firstOrCreate(['branch_id' => $branchId, 'catalog_product_id' => $cp->id], ['quantity' => 0]);
        }
        $stock->increment('quantity', $amount);
        StockMovement::create([
            'branch_id' => $branchId,
            'catalog_product_id' => $stock->catalog_product_id,
            'type' => 'adjustment',
            'qty_change' => $amount,
            'balance_after' => $stock->fresh()->quantity,
            'ref_type' => 'branch_order',
            'ref_id' => $orderId,
            'note' => 'Refund — customised order rejected',
            'moved_on' => Carbon::now()->toDateString(),
            'created_by' => $userId,
        ]);
    }

    /**
     * Payment-proof files (board phase-1, 2026-08-21 / private disk 2026-08-26): already
     * stored by the form; record them against the order for the approver. Files land on
     * the private `local` disk now; the `public` disk is checked for older uploads.
     */
    protected function recordAttachments(BranchOrderRequest $request, array $data, ?int $userId): void
    {
        $names = (array) ($data['attachment_names'] ?? []);
        foreach ((array) ($data['attachments'] ?? []) as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }
            $diskName = 'local';
            $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
            if (! $disk->exists($path)) {
                $diskName = 'public';
                $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
            }
            $exists = $disk->exists($path);
            \App\Models\BranchOrderAttachment::create([
                'order_request_id' => $request->id,
                'path' => $path,
                'disk' => $diskName,
                'original_name' => $names[$path] ?? basename($path),
                'mime' => $exists ? $disk->mimeType($path) : null,
                'size' => $exists ? $disk->size($path) : null,
                'uploaded_by' => $userId,
            ]);
        }
    }

    /**
     * The order limit is a silent per-order ceiling (user 2026-11-03): THIS order's value may
     * not exceed the limit — ₹5,00,000 then ₹4,50,000 then ₹50,000 all pass a ₹5,00,000 limit,
     * ₹5,00,001 never does. Pending orders are NOT added up. The limit is the branch's Order
     * limit when HQ set one, else max(member BV, invested) (User::orderLimit). Admin / HQ staff
     * are unlimited; a distributor with no limit on record is not locked out.
     */
    protected function assertWithinOrderLimit(?User $user, int $branchId, float $grand): void
    {
        if (! $user || ! $user->isDistributor()) {
            return;   // admin / HQ staff: unlimited
        }
        $limit = $user->orderLimit();
        if ($limit <= 0) {
            return;
        }

        abort_if(
            $grand > $limit + 0.004,
            422,
            sprintf('This order of ₹%s exceeds your order limit of ₹%s.', \App\Support\Money::group($grand), \App\Support\Money::group($limit))
        );
    }

    /**
     * The smallest order the Order Form accepts for a distributor — 0 = no minimum. Admin / HQ
     * staff have none; nor has a distributor whose own order limit is below the minimum (the
     * ceiling wins, otherwise that branch could never order at all).
     */
    public static function orderMinimumFor(?User $user): float
    {
        if (! $user || ! $user->isDistributor()) {
            return 0.0;
        }
        $limit = (float) $user->orderLimit();

        return $limit > 0 && $limit < self::MIN_ORDER_VALUE ? 0.0 : (float) self::MIN_ORDER_VALUE;
    }

    /** Order Form orders below the minimum are refused (user 2026-11-13: ₹15,000). */
    protected function assertMeetsOrderMinimum(?User $user, float $grand): void
    {
        $min = static::orderMinimumFor($user);

        abort_if(
            $min > 0 && $grand < $min - 0.004,
            422,
            sprintf('This order of ₹%s is below the minimum order of ₹%s.', \App\Support\Money::group($grand), \App\Support\Money::group($min))
        );
    }

    /**
     * Branch Sales (user 2026-11-22, old system `generatebranchsales`): Head Office allocates
     * stock DIRECTLY to any branch — no request from the dealer, no waiting. The allocation is
     * written as an order (source branch_sales) and approved in the same transaction, so it
     * shows in Order Requests, the stock ledger and every stock report like any other order.
     * Head Office staff only; the supplier is always Head Office.
     *
     * @param array $data as submit(): branch_id, lines[[catalog_product_id, weight]], payment_type?,
     *                    payment_remarks?, urn_no?, urn_amount?, attachments?, attachment_names?
     */
    public function allocate(array $data, ?User $by = null): BranchOrderRequest
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport(), 403, 'Branch Sales is done by Head Office only.');
        $branch = Branch::find((int) ($data['branch_id'] ?? 0));
        abort_if(! $branch, 422, 'Select the branch that receives the stock.');
        abort_if(($data['payment_type'] ?? null) === 'digi_cash', 422, 'Branch Sales cannot be paid from the branch wallet.');

        $request = DB::transaction(function () use ($data, $by, $branch) {
            $request = $this->submit(array_merge($data, [
                'branch_id' => $branch->id,
                'requested_by' => $by->id,
                'source' => self::SOURCE_BRANCH_SALES,
                'urn_required' => false,
            ]));
            $this->approve($request, $by->id);

            return $request->fresh('lines');
        });

        \App\Services\Activity\ActivityLogger::log('orders', 'branch_sales',
            'Branch Sales ' . $request->request_no . ': stock of ₹' . \App\Support\Money::group((float) $request->grand_total)
                . ' allocated by Head Office to ' . $branch->name, [
                'subject' => $request,
                'details' => ['order' => $request->request_no, 'branch_id' => $branch->id,
                    'grand_total' => (float) $request->grand_total, 'items' => $request->no_of_items],
            ]);

        return $request;
    }

    /**
     * Approve a branch order = fulfil it. For every line the goods move from the SELLER
     * (the branch the order was placed with — the buyer's source) to the buyer: the
     * buyer's stock goes up, the seller's stock goes down, a stock_transfers row is logged
     * and the seller earns the stock-transfer commission (StockTransferService). Cash lines
     * carry no goods transfer. When no seller is configured (buyer sources direct from HQ)
     * the stock is simply added, as before.
     */
    /**
     * $givenManually (board 2026-12-21): Head Office already handed this stock to the branch outside
     * the system (old-system days, never reported). The order is closed as approved and NOTHING is
     * added to the branch — nor taken from a supplier. Head Office only, restock orders only.
     */
    public function approve(BranchOrderRequest $request, ?int $approverId = null, bool $givenManually = false): void
    {
        DB::transaction(function () use ($request, $approverId, $givenManually) {
            // two approvers on the same order: the second waits here and finds it decided
            $request = $request->setRawAttributes(
                BranchOrderRequest::whereKey($request->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            abort_unless($request->status === 'pending', 422, 'Only pending requests can be approved.');
            // Customized orders travel the ladder and are ACCEPTED by HQ (CustomizeOrderService).
            abort_if($request->source === self::SOURCE_CUSTOMIZE, 422,
                'Customized orders are forwarded up the chain and accepted by Head Office — use Forward / Accept.');
            $approverId = $approverId ?? auth()->id();
            $this->assertMayDecide($request, $approverId);
            if ($givenManually) {
                abort_unless($request->isRestock(), 422, '"Stock already given manually" is for restock orders only.');
                abort_if(($approver = $approverId ? User::find($approverId) : null) && $approver->isDistributor(), 403,
                    'Only Head Office can close an order as given manually.');
            }
            // Board 2026-12-27: the dealer asked for its Digi cash instead of the stock — Head Office pays it.
            $digi = $request->wantsDigiCash() ? round((float) $request->digi_credit, 2) : 0.0;
            if ($digi > 0) {
                abort_if($givenManually, 422, 'This request asks for Digi cash, not stock — approve it without "given manually", or reject it.');
                abort_if(($approver = $approverId ? User::find($approverId) : null) && $approver->isDistributor(), 403,
                    'Only Head Office can pay a restock into the branch Digi cash.');
            }
            // Restock of a redemption: the QR data is verified before the approval (user 2026-11-20).
            // An old-system (LEG-) restock is checked too: a copy of a redemption gets no stock.
            if ($request->isRestock() && ($redemption = $request->redemptionInvoice)) {
                $this->assertNotRedeemedBefore($redemption);
                // 2026-12-06: the 20 % rule is checked AGAIN here — a bill made to open the lock and
                // cancelled after the order was raised no longer counts. Orders raised before the
                // rule (2026-12-05) are approved as before.
                if ($request->source === self::SOURCE_REDEMPTION && ! $givenManually
                    && $request->created_at && $request->created_at->gte(Carbon::parse(self::RESTOCK_RULE_FROM))) {
                    self::forgetRestockHolds();
                    abort_if(($hold = self::restockHold($request->branch_id)) !== null, 422, (string) ($hold['message'] ?? ''));
                }
            }

            $buyerId = $request->branch_id;
            // The fulfilling branch (one hop up) — only a supplier the board matrix allows.
            // A sponsor the legacy import recorded as "supplier" ships nothing (2026-11-11).
            // Branch Sales is Head Office's own allocation — never shipped from a dealer.
            $seller = $request->source === self::SOURCE_BRANCH_SALES ? null : $request->branch?->orderSupplier();
            $today = Carbon::now()->toDateString();

            if ($digi > 0) {   // no stock moves: the invoice amount goes to the branch Digi cash
                Branch::whereKey($buyerId)->lockForUpdate()->firstOrFail()->increment('digi_cash_balance', $digi);
            }

            foreach ($givenManually || $digi > 0 ? [] : $request->lines as $line) {
                if (! $line->catalog_product_id) {
                    continue;
                }
                $weight = (float) $line->weight;
                $unitRate = (float) $line->rate;
                $cp = CatalogProduct::find($line->catalog_product_id);
                if ($request->source === self::SOURCE_LEGACY && $cp && $cp->material !== 'cash') {
                    // An old-system order line counts PIECES at a per-piece price ("100 mg Gold" × 6
                    // at ₹1,273 = six coins, not 6 g): the stock rises by exactly that count
                    // (user 2026-11-16). Grams / per-gram rate are derived for the transfer maths.
                    $pieces = $weight;
                    $weight = $cp->gramsFromPieces($pieces);
                    $unitRate = $weight > 0 ? round($unitRate * $pieces / $weight, 2) : $unitRate;
                } else {
                    // Order lines are priced in grams (cash = ₹); STOCK moves in pieces.
                    $pieces = $cp?->piecesFromWeight($weight) ?? $weight;
                }

                // Buyer receives the goods.
                $stock = Stock::firstOrCreate(
                    ['branch_id' => $buyerId, 'catalog_product_id' => $line->catalog_product_id],
                    ['quantity' => 0]
                );
                $stock->increment('quantity', $pieces);
                if ($unitRate > 0) {
                    $stock->update(['last_rate' => $unitRate]);
                }
                StockMovement::create([
                    'branch_id' => $buyerId,
                    'catalog_product_id' => $line->catalog_product_id,
                    'type' => 'purchase',
                    'qty_change' => $pieces,
                    'balance_after' => $stock->fresh()->quantity,
                    'ref_type' => 'branch_order',
                    'ref_id' => $request->id,
                    'moved_on' => $today,
                    'created_by' => $approverId,
                ]);

                // Seller (source branch) ships the goods + earns the stock-transfer commission.
                // User 2027-01-01: a cash-stock order goes to the up-dealer too — the cash stock
                // comes out of the supplier's own cash stock (no transfer margin on money).
                if ($seller && $line->material === 'cash') {
                    $this->cashFromSeller($seller, (float) $pieces, $request->id, $today, $approverId);
                } elseif ($seller) {
                    $this->shipFromSeller($seller, $buyerId, $line, $weight, $pieces, $request->id, $today, $approverId, $unitRate);
                }
            }

            $request->update([
                'status' => 'approved',
                'stock_given_manually' => $givenManually,
                'approved_by' => $approverId,
                'approved_at' => Carbon::now(),
            ]);

            // A redemption-sourced order closes the loop: approving the restock marks the
            // originating redemption invoice as passed (pending → passed).
            if ($request->source === self::SOURCE_REDEMPTION && $request->source_ref) {
                RedemptionInvoice::whereKey($request->source_ref)->update(['payment_mode' => 'passed']);
            }

            if ($givenManually) {
                \App\Services\Activity\ActivityLogger::log('orders', 'approved_given_manually',
                    'Order ' . $request->request_no . ' closed as GIVEN MANUALLY — approved, no stock added', [
                        'subject' => $request,
                        'details' => ['order' => $request->request_no, 'branch_id' => $request->branch_id,
                            'grand_total' => (float) $request->grand_total, 'by' => $approverId],
                    ]);
            }
            if ($digi > 0) {
                \App\Services\Activity\ActivityLogger::log('orders', 'approved_as_digi_cash',
                    'Order ' . $request->request_no . ' paid into the branch Digi cash — ₹' . \App\Support\Money::group($digi) . ', no stock added', [
                        'subject' => $request,
                        'details' => ['order' => $request->request_no, 'branch_id' => $request->branch_id, 'digi_credit' => $digi, 'by' => $approverId],
                    ]);
            }
        });

        // Order-approved acknowledgement to the ordering dealer (board 2026-08-11).
        $customize = $request->source === self::SOURCE_CUSTOMIZE;
        $allocated = $request->source === self::SOURCE_BRANCH_SALES;
        if ($request->wantsDigiCash()) {
            \App\Services\Push\Notifier::to(
                Branch::find($request->branch_id)?->distributorUser?->memberAccount,
                'wallet',
                'Digi cash credited — ' . $request->request_no,
                'Head Office approved your request: ' . \App\Support\Money::inr((float) $request->digi_credit)
                    . ' has been credited to your branch Digi cash. No stock was added.',
                route: '/stock-orders/' . $request->id,
            );

            return;
        }
        \App\Services\Push\Notifier::to(
            Branch::find($request->branch_id)?->distributorUser?->memberAccount,
            'order',
            ($customize ? 'Customize order accepted — ' : ($allocated ? 'Stock allocated by Head Office — ' : ($givenManually ? 'Stock order closed — ' : 'Stock order approved — '))) . $request->request_no,
            $customize
                ? 'Your supplier accepted your customised order of ₹' . \App\Support\Money::group((float) $request->grand_total) . '.'
                : ($givenManually
                    ? 'Head Office closed your order of ₹' . \App\Support\Money::group((float) $request->grand_total)
                        . ': this stock was already handed to your branch, so nothing was added.'
                    : ($allocated ? 'Head Office allocated stock worth ₹' : 'Head Office approved your order of ₹') . \App\Support\Money::group((float) $request->grand_total)
                        . '. The stock has been added to your branch.'),
            route: '/stock-orders/' . $request->id,
        );
    }

    /**
     * Board 2026-12-21: Head Office takes an APPROVED restock back — it was given twice, given for
     * a copy of a redemption, or the branch had the stock by hand already. Every stock entry the
     * order made (its corrections included) is reversed: the branch gives the pieces back, a
     * supplier that shipped them gets them back. The order ends "cancelled" with the reason, and
     * the redemption invoice can NOT be restocked again — unless $reopen, which frees the invoice
     * so the branch may raise a fresh order.
     *
     * A branch that already sold the pieces would go below zero: refused, unless $allowNegative
     * (the branch then owes that stock and tops it up through an order).
     *
     * @return array<int, array{branch_id:int, catalog_product_id:int, change:float, balance:float}>
     */
    public function undoRestock(BranchOrderRequest $request, ?User $by = null, ?string $reason = null, bool $allowNegative = false, bool $reopen = false, bool $notify = true): array
    {
        $by ??= auth()->user();
        abort_if($by && ($by->isDistributor() || $by->isSupport()), 403, 'Only Head Office can undo a restock.');
        $reason = mb_substr(trim((string) $reason), 0, 400);
        abort_if($reason === '', 422, 'Give the reason for undoing this restock.');

        $changes = DB::transaction(function () use ($request, $by, $reason, $allowNegative, $reopen) {
            $order = BranchOrderRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'approved', 422, 'Only an approved order can be undone — this one is ' . $order->status . '.');
            abort_unless($order->isRestock(), 422, 'Only a restock order can be undone here.');
            $invoice = $order->redemption_invoice_id ? RedemptionInvoice::withTrashed()->find($order->redemption_invoice_id) : null;

            // paid into the Digi cash instead of stock (board 2026-12-27): the money is taken back
            if ($order->wantsDigiCash() && ($digi = round((float) $order->digi_credit, 2)) > 0) {
                $branch = Branch::whereKey($order->branch_id)->lockForUpdate()->firstOrFail();
                abort_if(! $allowNegative && (float) $branch->digi_cash_balance + 0.005 < $digi, 422, sprintf(
                    '%s holds ₹%s of Digi cash, but ₹%s must be taken back — it is already spent. Tick "Take it back even below zero" to go ahead.',
                    $branch->name, \App\Support\Money::group((float) $branch->digi_cash_balance), \App\Support\Money::group($digi)));
                $branch->decrement('digi_cash_balance', $digi);
            }

            $changes = [];
            $net = StockMovement::whereIn('ref_type', ['branch_order', 'branch_order_undo'])->where('ref_id', $order->id)
                ->selectRaw('branch_id, catalog_product_id, SUM(qty_change) AS q')->groupBy('branch_id', 'catalog_product_id')->get();
            foreach ($net as $m) {
                $back = round((float) $m->q, 4);   // what the order left in (+) or took out of (−) this branch
                if (abs($back) < 0.0001) {
                    continue;
                }
                $stock = Stock::where('branch_id', $m->branch_id)->where('catalog_product_id', $m->catalog_product_id)
                    ->where('order_line_id', 0)->lockForUpdate()->first()
                    ?? Stock::create(['branch_id' => $m->branch_id, 'catalog_product_id' => $m->catalog_product_id, 'order_line_id' => 0, 'quantity' => 0]);
                $held = (float) $stock->quantity;
                abort_if(! $allowNegative && $back > 0 && $held + 1e-6 < $back, 422, sprintf(
                    '%s holds %s of %s, but %s must be taken back — the stock of this order is already used. Tick "Take it back even below zero" to go ahead.',
                    Branch::find($m->branch_id)?->name ?? 'The branch', self::plain($held),
                    \App\Support\Translatable::pick(CatalogProduct::withTrashed()->find($m->catalog_product_id)?->name) ?? 'an item', self::plain($back)));
                $stock->decrement('quantity', $back);
                $balance = (float) $stock->fresh()->quantity;
                StockMovement::create([
                    'branch_id' => $m->branch_id,
                    'catalog_product_id' => $m->catalog_product_id,
                    'type' => 'adjustment',
                    'qty_change' => -$back,
                    'balance_after' => $balance,
                    'ref_type' => 'branch_order_undo',
                    'ref_id' => $order->id,
                    'note' => mb_substr('Restock ' . $order->request_no . ' undone — ' . $reason, 0, 250),
                    'moved_on' => Carbon::now()->toDateString(),
                    'created_by' => $by?->id,
                ]);
                $changes[] = ['branch_id' => (int) $m->branch_id, 'catalog_product_id' => (int) $m->catalog_product_id, 'change' => -$back, 'balance' => $balance];
            }

            $order->update(array_merge([
                'status' => 'cancelled',
                'cancelled_at' => Carbon::now(),
                'undone_by' => $by?->id,
                'decision_note' => mb_substr('Restock undone — ' . $reason, 0, 500),
            ], $reopen ? [
                // frees the invoice: "Raise restock order" is offered on it again
                'redemption_invoice_id' => null,
                'source_ref' => $order->source === self::SOURCE_REDEMPTION ? null : $order->source_ref,
                'payment_remarks' => trim((string) $order->payment_remarks . ' · was the restock of invoice ' . ($invoice?->invoice_no ?? '#' . $order->redemption_invoice_id)),
            ] : []));

            // a new-system redemption waits for its stock again
            if ($invoice && $invoice->legacy_restock === null && $order->source === self::SOURCE_REDEMPTION) {
                $invoice->forceFill(['payment_mode' => 'pending'])->save();
            }

            \App\Services\Activity\ActivityLogger::log('orders', 'restock_undone',
                'Restock ' . $order->request_no . ' UNDONE — ' . $reason . ($reopen ? ' (the invoice may be restocked again)' : ''), [
                    'subject' => $order,
                    'details' => ['order' => $order->request_no, 'branch_id' => $order->branch_id, 'invoice' => $invoice?->invoice_no,
                        'given_manually' => (bool) $order->stock_given_manually, 'reopened' => $reopen, 'stock' => $changes],
                ]);

            return $changes;
        });

        // $notify = false: the bulk command (and its dry run, which rolls everything back) tells nobody
        if ($notify && ! app()->runningUnitTests()) {
            \App\Services\Push\Notifier::to(
                Branch::find($request->branch_id)?->distributorUser?->memberAccount,
                'order',
                'Restock taken back — ' . $request->request_no,
                'Head Office undid restock order ' . $request->request_no . ' and took its stock back. Reason: ' . $reason,
                route: '/stock-orders/' . $request->id,
            );
        }

        return $changes;
    }

    protected static function plain(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * The old system saved some redemptions two to six times (the same bill and the same QR code,
     * one click each) and every copy was imported as its own invoice. The EARLIEST is the
     * redemption; a later copy gave out nothing more and is never restocked (board 2026-12-21).
     * Returns the original this invoice is a copy of, or null.
     */
    public static function duplicateOf(RedemptionInvoice $invoice): ?RedemptionInvoice
    {
        if ($invoice->legacy_restock === null || ! $invoice->bond_id || blank($invoice->payment_reference)) {
            return null;
        }

        return RedemptionInvoice::whereNotNull('legacy_restock')->where('bond_id', $invoice->bond_id)
            ->where('payment_reference', $invoice->payment_reference)->where('id', '<', $invoice->id)->orderBy('id')->first();
    }

    /**
     * No stock is claimed for a QR that was redeemed before (user 2026-11-20): the restock order
     * of a redemption is neither raised nor approved when its QR — or the old-system bill behind
     * it — already carries an earlier redemption. Reject the order instead.
     */
    protected function assertNotRedeemedBefore(RedemptionInvoice $invoice): void
    {
        $qr = $invoice->legacy_restock === null ? $invoice->qr : null;   // an old-system redemption is the original
        $why = $qr ? app(\App\Services\Redeem\RedemptionService::class)->redeemedBefore($qr, $invoice) : null;
        abort_if($why !== null, 422, 'Redemption ' . $invoice->invoice_no . ' is a duplicate — no stock can be claimed for it. ' . $why);
        // … unless the old system saved it more than once: only the first copy is the redemption
        $original = self::duplicateOf($invoice);
        abort_if($original !== null, 422, 'Redemption ' . $invoice->invoice_no . ' is a copy of invoice ' . $original?->invoice_no
            . ' (the same QR, saved more than once in the old system) — no stock can be claimed for it.');
    }

    /** Hard gate behind the Approve / Reject buttons (complaint 2026-11-11). */
    protected function assertMayDecide(BranchOrderRequest $request, ?int $approverId): void
    {
        $user = $approverId ? User::find($approverId) : null;
        if (! $user || ! $user->isDistributor()) {
            return;   // Head Office staff / system
        }
        abort_unless($request->decidableBy($user), 422, 'This order is decided by Head Office — your branch is not its supplier.');
    }

    /**
     * A cash-stock order supplied by an up-dealer (user 2027-01-01): the amount leaves the
     * supplier's own cash stock, largest pot first. A supplier gives only what it holds. The
     * movements carry the order's reference, so undoing the order puts the cash back.
     */
    protected function cashFromSeller($seller, float $amount, int $orderId, string $today, ?int $approverId): void
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return;
        }
        $rows = Stock::where('branch_id', $seller->id)
            ->whereHas('catalogProduct', fn ($q) => $q->where('material', 'cash'))
            ->where('quantity', '>', 0)->lockForUpdate()->orderByDesc('quantity')->get();
        $held = round((float) $rows->sum('quantity'), 2);
        abort_if($held + 0.01 < $amount, 422, 'The supplying branch (' . $seller->name . ') holds ₹' . \App\Support\Money::group($held)
            . ' of cash stock — it cannot give ₹' . \App\Support\Money::group($amount) . ' until its own cash stock is topped up.');

        $left = $amount;
        foreach ($rows as $stock) {
            if ($left <= 0) {
                break;
            }
            $take = round(min($left, (float) $stock->quantity), 2);
            $stock->decrement('quantity', $take);
            StockMovement::create([
                'branch_id' => $seller->id,
                'catalog_product_id' => $stock->catalog_product_id,
                'type' => 'transfer',
                'qty_change' => -$take,
                'balance_after' => $stock->fresh()->quantity,
                'ref_type' => 'branch_order',
                'ref_id' => $orderId,
                'note' => 'Cash stock given to the ordering branch',
                'moved_on' => $today,
                'created_by' => $approverId,
            ]);
            $left = round($left - $take, 2);
        }
    }

    /** Deduct the line from the seller's stock, log the move, and book the transfer + commission. */
    protected function shipFromSeller($seller, int $buyerId, BranchOrderLine $line, float $weight, float $pieces, int $orderId, string $today, ?int $approverId, ?float $unitRate = null): void
    {
        $sellerStock = Stock::firstOrCreate(
            ['branch_id' => $seller->id, 'catalog_product_id' => $line->catalog_product_id],
            ['quantity' => 0]
        );
        // a supplier ships only what it holds (2026-11-25: no stock row may be taken below zero)
        $sellerStock = Stock::whereKey($sellerStock->id)->lockForUpdate()->first();
        abort_if((float) $sellerStock->quantity + 1e-6 < $pieces, 422, 'The supplying branch (' . $seller->name . ') does not hold enough stock for '
            . ($line->description ?: 'a line of this order') . ' — it cannot be approved until the supplier is restocked.');
        // stock ledger moves PIECES; the money/transfer maths below stay gram-based
        $sellerStock->decrement('quantity', $pieces);
        StockMovement::create([
            'branch_id' => $seller->id,
            'catalog_product_id' => $line->catalog_product_id,
            'type' => 'transfer',
            'qty_change' => -$pieces,
            'balance_after' => $sellerStock->fresh()->quantity,
            'ref_type' => 'branch_order',
            'ref_id' => $orderId,
            'moved_on' => $today,
            'created_by' => $approverId,
        ]);

        $isVessel = $line->material === 'vessel';
        app(StockTransferService::class)->record([
            'source_branch_id' => $seller->id,
            'destination_branch_id' => $buyerId,
            'catalog_product_id' => $line->catalog_product_id,
            'weight' => $isVessel ? 0 : $weight,
            'quantity' => $isVessel ? $weight : 0,
            'unit_rate' => $unitRate ?? (float) $line->rate,
            'transfer_date' => $today,
            'created_by' => $approverId,
        ]);
    }

    /**
     * $reason (board 2026-11-15): why the order is refused — kept on the order, written to the
     * activity log and sent to the dealer by push + inbox.
     */
    public function reject(BranchOrderRequest $request, ?int $approverId = null, ?string $reason = null): void
    {
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;
        // 2026-12-21: decided under a row lock, refund in the same transaction — two rejects (or a
        // reject racing an approve) on one order can no longer refund twice / refund an approved order
        $refunded = DB::transaction(function () use ($request, $approverId, $reason) {
            $request->setRawAttributes(
                BranchOrderRequest::whereKey($request->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            abort_unless($request->status === 'pending', 422, 'Only pending requests can be rejected.');
            if (! $request->isCustomize()) {
                $this->assertMayDecide($request, $approverId ?? auth()->id());
            }
            $request->update([
                'status' => 'rejected',
                'approved_by' => $approverId ?? auth()->id(),
                'approved_at' => Carbon::now(),
                'decision_note' => $reason,
            ]);

            return $this->refundPayment($request, $approverId ?? auth()->id());
        });

        \App\Services\Activity\ActivityLogger::log('orders', 'rejected',
            'Order ' . $request->request_no . ' rejected' . ($reason ? ': ' . $reason : ''), [
                'subject' => $request, 'status' => 'denied',
                'details' => ['order' => $request->request_no, 'branch_id' => $request->branch_id, 'reason' => $reason,
                    'grand_total' => (float) $request->grand_total, 'refunded' => $refunded],
            ]);

        \App\Services\Push\Notifier::to(
            Branch::find($request->branch_id)?->distributorUser?->memberAccount,
            'order',
            'Stock order rejected — ' . $request->request_no,
            'Head Office rejected your stock order of ₹' . \App\Support\Money::group((float) $request->grand_total)
                . ($reason ? '. Reason: ' . $reason : '')
                . ($refunded ? '. Your payment has been refunded.' : '.'),
            route: '/stock-orders/' . $request->id,
            data: array_filter(['reason' => $reason]),
        );
    }

    /**
     * May the ordering branch withdraw this order itself? User 2026-11-15: ONLY a stock request
     * typed on the Order Form, while it is still PENDING (before approval / transit / delivery)
     * — the dealer keyed a wrong figure (10,000 cash typed as 1,00,00,000) and must be able to
     * withdraw it and submit a new one. Never an old-system order, a redemption restock or a
     * customised order. There is NO refund on a cancel, so an order that already took money from
     * the branch wallet (digi cash) is not cancellable here — Head Office rejects that one,
     * which returns the money.
     */
    public static function cancellableBy(BranchOrderRequest $request, ?User $user): bool
    {
        if (! $user || $request->status !== 'pending' || $request->source !== self::SOURCE_ORDER_FORM
            || $request->payment_type === 'digi_cash') {
            return false;
        }

        return $user->isDistributor() && $user->branch_id && (int) $user->branch_id === (int) $request->branch_id;
    }

    /**
     * The ordering dealer cancels its own Order Form request before approval (user 2026-11-15).
     * Nothing is refunded and nothing moves: the request is withdrawn and leaves Head Office's
     * Order Requests list (the row is kept as "cancelled" for the dealer and the activity log).
     */
    public function cancel(BranchOrderRequest $request, ?User $user = null, ?string $reason = null): void
    {
        $user ??= auth()->user();
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;

        DB::transaction(function () use ($request, $user, $reason) {
            $request = BranchOrderRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless($request->status === 'pending', 422, 'This order was already decided — it can no longer be cancelled.');
            abort_unless(self::cancellableBy($request, $user), 403, 'Only a pending Order Form stock request can be cancelled, by the branch that placed it.');

            $request->update([
                'status' => 'cancelled',
                'cancelled_by' => $user->id,
                'cancelled_at' => Carbon::now(),
                'decision_note' => $reason,
            ]);
        });

        \App\Services\Activity\ActivityLogger::log('orders', 'cancelled',
            'Order ' . $request->request_no . ' cancelled by the ordering branch' . ($reason ? ': ' . $reason : ''), [
                'subject' => $request,
                'details' => ['order' => $request->request_no, 'branch_id' => $request->branch_id, 'reason' => $reason,
                    'grand_total' => (float) $request->grand_total],
            ]);
    }

    /**
     * Give back what an order charged at submission — on REJECTION only (a dealer's own cancel
     * refunds nothing): the branch wallet for a digi-cash stock order (whole total) or a customised
     * order's wallet share, and the cash-stock share of a customised order. Returns whether
     * anything was refunded.
     */
    protected function refundPayment(BranchOrderRequest $request, ?int $actorId): bool
    {
        $walletRefund = $request->isCustomize()
            ? (float) $request->pay_wallet
            : ($request->payment_type === 'digi_cash' ? (float) $request->grand_total : 0.0);
        if ($walletRefund > 0) {
            Branch::where('id', $request->branch_id)->increment('digi_cash_balance', $walletRefund);
        }
        $cashRefund = $request->isCustomize() ? (float) $request->pay_cash : 0.0;
        if ($cashRefund > 0) {
            $this->creditCashStock($request->branch_id, $cashRefund, $request->id, $actorId);
        }

        // Coins not yet collected are simply not collected; already-collected coins stay
        // in the branch stock for the distributor to hand back to the customer.
        if ($request->sales_return_id && ($sr = $request->salesReturn) && $sr->status === SalesReturn::STATUS_PENDING) {
            app(SalesReturnService::class)->cancel($sr);
        }

        return $walletRefund > 0 || $cashRefund > 0;
    }

    /** Server-side price of one line from the catalog product + live rate. Cash = rupee value. */
    public function priceLine(CatalogProduct $cp, float $weight, ?LiveRate $rate): array
    {
        if ($cp->material === 'cash') {
            $total = round($weight, 2);

            return [
                'rate' => 1.0, 'making_charge_pct' => 0.0, 'wastage_charge_pct' => 0.0,
                'hallmark_charge' => 0.0, 'gst_pct' => 0.0,
                'subtotal' => $total, 'gst' => 0.0, 'line_total' => $total,
            ];
        }

        $per = $cp->material === 'silver' ? (float) ($rate->silver ?? 0) : (float) ($rate->gold ?? 0);
        $matValue = $weight * $per;
        $making = $matValue * (float) $cp->making_charge_pct / 100;
        $wastage = $matValue * (float) $cp->wastage_charge_pct / 100;
        $hallmark = (float) $cp->hallmark_charge;
        $subtotal = $matValue + $making + $wastage + $hallmark;
        $gst = $subtotal * (float) $cp->gst_pct / 100;

        return [
            'rate' => round($per, 2),
            'making_charge_pct' => (float) $cp->making_charge_pct,
            'wastage_charge_pct' => (float) $cp->wastage_charge_pct,
            'hallmark_charge' => round($hallmark, 2),
            'gst_pct' => (float) $cp->gst_pct,
            'subtotal' => round($subtotal, 2),
            'gst' => round($gst, 2),
            'line_total' => round($subtotal + $gst, 2),
        ];
    }

    protected function nextRequestNo(): string
    {
        $n = (int) BranchOrderRequest::max('id') + 1;

        return 'ORD-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
