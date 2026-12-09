<?php

namespace App\Services\Contract;

use App\Models\Bond;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

/**
 * Renders the member contract / MOU (legacy "CONTRACT" PDF) for a bond. Used for
 * download from the admin, and for storing a public copy whose URL is sent over
 * WhatsApp as the contract media message.
 */
class ContractService
{
    protected function pdf(Bond $bond)
    {
        $bond->loadMissing(['plan', 'member', 'branch', 'mou', 'memberContract']);

        // Prefer the stored per-sale snapshot; fall back to building it live (old bonds).
        $contract = $bond->memberContract;
        // Gold Saving (board 2026-12-09): always built live — its body is the chart of the payments
        // made so far, and the snapshots stored before that day carry the old one-line-per-month
        // chart that ran into the footer.
        $body = ($bond->plan?->type === 'rd' ? null : $contract?->content) ?: app(ContractContentBuilder::class)->build($bond);

        $contractNo = $contract?->contract_no ?? $bond->invoice_no;

        return Pdf::setOptions([
            'isRemoteEnabled' => true,
            'isFontSubsettingEnabled' => true,
            // local files dompdf may read: storage/ (uploads, overrides) + the bundled letterhead/font
            'chroot' => [storage_path(), resource_path('pdf-assets')],
            'defaultFont' => 'DejaVu Sans',
        ])->loadView('pdf.contract', [
            'bond' => $bond,
            'contractBody' => $body,
            'contractNo' => $contractNo,
            'barcode' => $this->barcode($contractNo),
        ])->setPaper('a4');
    }

    /** Code-128 barcode of the contract number as a base64 PNG data URI (for the PDF). */
    protected function barcode(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }
        try {
            $png = (new \Picqer\Barcode\BarcodeGeneratorPNG)
                ->getBarcode($value, \Picqer\Barcode\BarcodeGeneratorPNG::TYPE_CODE_128, 2, 50);

            return 'data:image/png;base64,' . base64_encode($png);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Stream/download the contract inline. */
    public function download(Bond $bond)
    {
        return $this->pdf($bond)->download($this->filename($bond));
    }

    public function stream(Bond $bond)
    {
        return $this->pdf($bond)->stream($this->filename($bond));
    }

    /** Save to the public disk and return the absolute URL (for WhatsApp media). */
    public function store(Bond $bond): string
    {
        $path = 'contracts/' . $this->filename($bond);
        Storage::disk('public')->put($path, $this->pdf($bond)->output());

        // Request-host URL (NOT Storage::url/APP_URL): this link is pushed to the
        // mobile app, which must reach it on whatever host it called us on.
        return url('storage/' . $path);
    }

    protected function filename(Bond $bond): string
    {
        // Public-disk URLs must be UNGUESSABLE (board 2026-08-11): serial invoice
        // numbers alone would let anyone enumerate /storage/contracts/… and download
        // every customer's contract. A per-bond HMAC (keyed on APP_KEY) makes the
        // link shareable-but-unenumerable, while staying deterministic so re-sends
        // and renewals overwrite the same file.
        $token = substr(hash_hmac('sha256', 'contract-' . $bond->id, (string) config('app.key')), 0, 16);

        return 'contract-' . str_replace(['/', '\\', ' '], '-', (string) $bond->invoice_no) . '-' . $token . '.pdf';
    }
}
