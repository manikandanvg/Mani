<?php

namespace App\Services\Support;

use App\Models\Member;
use App\Models\MemberChange;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use Illuminate\Support\Facades\DB;

/**
 * The rules of the branch ticket desk (user 2026-12-23).
 *
 *  - CHANGE REQUESTS: a mobile number change, a name change and "switch the account to another
 *    person" are categories of their own. The dealer fills a short form (the new value, the
 *    reason) and attaches the three documents; the ticket then carries clear data in
 *    `support_tickets.details` instead of a sentence somebody has to read twice.
 *  - What the dealer TYPES is read first: the category, the distributor and the new number are
 *    picked out of it, so "i want change phone no 98… to 97…" opens the right form filled in.
 *  - Every category names the Track screens that answer it, for the dealer and for the desk.
 *
 * Tickets are never merged (user 2026-12-16, repeated 2026-12-23) — a second request for the
 * same change is refused while the first is open, which is not a merge.
 */
class TicketDesk
{
    public const PHONE = 'phone_change';

    public const NAME = 'name_change';

    public const TRANSFER = 'account_transfer';

    public const KYC = 'kyc_change';

    /** The categories raised through the request form. */
    public const CHANGE_REQUESTS = [self::PHONE, self::NAME, self::TRANSFER, self::KYC];

    /** The documents of a request: key => label. All of them are required. */
    public const DOCUMENTS = [
        self::PHONE => ['letter' => 'Request letter signed by the distributor and the dealer', 'aadhaar' => 'Aadhaar card', 'pan' => 'PAN card'],
        self::NAME => ['letter' => 'Request letter signed by the distributor and the dealer', 'aadhaar' => 'Aadhaar card', 'pan' => 'PAN card'],
        self::TRANSFER => ['letter' => 'Request letter signed by the distributor and the dealer', 'aadhaar' => 'Aadhaar card of the new person', 'pan' => 'PAN card of the new person'],
        self::KYC => ['letter' => 'Request letter signed by the distributor and the dealer', 'proof' => 'Proof of the new detail'],
    ];

    /** What a "PAN / Aadhaar / address / bank" request may change. */
    public const KYC_FIELDS = ['pan' => 'PAN number', 'aadhaar' => 'Aadhaar number', 'address' => 'Address / pincode', 'bank' => 'Bank details', 'other' => 'Other detail'];

    /**
     * What a ticket is about, from its wording: category => pattern. The first that fits wins,
     * so the narrow ones stand first. Nothing here → the dealer's own choice stays.
     */
    protected const CATEGORY_PATTERNS = [
        self::TRANSFER => 'old id to new|id to (a )?new person|to (a )?new person|switch(ing)? (the )?(account|id)|transfer (of )?(the )?(id|account)|change (the )?(id|account) (holder|owner)',
        // "mobile" needs its "number" beside it ("mobile app" is not a number change); "phone" / "cell" do not
        self::PHONE => '(mobile|mobil|moile|mob|phone|pnone|cell|contact)\s*(no\b|no\.|num\w*|nuber)\D{0,25}(chang|chamg|correct|updat|wrong)'
            . '|(chang\w*|correct\w*|updat\w*).{0,30}(mobile|mobil|mob)\s*(no\b|no\.|num\w*|nuber)'
            . '|(chang\w*|correct\w*)\D{0,25}(phone|pnone|cell)|(phone|pnone|cell)\D{0,12}(chang|correct)|மொபைல் எண்|போன் நம்பர்',
        self::NAME => 'name.{0,20}(chang|correct|spell|mistake)|(chang|correct)\w*.{0,20}\bname\b|spelling|பெயர் மாற்ற|நேம் சேஞ்ச்',
        self::KYC => '\bpan\b|aadhaa?r|kyc|address|pincode|pin code|bank detail|ifsc|nominee',
        'settlement' => 'settl|settalment|matur|(contract|scheme|plan|\\bg ?\\d{1,2}\\b).{0,25}expir|expir\\w*.{0,25}(contract|scheme|plan|\\bg ?\\d{1,2}\\b)',
        SupportTicket::CATEGORY_CANCEL => 'cancel|delete (this )?id|duplicat|wrongly (put|selected)',
        'sales_return' => 'sales? returns?|return sales|\bSR-\d',
        'old_system' => '\bold\s+(app|software|billing|digi|wallet)|migrat|not credited\s+to new|transfer to new app',
        'withdrawal' => 'withdr|payout',
        'incentive' => 'incentive|insentive|insensitive|incencentive|bill ?margin|margin|\bic\b|commission|commision|spot income|level income|bonus|ponus|salary|turn ?over',
        'gold_saving' => 'gold sav|\bgs\b|plus ?[123]\b|chit|instal|saving.{0,15}ren[ei]w|ren[ei]w.{0,15}saving',
        'login' => 'log ?in|password|credential|username|\botp\b',
        'device' => 'l-?box|branch qr|my branch',
        'stock' => 'restock|stock|stack|\bord[-=]?\d|order|supply|top ?up',
        'billing' => 'invoice|\bbill\b|billing|gst|redeem|redem|redeemp',
    ];

