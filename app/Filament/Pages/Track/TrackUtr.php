<?php

namespace App\Filament\Pages\Track;

use App\Models\AdvanceBookingPayment;
use App\Models\BranchOrderRequest;
use App\Models\BranchPayoutRequest;
use App\Models\SalesInvoice;
use App\Services\BranchOrderService;
use Filament\Forms;
use Filament\Forms\Form;

/**
 * Track UTR Number (board 2026-12-02) — the bank reference (UTR / URN) a dealer attached to an
 * order request in, the full flow out: request, approval and billing. Head Office and the
 * support desk use it to check a payment against the bank record; dealers do not see it.
 */
class TrackUtr extends TrackPage
{
    protected static ?string $navigationIcon = 'heroicon-o-hashtag';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Track UTR Number';

    protected static ?string $title = 'Track UTR Number';

    protected static ?string $slug = 'track-utr';

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isDistributor();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\TextInput::make('query')
                    ->label('UTR / URN number')
                    ->required(),
            ]),
        ])->statePath('data');
    }

    public function lookup(): void
    {
        $utr = BranchOrderService::normalizeUrn($this->form->getState()['query'] ?? '');
        $this->sections = [];
        $this->searched = true;
        if ($utr === null) {
            return;
        }

        $key = BranchOrderService::urnKey($utr);
        $orders = BranchOrderRequest::where('urn_key', $key)
            ->with(['branch', 'requester', 'approver', 'lines', 'events.branch', 'events.toBranch', 'events.user'])
            ->orderBy('id')->get();

        if ($orders->count() > 1) {
            $this->sections[] = ['heading' => __('Orders paid by :utr', ['utr' => $utr]),
                'columns' => [__('Order #'), __('Branch'), __('Requested'), __('Order value'), __('Paid on this UTR'), __('Status')],
                'rows' => $orders->map(fn ($o) => [
                    $o->request_no, $o->branch?->name, $o->created_at?->format('d M Y H:i'), $this->money($o->grand_total),
                    $o->urn_amount !== null ? $this->money($o->urn_amount) : '—', ucfirst((string) $o->status),
                ])->all()];
        }

        foreach ($orders as $o) {
            $invoices = SalesInvoice::whereIn('id', $o->lines->pluck('sales_invoice_id')->filter()->unique())->get()->keyBy('id');
            $decided = in_array($o->status, ['approved', 'delivered', 'billed', 'in_transit'], true);

            $steps = [
                ['title' => __('Requested'), 'when' => $o->created_at?->format('d M Y H:i'), 'where' => $o->branch?->name,
                    'note' => trim(($o->requester?->name ? $o->requester->name . ' · ' : '') . $o->typeLabel() . ' · ₹' . $this->money($o->grand_total)
                        . ' · ' . BranchOrderRequest::paymentLabel($o->payment_type)
                        . ($o->urn_amount !== null ? ' · ' . __('paid') . ' ₹' . $this->money($o->urn_amount) : ''))],
                ['title' => match ($o->status) {
                    'rejected' => __('Rejected'), 'cancelled' => __('Cancelled'), default => __('Approved'),
                },
                    'done' => $decided || in_array($o->status, ['rejected', 'cancelled'], true),
                    'when' => ($o->approved_at ?? $o->cancelled_at)?->format('d M Y H:i'),
                    'where' => $o->approver ? ($o->decidedByDealer() ? __('Dealer') : __('Head Office')) : null,
                    'note' => trim(($o->approver?->name ?? '') . ($o->decision_note ? ' · ' . $o->decision_note : '')) ?: ($decided ? null : __('Waiting for a decision'))],
            ];
            foreach ($o->events as $e) {
                $steps[] = ['title' => ucfirst(str_replace('_', ' ', (string) $e->action)), 'when' => $e->created_at?->format('d M Y H:i'),
                    'where' => trim(($e->branch?->name ?? '') . ($e->toBranch ? ' → ' . $e->toBranch->name : '')) ?: null,
                    'note' => trim(($e->user?->name ?? '') . ($e->note ? ' · ' . $e->note : '')) ?: null];
            }
            $steps[] = ['title' => __('Billed'), 'done' => $invoices->isNotEmpty(),
                'when' => $o->lines->max('billed_at') ? \Illuminate\Support\Carbon::parse($o->lines->max('billed_at'))->format('d M Y H:i') : null,
                'note' => $invoices->isNotEmpty()
                    ? $invoices->map(fn ($i) => $i->invoice_no . ' · ₹' . $this->money($i->grand_total))->implode(', ')
                    : ($decided ? __('Stock given on approval — no separate bill') : null)];

            $this->sections[] = ['heading' => __('Order') . ' ' . $o->request_no . ' — ' . __('road map'), 'timeline' => $steps];

            $this->sections[] = ['heading' => __('Order') . ' ' . $o->request_no, 'kv' => [
                __('UTR / URN number') => $o->urn_no,
                __('Paid on this UTR') => $o->urn_amount !== null ? '₹' . $this->money($o->urn_amount) : null,
                __('Shared with') => $o->urnNote(),
                __('Branch') => $o->branch?->pickLabel(),
                __('Requested by') => $o->requester?->name,
                __('Requested on') => $o->created_at?->format('d M Y H:i'),
                __('Type') => $o->typeLabel(),
                __('Payment') => BranchOrderRequest::paymentLabel($o->payment_type),
                __('Payment remarks') => $o->payment_remarks,
                __('Order value') => '₹' . $this->money($o->grand_total),
                __('GST') => '₹' . $this->money($o->gst_total),
                __('Status') => ucfirst((string) $o->status),
                __('Decided by') => $o->approver?->name,
                __('Decided on') => $o->approved_at?->format('d M Y H:i'),
                __('Decision note') => $o->decision_note,
            ]];

            $this->sections[] = ['heading' => __('Items of') . ' ' . $o->request_no,
                'columns' => [__('Item'), __('Metal'), __('Weight / qty'), __('Rate'), __('Line total'), __('Bill'), __('Billed on')],
                'rows' => $o->lines->map(fn ($l) => [
                    $l->description, strtoupper((string) $l->material), rtrim(rtrim(number_format((float) $l->weight, 4), '0'), '.'),
                    $this->money($l->rate), $this->money($l->line_total),
                    $invoices[$l->sales_invoice_id]->invoice_no ?? '—',
                    $l->billed_at ? \Illuminate\Support\Carbon::parse($l->billed_at)->format('d M Y') : '—',
                ])->all()];
        }

        // Advance booking top-ups paid with this UTR.
        $payments = AdvanceBookingPayment::where('urn_key', $key)->with('booking.branch')->get();
        if ($payments->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Advance booking payments'),
                'columns' => [__('Booking #'), __('Branch'), __('For'), __('Paid on'), __('Amount'), __('Booking status')],
                'rows' => $payments->map(fn ($p) => [
                    $p->booking?->booking_no, $p->booking?->branch?->name, ucfirst((string) $p->booking?->kind), $this->dmy($p->paid_on),
                    $this->money($p->amount), ucfirst((string) $p->booking?->status),
                ])->all()];
        }

        // A branch payout Head Office paid with this bank reference.
        $payouts = BranchPayoutRequest::where('payment_ref', $utr)->with('branch')->get();
        if ($payouts->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Branch payouts paid with this reference'),
                'columns' => [__('Branch'), __('Amount'), __('Status'), __('Paid on')],
                'rows' => $payouts->map(fn ($p) => [
                    $p->branch?->name, $this->money($p->amount), ucfirst((string) $p->status), $p->paid_at ? $this->dmy($p->paid_at) : '—',
                ])->all()];
        }
    }
}
