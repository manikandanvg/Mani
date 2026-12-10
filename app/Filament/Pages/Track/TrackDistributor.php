<?php

namespace App\Filament\Pages\Track;

use App\Models\Member;
use App\Models\RdEntry;
use App\Models\RedeemableQr;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\SupportTicket;
use App\Support\Mask;
use App\Support\Translatable;
use Filament\Forms;
use Filament\Forms\Form;

/**
 * Track Distributor — a code, phone or name in, the distributor's whole story out, in the
 * order the support desk asks for it (2026-12-10): the Support check (what is blocked or
 * waiting, and where), profile and KYC, wallet, withdrawals stage by stage, contracts with
 * their settlement position, settlements made, QRs, Digi Market, commissions, purchases,
 * tickets and the activity feed.
 */
class TrackDistributor extends TrackPage
{
    protected static ?string $navigationIcon = 'heroicon-o-user-circle';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Track Distributor';

    protected static ?string $title = 'Track Distributor';

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\TextInput::make('query')
                    ->label('Distributor code / phone / name')
                    ->placeholder('LJW01, 98xxxxxx00 or a name')
                    ->required(),
            ]),
        ])->statePath('data');
    }

    public function lookup(): void
    {
        $q = trim((string) ($this->form->getState()['query'] ?? ''));
        $this->sections = [];
        $this->searched = true;

        $matches = MemberTrail::search($q, static::dealerBranchId());
        if ($matches->isEmpty()) {
            if ($removed = MemberTrail::removedSection($q)) {
                $this->sections[] = $removed;
            }

            return;
        }
        if ($matches->count() > 1) {
            $this->sections[] = MemberTrail::matchesSection($matches);

            return;
        }

        /** @var Member $member */
        $member = $matches->first();
        $member->load(['rank', 'branch', 'referrer', 'upline', 'wallet']);
        $dealer = (bool) auth()->user()?->isDistributor();

        $check = MemberTrail::findings($member);
        $check['links'] = array_values(array_filter([
            static::trackLink(TrackEarning::class, __('Track Earning'), $member->member_code),
        ]));
        $this->sections[] = $check;

        $last4 = fn (?string $v) => filled($v) ? '…' . substr((string) $v, -4) : null;
        $this->sections[] = ['heading' => __('Profile'), 'kv' => [
            __('Member code') => $member->member_code,
            __('Name') => $member->name,
            __('Phone') => MemberTrail::phone($member),
            __('Status') => ucfirst((string) $member->status),
            __('Joined on') => $this->dmy($member->joined_on),
            __('Stage') => Translatable::pick($member->rank?->name),
            __('Branch') => $member->branch?->name,
            __('Placement') => ucfirst((string) $member->placement),
            __('Sponsor') => $member->referrer ? "{$member->referrer->member_code} — {$member->referrer->name}" : null,
            __('Upline') => $member->upline ? "{$member->upline->member_code} — {$member->upline->name}" : null,
            __('BV') => $this->money($member->bv),
            __('Group BV') => $this->money($member->gbv),
            __('Downlines') => (string) $member->downline_count,
            __('City') => trim(($member->city ?? '') . ($member->pincode ? ' ' . $member->pincode : '')) ?: null,
            __('PAN') => filled($member->pan)
                ? ($dealer ? Mask::pan($member->pan) : $member->pan) . ' · ' . ($member->pan_verified ? __('verified') : __('not verified')) : __('not entered'),
            __('Aadhaar') => filled($member->aadhaar)
                ? Mask::aadhaar($member->aadhaar) . ' · ' . ($member->aadhaar_verified ? __('verified') : __('not verified')) : __('not entered'),
            __('Bank account') => filled($member->bank_acno)
                ? trim(($member->bank_name ?? '') . ' ' . $last4($member->bank_acno) . ($member->ifsc ? ' · ' . $member->ifsc : '')) : __('not entered'),
            __('UPI') => $dealer ? null : $member->upi,
            __('Nominee') => filled($member->nominee_name) ? trim($member->nominee_name . ($member->nominee_relation ? ' (' . $member->nominee_relation . ')' : '')) : null,
        ]];

        if ($w = $member->wallet) {
            // Board 2026-11-01: no EPIN wallet in the new system; the coupon wallet (CBC remainder)
            // is a Head Office reference figure only — shown to the super admin, never to dealers.
            $this->sections[] = ['heading' => __('Wallet'), 'kv' => array_filter([
                __('Cash balance') => $this->money($w->cash_balance),
                __('Coupon wallet (HQ reference)') => auth()->user()?->isSuperAdmin() ? $this->money($w->coupon_balance) : null,
                __('Digi gold (g)') => number_format((float) $w->digi_gold_grams, 4),
                __('Digi silver (g)') => number_format((float) $w->digi_silver_grams, 4),
                __('Total earned') => $this->money($w->earning_total),
                __('Total withdrawn') => $this->money($w->withdrawn_total),
            ], fn ($v) => $v !== null)];
        }

        foreach (MemberTrail::withdrawalSections($member, null, null, 150) as $s) {
            $this->sections[] = $s;
        }

        $this->sections[] = MemberTrail::contractsSection($member);
        $this->sections[] = MemberTrail::settlementsSection($member);

        $rd = RdEntry::with('branch')->where('member_id', $member->id)->latest('paid_on')->limit(60)->get();
        $this->sections[] = ['heading' => __('Recent Gold Saving collections'),
            'columns' => [__('Paid on'), __('Amount'), __('Instalment #'), __('Bond'), __('Collected at')],
            'rows' => $rd->map(fn ($r) => [
                $this->dmy($r->paid_on), $this->money($r->value), (string) $r->due_count, (string) $r->bond_id, $r->branch?->name,
            ])->all()];

        $qrs = RedeemableQr::with(['branch', 'redeemBranch'])->where('member_id', $member->id)->latest()->limit(100)->get();
        $held = SalesReturn::whereIn('redeemable_qr_id', $qrs->pluck('id'))->where('status', SalesReturn::STATUS_QR_APPROVAL)->pluck('return_no', 'redeemable_qr_id');
        $this->sections[] = ['heading' => __('Redeemable QRs'),
            'links' => array_values(array_filter([static::trackLink(TrackQr::class, __('Track these QRs'), $member->member_code)])),
            'columns' => [__('QR code'), __('Type'), __('Metal'), __('Gram worth'), __('Cash worth'), __('Status'), __('Sent on WhatsApp'), __('Generated at'), __('Redeemed at')],
            'rows' => $qrs->map(fn ($r) => [
                $r->qr_code, TrackQr::kindLabel($r), strtoupper((string) $r->qr_mode), number_format((float) $r->gram_worth, 4),
                $this->money($r->cash_worth),
                isset($held[$r->id]) ? __('Pending — on sales return :no, awaiting Head Office', ['no' => $held[$r->id]]) : ucfirst((string) $r->status),
                $r->qr_sent ? ($r->sent_at?->format('d M Y') ?? __('Yes')) : __('No'),
                trim(($r->branch?->name ?? '—') . ' · ' . $this->dmy($r->created_at)),
                $r->redeemed_at ? trim(($r->redeemBranch?->name ?? '—') . ' · ' . $r->redeemed_at->format('d M Y')) : null,
            ])->all()];

        foreach (MemberTrail::digiSections($member) as $s) {
            $this->sections[] = $s;
        }

        // Board 2026-11-15: every kind of commission — IC, CBC, level income, margins — booked,
        // paid and pending, then each transaction with its date and the branch it came from.
        $this->sections[] = CommissionTrail::summarySection($member);
        $this->sections[] = CommissionTrail::transactionsSection($member, null, null, 100);

        $sales = SalesInvoice::with('branch')->where('customer_member_id', $member->id)->latest('date')->limit(50)->get();
        $this->sections[] = ['heading' => __('Recent purchases (sales invoices)'),
            'columns' => [__('Invoice #'), __('Date'), __('Billed at'), __('Grand total'), __('Payment'), __('Status')],
            'rows' => $sales->map(fn ($s) => [
                $s->invoice_no, $this->dmy($s->date), $s->branch?->name, $this->money($s->grand_total), strtoupper((string) $s->payment_type),
                $s->status === 'cancelled' ? __('Cancelled') . ($s->cancel_reason ? ' — ' . $s->cancel_reason : '') : ucfirst((string) ($s->status ?: 'ok')),
            ])->all()];

        $returns = SalesReturn::with('branch')->where('member_id', $member->id)->latest('id')->limit(50)->get();
        if ($returns->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Sales returns'),
                'columns' => [__('Return #'), __('Date'), __('Branch'), __('Metal'), __('Grams'), __('Total value'), __('Status'), __('Paid to the distributor'), __('Bill no')],
                'rows' => $returns->map(fn ($s) => [
                    $s->return_no, $this->dmy($s->created_at), $s->branch?->name, strtoupper((string) $s->material), number_format((float) $s->grams, 4),
                    $this->money($s->total_value),
                    $s->status === SalesReturn::STATUS_QR_APPROVAL ? __('QR — awaiting Head Office approval') : ucfirst(str_replace('_', ' ', (string) $s->status)),
                    $s->disbursed_at ? $this->money($s->disbursed_amount) . ' · ' . $s->disbursed_at->format('d M Y') : '—', $s->bill_no,
                ])->all()];
        }

        $tickets = SupportTicket::where('member_id', $member->id)->latest('id')->limit(50)->get();
        if ($tickets->isNotEmpty()) {
            $this->sections[] = ['heading' => __('Support tickets'),
                'columns' => [__('Ticket #'), __('Opened'), __('Subject'), __('Category'), __('Priority'), __('Status'), __('Closed')],
                'rows' => $tickets->map(fn ($t) => [
                    $t->ticket_no, $this->dmy($t->created_at), $t->subject, SupportTicket::CATEGORIES[$t->category] ?? ucfirst((string) $t->category),
                    ucfirst((string) $t->priority), ucfirst((string) $t->status), $t->closed_at ? $t->closed_at->format('d M Y') : '—',
                ])->all()];
        }

        $devices = MemberTrail::devices($member);
        if ($devices->isNotEmpty()) {
            $this->sections[] = ['heading' => __('App devices'),
                'columns' => [__('Device'), __('Platform'), __('App version'), __('First seen'), __('Last used')],
                'rows' => $devices->map(fn ($d) => [
                    $d->device_name ?: '—', ucfirst((string) $d->platform), $d->app_version, $this->dmy($d->created_at),
                    $d->last_seen_at ? \Illuminate\Support\Carbon::parse($d->last_seen_at)->format('d M Y H:i') : '—',
                ])->all()];
        }

        $this->sections[] = MemberTrail::activitySection($member);
    }
}
