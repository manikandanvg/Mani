<?php

use App\Http\Controllers\CartController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\RazorpayWebhookController;
use App\Http\Controllers\StorefrontController;
use App\Http\Middleware\SetLocale;
use App\Models\Bond;
use App\Services\Contract\ContractService;
use Illuminate\Support\Facades\Route;

// Razorpay subscription webhook (RD auto-debit / e-mandate). No auth; the payload is
// signature-verified in the controller and the route is CSRF-exempt (bootstrap/app.php).
Route::post('/webhooks/razorpay', RazorpayWebhookController::class)->name('webhooks.razorpay');

// Zoom event webhook (board phase-1, 2026-08-21): meeting attendance capture.
// No auth; HMAC-verified in the controller, CSRF-exempt via webhooks/* (bootstrap/app.php).
Route::post('/webhooks/zoom', [\App\Http\Controllers\ZoomWebhookController::class, 'handle'])->name('webhooks.zoom');
// Exotel Passthru (missed-call number verification, board 2026-11-02) — Exotel calls it with GET
Route::match(['get', 'post'], '/webhooks/exotel/missed-call', [\App\Http\Controllers\ExotelWebhookController::class, 'missedCall'])->name('webhooks.exotel.missed-call');

// In-app Zoom join (2026-08-12): the app's WebView opens this signed page; the Web
// Meeting SDK joins with a server-signed JWT (secret never leaves the server).
Route::get('/zoom/join/{meeting}', [\App\Http\Controllers\ZoomJoinController::class, 'show'])
    ->middleware('signed')->name('zoom.join');

// Member genealogy web page (2026-08-12 item 12): the admin-style org chart scoped
// to the member's subtree, opened by the app in a WebView via a signed URL.
Route::get('/app/genealogy/{member}', [\App\Http\Controllers\MemberGenealogyController::class, 'show'])
    ->name('app.genealogy');

// Domain move (1 Nov 2026): the legacy site is now old.lordicl.com, but the OLD Android app
// still calls lordicl.com/app/… — forward every such call there, same path, query and method
// (308 = permanent, method + body preserved, so its POSTs keep working). /app/genealogy above
// belongs to the NEW app and stays.
Route::any('/app/{path?}', function (\Illuminate\Http\Request $request, ?string $path = null) {
    $target = config('services.legacy_site.url') . '/app' . ($path !== null && $path !== '' ? '/' . ltrim($path, '/') : '');
    if ($qs = $request->getQueryString()) {
        $target .= '?' . $qs;
    }

    return redirect()->away($target, 308);
})->where('path', '(?!genealogy(/|$)).*')->name('legacy.app');

// Digi-gold buy — browser leg of the app flow (Phase 3). The pay page is opened from
// the app with a 30-min signed URL; verify is posted by Razorpay Checkout JS.
Route::get('/digigold/{purchase}/pay', [\App\Http\Controllers\DigiGoldPayController::class, 'pay'])
    ->middleware('signed')->name('digigold.pay');
Route::post('/digigold/payment/verify', [\App\Http\Controllers\DigiGoldPayController::class, 'verify'])
    ->name('digigold.verify');

