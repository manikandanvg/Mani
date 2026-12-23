<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One change of a distributor's bank details or profile picture (board 2026-12-02): what it
 * was, what it became, who changed it (the distributor in the app, or a staff login) and when.
 * Written by the Member model itself, whatever screen saved it.
 */
class MemberChange extends Model
{
    public const BANK_FIELDS = ['bank_holder' => 'Account name', 'bank_acno' => 'Account number', 'bank_name' => 'Bank name', 'ifsc' => 'IFSC code', 'upi' => 'UPI'];

    /** 'profile' = a name / mobile number change made from a ticket request (TicketDesk::apply, 2026-12-23). */
    public const KINDS = ['bank' => 'Bank details', 'photo' => 'Profile picture', 'profile' => 'Name / mobile number'];

    protected $guarded = [];

    protected $casts = ['old' => 'array', 'new' => 'array', 'is_first' => 'boolean'];

    public function member() { return $this->belongsTo(Member::class); }

    /** "Account name X · Account number Y · …" of one side of the change. */
    public function describe(string $side): string
    {
        $values = (array) $this->{$side};
        if ($this->kind === 'photo') {
            return filled($values['photo_path'] ?? null) ? 'Picture on file' : '—';
        }
        $parts = [];
        if ($this->kind === 'profile') {
            return implode(' · ', array_filter([
                filled($values['name'] ?? null) ? 'Name ' . $values['name'] : null,
                filled($values['phone'] ?? null) ? 'Mobile ' . $values['phone'] : null,
            ])) ?: '—';
        }
        foreach (self::BANK_FIELDS as $field => $label) {
            if (filled($values[$field] ?? null)) {
                $parts[] = $label . ' ' . $values[$field];
            }
        }

        return $parts ? implode(' · ', $parts) : '—';
    }
}
