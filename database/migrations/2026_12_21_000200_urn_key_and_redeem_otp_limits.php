<?php

use App\Services\BranchOrderService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-21.
 *
 *  urn_key           what two bank references are compared by: letters + numbers only, leading
 *                    zeros dropped. The URN as typed stays in urn_no. Back-filled for every row.
 *  otp_attempts /    redemption code: 15 minutes, five wrong attempts, then no redemption of that
 *  otp_locked_until  QR until the next day.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['branch_order_requests', 'advance_booking_payments'] as $table) {
            if (! Schema::hasColumn($table, 'urn_key')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('urn_key', 60)->nullable()->after('urn_no')->index();
                });
            }
            DB::table($table)->whereNotNull('urn_no')->orderBy('id')->select('id', 'urn_no')
                ->chunkById(1000, function ($rows) use ($table) {
                    foreach ($rows as $r) {
                        DB::table($table)->where('id', $r->id)->update(['urn_key' => BranchOrderService::urnKey($r->urn_no)]);
                    }
                });
        }

        Schema::table('redeemable_qrs', function (Blueprint $t) {
            if (! Schema::hasColumn('redeemable_qrs', 'otp_attempts')) {
                $t->unsignedTinyInteger('otp_attempts')->default(0)->after('otp_sent_at');
                $t->timestamp('otp_locked_until')->nullable()->after('otp_attempts');
            }
        });
    }

    public function down(): void
    {
        foreach (['branch_order_requests', 'advance_booking_payments'] as $table) {
            if (Schema::hasColumn($table, 'urn_key')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('urn_key'));
            }
        }
        if (Schema::hasColumn('redeemable_qrs', 'otp_attempts')) {
            Schema::table('redeemable_qrs', fn (Blueprint $t) => $t->dropColumn(['otp_attempts', 'otp_locked_until']));
        }
    }
};