// Branch static payment QR (board 2026-10-31, common 3): PNG of the branch's UPI link,
// used by the app's store cards when no printed QR image was uploaded. Public — the QR
// carries nothing but the branch's own UPI id, exactly like the sticker on the counter.
Route::get('/branches/{branch}/payment-qr.png', function (\App\Models\Branch $branch) {
    abort_unless($branch->upiLink(), 404);

    return response(app(\App\Services\Qr\QrCodeService::class)->png($branch->upiLink()), 200, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->name('branch.payment-qr');

// Admin: stream a bond's contract / MOU as a PDF (auth-guarded).
// User 2026-12-21: a dealer opens only the contracts of the sales it made — billed at its branch,
// a renewal it collected, or its own. Head Office and support open any.
Route::get('/admin/contracts/{bond}/pdf', function (Bond $bond) {
    $user = auth()->user();
    if ($user->isDistributor()) {
        $branchId = (int) $user->branch_id;
        abort_unless(
            ($branchId && (int) $bond->branch_id === $branchId)
            || ($branchId && \App\Models\MemberContract::where('bond_id', $bond->id)->where('branch_id', $branchId)->exists())
            || ($branchId && \App\Models\RdEntry::where('bond_id', $bond->id)->where('branch_id', $branchId)->exists())
            || (filled($user->member_code) && $bond->member?->member_code === $user->member_code),
            403, 'This contract was not sold at your branch.');
    }

    return app(ContractService::class)->stream($bond);
})->middleware(['web', 'auth'])->name('contract.pdf');

// Admin: the Premium Pass of an expo participant / the receipt of an expo checkout (Head Office only).
Route::get('/admin/expo-passes/{participant}/pdf', function (\App\Models\ExpoParticipant $participant) {
    abort_unless(\App\Filament\Resources\ExpoResource::isHq(), 403);

    return app(\App\Services\ExpoPassService::class)->stream($participant);
})->middleware(['web', 'auth'])->name('expo.pass');
// The same pass from a shared link (signed, until the expo ends): opens in any browser, no login.
Route::get('/expo-pass/{participant}', fn (\App\Models\ExpoParticipant $participant) => app(\App\Services\ExpoPassService::class)->stream($participant))
    ->middleware('signed')->name('expo.pass.open');
Route::get('/admin/expo-sales/{sale}/pdf', function (\App\Models\ExpoSale $sale) {
    abort_unless(\App\Filament\Resources\ExpoResource::isHq(), 403);

    return app(\App\Services\ExpoCheckoutService::class)->receipt($sale);
})->middleware(['web', 'auth'])->name('expo.sale');

// Admin: stream a redemption TAX INVOICE as a PDF (auth-guarded).
Route::get('/admin/redemptions/{invoice}/pdf', function (\App\Models\RedemptionInvoice $invoice) {
    // 2026-12-06: a dealer login opens only the invoices of its own branch, or its own as a distributor
    $user = auth()->user();
    abort_if($user->isExpoUser() && $invoice->expo_sale_id === null, 403);   // expo desk staff: checkout invoices only
    abort_if($user->isDistributor() && (int) $user->branch_id !== (int) $invoice->branch_id
        && ! (filled($user->member_code) && $invoice->member?->member_code === $user->member_code), 403);

    return app(\App\Services\Redeem\RedemptionInvoicePdf::class)->stream($invoice);
})
    // a CANCELLED invoice stays on record and can be opened too — it prints with a CANCELLED stamp (user 2026-12-05)
    ->withTrashed()->middleware(['web', 'auth'])->name('redemption.pdf');

// Public-disk fallback (user 2026-08-29: photos / attachments show locally, not on live).
// The web server serves public/storage/... directly when the `storage:link` symlink exists;
// where it is missing the request falls through to Laravel and this route streams the same
// file from storage/app/public. Public-disk content is public by design (member photos,
// product images, selfies the admin shows) — no auth, but the path is confined to that disk.
Route::get('/storage/{path}', function (string $path) {
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
    $path = ltrim(str_replace('\\', '/', $path), '/');
    abort_if($path === '' || str_contains($path, '..'), 404);
    abort_unless($disk->exists($path), 404);

    // Explicit Content-Length: FilesystemAdapter::response() is a StreamedResponse
    // with no length, so Apache sends it chunked. The L-BOX Pro fetches its voice
    // WAVs through the SIM7600's own HTTP stack, which cannot follow chunked
    // encoding (2026-09-20: a 146 KB Tamil line arrived as a 1780-byte fragment
    // and the box "spoke" a click). A length header makes every client happy.
    return $disk->response($path, null, [
        'Cache-Control' => 'public, max-age=86400',
        'Content-Length' => (string) $disk->size($path),
    ]);
})->where('path', '.*')->name('storage.fallback');

// Admin: stream a stock-order payment receipt (auth-guarded, branch-scoped) — replaces
// direct /storage/order-receipts links that 404 without the public/storage symlink.
Route::get('/admin/order-attachments/{attachment}', [\App\Http\Controllers\OrderAttachmentController::class, 'show'])
    ->middleware(['web', 'auth'])->name('order.attachment');

// Admin: stream a support-ticket attachment (auth-guarded, branch-scoped) — private disk.
Route::get('/admin/ticket-attachments/{ticket}/{index}', [\App\Http\Controllers\TicketAttachmentController::class, 'show'])
    ->whereNumber('index')->middleware(['web', 'auth'])->name('ticket.attachment');

// Admin: open the bill copy attached to a stock return (Head Office, or the branch that raised it) - private disk.
Route::get('/admin/stock-return-attachments/{stockReturn}/{index}', function (\App\Models\StockReturn $stockReturn, int $index) {
    $user = auth()->user();
    abort_unless($user && ! $user->isSupport(), 403);
    abort_if($user->isDistributor() && (int) $user->branch_id !== (int) $stockReturn->branch_id, 403);
    $path = array_values((array) $stockReturn->attachments)[$index] ?? null;
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    abort_unless($path && $disk->exists($path), 404, 'File not found on the server.');

    return $disk->response($path);
})->whereNumber('index')->middleware(['web', 'auth'])->name('stock-return.attachment');

// Admin: open the receipt of an advance-booking payment (Head Office, or the branch that booked) - private disk.
Route::get('/admin/advance-booking-receipts/{payment}', function (\App\Models\AdvanceBookingPayment $payment) {
    $user = auth()->user();
    abort_unless($user && ! $user->isSupport(), 403);
    abort_if($user->isDistributor() && (int) $user->branch_id !== (int) $payment->booking?->branch_id, 403);
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    abort_unless($payment->attachment && $disk->exists($payment->attachment), 404, 'File not found on the server.');

    return $disk->response($payment->attachment);
})->middleware(['web', 'auth'])->name('advance-booking.receipt');

// Admin: open a document of an advance booking - application form, Aadhaar, photograph, PAN (Head Office, or the branch that booked).
Route::get('/admin/advance-booking-documents/{booking}/{index}', function (\App\Models\AdvanceBooking $booking, int $index) {
    $user = auth()->user();
    abort_unless($user && ! $user->isSupport(), 403);
    abort_if($user->isDistributor() && (int) $user->branch_id !== (int) $booking->branch_id, 403);
    $path = array_values((array) $booking->documents)[$index] ?? null;
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    abort_unless($path && $disk->exists($path), 404, 'File not found on the server.');

    return $disk->response($path);
})->whereNumber('index')->middleware(['web', 'auth'])->name('advance-booking.document');

// Admin: advance payment vouchers to vendors (Head Office only, board 2026-12-15) - the item files, the receipts, the printed voucher.
Route::middleware(['web', 'auth'])->group(function () {
    $gate = fn () => abort_unless(\App\Filament\Resources\PurchaseAdvanceResource::canViewAny(), 403);
    $serve = function (?string $path) {
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404, 'File not found on the server.');

        return $disk->response($path);
    };
    Route::get('/admin/purchase-advance-items/{advance}/{index}', function (\App\Models\PurchaseAdvance $advance, int $index) use ($gate, $serve) {
        $gate();

        return $serve(array_values((array) $advance->attachments)[$index] ?? null);
    })->whereNumber('index')->name('purchase-advance.item');
    Route::get('/admin/purchase-advance-receipts/{payment}', function (\App\Models\PurchaseAdvancePayment $payment) use ($gate, $serve) {
        $gate();

        return $serve($payment->attachment);
    })->name('purchase-advance.receipt');
    Route::get('/admin/purchase-advance-voucher/{advance}', function (\App\Models\PurchaseAdvance $advance) use ($gate) {
        $gate();

        return app(\App\Services\PurchaseAdvanceService::class)->pdf($advance)->stream($advance->voucher_no . '.pdf');
    })->name('purchase-advance.pdf');
});

// Admin: open the bill / receipt of an expense (Head Office only) - private disk.
Route::get('/admin/expense-attachments/{expense}/{index}', function (\App\Models\Expense $expense, int $index) {
    abort_unless(auth()->check() && ! auth()->user()->isDistributor() && ! auth()->user()->isSupport(), 403);
    $path = ((array) $expense->attachments)[$index] ?? null;
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    abort_unless($path && $disk->exists($path), 404, 'File not found on the server.');

    return $disk->response($path);
})->whereNumber('index')->middleware(['web', 'auth'])->name('expense.attachment');

// Admin: open a Training Library file (auth-guarded; the app uses signed /api/v1/library/files).
Route::get('/admin/library-files/{file}', function (\App\Models\DriveFile $file) {
    abort_unless(auth()->check() && ! auth()->user()->isDistributor(), 403);
    $disk = \Illuminate\Support\Facades\Storage::disk($file->disk ?: 'local');
    abort_unless($disk->exists($file->path), 404, 'File not found on the server.');

    return $disk->response($file->path, $file->name);
})->middleware(['web', 'auth'])->name('library.file.admin');

// Admin: stream a monthly-task proof photo (auth-guarded).
Route::get('/admin/task-proof/{submission}', [\App\Http\Controllers\TaskProofController::class, 'show'])
    ->middleware(['web', 'auth'])->name('task.proof');

// Admin: stream a payroll payslip as a PDF (auth-guarded).
Route::get('/admin/payslips/{payslip}/pdf', function (\App\Models\Payslip $payslip) {
    // 2026-12-21: Head Office only — a dealer or support login could open any payslip by its number
    abort_unless(auth()->check() && ! auth()->user()->isDistributor() && ! auth()->user()->isSupport(), 403);

    return app(\App\Services\Payroll\PayslipPdf::class)->stream($payslip);
})->middleware(['web', 'auth'])->name('payslip.pdf');

// "View as Dealer" — super-admin impersonates a branch's distributor login, then steps back.
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/admin/impersonate/leave', [ImpersonationController::class, 'leave'])->name('impersonate.leave');
    Route::get('/admin/impersonate/{user}', [ImpersonationController::class, 'start'])->name('impersonate.start');
});

