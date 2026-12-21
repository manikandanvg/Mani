<?php

namespace App\Services;

use App\Models\AdvanceBooking;
use App\Models\AdvanceBookingPayment;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Advance bookings (board 2026-12-02). The dealer books gold, silver or cash stock with a
 * purpose and a target amount, and tops the booking up as the customer pays; Head Office holds
 * the fund. Approval is possible only once the whole target is collected: the stock is then
 * allocated to the branch like a Head Office order, priced at the rate of the APPROVAL day.
 * A rejection returns everything collected to the branch Digi cash.
 */
class AdvanceBookingService
{
    /**
     * @param array $data branch_id, kind, catalog_product_id? (gold / silver), purpose, target_amount,
     *                    amount, urn_no, paid_on?, requested_by?
     */
    public function create(array $data): AdvanceBooking
    {
        $kind = (string) ($data['kind'] ?? '');
        abort_unless(isset(AdvanceBooking::BOOKABLE[$kind]), 422, 'An advance booking is for cash stock only.');
        $target = round((float) ($data['target_amount'] ?? 0), 2);
        abort_if($target <= 0, 422, 'Enter the amount to be collected.');
        // Board 2026-12-09: the booker's name and phone take the place of the free "purpose".
        abort_if(blank($data['booker_name'] ?? null) && blank($data['purpose'] ?? null), 422, 'Enter the name of the person booking.');

        $cp = $kind === 'cash'
            ? CatalogProduct::where('material', 'cash')->where('is_active', true)->orderBy('id')->first()
            : CatalogProduct::where('material', $kind)->whereKey((int) ($data['catalog_product_id'] ?? 0))->first();
        abort_if(! $cp, 422, $kind === 'cash' ? 'No cash-stock item is set up in the catalog.' : 'Pick the ' . $kind . ' item being booked.');
        abort_if($kind !== 'cash' && $cp->unitWeight() <= 0, 422, 'The selected item has no per-piece weight — pick a coin / bar.');

        // Board 2026-12-08: booked against a scheme — its minimum × 1 … 10 — with at least 10 %
        // of that value paid as the advance.
        $plan = null;
        if (filled($data['plan_id'] ?? null)) {
            $plan = \App\Models\Plan::where('is_active', true)->whereKey((int) $data['plan_id'])->first();
            abort_if(! $plan, 422, 'Pick the scheme being booked.');
            // Board 2026-12-09: any value from the scheme minimum upwards (was: minimum × 1 … 10 only).
            abort_if(($why = AdvanceBooking::valueBlock($plan, $target)) !== null, 422, (string) $why);
            $advance = AdvanceBooking::advanceFor($target);
            abort_if(round((float) ($data['amount'] ?? 0), 2) + 0.004 < $advance, 422,
                'The advance is at least ' . AdvanceBooking::ADVANCE_PCT . ' % of the value booked — ₹' . Money::group($advance) . '.');
        }

        // Board 2026-12-09: "Stock items expected to purchase" — a dummy cart of what the booker plans
        // to buy later, so Head Office can prepare the stock once the booking is complete. It is
        // only recorded: not priced, not checked against the value booked, not allocated.
        $items = AdvanceBooking::cleanItems($data['items'] ?? []);

        return DB::transaction(function () use ($data, $kind, $target, $cp, $plan, $items) {
            $booking = AdvanceBooking::create([
                'booking_no' => 'ADV-' . str_pad((string) ((int) AdvanceBooking::max('id') + 1), 6, '0', STR_PAD_LEFT),
                'branch_id' => (int) $data['branch_id'],
                'kind' => $kind,
                'catalog_product_id' => $cp->id,
                'plan_id' => $plan?->id,
                'purpose' => filled($data['purpose'] ?? null) ? mb_substr(trim((string) $data['purpose']), 0, 255) : null,
                'booker_name' => filled($data['booker_name'] ?? null) ? mb_substr(trim((string) $data['booker_name']), 0, 150) : null,
                'booker_phone' => filled($data['booker_phone'] ?? null) ? mb_substr(preg_replace('/[^0-9+]/', '', (string) $data['booker_phone']), 0, 20) : null,
                'booker_area' => filled($data['booker_area'] ?? null) ? mb_substr(trim((string) $data['booker_area']), 0, 150) : null,
                'items' => $items ?: null,
                'documents' => array_values(array_filter((array) ($data['documents'] ?? []))) ?: null,
                'target_amount' => $target,
                'status' => AdvanceBooking::STATUS_OPEN,
                'requested_by' => $data['requested_by'] ?? auth()->id(),
            ]);
            $this->topUp($booking, (float) ($data['amount'] ?? 0), $data['urn_no'] ?? null, $data['paid_on'] ?? null, null, $booking->requested_by,
                $data['attachment'] ?? null);

            return $booking->fresh();
        });
    }

