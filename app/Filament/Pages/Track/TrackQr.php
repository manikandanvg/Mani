<?php

namespace App\Filament\Pages\Track;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\ContractSettlement;
use App\Models\DigiWithdrawal;
use App\Models\MemberContract;
use App\Models\RdSettlement;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\SalesReturn;
use App\Services\Redeem\RedemptionService;
use Filament\Forms;
use Filament\Forms\Form;

/**
 * Track QR — a redeemable-stock QR code in (or its invoice, redemption invoice, contract, or
 * the owner's code / phone — then the list to pick from), the QR's life out: the Support
 * check (can it be redeemed, where, and if not why), road map, worth, WhatsApp delivery, OTP,
 * redemption branch, tax invoice, restock, the settlement it was issued for and its log.
 */
class TrackQr extends TrackPage
{
    protected static ?string $navigationIcon = 'heroicon-o-qr-code';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Track QR';

    protected static ?string $title = 'Track QR';

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\TextInput::make('query')
                    ->label('QR code / invoice # / contract # / distributor code or phone')
                    ->required(),
            ]),
        ])->statePath('data');
    }

    /** What a QR is — billing, Gold Saving renewal or settlement (board 2026-11-15). */
    public static function kindLabel(RedeemableQr $qr): string
    {
        $kind = $qr->kind;
        if (! $kind) {
            if ($qr->source === RedeemableQr::SOURCE_LEGACY) {
                return __('Old-system QR');
            }
            // rows from before the column existed: the first QR of a bond is its billing QR
            $kind = $qr->bond_id && RedeemableQr::where('bond_id', $qr->bond_id)->where('id', '<', $qr->id)->exists() ? 'renewal' : 'billing';
        }

        return match ($kind) {
            'settlement' => __('Settlement QR'),
            'renewal' => __('Gold Saving renewal QR'),
            default => __('Billing QR'),
        };
    }

    /** A row of a list was clicked: that QR by its id (two QRs can share one code). */
    public ?int $pickedId = null;

    public function pick(string $value): void
    {
        $this->pickedId = (int) $value;
        $this->lookup();
    }

    /** Several QRs matched: a list to pick from, each with its owner and what it is doing now. */
    protected function listSection(string $heading, $qrs): array
    {
        $held = SalesReturn::whereIn('redeemable_qr_id', $qrs->pluck('id'))->where('status', SalesReturn::STATUS_QR_APPROVAL)->pluck('return_no', 'redeemable_qr_id');

        return ['heading' => $heading,
            'columns' => [__('QR code'), __('Owner'), __('Type'), __('Metal'), __('Gram worth'), __('Cash worth'), __('Status'), __('Sent on WhatsApp'), __('Generated at'), __('Redeemed at'), __('Redeem branch')],
            'rows' => $qrs->map(fn ($r) => [
                $r->qr_code, $r->member ? $r->member->member_code . ' — ' . $r->member->name : null,
                static::kindLabel($r), strtoupper((string) $r->qr_mode), number_format((float) $r->gram_worth, 4),
                $this->money($r->cash_worth),
                isset($held[$r->id]) ? __('Pending — on sales return :no, awaiting Head Office', ['no' => $held[$r->id]]) : ucfirst((string) $r->status),
                $r->qr_sent ? ($r->sent_at?->format('d M Y') ?? __('Yes')) : __('No'),
                trim(($r->branch?->name ?? '—') . ' · ' . $this->dmy($r->created_at)),
                $r->redeemed_at?->format('d M Y H:i'), $r->redeemBranch?->name,
            ])->all(),
            'pick' => $qrs->pluck('id')->all()];
    }

    /** An old-system Digi withdrawal request carries a QR code too (Pending Gold QR, route DIGIWD). */
    protected function digiWithdrawalSections(string $q): array
    {
        $branch = static::dealerBranchId();
        $rows = DigiWithdrawal::with(['member.branch', 'decidedBy'])->where('qr_code', $q)
            ->when($branch, fn ($qq, $b) => $qq->whereHas('member', fn ($m) => $m->where('branch_id', $b)))->get();
        $sections = [];
        foreach ($rows as $d) {
            $finding = match (true) {
                $d->status === 'pending' => ['level' => 'warn', 'title' => __('Old-system Digi withdrawal (cash QR) — awaiting Head Office'),
                    'note' => __('Nothing has moved yet. Head Office sends it to the cash wallet or to the Digi-gold purse (Pending Cash QR).')],
                $d->decision === DigiWithdrawal::DECISION_DIGI => ['level' => 'ok', 'title' => __('Sent to the Digi-gold purse on :d', ['d' => MemberTrail::dt($d->decided_at)]),
                    'note' => number_format((float) $d->gold_wt, 4) . ' g ' . __('credited to the distributor\'s Digi Market purse.')],
                $d->decision === DigiWithdrawal::DECISION_CASH => ['level' => 'ok', 'title' => __('Sent to the cash wallet on :d', ['d' => MemberTrail::dt($d->decided_at)]),
                    'note' => '₹' . $this->money($d->worth) . ' ' . __('credited to the distributor\'s cash wallet.')],
                default => ['level' => 'info', 'title' => __('Status') . ': ' . ucfirst((string) $d->status), 'note' => $d->remarks],
            };
            $sections[] = ['heading' => __('Support check'), 'findings' => [$finding],
                'links' => array_values(array_filter([static::trackLink(TrackDistributor::class, __('Track Distributor'), $d->member?->member_code)]))];
            $sections[] = ['heading' => __('Old-system Digi withdrawal request'), 'kv' => [
                __('QR code') => $d->qr_code,
                __('Distributor') => $d->member ? $d->member->member_code . ' — ' . $d->member->name : null,
                __('Branch') => $d->member?->branch?->name,
                __('Gold (g)') => number_format((float) $d->gold_wt, 4),
                __('Worth') => $this->money($d->worth),
                __('Rate / g') => $this->money($d->rate),
                __('Asked on') => $this->dmy($d->created_at),
                __('Status') => ucfirst((string) $d->status),
                __('Decision') => match ($d->decision) {
                    DigiWithdrawal::DECISION_DIGI => __('Sent to the Digi-gold purse'), DigiWithdrawal::DECISION_CASH => __('Sent to the cash wallet'), default => null,
                },
                __('Decided on') => $d->decided_at?->format('d M Y H:i'),
                __('Decided by') => $d->decidedBy?->name,
                __('Remarks') => $d->remarks,
            ]];
        }

        return $sections;
    }

    /**
     * The desk's answer for one QR: can it be redeemed, where, and if not — why. Read from the
     * same checks Redeem QR itself runs (RedemptionService).
     */
    protected function check(RedeemableQr $qr, ?RedemptionInvoice $inv, bool $modeA): array
    {
        $svc = app(RedemptionService::class);
        $f = [];
        $add = function (string $level, string $title, ?string $note = null) use (&$f) {
            $f[] = ['level' => $level, 'title' => $title, 'note' => $note];
        };
        $legacy = $qr->source === RedeemableQr::SOURCE_LEGACY;

        $why = $svc->redeemedBefore($qr);
        $waiting = $why === null && $qr->status === 'pending' ? $svc->awaitingSalesReturn($qr) : null;
        $expo = $why === null && $qr->status === 'pending' ? \App\Models\ExpoEntryItem::holdOnQr($qr) : null;
        if ($qr->status === 'cancelled') {
            $add('bad', __('Cancelled — this QR can no longer be redeemed'));
        } elseif ($why !== null) {
            $add($qr->status === 'redeemed' ? 'info' : 'bad', $why,
                $qr->status === 'redeemed' ? null : __('The QR still reads pending, but Redeem QR will refuse it for this reason.'));
        } elseif ($waiting !== null) {
            $add('warn', __('On sales return :no — awaiting Head Office approval', ['no' => $waiting]),
                __('It cannot be redeemed until Head Office approves or rejects that return.'));
        } elseif ($expo !== null) {
            $add('warn', $expo);
        } elseif ($qr->status === 'pending') {
            $add('ok', __('Not redeemed yet — it can be redeemed'));
        } else {
            $add('info', __('Status') . ': ' . ucfirst((string) $qr->status));
        }

        // where
        if ($qr->status === 'pending' && $why === null) {
            if ($qr->kind === 'settlement') {
                $only = (int) ($qr->only_branch_id ?? 0);
                $only = $only ? (int) (Branch::settlementBranchId($only) ?: $only) : 0;
                $add('info', __('Settlement QR — redeemed on Redeem QR, or taken back on Sales Returns'),
                    __('At') . ' ' . (($only ? Branch::whereKey($only)->value('name') : null) ?: __('the dealer branch of the contract')) . ' ' . __('or at Head Office.')
                    . ' ' . __('The branch that billed the contract may also take it back on Sales Returns.'));
            } elseif ($modeA) {
                $add('info', __('Redeemable only at the billing branch: :b', ['b' => $qr->bond?->branch?->name ?? $qr->branch?->name ?? '—']),
                    __('A gold / silver purchase bill is handed over by the branch that billed it.'));
            } else {
                $add('info', __('Redeemable at any dealer branch or at Head Office'),
                    __('An Area Distributor branch cannot redeem it for stock.'));
            }
        }

        $add('info', __('Worth :a — :g g :m', ['a' => '₹' . $this->money($qr->cash_worth), 'g' => number_format((float) $qr->gram_worth, 4), 'm' => $qr->qr_mode]),
            ($qr->frozen_rate ? __('Price frozen at') . ' ₹' . $this->money($qr->frozen_rate) . ' / g' . ($qr->priced_on ? ' (' . $this->dmy($qr->priced_on) . ')' : '') : null)
            ?: ($legacy ? __('Old-system QR — redeemed at the metal price of its own date.') : null));

        if (! $qr->member) {
            $add('warn', __('No owner is linked to this QR'));
        }
        if ($qr->status === 'pending') {
            if ($qr->qr_sent) {
                $add('info', __('Sent to the owner on WhatsApp on :d', ['d' => $qr->sent_at?->format('d M Y H:i') ?? '—']),
                    $qr->member ? MemberTrail::phone($qr->member) : null);
            } else {
                $add('warn', __('Not sent to the owner on WhatsApp'), $legacy ? __('Old-system QR — carried over, never sent from this system.') : null);
            }
            if ($qr->otp_sent_at) {
                $add('info', __('A redemption OTP was sent on :d', ['d' => \Illuminate\Support\Carbon::parse($qr->otp_sent_at)->format('d M Y H:i')]),
                    __('A branch started redeeming it then; it was not completed.'));
            }
        }

        if ($inv) {
            $order = $inv->restockOrder;
            $restocked = $order && in_array($order->status, ['approved', 'delivered', 'billed', 'in_transit'], true);
            if ($restocked || $inv->legacy_restock) {
                $add('ok', $restocked ? __('Stock restored to :b — restock order :no', ['b' => $inv->branch?->name ?? '—', 'no' => $order->request_no]) : __('Restocked in the old system'));
            } elseif ($order) {
                $add('warn', __('Restock order :no is :s', ['no' => $order->request_no, 's' => ucfirst((string) $order->status)]),
                    __('The redeeming branch has not got its stock back yet.'));
            } else {
                $add('info', __('No restock order raised yet by :b', ['b' => $inv->branch?->name ?? '—']));
            }
        }

        return $f;
    }

    public function lookup(): void
    {
        $q = trim((string) ($this->form->getState()['query'] ?? ''));
        $this->sections = [];
        $this->searched = true;
        $picked = $this->pickedId;
        $this->pickedId = null;

        $base = RedeemableQr::query()
            ->when(static::dealerBranchId(), fn ($qq, $b) => $qq
                ->where(fn ($w) => $w->where('branch_id', $b)->orWhere('redeem_branch_id', $b)))
            ->with(['member.branch', 'branch', 'redeemBranch', 'bond.plan', 'bond.branch']);

        $heading = __('QRs with code :no', ['no' => $q]);
        if ($picked) {
            $matches = (clone $base)->whereKey($picked)->get();
        } else {
            $matches = (clone $base)->where('qr_code', $q)->get();
            if ($matches->isEmpty()) {
                $heading = __('QRs on invoice :no', ['no' => $q]);
                $matches = (clone $base)->where('invoice_no', $q)->latest()->limit(50)->get();
            }
            if ($matches->isEmpty()) {
                // a redemption invoice number (a cancelled one too)
                $ids = RedemptionInvoice::withTrashed()->where('invoice_no', $q)->pluck('redeemable_qr_id')->filter();
                if ($ids->isNotEmpty()) {
                    $heading = __('QRs redeemed on invoice :no', ['no' => $q]);
                    $matches = (clone $base)->whereIn('id', $ids)->get();
                }
            }
            if ($matches->isEmpty()) {
                $bondIds = MemberContract::where('contract_no', $q)->whereNotNull('bond_id')->pluck('bond_id');
                if ($bondIds->isNotEmpty()) {
                    $heading = __('QRs of contract :no', ['no' => $q]);
                    $matches = (clone $base)->whereIn('bond_id', $bondIds)->latest()->limit(100)->get();
                }
            }
            if ($matches->isEmpty()) {
                // a distributor code / phone / name: every QR of theirs
                $members = MemberTrail::search($q, static::dealerBranchId());
                if ($members->isNotEmpty() && $members->count() <= 10) {
                    $heading = __('QRs of :who', ['who' => $members->count() === 1 ? $members->first()->member_code . ' — ' . $members->first()->name : $q]);
                    $matches = (clone $base)->whereIn('member_id', $members->pluck('id'))->latest()->limit(300)->get();
                }
            }
        }

        if ($matches->isEmpty()) {
            $this->sections = $picked ? [] : $this->digiWithdrawalSections($q);

            return;
        }

        if ($matches->count() > 1) {
            $this->sections[] = $this->listSection($heading, $matches);

            return;
        }

        $qr = $matches->first();
        if ($picked) {
            $this->data['query'] = $qr->qr_code;
        }

        $inv = RedemptionInvoice::where('redeemable_qr_id', $qr->id)->with(['branch', 'lines', 'restockOrder.approver'])->first();
        $order = $inv?->restockOrder;
        $restocked = $order && in_array($order->status, ['approved', 'delivered', 'billed', 'in_transit'], true);
        $place = fn ($b) => $b ? $b->pickLabel() : null;
        // Mode A — a gold / silver purchase bill: only the billing branch. Never an old-system QR.
        $branchLocked = $qr->bond?->plan && $qr->source !== RedeemableQr::SOURCE_LEGACY
            ? app(RedemptionService::class)->isMetalPurchasePlan($qr->bond->plan) : false;
        $contract = $qr->bond_id ? MemberContract::with('plan')->where('bond_id', $qr->bond_id)->first() : null;

        $this->sections[] = ['heading' => __('Support check'), 'findings' => $this->check($qr, $inv, $branchLocked),
            'links' => array_values(array_filter([
                static::trackLink(TrackDistributor::class, __('Track Distributor'), $qr->member?->member_code),
                static::trackLink(TrackEarning::class, __('Track Earning'), $qr->member?->member_code),
                static::dealerBranchId() && $contract && (int) $contract->branch_id !== static::dealerBranchId()
                    ? null : static::trackLink(TrackContract::class, __('Track Contract'), $contract?->contract_no),
            ]))];

        // Board 2026-11-15: the QR's life as a road map.
        $this->sections[] = ['heading' => __('Road map'), 'timeline' => [
            ['title' => static::kindLabel($qr) . ' ' . __('generated'), 'when' => $qr->created_at?->format('d M Y H:i'), 'where' => $qr->branch?->name,
                'note' => strtoupper((string) $qr->qr_mode) . ' ' . number_format((float) $qr->gram_worth, 4) . ' g · ₹' . $this->money($qr->cash_worth)
                    . ($qr->invoice_no ? ' · ' . __('from invoice') . ' ' . $qr->invoice_no : '')],
            ['title' => __('Sent to the owner'), 'done' => (bool) $qr->qr_sent, 'when' => $qr->sent_at?->format('d M Y H:i'),
                'note' => $qr->qr_sent ? null : __('Not sent yet')],
            // an old-system redemption carries its invoice but not the QR's own redeemed stamp
            ['title' => __('Redeemed'), 'done' => $qr->status === 'redeemed' || (bool) $inv,
                'when' => $qr->redeemed_at?->format('d M Y H:i') ?? ($inv ? $this->dmy($inv->invoice_date) : null),
                'where' => $qr->redeemBranch?->name ?? $inv?->branch?->name,
                'note' => match (true) {
                    $qr->status === 'cancelled' => __('QR cancelled — it can no longer be redeemed'),
                    (bool) $inv => __('Redemption invoice') . ' ' . $inv->invoice_no . ' · ₹' . $this->money($inv->grand_total),
                    $qr->status === 'redeemed' => null,
                    $qr->kind === 'settlement' => __('Settlement QR — Redeem QR or Sales Returns'),
                    default => $branchLocked ? __('Redeemable only at') . ' ' . ($qr->branch?->name ?? __('the billing branch')) : __('Redeemable at any dealer'),
                }],
            ['title' => __('Stock given from'), 'done' => (bool) $inv, 'when' => $inv ? $this->dmy($inv->invoice_date) : null,
                'where' => $inv?->branch?->name,
                'note' => $inv ? $inv->lines->map(fn ($l) => rtrim(rtrim(number_format((float) $l->quantity, 3), '0'), '.') . ' × ' . $l->description)->implode(', ') : null],
            ['title' => __('Stock restored (restock)'), 'done' => $restocked || (bool) $inv?->legacy_restock,
                'when' => $restocked ? $order->approved_at?->format('d M Y H:i') : null,
                'where' => $restocked ? __('Head Office') . ' → ' . ($inv->branch?->name ?? '') : null,
                'note' => match (true) {
                    $restocked => __('Restock order') . ' ' . $order->request_no . ' ' . __('approved') . ($order->approver ? ' · ' . $order->approver->name : ''),
                    (bool) $order => __('Restock order') . ' ' . $order->request_no . ' — ' . ucfirst((string) $order->status),
                    (bool) $inv?->legacy_restock => __('Restocked in the old system'),
                    (bool) $inv => __('No restock order raised yet'),
                    default => null,
                }],
        ]];

        $this->sections[] = ['heading' => __('QR'), 'kv' => [
            __('QR code') => $qr->qr_code,
            __('Type') => static::kindLabel($qr),
            __('Metal') => strtoupper((string) $qr->qr_mode),
            __('Scheme') => $qr->bond?->plan ? trim($qr->bond->plan->code . ' — ' . (\App\Support\Translatable::pick($qr->bond->plan->name) ?? '')) : null,
            __('Generated at (branch)') => $place($qr->branch),
            __('Generated on') => $qr->created_at?->format('d M Y H:i'),
            __('Frozen price / g') => $qr->frozen_rate ? '₹' . $this->money($qr->frozen_rate) . ($qr->priced_on ? ' (' . $this->dmy($qr->priced_on) . ')' : '') : null,
            __('Where it can be redeemed') => $qr->kind === 'settlement' ? __('Sales Returns — its dealer branch or Head Office') : ($branchLocked ? __('Only at the billing branch') : __('Any dealer')),
            __('Redeemed at (branch)') => $place($qr->redeemBranch),
            __('Stock given from') => $inv ? $place($inv->branch) : null,
            __('Gram worth') => number_format((float) $qr->gram_worth, 4),
            __('Cash worth') => $this->money($qr->cash_worth),
            __('Status') => ucfirst((string) $qr->status),
            __('Source invoice') => $qr->invoice_no,
            __('Issued at branch') => $qr->branch?->name,
            __('WhatsApp sent') => $qr->qr_sent ? __('Yes') : __('No'),
            __('Sent at') => $qr->sent_at?->format('d M Y H:i'),
            __('OTP sent at') => $qr->otp_sent_at // not cast on the model — raw string
                ? \Illuminate\Support\Carbon::parse($qr->otp_sent_at)->format('d M Y H:i')
                : null,
            __('Redeemed at') => $qr->redeemed_at?->format('d M Y H:i'),
            __('Redeem branch') => $qr->redeemBranch?->name,
        ]];

        if ($qr->member) {
            $this->sections[] = ['heading' => __('Owner'), 'kv' => [
                __('Member code') => $qr->member->member_code,
                __('Name') => $qr->member->name,
                __('Phone') => MemberTrail::phone($qr->member),
                __('Status') => ucfirst((string) $qr->member->status),
                __('Branch') => $qr->member->branch?->name,
            ]];
        }

        if ($inv) {
            $this->sections[] = ['heading' => __('Items given at redemption (stock out of :b)', ['b' => $inv->branch?->name ?? '—']),
                'columns' => [__('Item'), __('Metal'), __('Pieces'), __('Weight (g)'), __('Rate'), __('Line total')],
                'rows' => $inv->lines->map(fn ($l) => [
                    $l->description, strtoupper((string) $l->material), rtrim(rtrim(number_format($l->display()['pieces'], 3), '0'), '.'),
                    number_format($l->display()['weight'] * $l->display()['pieces'], 4), $this->money($l->display()['rate']), $this->money($l->line_total),
                ])->all(),
                'totals' => [__('Total'), '', rtrim(rtrim(number_format((float) $inv->lines->sum(fn ($l) => $l->display()['pieces']), 3), '0'), '.'),
                    number_format((float) $inv->lines->sum(fn ($l) => $l->display()['weight'] * $l->display()['pieces']), 4), '', $this->money($inv->lines->sum('line_total'))]];

            if ($order) {
                $this->sections[] = ['heading' => __('Restock order (stock back to the redeeming branch)'), 'kv' => [
                    __('Order #') => $order->request_no,
                    __('Status') => ucfirst((string) $order->status),
                    __('Amount') => $this->money($order->grand_total),
                    __('Raised on') => $this->dmy($order->created_at),
                    __('Approved at') => $order->approved_at?->format('d M Y H:i'),
                    __('Approved by') => $order->approver?->name,
                    __('Stock restored to') => $place($inv->branch),
                ]];
            }

            $this->sections[] = ['heading' => __('Redemption invoice'), 'kv' => [
                __('Invoice #') => $inv->invoice_no,
                __('Date') => $this->dmy($inv->invoice_date),
                __('Taxable total') => $this->money($inv->taxable_total),
                __('CGST') => $this->money($inv->cgst),
                __('SGST') => $this->money($inv->sgst),
                __('Grand total') => $this->money($inv->grand_total),
                __('Payment mode') => strtoupper((string) $inv->payment_mode),
                __('Branch') => $inv->branch?->name,
            ]];
        }

        // What the QR was issued for: a settlement, and the contract behind it.
        $cs = ContractSettlement::with(['contract', 'creator'])->where('redeemable_qr_id', $qr->id)->first();
        $rs = $cs ? null : RdSettlement::with(['contract', 'branch'])->where('redeemable_qr_id', $qr->id)->first();
        if ($cs) {
            $this->sections[] = ['heading' => __('Settlement this QR was issued for'), 'kv' => [
                __('Contract #') => $cs->contract?->contract_no,
                __('Settlement') => $cs->stage ? ucfirst((string) $cs->stage) : __('Final'),
                __('Rule amount') => $cs->rule_amount !== null ? $this->money($cs->rule_amount) : null,
                __('Settled amount') => $this->money($cs->amount),
                __('Settled on') => $this->dmy($cs->paid_on),
                __('Settled by') => $cs->creator?->name,
                __('Note') => $cs->note,
            ]];
        } elseif ($rs) {
            $this->sections[] = ['heading' => __('Gold Saving settlement this QR was issued for'), 'kv' => [
                __('Contract #') => $rs->contract?->contract_no,
                __('Dues paid') => $rs->dues_paid . ' / ' . $rs->dues_total,
                __('Paid in total') => $this->money($rs->paid_total),
                __('Bonus') => $this->money($rs->bonus),
                __('Coins returned') => (string) (int) $rs->coins_returned,
                __('Deduction') => $this->money($rs->deduction),
                __('Rule amount') => $rs->rule_worth !== null ? $this->money($rs->rule_worth) : null,
                __('Settled amount') => $this->money($rs->worth),
                __('Settled on') => $this->dmy($rs->settled_on),
                __('Settling branch') => $rs->branch?->name,
                __('Note') => $rs->note,
            ]];
        }

        if ($contract) {
            $this->sections[] = ['heading' => __('Contract behind this QR'), 'kv' => [
                __('Contract #') => $contract->contract_no,
                __('Scheme') => trim($contract->plan?->code . ' — ' . (\App\Support\Translatable::pick($contract->plan?->name) ?? '')),
                __('Amount') => $this->money($contract->amount),
                __('Start') => $this->dmy($contract->start_date),
                __('End') => $this->dmy($contract->end_date),
                __('Status') => ucfirst(str_replace('_', ' ', (string) $contract->status)),
                __('Settlement position') => MemberTrail::settlementPosition($contract->load(['closure', 'carriedInto', 'settlements', 'rdSettlement', 'bond']))[0],
            ]];
        }

        $returns = SalesReturn::with('branch')->where('redeemable_qr_id', $qr->id)->latest('id')->get();
        if ($returns->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Sales returns with this QR'),
                'columns' => [__('Return #'), __('Date'), __('Branch'), __('Total value'), __('Added to branch cash stock'), __('Status'), __('Notes')],
                'rows' => $returns->map(fn ($s) => [
                    $s->return_no, $this->dmy($s->created_at), $s->branch?->name, $this->money($s->total_value),
                    (float) $s->cash_stock_credit > 0 ? $this->money($s->cash_stock_credit) : '—',
                    $s->status === SalesReturn::STATUS_QR_APPROVAL ? __('Awaiting Head Office approval') : ucfirst(str_replace('_', ' ', (string) $s->status)),
                    $s->notes,
                ])->all()];
        }

        $cancelled = RedemptionInvoice::onlyTrashed()->with('branch')->where('redeemable_qr_id', $qr->id)->get();
        if ($cancelled->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Cancelled redemption invoices'),
                'columns' => [__('Invoice #'), __('Date'), __('Branch'), __('Grand total'), __('Cancelled on'), __('Reason')],
                'rows' => $cancelled->map(fn ($i) => [
                    $i->invoice_no, $this->dmy($i->invoice_date), $i->branch?->name, $this->money($i->grand_total),
                    $i->deleted_at?->format('d M Y H:i'), $i->cancel_reason,
                ])->all()];
        }

        if ($qr->bond_id) {
            $others = RedeemableQr::with(['member', 'branch', 'redeemBranch'])->where('bond_id', $qr->bond_id)->whereKeyNot($qr->id)
                ->when(static::dealerBranchId(), fn ($qq, $b) => $qq->where(fn ($w) => $w->where('branch_id', $b)->orWhere('redeem_branch_id', $b)))
                ->orderBy('id')->limit(60)->get();
            if ($others->isNotEmpty()) {
                $this->sections[] = $this->listSection(__('Other QRs of the same contract'), $others);
            }
        }

        if (! auth()->user()?->isDistributor()) {
            $log = ActivityLog::where('subject_type', RedeemableQr::class)->where('subject_id', $qr->id)->latest('occurred_at')->limit(100)->get();
            if ($log->isNotEmpty()) {
                $this->sections[] = ['heading' => __('Who did what on this QR'),
                    'columns' => [__('When'), __('Action'), __('By'), __('Detail')],
                    'rows' => $log->map(fn ($a) => [$a->occurred_at?->format('d M Y H:i'), ucfirst(str_replace('_', ' ', (string) $a->action)), $a->actor_name, $a->summary])->all()];
            }
        }
    }
}
