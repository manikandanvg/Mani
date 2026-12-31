<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Setting;
use Illuminate\Support\HtmlString;

/**
 * The company's bank account a dealer pays a stock order into (New Year announcement 2027,
 * point 1 — account name "LORDICL GLOBAL GOLD PRIVATE LIMITED"). Shown on the Order Form and
 * the Customize Order Form (user 2027-01-01).
 *
 * The figures below are the defaults; a `settings` row of group `company` with the same key
 * (bank_holder, bank_account, bank_name, bank_ifsc, bank_branch, bank_address) overrides one
 * without a code change.
 */
class CompanyBank
{
    public const DEFAULTS = [
        'bank_holder' => 'LORDICL GLOBAL GOLD PRIVATE LIMITED',
        'bank_account' => '00000045243561806',
        'bank_name' => 'STATE BANK OF INDIA',
        'bank_ifsc' => 'SBIN0009664',
        'bank_branch' => 'SIVAKASI TOWN (09664)',
        'bank_address' => '15, Gandhi Road, Sivakasi Bus Stand, Sivakasi, Virudhunagar - 626123',
    ];

    /** @return array{bank_holder:string, bank_account:string, bank_name:string, bank_ifsc:string, bank_branch:string, bank_address:string} */
    public static function details(): array
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $kv = Setting::where('group', 'company')->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all();
            } catch (\Throwable) {
                $kv = [];
            }
            $cache = self::DEFAULTS;
            foreach ($kv as $k => $v) {
                if (filled($v)) {
                    $cache[$k] = (string) $v;
                }
            }
        }

        return $cache;
    }

    /**
     * The "pay into" block of an order form. $supplier = the dealer that supplies this branch
     * (hierarchy): its own bank account is shown for the goods, the company account stays for
     * what is always paid to Head Office.
     */
    public static function block(?Branch $supplier = null): HtmlString
    {
        $d = self::details();
        $card = function (string $title, array $rows): string {
            $html = '<div class="rounded-lg border border-gray-200 dark:border-white/10 p-3"><div class="text-xs font-semibold uppercase tracking-wide text-gray-500">' . e($title) . '</div>'
                . '<dl class="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2">';
            foreach ($rows as [$k, $v, $wide]) {
                if (blank($v)) {
                    continue;
                }
                $html .= '<div class="' . ($wide ? 'sm:col-span-2' : '') . '"><dt class="inline text-gray-500">' . e($k) . ': </dt><dd class="inline font-semibold select-all">' . e($v) . '</dd></div>';
            }

            return $html . '</dl></div>';
        };

        $html = '';
        if ($supplier && filled($supplier->bank_acno)) {
            $html .= $card(__('Pay your supplier') . ' — ' . $supplier->name, [
                [__('Account name'), $supplier->bank_holder ?: $supplier->name, true],
                [__('Account number'), $supplier->bank_acno, false],
                [__('IFSC code'), $supplier->bank_ifsc, false],
                [__('Bank'), $supplier->bank_name, true],
            ]);
        }
        $html .= $card($supplier ? __('Head Office bank account') : __('Pay into this bank account'), [
            [__('Account name'), $d['bank_holder'], true],
            [__('Account number'), $d['bank_account'], false],
            [__('IFSC code'), $d['bank_ifsc'], false],
            [__('Bank'), $d['bank_name'], false],
            [__('Branch'), $d['bank_branch'], false],
            [__('Address'), $d['bank_address'], true],
        ]);

        return new HtmlString('<div class="space-y-3">' . $html . '</div>');
    }
}