    /** Track screens that answer a ticket of a category — offered before / beside the ticket. */
    protected const GUIDES = [
        'incentive' => ['earning', 'distributor'],
        'commission' => ['earning', 'distributor'],
        'withdrawal' => ['earning', 'distributor'],
        'old_system' => ['distributor', 'earning'],
        self::PHONE => ['distributor'],
        self::NAME => ['distributor'],
        self::TRANSFER => ['distributor'],
        self::KYC => ['distributor'],
        'login' => ['distributor'],
        'billing' => ['qr', 'distributor'],
        'scheme' => ['distributor', 'qr'],
        'gold_saving' => ['distributor', 'qr'],
        'settlement' => ['settlement', 'distributor', 'qr'],
        SupportTicket::CATEGORY_CANCEL => ['distributor'],
        'sales_return' => ['qr', 'stock'],
        'stock' => ['stock', 'qr'],
        'general' => ['distributor'],
    ];

    protected const TRACK = [
        'earning' => [\App\Filament\Pages\Track\TrackEarning::class, 'Track Earning'],
        'distributor' => [\App\Filament\Pages\Track\TrackDistributor::class, 'Track Distributor'],
        'qr' => [\App\Filament\Pages\Track\TrackQr::class, 'Track QR'],
        'stock' => [\App\Filament\Pages\Track\TrackStock::class, 'Track Stock'],
        // Board 2026-12-25: a settlement ticket opens the Settlements page on the contract it asks about.
        'settlement' => [\App\Filament\Resources\MemberContractResource::class, 'Track settlement'],
    ];

    public static function isChangeRequest(?string $category): bool
    {
        return in_array($category, self::CHANGE_REQUESTS, true);
    }

