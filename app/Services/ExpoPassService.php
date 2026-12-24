<?php

namespace App\Services;

use App\Models\Expo;
use App\Models\ExpoAttendance;
use App\Models\ExpoEntry;
use App\Models\ExpoParticipant;
use App\Models\Member;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Services\Qr\QrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Premium Pass (board 2026-12-16): issued to every participant of an application the moment Head
 * Office approves it, shown in the app under My Documents, scanned at the gate. One entry a day.
 */
class ExpoPassService
{
    /** Called inside the approval's transaction. */
    public function issue(ExpoEntry $entry): void
    {
        foreach ($entry->people()->whereNull('pass_no')->get() as $person) {
            $person->update([
                'pass_no' => $entry->expo->expo_no . '-P' . str_pad((string) $person->id, 5, '0', STR_PAD_LEFT),
                'pass_code' => 'LXP' . Str::upper(Str::random(24)),
                'pass_issued_at' => now(),
            ]);
        }
    }

    /** The distributor's passes for expos that are not over. */
    public function passesOf(Member $member): Collection
    {
        return ExpoParticipant::with('entry.expo')->where('member_id', $member->id)->whereNotNull('pass_no')
            ->whereHas('entry', fn ($q) => $q->where('status', ExpoEntry::APPROVED)
                ->whereHas('expo', fn ($e) => $e->where('ends_at', '>=', now()->startOfDay())))->latest('id')->get();
    }

    /** The holder of a scanned QR — or of a pass number / distributor ID / phone number typed at the desk. */
    public function find(Expo $expo, string $code): ExpoParticipant
    {
        $code = trim($code);
        abort_if($code === '', 422, 'Scan the Premium Pass.');
        $pass = ExpoParticipant::with('member', 'entry.branch', 'entry.expo')->whereNotNull('pass_no')
            ->where(fn ($q) => $q->where('pass_code', $code)
                ->orWhere(fn ($w) => $w->whereHas('entry', fn ($e) => $e->where('expo_id', $expo->id))
                    ->where(fn ($x) => $x->where('pass_no', $code)->orWhereHas('member', fn ($m) => $m->where('member_code', $code)->orWhere('phone', $code)))))
            ->first();
        abort_unless($pass, 422, 'No Premium Pass found for this code.');
        abort_unless((int) $pass->entry->expo_id === (int) $expo->id, 422, 'This pass is for another expo: ' . $pass->entry->expo->name . '.');
        abort_unless($pass->entry->status === ExpoEntry::APPROVED, 422, 'This pass is no longer valid.');

        return $pass;
    }

    /**
     * Grant entry for today.
     *
     * @return array{pass: ExpoParticipant, entered_at: \Illuminate\Support\Carbon, again: bool}  again = this pass already entered today
     */
    public function enter(Expo $expo, string $code, ?User $by = null): array
    {
        $by ??= auth()->user();
        abort_if(! $by || $by->isDistributor() || $by->isSupport(), 403, 'Head Office only.');
        $pass = $this->find($expo, $code);
        // on the developer's machine (APP_ENV=local) the gate may be tried before the opening day (user 2026-12-24)
        abort_if(! app()->environment('local') && now()->lt($expo->starts_at->copy()->startOfDay()), 422, 'The expo starts on ' . $expo->starts_at->format('d M Y') . '.');
        abort_if(now()->gt($expo->ends_at->copy()->endOfDay()), 422, 'The expo is over.');

        return DB::transaction(function () use ($pass, $by) {
            ExpoParticipant::whereKey($pass->id)->lockForUpdate()->first();   // two gates, one pass: one entry
            $day = now()->toDateString();
            $row = ExpoAttendance::where('expo_participant_id', $pass->id)->whereDate('day', $day)->first();
            $again = $row !== null;
            $row ??= ExpoAttendance::create(['expo_participant_id' => $pass->id, 'day' => $day, 'entered_at' => now(), 'scanned_by' => $by->id]);

            return ['pass' => $pass, 'entered_at' => $row->entered_at, 'again' => $again];
        });
    }

    /** The pass for any browser, without a login — a signed link that ends with the expo. */
    public function link(ExpoParticipant $pass): string
    {
        $pass->loadMissing('entry.expo');

        return URL::temporarySignedRoute('expo.pass.open', $pass->entry->expo->ends_at->copy()->endOfDay(), ['participant' => $pass->id]);
    }

    /** Send the pass to the distributor's app: the tap opens it in the app's viewer (installed versions too). */
    public function share(ExpoParticipant $pass): bool
    {
        $pass->loadMissing('member', 'entry.expo');
        abort_unless($pass->pass_no && $pass->entry->status === ExpoEntry::APPROVED, 422, 'This pass is no longer valid.');
        abort_if($pass->entry->expo->ends_at->copy()->endOfDay()->isPast(), 422, 'The expo is over.');
        Notifier::to($pass->member, 'news', 'Your Premium Pass — ' . $pass->entry->expo->name, 'Pass ' . $pass->pass_no . '. Tap to open it and show its QR code at the entrance.',
            route: '/viewer/pdf?' . http_build_query(['url' => $this->link($pass), 'title' => 'Premium Pass'], '', '&', PHP_QUERY_RFC3986));

        return (bool) $pass->member?->deviceTokens()->exists();
    }

    public function stream(ExpoParticipant $pass)
    {
        $pass->loadMissing('member', 'entry.expo', 'entry.branch');
        abort_unless($pass->pass_no && $pass->entry->status === ExpoEntry::APPROVED, 404);
        $data = fn (string $path) => 'data:image/png;base64,' . base64_encode((string) @file_get_contents($path));

        return Pdf::setOptions(['isFontSubsettingEnabled' => true, 'defaultFont' => 'DejaVu Sans'])->loadView('pdf.expo-pass', [
            'pass' => $pass, 'member' => $pass->member, 'expo' => $pass->entry->expo, 'branch' => $pass->entry->branch,
            'qr' => 'data:image/png;base64,' . base64_encode(app(QrCodeService::class)->png($pass->pass_code)),
            'logo' => $data(public_path('images/icon-192.png')),
        ])->setPaper([0, 0, 240, 450])->stream('premium-pass-' . $pass->pass_no . '.pdf');
    }
}
