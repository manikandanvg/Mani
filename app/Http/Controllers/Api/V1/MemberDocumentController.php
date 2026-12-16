<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Bond;
use App\Models\Member;
use App\Models\RedemptionInvoice;
use App\Services\Contract\ContractService;
use App\Services\Redeem\RedemptionInvoicePdf;
use App\Support\Translatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Document Vault (Phase 2b) — a member's contracts and tax invoices as PDFs.
 *
 * The list is token-authed; each item carries a short-lived SIGNED download URL so
 * the app can open the PDF directly in a viewer/browser without juggling the bearer
 * token. The signature covers the member id, so a link can't be re-pointed to
 * another member's document.
 */
class MemberDocumentController extends Controller
{
    public const LINK_TTL_MINUTES = 15;

    /** GET /member/documents — the member's contracts + redemption invoices. */
    public function index(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $contracts = Bond::where('member_id', $member->id)
            ->whereHas('plan', fn ($q) => $q->where('is_contract', true))
            ->with('plan')->latest('bond_date')->get()
            ->map(fn (Bond $b) => [
                'type' => 'contract',
                'id' => $b->id,
                'title' => trim((Translatable::pick($b->plan?->name) ?: $b->plan?->code ?: 'Plan') . ' — Contract'),
                'reference' => $b->invoice_no,
                'date' => optional($b->bond_date)->toDateString(),
                'download_url' => $this->signedUrl('contract', $b->id, $member->id),
            ]);

        $invoices = RedemptionInvoice::where('member_id', $member->id)->latest('invoice_date')->get()
            ->map(fn (RedemptionInvoice $i) => [
                'type' => 'redemption_invoice',
                'id' => $i->id,
                'title' => 'Tax Invoice — ' . $i->invoice_no,
                'reference' => $i->invoice_no,
                'date' => optional($i->invoice_date)->toDateString(),
                'download_url' => $this->signedUrl('redemption_invoice', $i->id, $member->id),
            ]);

        // Expo Mela (board 2026-12-16): the Premium Pass, from the approval until the expo is over — first on the list
        $passes = app(\App\Services\ExpoPassService::class)->passesOf($member)
            ->map(fn (\App\Models\ExpoParticipant $p) => [
                'type' => 'premium_pass',
                'id' => $p->id,
                'title' => 'Premium Pass — ' . $p->entry->expo->name,
                'reference' => $p->pass_no,
                'date' => $p->entry->expo->starts_at->toDateString(),
                'download_url' => $this->signedUrl('premium_pass', $p->id, $member->id),
            ]);

        $docs = $passes->concat($contracts->concat($invoices)->sortByDesc('date'))->values();

        // Item 10 (board 2026-08-12): the member's redeemable contract QRs with
        // status + worth. Image URLs are request-host-derived (QrCodeService).
        $qrSvc = app(\App\Services\Qr\RedeemableQrService::class);
        $qrs = \App\Models\RedeemableQr::where('member_id', $member->id)
            ->latest()->get()
            ->map(fn (\App\Models\RedeemableQr $q) => [
                'id' => $q->id,
                'qr_code' => $q->qr_code,
                'mode' => $q->qr_mode,
                // board 2026-12-02: a settlement QR is listed like an invoice QR, under its own heading
                'kind' => $q->kind ?: 'billing',
                'kind_label' => \App\Filament\Pages\Track\TrackQr::kindLabel($q),
                'status' => $q->redeemed_at ? 'redeemed' : ($q->status ?: 'active'),
                'gram_worth' => (float) $q->gram_worth,
                'cash_worth' => (float) $q->cash_worth,
                'invoice_no' => $q->invoice_no,
                'image_url' => $qrSvc->imageUrl($q),
                'issued_at' => optional($q->created_at)->toDateString(),
                'redeemed_at' => optional($q->redeemed_at)->toDateString(),
            ])->values();

        return response()->json(['data' => $docs, 'qrs' => $qrs]);
    }

    /** GET /member/documents/{type}/{id} (signed) — stream the PDF, scoped to the member. */
    public function download(Request $request, string $type, int $id)
    {
        $memberId = (int) $request->query('m');

        return match ($type) {
            'contract' => app(ContractService::class)->stream(
                Bond::where('id', $id)->where('member_id', $memberId)->firstOrFail()
            ),
            'redemption_invoice' => app(RedemptionInvoicePdf::class)->stream(
                RedemptionInvoice::where('id', $id)->where('member_id', $memberId)->firstOrFail()
            ),
            'premium_pass' => app(\App\Services\ExpoPassService::class)->stream(
                \App\Models\ExpoParticipant::where('id', $id)->where('member_id', $memberId)->firstOrFail()
            ),
            default => abort(404),
        };
    }

    protected function signedUrl(string $type, int $id, int $memberId): string
    {
        return URL::temporarySignedRoute(
            'api.member.document',
            now()->addMinutes(self::LINK_TTL_MINUTES),
            ['type' => $type, 'id' => $id, 'm' => $memberId],
        );
    }

    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }
}