// Public storefront (admin back-office is the Filament panel at /admin).
Route::middleware(SetLocale::class)->group(function () {
    Route::get('/', [StorefrontController::class, 'home'])->name('home');
    Route::get('/shop', [StorefrontController::class, 'shop'])->name('shop');
    Route::get('/product/{id}', [StorefrontController::class, 'product'])->name('product');

    Route::get('/blog', fn () => app(StorefrontController::class)->posts('blog'))->name('blog');
    Route::get('/blog/{slug}', fn (string $slug) => app(StorefrontController::class)->postShow('blog', $slug))->name('blog.show');
    Route::get('/news', fn () => app(StorefrontController::class)->posts('news'))->name('news');
    Route::get('/news/{slug}', fn (string $slug) => app(StorefrontController::class)->postShow('news', $slug))->name('news.show');

    Route::get('/about', fn () => app(StorefrontController::class)->page('about'))->name('about');
    Route::get('/services', fn () => app(StorefrontController::class)->page('services'))->name('services');
    Route::get('/page/{slug}', [StorefrontController::class, 'page'])->name('page');
    Route::get('/faq', [StorefrontController::class, 'faq'])->name('faq');
    Route::get('/stores', [StorefrontController::class, 'stores'])->name('stores');
    Route::get('/contact', [StorefrontController::class, 'contact'])->name('contact');
    Route::post('/contact', [StorefrontController::class, 'contactSubmit'])->name('contact.submit');

    // cart + checkout
    Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
    Route::post('/cart/add/{id}', [CartController::class, 'add'])->name('cart.add');
    Route::post('/cart/update', [CartController::class, 'update'])->name('cart.update');
    Route::post('/cart/remove/{id}', [CartController::class, 'remove'])->name('cart.remove');
    Route::get('/checkout', [CartController::class, 'checkout'])->name('checkout');
    Route::post('/checkout', [CartController::class, 'placeOrder'])->name('checkout.place');
    Route::get('/order/{orderNo}/pay', [CartController::class, 'pay'])->name('order.pay');
    Route::post('/payment/verify', [CartController::class, 'verify'])->name('payment.verify');
    Route::get('/order/{orderNo}', [CartController::class, 'confirmation'])->name('order.confirmation');

    // locale + currency switch
    Route::get('/lang', [LocaleController::class, 'language'])->name('lang.switch');
    Route::get('/currency', [LocaleController::class, 'currency'])->name('currency.switch');
});