    /** The category a wording points to; null when it names none. */
    public static function categoryOf(?string $text): ?string
    {
        $text = mb_strtolower(trim((string) $text));
        if ($text === '') {
            return null;
        }
        foreach (self::CATEGORY_PATTERNS as $category => $pattern) {
            if (preg_match('/' . $pattern . '/iu', $text)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Everything that can be read out of what the dealer typed.
     *
     * @return array{category: ?string, member_id: ?int, new_phone: ?string, new_name: ?string}
     */
    public static function read(?string $text, ?int $memberId = null): array
    {
        $text = trim((string) $text);
        $out = ['category' => static::categoryOf($text), 'member_id' => null, 'new_phone' => null, 'new_name' => null];
        if ($text === '') {
            return $out;
        }

        // the distributor: LJW…, written with or without a dash / space
        if (preg_match_all('/\bLJ[A-Z]{0,2}[\s-]?\d{2,}\b/i', $text, $codes) === 1) {
            $out['member_id'] = Member::where('member_code', strtoupper((string) preg_replace('/[\s-]+/', '', $codes[0][0])))->value('id');
        }
        $member = Member::find($memberId ?: $out['member_id']);

        // the new number: the one after "new", else the one that is not the present number
        preg_match_all('/(?<!\d)[6-9]\d{9}(?!\d)/', $text, $phones);
        $phones = array_values(array_unique($phones[0]));
        if (preg_match('/new\D{0,25}([6-9]\d{9})(?!\d)/i', $text, $m)) {
            $out['new_phone'] = $m[1];
        } elseif ($phones) {
            $current = static::digits($member?->phone);
            $others = array_values(array_filter($phones, fn ($p) => $p !== $current));
            $out['new_phone'] = count($phones) >= 2 ? (end($others) ?: null) : ($current !== '' ? ($others[0] ?? null) : null);
        }

        // "(Amutha to Vetrivelan)" / "name change Amutha to Vetrivelan"
        if ($out['category'] === self::NAME && preg_match('/([\p{L}.][\p{L}. ]{1,40}?)\s+to\s+([\p{L}.][\p{L}. ]{1,40})/u', (string) preg_replace('/[()]/', ' ', $text), $m)) {
            $new = trim($m[2], " .\t");
            $out['new_name'] = mb_strlen($new) >= 2 && ! preg_match('/^(new|the|be|change)/i', $new) ? $new : null;
        }

        return $out;
    }

    public static function digits(?string $phone): string
    {
        $d = (string) preg_replace('/\D+/', '', (string) $phone);

        return strlen($d) > 10 ? substr($d, -10) : $d;
    }

    /**
     * The request as stored on the ticket, from the form's fields. Keeps what the record said
     * when the request was raised, so the ticket still reads true after the change is made.
     */
    public static function details(string $category, ?Member $member, array $request, ?string $typed = null): array
    {
        $new = match ($category) {
            self::PHONE => ['phone' => static::digits($request['new_phone'] ?? null)],
            self::NAME => ['name' => static::tidyName($request['new_name'] ?? null)],
            self::TRANSFER => ['name' => static::tidyName($request['new_name'] ?? null), 'phone' => static::digits($request['new_phone'] ?? null),
                'relation' => trim((string) ($request['relation'] ?? '')) ?: null],
            self::KYC => ['field' => $request['kyc_field'] ?? 'other', 'value' => trim((string) ($request['new_value'] ?? ''))],
            default => [],
        };

        return array_filter([
            'type' => $category,
            'old' => ['name' => $member?->name, 'phone' => $member?->phone],
            'new' => $new,
            'reason' => trim((string) ($request['reason'] ?? '')) ?: null,
            'typed' => trim((string) $typed) ?: null,
        ], fn ($v) => $v !== null);
    }

    protected static function tidyName(?string $name): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $name)));
    }

    /** The one-line subject of a request: who, and from what to what. */
    public static function subject(string $category, ?Member $member, array $details): string
    {
        $who = $member ? $member->member_code . ' ' . $member->name : '';
        $old = $details['old'] ?? [];
        $new = $details['new'] ?? [];
        $line = match ($category) {
            self::PHONE => 'Mobile number change — ' . $who . ' — ' . ($old['phone'] ?? '?') . ' → ' . ($new['phone'] ?? '?'),
            self::NAME => 'Name change — ' . ($member?->member_code ?? '') . ' — ' . ($old['name'] ?? '?') . ' → ' . ($new['name'] ?? '?'),
            self::TRANSFER => 'Switch account — ' . $who . ' → ' . ($new['name'] ?? '?') . ' (' . ($new['phone'] ?? '?') . ')',
            self::KYC => (self::KYC_FIELDS[$new['field'] ?? 'other'] ?? 'Detail') . ' change — ' . $who,
            default => '',
        };

        return mb_substr(trim($line), 0, 200);
    }

    /** The request as label => [was, becomes] rows, for the popup and the edit page. */
    public static function rows(SupportTicket $ticket): array
    {
        $d = (array) ($ticket->details ?? []);
        $old = (array) ($d['old'] ?? []);
        $new = (array) ($d['new'] ?? []);
        $rows = [];
        if (isset($new['name'])) {
            $rows[$ticket->category === self::TRANSFER ? 'Account holder' : 'Name'] = [$old['name'] ?? '—', $new['name']];
        }
        if (isset($new['phone'])) {
            $rows['Mobile number'] = [$old['phone'] ?? '—', $new['phone']];
        }
        if (isset($new['relation'])) {
            $rows['Relation to the present holder'] = [null, $new['relation']];
        }
        if (isset($new['field'])) {
            $rows[self::KYC_FIELDS[$new['field']] ?? 'Detail'] = [null, (string) ($new['value'] ?? '')];
        }
        if (filled($d['reason'] ?? null)) {
            $rows['Reason'] = [null, (string) $d['reason']];
        }
        if (filled($d['typed'] ?? null)) {
            $rows['As typed by the dealer'] = [null, (string) $d['typed']];
        }

        return $rows;
    }

    /** "Request letter …", "Aadhaar card" … of each attached file of a request, by its place. */
    public static function documentLabels(SupportTicket $ticket): array
    {
        $labels = [];
        foreach ((array) ($ticket->details['documents'] ?? []) as $key => $indexes) {
            foreach ((array) $indexes as $i) {
                $labels[(int) $i] = self::DOCUMENTS[$ticket->category][$key] ?? ucfirst((string) $key);
            }
        }

        return $labels;
    }

    /** An open request of the same kind for the same distributor — the one to reply on. */
    public static function openTwin(string $category, ?int $memberId): ?SupportTicket
    {
        if (! static::isChangeRequest($category) || ! $memberId) {
            return null;
        }

        return SupportTicket::where('status', 'open')->where('category', $category)->where('member_id', $memberId)->oldest('id')->first();
    }

    /**
     * The Track screens for a ticket of this category, opened on the distributor when one is known.
     *
     * @param  string|null  $text  what the ticket says — a contract number in it opens the Settlements page on that contract
     * @return array<int, array{label: string, url: string}>
     */
    public static function guides(?string $category, ?Member $member = null, ?string $text = null): array
    {
        $out = [];
        foreach (self::GUIDES[$category ?: 'general'] ?? [] as $key) {
            [$page, $label] = self::TRACK[$key];
            if (! $page::canAccess()) {
                continue;
            }
            if ($key === 'settlement') {
                $find = static::settlementSearch($member, $text);
                $out[] = ['label' => $label, 'url' => $page::getUrl('index', $find === null ? [] : ['tableSearch' => $find])];

                continue;
            }
            // Track Stock searches by branch, not by distributor
            $out[] = ['label' => $label, 'url' => $page::getUrl($member && $key !== 'stock' ? ['q' => $member->member_code] : [])];
        }

        return $out;
    }

    /**
     * What the Settlements page is searched for: the contract the ticket names (its number, or the
     * number of its bill), else the distributor — every contract of theirs is then listed.
     */
    public static function settlementSearch(?Member $member, ?string $text): ?string
    {
        preg_match_all('/[A-Z]{2,5}[-\/][A-Z0-9\/-]*\d[A-Z0-9\/-]*/i', (string) $text, $found);
        $numbers = array_values(array_unique(array_map('strtoupper', $found[0])));
        if ($numbers !== []) {
            $contract = \App\Models\MemberContract::query()
                ->when($member, fn ($q) => $q->where('member_id', $member->id))
                ->where(fn ($w) => $w->whereIn('contract_no', $numbers)->orWhereHas('bond', fn ($b) => $b->whereIn('invoice_no', $numbers)))
                ->orderBy('id')->value('contract_no');
            if ($contract) {
                return (string) $contract;
            }
        }

        return $member?->member_code;
    }

    /** The Track screens of one distributor, for the Support Chat popup. */
    public static function guidesForMember(?Member $member): array
    {
        if (! $member) {
            return [];
        }
        $out = [];
        foreach (['distributor', 'earning', 'qr'] as $key) {
            [$page, $label] = self::TRACK[$key];
            if ($page::canAccess()) {
                $out[] = ['label' => $label, 'url' => $page::getUrl(['q' => $member->member_code])];
            }
        }

        return $out;
    }

    /** May this login write the requested change into the distributor's record? (as on Distributors: the super admin) */
    public static function canApply(SupportTicket $ticket): bool
    {
        return (bool) auth()->user()?->isSuperAdmin()
            && $ticket->status === 'open'
            && in_array($ticket->category, [self::PHONE, self::NAME, self::TRANSFER], true)
            && $ticket->member !== null
            && empty($ticket->details['applied_at'])
            && array_filter((array) ($ticket->details['new'] ?? [])) !== [];
    }

    /**
     * Write the requested name / mobile number into the distributor's record: logged in the
     * Distributor Change Log, said on the ticket, and the app is signed out on a new number.
     */
    public static function apply(SupportTicket $ticket): SupportTicket
    {
        abort_unless(static::canApply($ticket), 403, 'This request cannot be applied.');

        return DB::transaction(function () use ($ticket) {
            $member = Member::whereKey($ticket->member_id)->lockForUpdate()->firstOrFail();
            $new = (array) $ticket->details['new'];
            $set = array_filter(['name' => $new['name'] ?? null, 'phone' => $new['phone'] ?? null], fn ($v) => filled($v));
            $old = array_intersect_key(['name' => $member->name, 'phone' => $member->phone], $set);
            $member->update($set);

            MemberChange::create(['member_id' => $member->id, 'kind' => 'profile', 'old' => $old, 'new' => $set, 'is_first' => false,
                'source' => 'admin', 'changed_by' => auth()->id(), 'changed_by_name' => mb_substr((string) auth()->user()?->name, 0, 150)]);
            // the app on the old number / of the old holder is signed out
            if (isset($set['phone']) && method_exists($member, 'tokens')) {
                $member->tokens()->delete();
            }

            $said = collect($set)->map(fn ($v, $k) => ($k === 'phone' ? 'Mobile number' : 'Name') . ': ' . ($old[$k] ?: '—') . ' → ' . $v)->implode("\n");
            SupportTicketReply::create(['ticket_id' => $ticket->id, 'user_id' => auth()->id(),
                'body' => "Changed in the distributor's record on " . now()->format('d M Y H:i') . ".\n" . $said]);
            $ticket->update(['details' => ['applied_at' => now()->toIso8601String(), 'applied_by' => auth()->id()] + (array) $ticket->details]);

            return $ticket->fresh();
        });
    }

    /**
     * Put the open tickets that sit under a broad category (General, Mobile App …) into the
     * category their wording names. Returns [ticket_no => [from, to, subject]]; writes only with $apply.
     */
    public static function recategorise(bool $apply = false): array
    {
        $catchAll = ['general', 'app'];
        // the categories added on 2026-12-23 — the only ones a billing / scheme / commission ticket moves to
        $narrow = array_merge(self::CHANGE_REQUESTS, ['incentive', 'withdrawal', 'sales_return', 'old_system', 'gold_saving', 'login']);
        $moved = [];
        SupportTicket::where('status', 'open')
            ->where(fn ($q) => $q->whereNull('category')->orWhereIn('category', array_merge($catchAll, ['billing', 'scheme', 'commission'])))
            ->orderBy('id')->each(function (SupportTicket $t) use (&$moved, $apply, $catchAll, $narrow) {
                $to = static::categoryOf($t->subject);
                // never INTO a request Head Office acts on (cancel / settlement): those are raised as such
                if (! $to || $to === $t->category || ! isset(SupportTicket::CATEGORIES[$to]) || in_array($to, SupportTicket::REQUESTS, true)) {
                    return;
                }
                if ($t->category !== null && ! in_array($t->category, $catchAll, true) && ! in_array($to, $narrow, true)) {
                    return;
                }
                $moved[$t->ticket_no] = [$t->category, $to, $t->subject];
                if ($apply) {
                    SupportTicket::withoutEvents(fn () => $t->forceFill(['category' => $to])->save());
                }
            });

        return $moved;
    }
}