    /** Add money to an open booking. Every top-up carries its own bank reference, used once. */
    public function topUp(AdvanceBooking $booking, float $amount, ?string $urn, $paidOn = null, ?string $note = null, ?int $userId = null,
        ?string $attachment = null): AdvanceBookingPayment
    {
        $amount = round($amount, 2);
        $urn = BranchOrderService::normalizeUrn($urn);
        abort_if($amount <= 0, 422, 'Enter the amount paid.');
        abort_if($urn === null, 422, 'Enter the UTR / URN number of the payment.');
        abort_if(($why = BranchOrderService::urnFormatProblem($urn)) !== null, 422, (string) $why);

        return DB::transaction(function () use ($booking, $amount, $urn, $paidOn, $note, $userId, $attachment) {
            $booking = AdvanceBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless($booking->status === AdvanceBooking::STATUS_OPEN, 422, 'This booking is closed.');
            abort_if($amount > $booking->balance() + 0.004, 422, 'Only ₹' . Money::group($booking->balance()) . ' is left to collect on ' . $booking->booking_no . '.');
            abort_if(AdvanceBookingPayment::where('urn_key', BranchOrderService::urnKey($urn))->exists(), 422, 'UTR / URN number ' . $urn . ' was already used on an advance booking.');
            abort_if(BranchOrderService::urnOrders($urn)->isNotEmpty(), 422, 'UTR / URN number ' . $urn . ' was already used on an order request.');

            $payment = AdvanceBookingPayment::create([
                'advance_booking_id' => $booking->id,
                'amount' => $amount,
                'urn_no' => $urn,
                'paid_on' => $paidOn ? Carbon::parse($paidOn)->toDateString() : Carbon::today()->toDateString(),
                'note' => $note ?: null,
                'attachment' => $attachment ?: null,
                'created_by' => $userId ?? auth()->id(),
            ]);
            $booking->increment('paid_amount', $amount);

            if ($booking->fresh()->isFullyPaid()) {
                DB::afterCommit(fn () => Notifier::admins(
                    'Advance booking fully collected — ' . $booking->booking_no,
                    ($booking->branch?->name ?? 'A branch') . ' has collected ₹' . Money::group((float) $booking->target_amount) . '. It is ready for approval.',
                    \App\Filament\Resources\AdvanceBookingResource::getUrl('index'),
                    'order',
                ));
            }

            return $payment;
        });
    }

    /** The gold / silver items a booking may list: every active coin / bar of the catalogue. */
    public static function itemOptions(): array
    {
        return CatalogProduct::where('is_active', true)->whereIn('material', ['gold', 'silver'])
            ->where('default_weight', '>', 0)->orderBy('material')->orderBy('default_weight')->get()
            ->reject(fn (CatalogProduct $cp) => (bool) $cp->is_custom_order)
            ->mapWithKeys(fn (CatalogProduct $cp) => [$cp->id => $cp->code . ' — ' . \App\Support\Translatable::pick($cp->name)
                . ' (' . strtoupper((string) $cp->material) . ')'])->all();
    }

    /**
     * What an approval today would give: cash = the whole fund as cash stock; gold / silver =
     * the whole pieces the fund buys at today's price, the rest to the branch Digi cash.
     *
     * @return array{pieces: float, weight: float, rate: float, unit_price: float, value: float, remainder: float}
     */
    public function quote(AdvanceBooking $booking): array
    {
        $paid = round((float) $booking->paid_amount, 2);
        $cp = $booking->catalogProduct;
        if (! $cp || $booking->kind === 'cash') {
            return ['pieces' => $paid, 'weight' => $paid, 'rate' => 1.0, 'unit_price' => 1.0, 'value' => $paid, 'remainder' => 0.0];
        }
        $rate = LiveRate::latestFor('IN') ?? LiveRate::query()->latest('id')->first();
        $orders = app(BranchOrderService::class);
        $unit = $cp->unitWeight();
        $price = (float) $orders->priceLine($cp, $unit, $rate)['line_total'];
        $pieces = $price > 0 ? (float) floor(($paid + 0.004) / $price) : 0.0;
        $weight = round($pieces * $unit, 4);
        $value = $pieces > 0 ? (float) $orders->priceLine($cp, $weight, $rate)['line_total'] : 0.0;
        if ($value > $paid + 0.004 && $pieces > 0) {   // rounding of the combined line
            $pieces--;
            $weight = round($pieces * $unit, 4);
            $value = $pieces > 0 ? (float) $orders->priceLine($cp, $weight, $rate)['line_total'] : 0.0;
        }

        return ['pieces' => $pieces, 'weight' => $weight, 'rate' => (float) ($booking->kind === 'silver' ? $rate?->silver : $rate?->gold),
            'unit_price' => round($price, 2), 'value' => round($value, 2), 'remainder' => max(0.0, round($paid - $value, 2))];
    }

