<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'branch';

    use SoftDeletes;

    protected $guarded = [];

    /**
     * Dealership ladder (board 2026-08-26) — the Plans `hid` order, top → bottom:
     *   0 hq · 1 regional · 2 zonal · 3 district · 4 taluk · 5 sub_dealer · 6 reseller (G5 Retailer) ·
     *   7 wholesaler (G24) · 8 area_dealer. (LEVELS keeps the Retailer above the Sub Dealer.)
     * HQ → … → Taluka is the distributor chain; Taluka is its last node — the offline
     * showroom branch that runs the L-BOX. Below it sits the retail tier.
     */
    public const LEVELS = ['hq', 'regional', 'zonal', 'district', 'taluk', 'reseller', 'sub_dealer', 'wholesaler', 'area_dealer'];

    public const LEVEL_LABELS = [
        'hq' => 'Lord (HQ / Super-admin)',
        'regional' => 'Regional Dealership',
        'zonal' => 'Zonal Dealership',
        'district' => 'District Dealership',
        'taluk' => 'Taluka Dealership (showroom / L-BOX)',
        'reseller' => 'G5 Retailer',
        'sub_dealer' => 'Sub Dealer',
        'wholesaler' => 'G24 Wholesaler',
        'area_dealer' => 'Area Distributor',
    ];

    /**
     * Board resolution 2026-10-24: every dealership is either an independent DEALER or one of
     * LORD'S BRANCHES (the dealer becomes the branch in-charge; by TBP stage they move onto
     * the payroll). Schemes may be limited to one kind (Plan::available_to).
     */
    /**
     * Board 2026-11-02/03: only dealers of the HQ chain (regional → taluka) and wholesalers may
     * show their branch payment QR to receive payments; retailers (reseller), area dealers and
     * sub dealers may not.
     */
    public const NO_PAYMENT_QR_LEVELS = ['reseller', 'area_dealer', 'sub_dealer'];

    /** Admin override on the branch form (user 2026-11-03): null = by level, on, off. */
    /**
     * Board 2026-11-25: only DEALERS do a settlement — a Reseller, Sub Dealer or Area Distributor
     * takes no part in it. User, the same day: Head Office decides it per dealership scheme
     * (plans.settlement_enabled, the "Settlement access" switch); these three are how it starts.
     */
    public const NO_SETTLEMENT_LEVELS = ['reseller', 'sub_dealer', 'area_dealer'];

    /** The branch levels whose scheme has the Settlement switched OFF. */
    public static function noSettlementLevels(): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('plans', 'settlement_enabled')) {
            return self::NO_SETTLEMENT_LEVELS;
        }
        $on = [];
        $off = [];
        foreach (\Illuminate\Support\Facades\DB::table('plans')->whereNotNull('hid')->where('hid', '>', 0)
            ->get(['hid', 'settlement_enabled']) as $p) {
            if ($level = self::levelForHid($p->hid)) {
                $p->settlement_enabled ? $on[$level] = true : $off[$level] = true;
            }
        }

        // a level is out only when no scheme of that level has it on
        return array_values(array_diff(array_keys($off), array_keys($on)));
    }

    /** May this branch access the Settlement (Head Office always may)? */
    public function canAccessSettlement(): bool
    {
        return $this->level === 'hq' || ! in_array($this->level, self::noSettlementLevels(), true);
    }

    /**
     * The branch that settles a contract billed at $branchId: that branch when it is an active
     * dealer (or Head Office); otherwise the first active dealer up its supply chain; otherwise
     * Head Office. Null only when no branch is given.
     */
    public static function settlementBranchId(?int $branchId): ?int
    {
        if (! $branchId) {
            return null;
        }
        $seen = [];
        $out = self::noSettlementLevels();
        $branch = static::find($branchId);
        while ($branch && ! isset($seen[$branch->id])) {
            $seen[$branch->id] = true;
            if ($branch->is_active && ! in_array($branch->level, $out, true)) {
                return (int) $branch->id;
            }
            $branch = $branch->source_branch_id ? static::find($branch->source_branch_id) : null;
        }

        return (int) static::where('level', 'hq')->orderBy('id')->value('id') ?: null;
    }

    public const STATIC_QR_OPTIONS = ['on' => 'Enabled', 'off' => 'Disabled'];

    public function showsPaymentQr(): bool
    {
        return match ((string) $this->static_qr) {
            'on' => true,
            'off' => false,
            default => ! in_array((string) $this->level, self::NO_PAYMENT_QR_LEVELS, true),
        };
    }

    public const KIND_DEALER = 'dealer';
    public const KIND_BRANCH = 'branch';
    public const KINDS = [self::KIND_DEALER, self::KIND_BRANCH];
    public const KIND_LABELS = [
        self::KIND_DEALER => 'Dealer (independent dealership)',
        self::KIND_BRANCH => "Lord's Branch (company branch · dealer is the in-charge)",
    ];

    public static function kindLabel(?string $kind): string
    {
        return self::KIND_LABELS[$kind] ?? ($kind ? ucfirst($kind) : '—');
    }

    /** True for HQ and every converted "Lord's Branch"; false for an independent dealer. */
    /** upi://pay deep link for this branch's static QR (null when no UPI id is set). */
    public function upiLink(): ?string
    {
        if (blank($this->upi_id)) {
            return null;
        }

        return 'upi://pay?pa=' . rawurlencode(trim((string) $this->upi_id))
            . '&pn=' . rawurlencode(mb_substr(trim((string) $this->name), 0, 40)) . '&cu=INR';
    }

    /**
     * Board 2026-10-31: the branch payment QR IS the L-BOX static QR — the same QR the app's
     * Wallet → Withdraw at branch screen scans. Launching without boxes, every dealer gets a
     * virtual "static QR" device (board_type qr) so the existing app flow works unchanged.
     */
    public function staticQrDevice(): ?Device
    {
        return Device::where('branch_id', $this->id)->where('status', 'active')
            ->orderByRaw("CASE WHEN board_type = 'qr' THEN 1 ELSE 0 END")   // a real box wins
            ->orderBy('id')->first();
    }

    /** Create the virtual static-QR device for this branch if it has no active device yet. */
    public function ensureStaticQr(): Device
    {
        return $this->staticQrDevice() ?? Device::create([
            'name' => trim((string) $this->name) . ' — payment QR',
            'serial_no' => 'QR-' . $this->id,
            'board_type' => Device::BOARD_STATIC_QR,
            'branch_id' => $this->id,
            'status' => 'active',
            'registered_at' => now(),
            'notes' => 'Static payment QR (no L-BOX) — board 2026-10-31',
        ]);
    }

    /** PNG of the branch's static QR (device uuid), or null when none was generated. */
    public function staticQrUrl(): ?string
    {
        $device = $this->staticQrDevice();

        return $device ? app(\App\Services\Qr\QrCodeService::class)->store($device->uuid, 'lbox-' . $device->serial_no) : null;
    }

    /** The static QR first; else the uploaded image; else a generated QR of the UPI link. */
    public function paymentQrUrl(): ?string
    {
        if ($url = $this->staticQrUrl()) {
            return $url;
        }
        if (filled($this->payment_qr_path)) {
            return media_url($this->payment_qr_path);
        }

        return $this->upiLink() ? route('branch.payment-qr', $this) : null;
    }

    public function isLordBranch(): bool
    {
        return $this->kind === self::KIND_BRANCH || $this->level === 'hq';
    }

    /** The kind used for scheme availability checks (HQ always counts as a Lord's Branch). */
    public function kindForSchemes(): string
    {
        return $this->isLordBranch() ? self::KIND_BRANCH : self::KIND_DEALER;
    }

    /** Plans.hid → branch level (0 = HQ itself, never assigned to a dealer). User 2026-12-21: hid 5 is the Sub Dealer plan (P213) and hid 6 the G5 Retailer plan (P201) — the two were crossed. */
    public const HID_LEVELS = [1 => 'regional', 2 => 'zonal', 3 => 'district', 4 => 'taluk', 5 => 'sub_dealer', 6 => 'reseller', 7 => 'wholesaler', 8 => 'area_dealer'];

    /**
     * Who each level may order stock FROM — the board's FINAL matrix (2026-08-26):
     *
     *   Buyer            HQ  Regional Zonal District Taluka Retailer Wholesaler
     *   1 Regional        ✓
     *   2 Zonal           ✓    ✓
     *   3 District        ✓    ✓       ✓
     *   4 Taluka          ✓    ✓       ✓      ✓
     *   5 G5 Retailer     ✓    ✓       ✓      ✓        ✓
     *   6 Sub Dealer      ✓    ✓       ✓      ✓        ✓
     *   7 G24 Wholesaler  ✓                            ✓       ✓
     *   8 Area Distrib.   ✓    ✓       ✓      ✓        ✓       ✓        ✓
     *
     * User 2026-12-21: G5 Retailer and Sub Dealer both order from Taluka and above — a Sub
     * Dealer no longer orders from a Retailer or a Wholesaler.
     */
    public const ALLOWED_SOURCES = [
        'regional' => ['hq'],
        'zonal' => ['hq', 'regional'],
        'district' => ['hq', 'regional', 'zonal'],
        'taluk' => ['hq', 'regional', 'zonal', 'district'],
        'reseller' => ['hq', 'regional', 'zonal', 'district', 'taluk'],
        'sub_dealer' => ['hq', 'regional', 'zonal', 'district', 'taluk'],
        'wholesaler' => ['hq', 'taluk', 'reseller'],
        'area_dealer' => ['hq', 'regional', 'zonal', 'district', 'taluk', 'reseller', 'wholesaler'],
    ];

    /** Seller levels that earn a stock-transfer margin (HQ earns none; Sub Dealer / Area Distributor never sell on). */
    public const SELLER_LEVELS = ['regional', 'zonal', 'district', 'taluk', 'reseller', 'wholesaler'];

    public static function levelLabel(?string $level): string
    {
        return self::LEVEL_LABELS[$level] ?? ($level ? ucfirst(str_replace('_', ' ', $level)) : '—');
    }

    /** Branch level a dealership plan confers, from its hid (null for non-dealership plans). */
    public static function levelForHid(int|string|null $hid): ?string
    {
        return $hid === null || $hid === '' ? null : (self::HID_LEVELS[(int) $hid] ?? null);
    }

    /** Allowed source levels for a level; unknown / unset level → the levels above it (legacy rule). */
    public static function allowedSourceLevels(?string $level): array
    {
        if (isset(self::ALLOWED_SOURCES[$level])) {
            return self::ALLOWED_SOURCES[$level];
        }
        $own = static::levelIndex($level);

        return array_values(array_filter(array_slice(self::LEVELS, 0, $own), fn ($l) => $l === 'hq' || in_array($l, self::SELLER_LEVELS, true)));
    }

    protected $casts = [
        'order_limit' => 'decimal:2',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'bill_margin' => 'decimal:3',
        'digi_cash_balance' => 'decimal:2',
        'gold_gm_margin' => 'decimal:2',
        'silver_gm_margin' => 'decimal:2',
        'stock_trans_margin' => 'decimal:3',
        'vat_pct' => 'decimal:3',
        'is_active' => 'boolean',
    ];

    /**
     * INR per 1 unit of this branch's operating currency, read now (callers freeze it
     * onto the document). INR base → 1.0; otherwise the inverse of currencies.rate_to_base
     * (which is "currency units per 1 INR").
     */
    public function fxRateToBase(): float
    {
        $code = strtoupper($this->currency_code ?: 'INR');
        $base = strtoupper(\App\Support\Money::base()?->code ?? 'INR');
        if ($code === $base) {
            return 1.0;
        }
        $perInr = (float) Currency::where('code', $code)->value('rate_to_base');
        if ($perInr <= 0) {
            // Fail LOUDLY: a silent 1.0 here would freeze fx=1.0 onto invoices,
            // ledgers and CBC/RD entries — mispricing everything at this branch
            // by the whole fx factor with no visible symptom.
            throw new \RuntimeException(
                "No usable exchange rate for {$code}: currencies.rate_to_base must be set > 0 before this branch can transact."
            );
        }

        return round(1 / $perInr, 6);
    }

    public function currencySymbol(): string
    {
        return \App\Support\Money::currency($this->currency_code ?: 'INR')?->symbol ?? '';
    }

    /**
     * Tax structure for a sale at this branch. GST splits the per-line GST into CGST/SGST
     * (India); VAT applies vat_pct to the taxable base; none is tax-free.
     *
     * @return array{mode:string,total:float,cgst:float,sgst:float}
     */
    public function taxOn(float $taxable, float $gstFromLines): array
    {
        return match ($this->tax_regime) {
            'vat' => ['mode' => 'vat', 'total' => round($taxable * (float) $this->vat_pct / 100, 2), 'cgst' => 0.0, 'sgst' => 0.0],
            'none' => ['mode' => 'none', 'total' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0],
            default => ['mode' => 'gst', 'total' => round($gstFromLines, 2), 'cgst' => round($gstFromLines / 2, 2), 'sgst' => round($gstFromLines / 2, 2)],
        };
    }

    /** Legacy ci_users.desiname → dealership level (null when the designation is blank / unknown). */
    public static function levelFromDesignation(?string $designation): ?string
    {
        return match (mb_strtolower(trim((string) $designation))) {
            'reseller' => 'reseller', 'taluk', 'taluka' => 'taluk', 'zonal' => 'zonal', 'district' => 'district',
            'regional' => 'regional', 'wholesaler' => 'wholesaler', 'area dealer', 'area distributor' => 'area_dealer',
            'sub dealer' => 'sub_dealer', default => null,
        };
    }

    /**
     * The FULL branch name used in every dropdown (board 2026-11-15):
     * "Branch name (in-charge / city / phone)" — blank parts are dropped. It is what tells
     * 1,180 "LORD JEWELLER" rows apart (user 2026-11-02).
     */
    public function pickLabel(): string
    {
        $parts = array_filter([trim((string) $this->incharge), trim((string) $this->city), trim((string) $this->phone)]);

        return trim((string) $this->name) . ($parts ? ' (' . implode(' / ', $parts) . ')' : '');
    }

    /** pickLabel() as a dropdown shows it: Head Office is named as such. */
    public function optionLabel(): string
    {
        return ($this->level === 'hq' ? 'Head Office — ' : '') . $this->pickLabel();
    }

    /**
     * [id => full name] of every branch, for a form dropdown (board 2026-11-15: every branch
     * dropdown is searchable on the full name). Kept for the request — a page may hold several.
     */
    public static function fullOptions(bool $activeOnly = false): array
    {
        static $cache = [];

        return $cache[(int) $activeOnly] ??= static::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderByRaw("level = 'hq' desc")->orderBy('name')->orderBy('city')
            ->get(['id', 'name', 'level', 'incharge', 'city', 'phone'])
            ->mapWithKeys(fn (self $b) => [$b->id => $b->optionLabel()])->all();
    }

    /**
     * Options for a searchable branch select: matches name, city, phone or in-charge.
     * User 2026-12-16: Head Office comes first and is found by "HQ" / "Head Office" too — it
     * was lost among the branches of the same name, beyond the first 50.
     */
    public static function pickOptions(?string $search = null, int $limit = 50, ?\Closure $scope = null): array
    {
        $q = static::query()->orderByRaw("level = 'hq' desc")->orderBy('name')->orderBy('city');
        if ($scope) {
            $scope($q);
        }
        if (filled($search)) {
            $term = trim($search);
            $like = '%' . $term . '%';
            $hq = mb_strlen($term) >= 2 && (stripos('head office', $term) === 0 || stripos('hq', $term) === 0);
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('city', 'like', $like)
                ->orWhere('phone', 'like', $like)->orWhere('incharge', 'like', $like)
                ->when($hq, fn ($x) => $x->orWhere('level', 'hq')));
        }

        return $q->limit($limit)->get()->mapWithKeys(fn (self $b) => [$b->id => $b->optionLabel()])->all();
    }

    public function members() { return $this->hasMany(Member::class); }

    public function users() { return $this->hasMany(User::class); }

    /** @var array<int, array{phone: ?string, map: ?string}> per-request memo of staffPhone() / mapId() */
    protected static array $staffMemo = [];

    /** The branch's own login that the staff columns read: an active one first, the oldest of them. */
    protected function staffInfo(): array
    {
        $id = (int) $this->getKey();
        if (! isset(self::$staffMemo[$id])) {
            $logins = User::where('branch_id', $id)->orderByRaw("status = 'active' desc")->orderBy('id')->get(['phone', 'member_code']);
            self::$staffMemo[$id] = [
                'phone' => $logins->first(fn ($u) => filled($u->phone))?->phone,
                'map' => $logins->first(fn ($u) => filled($u->member_code))?->member_code,
            ];
        }

        return self::$staffMemo[$id];
    }

    /**
     * Board 2026-12-05: the phone shown for a branch is the one on its STAFF record (the branch's
     * login) — the branch's own phone only when the staff record has none.
     */
    public function staffPhone(): ?string
    {
        return $this->staffInfo()['phone'] ?: (filled($this->phone) ? (string) $this->phone : null);
    }

    /** MAP ID = the distributor ID the branch's login is mapped to (legacy ci_users.mapid). */
    public function mapId(): ?string
    {
        return $this->staffInfo()['map'];
    }

    /** Search helper for the staff-phone / MAP ID columns: branches whose login matches. */
    public static function idsMatchingStaff(string $search): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('users')->select('branch_id')->whereNotNull('branch_id')
            ->where(fn ($q) => $q->where('phone', 'like', "%{$search}%")->orWhere('member_code', 'like', "%{$search}%"));
    }

    /**
     * The four "who is this branch" columns every returns table carries (board 2026-12-05):
     * Branch Incharge, Staff phone, City, MAP ID. $relation = the record's branch relation.
     *
     * @return array<int, \Filament\Tables\Columns\TextColumn>
     */
    public static function whoColumns(string $relation = 'branch'): array
    {
        $branchOf = fn ($record) => $record->{$relation};
        $bySearch = fn (string $column) => fn ($query, string $search) => $query->whereHas($relation, fn ($b) => $b->where($column, 'like', "%{$search}%"));

        return [
            \Filament\Tables\Columns\TextColumn::make($relation . '_incharge')->label('Branch Incharge')
                ->state(fn ($record) => $branchOf($record)?->incharge)->placeholder('—')->wrap()
                ->searchable(query: $bySearch('incharge'))->toggleable(),
            \Filament\Tables\Columns\TextColumn::make($relation . '_staff_phone')->label('Staff phone')
                ->state(fn ($record) => $branchOf($record)?->staffPhone())->placeholder('—')->copyable()
                ->searchable(query: fn ($query, string $search) => $query->where(fn ($w) => $w
                    ->whereIn($query->getModel()->qualifyColumn($query->getModel()->{$relation}()->getForeignKeyName()), static::idsMatchingStaff($search))
                    ->orWhereHas($relation, fn ($b) => $b->where('phone', 'like', "%{$search}%"))))
                ->toggleable(),
            \Filament\Tables\Columns\TextColumn::make($relation . '_city')->label('City')
                ->state(fn ($record) => $branchOf($record)?->city)->placeholder('—')
                ->searchable(query: $bySearch('city'))->toggleable(),
            \Filament\Tables\Columns\TextColumn::make($relation . '_map_id')->label('MAP ID')
                ->state(fn ($record) => $branchOf($record)?->mapId())->placeholder('—')->copyable()
                ->searchable(query: fn ($query, string $search) => $query
                    ->whereIn($query->getModel()->qualifyColumn($query->getModel()->{$relation}()->getForeignKeyName()), static::idsMatchingStaff($search)))
                ->toggleable(),
        ];
    }

    /** The branch one hop up the chain that this branch orders stock from. */
    public function sourceBranch() { return $this->belongsTo(Branch::class, 'source_branch_id'); }

    /** Branches that source their stock from this branch (one hop down). */
    public function childBranches() { return $this->hasMany(Branch::class, 'source_branch_id'); }

    /**
     * Is this branch a VALID supplier of $buyer — its recorded source AND at a level the
     * board's buys-from matrix allows for the buyer's level? (Complaint 2026-11-11: the
     * legacy import wrote each dealer's SPONSOR as its "supplier", so 250 of the 326 links
     * break the matrix — an Area Distributor "supplying" another, etc. Those links confer
     * nothing: no approval right, no stock shipped from the sponsor.)
     */
    public function maySupply(?Branch $buyer): bool
    {
        if (static::hqOnlySourcing()) {
            return false;   // user 2026-11-11: every branch orders from Head Office until confirmed
        }

        // Head Office is never a "supplier branch": an order with no dealer supplier is simply
        // added by Head Office, exactly as while every branch ordered from it.
        if ((string) $this->level === 'hq') {
            return false;
        }

        return $buyer !== null
            && (int) $buyer->source_branch_id === (int) $this->getKey()
            && in_array((string) $this->level, static::allowedSourceLevels($buyer->level), true)
            && $buyer->sourceApprovedByAdmin();
    }

    /** @var array<string, bool> */
    protected static array $sourceApprovalCache = [];

    /**
     * User 2027-01-01 (hierarchy trial): a dealer becomes a branch's supplier ONLY through an
     * Order Source Request that Head Office approved since the hierarchy was opened
     * (config features.hierarchy_from). A supplier link from the old system, the auto-map or a
     * hand edit confers nothing — the branch stays on Head Office until its request is approved.
     */
    public function sourceApprovedByAdmin(): bool
    {
        if (! $this->source_branch_id) {
            return false;
        }
        $key = $this->getKey() . ':' . $this->source_branch_id;

        return static::$sourceApprovalCache[$key] ??= BranchSourceChangeRequest::query()
            ->where('branch_id', $this->getKey())
            ->where('requested_source_branch_id', $this->source_branch_id)
            ->where('status', 'approved')
            ->where('decided_at', '>=', (string) config('features.hierarchy_from', '2027-01-01'))
            ->exists();
    }

    public static function forgetSourceApprovals(): void
    {
        static::$sourceApprovalCache = [];
    }

    /** User 2026-11-11: all branches source from Head Office only (config features.hq_only_sourcing). */
    public static function hqOnlySourcing(): bool
    {
        return (bool) config('features.hq_only_sourcing', true);
    }

    /** The branch that fulfils this branch's stock orders: its valid supplier, else null (= Head Office adds the stock). */
    public function orderSupplier(): ?Branch
    {
        $source = $this->sourceBranch;

        return $source && $source->maySupply($this) ? $source : null;
    }

    /** Position of a level in the top→bottom chain; unknown/null sorts to the bottom. */
    public static function levelIndex(?string $level): int
    {
        $i = array_search($level, self::LEVELS, true);

        return $i === false ? count(self::LEVELS) : $i;
    }

    /**
     * Branches that may act as THIS branch's supplier (order source): active branches at
     * the levels in this level's allow-list (ALLOWED_SOURCES). Every level may buy from HQ
     * in the final matrix; $hqOverride is kept so the HQ Branch form always offers Head
     * Office even for a level whose list might later drop it.
     */
    public function sourceCandidates(bool $hqOverride = false)
    {
        $levels = static::allowedSourceLevels($this->level);
        if ($hqOverride && ! in_array('hq', $levels, true)) {
            $levels[] = 'hq';
        }

        return static::query()
            ->whereKeyNot($this->getKey())
            ->whereIn('level', $levels)
            ->where('is_active', true)
            ->orderBy('name');
    }

    /**
     * The distributor (semi-admin) login that operates this branch — the legacy
     * ci_users row keyed by brid. Used by the "View as Dealer" impersonation action.
     */
    public function distributorUser()
    {
        return $this->hasOne(User::class)
            ->where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('name', 'distributor'));
    }

    /** Bank details of the branch (board 2026-11-25) — every change to them is logged. */
    public const BANK_FIELDS = ['bank_name', 'bank_holder', 'bank_acno', 'bank_ifsc'];

    public function bankChanges() { return $this->hasMany(BranchBankChange::class)->orderByDesc('id'); }

    /** How many times the bank details were CHANGED (the first entry is not a change). */
    public function bankChangeCount(): int
    {
        return $this->bankChanges()->where('is_first', false)->count();
    }

    /** Write one line of the bank-change log; $old = the values before the save. */
    protected function logBankChange(array $old): void
    {
        $new = [];
        foreach (self::BANK_FIELDS as $f) {
            $old[$f] = filled($old[$f] ?? null) ? trim((string) $old[$f]) : null;
            $new[$f] = filled($this->{$f}) ? trim((string) $this->{$f}) : null;
        }
        if ($old === $new || ! \Illuminate\Support\Facades\Schema::hasTable('branch_bank_changes')) {
            return;
        }
        $user = auth()->user();
        $row = ['branch_id' => $this->getKey(), 'is_first' => array_filter($old) === [], 'changed_by' => $user?->id,
            'changed_by_name' => $user ? mb_substr((string) $user->name, 0, 150) : null];
        foreach (self::BANK_FIELDS as $f) {
            $row['old_' . $f] = $old[$f];
            $row['new_' . $f] = $new[$f];
        }
        BranchBankChange::create($row);
    }

    protected static function booted(): void
    {
        // Bank details (board 2026-11-25): whatever screen saves them, the change is logged.
        static::created(function (Branch $branch) {
            $branch->logBankChange([]);
        });
        static::updated(function (Branch $branch) {
            if ($branch->wasChanged(self::BANK_FIELDS)) {
                $branch->logBankChange(array_intersect_key($branch->getOriginal(), array_flip(self::BANK_FIELDS)));
            }
        });

        // HQ-only sourcing (user 2026-11-11): a branch can never be saved pointing at another
        // dealer — whatever screen or command tried, the supplier stays Head Office.
        static::saving(function (Branch $branch) {
            if ($branch->source_branch_id && static::hqOnlySourcing()
                && static::whereKey($branch->source_branch_id)->value('level') !== 'hq') {
                $branch->source_branch_id = null;
            }
        });

        // When a branch is saved without coordinates, geocode from its address so it
        // appears on the store map. Best-effort: silent on failure, skipped in tests.
        static::saved(function (Branch $branch) {
            if (app()->runningUnitTests()) {
                return;
            }
            // Only when the ADDRESS was touched (complaint 2026-11-27): nearly every branch has no
            // map pin, so every save — a bank-details save included — waited on the map service
            // (up to 20 s) and could time out before the page answered.
            if (! $branch->wasRecentlyCreated && ! $branch->wasChanged(['address', 'city', 'pincode'])) {
                return;
            }
            $missing = blank($branch->latitude) || (float) $branch->latitude == 0.0;
            // Board 2026-12-02: the store locator follows the PINCODE — a changed pincode moves
            // the pin, unless the same save typed the coordinates by hand.
            $pinMoved = ! $branch->wasRecentlyCreated && $branch->wasChanged('pincode') && filled($branch->pincode)
                && ! $branch->wasChanged(['latitude', 'longitude']);
            $hasAddress = filled($branch->address) || filled($branch->city) || filled($branch->pincode);
            if ((! $missing && ! $pinMoved) || ! $hasAddress) {
                return;
            }
            try {
                app(\App\Services\Geocode\BranchLocator::class)->locate($branch);
            } catch (\Throwable) {
                // ignore — the branches:geocode command can backfill later
            }
        });
    }
}

