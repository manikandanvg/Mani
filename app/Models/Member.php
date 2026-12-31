<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Member extends Model implements AuthenticatableContract
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'network';

    public const ACTIVITY_IGNORE = ['downline_count', 'gbv', 'unpure_gbv'];

    use Authenticatable;   // acts as the mobile API user (token auth, no password)
    use HasApiTokens;
    use Notifiable;        // app inbox (database channel) + FCM push later
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'joined_on' => 'date',
        'dob' => 'date',
        'bv' => 'decimal:2',
        'gbv' => 'decimal:2',
        'unpure_bv' => 'decimal:2',
        'unpure_gbv' => 'decimal:2',
        'pan_verified' => 'boolean',
        'aadhaar_verified' => 'boolean',
        'pan_verified_at' => 'datetime',
        'aadhaar_verified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Welcome notification for app-era joins (board 2026-08-11). Console paths
        // (legacy import, seeders) are excluded so bulk inserts never mass-welcome.
        static::created(function (self $member) {
            if (app()->runningInConsole()) {
                return;
            }
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($member) {
                \App\Services\Push\Notifier::to($member, 'system',
                    'Welcome to the Lord Jeweller family!',
                    'Your distributor ID is ' . $member->member_code
                        . '. Log into the app with your registered mobile to track your schemes, gold QRs and earnings.',
                    route: '/profile',
                );
            });
        });

        // Stamp the verified-at clock whenever a KYC flag flips (board 2026-08-12:
        // the Re-KYC window compares against these — an admin toggle must count).
        static::saving(function (self $member) {
            if ($member->isDirty('pan_verified')) {
                $member->pan_verified_at = $member->pan_verified ? now() : null;
            }
            if ($member->isDirty('aadhaar_verified')) {
                $member->aadhaar_verified_at = $member->aadhaar_verified ? now() : null;
            }
        });

        // Board 2026-12-02: a change of the bank details or the profile picture is logged
        // (Cloud Data → Distributor Change Log) and acknowledged to the distributor — whatever
        // screen made it. Bulk console work (imports) is left out.
        static::updated(function (self $member) {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return;
            }
            $actor = auth()->user();
            $by = ['source' => $actor instanceof self ? 'app' : 'admin',
                'changed_by' => $actor instanceof self ? null : $actor?->id,
                'changed_by_name' => $actor ? mb_substr((string) $actor->name, 0, 150) : null];

            $bank = array_keys(MemberChange::BANK_FIELDS);
            if ($member->wasChanged($bank)) {
                $clean = fn (array $v) => array_map(fn ($x) => filled($x) ? trim((string) $x) : null, $v);
                $old = $clean(array_intersect_key($member->getOriginal(), array_flip($bank)) + array_fill_keys($bank, null));
                $new = $clean($member->only($bank));
                if ($old != $new) {
                    MemberChange::create(['member_id' => $member->id, 'kind' => 'bank', 'old' => $old, 'new' => $new,
                        'is_first' => array_filter($old) === []] + $by);
                    \App\Services\Push\Notifier::to($member, 'system', 'Bank details changed',
                        'The bank details on your profile were ' . (array_filter($old) === [] ? 'added' : 'changed')
                            . ($new['bank_acno'] ? ' — account ending ' . substr($new['bank_acno'], -4) : '')
                            . '. If this was not you, contact your branch or Head Office at once.',
                        route: '/profile');
                }
            }
            if ($member->wasChanged('photo_path')) {
                MemberChange::create(['member_id' => $member->id, 'kind' => 'photo', 'old' => ['photo_path' => $member->getOriginal('photo_path')],
                    'new' => ['photo_path' => $member->photo_path], 'is_first' => blank($member->getOriginal('photo_path'))] + $by);
                \App\Services\Push\Notifier::to($member, 'system', 'Profile picture changed',
                    'Your profile picture was updated. If this was not you, contact your branch or Head Office.', route: '/profile');
            }
        });

        // KYC-verified acknowledgements (board 2026-08-11).
        static::updated(function (self $member) {
            if ($member->wasChanged('pan_verified') && $member->pan_verified) {
                \App\Services\Push\Notifier::to($member, 'system',
                    'PAN verified ✓',
                    'Your PAN has been verified successfully' . ($member->pan_verified_name ? ' as ' . $member->pan_verified_name : '') . '.',
                    route: '/profile',
                );
            }
            if ($member->wasChanged('aadhaar_verified') && $member->aadhaar_verified) {
                \App\Services\Push\Notifier::to($member, 'system',
                    'Aadhaar verified ✓',
                    'Your Aadhaar has been verified successfully. Your KYC is up to date.',
                    route: '/profile',
                );
            }
        });
    }

    /**
     * Distributor ID for running serial $n. User 2026-12-31 (New Year announcement, point 5):
     * from 1 Jan 2027 it is LJW + year (27) + day-month of joining (0101) + the SAME running
     * serial that was being issued (20,05x …) — e.g. LJW2701012005x. Before that date the old
     * zero-padded form. IDs already issued are never rewritten.
     */
    public static function formatCode(int $n, int $pad = 7, $date = null): string
    {
        $day = $date === null ? now() : \Illuminate\Support\Carbon::parse($date);
        if (Plan::newYear2027Applies($day)) {
            return 'LJW' . $day->format('y') . $day->format('dm') . $n;
        }

        return 'LJW' . str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
    }

    public function upline() { return $this->belongsTo(Member::class, 'upline_id'); }
    public function referrer() { return $this->belongsTo(Member::class, 'referrer_id'); }
    public function downlines() { return $this->hasMany(Member::class, 'upline_id'); }
    public function rank() { return $this->belongsTo(Rank::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function wallet() { return $this->hasOne(MemberWallet::class); }
    /** Settled TBP stage awards (board 2026-12-02). */
    public function tbpAwards() { return $this->hasMany(TbpAward::class); }
    public function employeeProfile() { return $this->hasOne(EmployeeProfile::class); }
    /** GBV / BV baseline per month (Monthly Tasks engine). */
    public function monthSnapshots() { return $this->hasMany(MemberMonthSnapshot::class); }
    public function bonds() { return $this->hasMany(Bond::class); }
    public function user() { return $this->belongsTo(User::class); }

    /**
     * Full KYC (board 2026-08-12 item 1): PAN digitally verified AND Aadhaar
     * verified. Drives the green "Verified" badge everywhere a member is shown
     * (admin tables, genealogy nodes, the app profile/tree).
     */
    public function getKycVerifiedAttribute(): bool
    {
        return (bool) $this->pan_verified && (bool) $this->aadhaar_verified;
    }

    public function deviceTokens() { return $this->morphMany(DeviceToken::class, 'owner'); }

    /** Push targets for the FCM notification channel. */
    public function routeNotificationForFcm(): array
    {
        return $this->deviceTokens()->pluck('token')->all();
    }
}