    /** Head Office approves a fully collected booking: the stock is allocated to the branch. */
    public function approve(AdvanceBooking $booking, ?User $by = null, ?string $note = null): AdvanceBooking
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport(), 403, 'An advance booking is approved by Head Office only.');

        $booking = DB::transaction(function () use ($booking, $by, $note) {
            $booking = AdvanceBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless($booking->status === AdvanceBooking::STATUS_OPEN, 422, 'This booking is already ' . $booking->status . '.');
            abort_unless($booking->isFullyPaid(), 422, '₹' . Money::group($booking->balance()) . ' is still to be collected — it cannot be approved yet.');

            $q = $this->quote($booking);
            abort_if($q['pieces'] <= 0, 422, 'The fund does not cover one piece of the booked item at today\'s rate.');

            $order = app(BranchOrderService::class)->allocate([
                'branch_id' => $booking->branch_id,
                'lines' => [['catalog_product_id' => $booking->catalog_product_id, 'weight' => $q['weight']]],
                'payment_type' => 'others',
                'payment_remarks' => 'Advance booking ' . $booking->booking_no . ' — ' . ($booking->booker_name ?: $booking->purpose),
            ], $by);

            if ($q['remainder'] > 0) {
                Branch::where('id', $booking->branch_id)->increment('digi_cash_balance', $q['remainder']);
            }
            $booking->update([
                'status' => AdvanceBooking::STATUS_APPROVED,
                'order_request_id' => $order->id,
                'rate' => $q['rate'],
                'pieces' => $q['pieces'],
                'grams' => $booking->kind === 'cash' ? null : $q['weight'],
                'refunded_amount' => $q['remainder'] > 0 ? $q['remainder'] : null,
                'decision_note' => $note ?: null,
                'decided_by' => $by->id,
                'decided_at' => Carbon::now(),
            ]);

            return $booking;
        });

        Notifier::to(
            $booking->branch?->distributorUser?->memberAccount,
            'order',
            'Advance booking approved — ' . $booking->booking_no,
            'Head Office approved your booking of ₹' . Money::group((float) $booking->paid_amount) . '. The stock has been added to your branch'
                . ((float) $booking->refunded_amount > 0 ? '; ₹' . Money::group((float) $booking->refunded_amount) . ' went to your branch Digi cash.' : '.'),
            route: '/wallet',
        );

        return $booking;
    }

    /** Head Office rejects an open booking: everything collected returns to the branch Digi cash. */
    public function reject(AdvanceBooking $booking, string $reason, ?User $by = null): AdvanceBooking
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport(), 403, 'An advance booking is rejected by Head Office only.');
        abort_if(blank($reason), 422, 'Give the reason for the rejection.');

        $booking = DB::transaction(function () use ($booking, $reason, $by) {
            $booking = AdvanceBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless($booking->status === AdvanceBooking::STATUS_OPEN, 422, 'This booking is already ' . $booking->status . '.');

            $refund = round((float) $booking->paid_amount, 2);
            if ($refund > 0) {
                Branch::where('id', $booking->branch_id)->increment('digi_cash_balance', $refund);
            }
            $booking->update([
                'status' => AdvanceBooking::STATUS_REJECTED,
                'refunded_amount' => $refund,
                'decision_note' => mb_substr(trim($reason), 0, 255),
                'decided_by' => $by->id,
                'decided_at' => Carbon::now(),
            ]);

            return $booking;
        });

        Notifier::to(
            $booking->branch?->distributorUser?->memberAccount,
            'order',
            'Advance booking rejected — ' . $booking->booking_no,
            'Reason: ' . $booking->decision_note . '. ₹' . Money::group((float) $booking->refunded_amount) . ' was returned to your branch Digi cash.',
            route: '/wallet',
        );

        return $booking;
    }
}
