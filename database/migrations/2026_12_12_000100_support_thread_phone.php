<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// User 2026-12-12: Support Chat is merged BY PHONE NUMBER — one person with several distributor
// IDs (or a distributor who is also a customer) on one number is ONE line on the desk's list.
// support_threads.phone = the owner's number, last 10 digits, kept on the chat so the list can
// group on it. Nothing is merged or removed: each login still owns its own chat in the app.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('support_threads', 'phone')) {
            Schema::table('support_threads', function (Blueprint $table) {
                $table->string('phone', 20)->nullable()->after('owner_id');
                $table->index(['phone', 'status']);
            });
        }

        DB::table('support_threads')->select('owner_type')->distinct()->pluck('owner_type')->each(function ($type) {
            $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel((string) $type) ?? (string) $type;
            if (! class_exists($class)) {
                return;
            }
            $table = (new $class)->getTable();
            if (! Schema::hasColumn($table, 'phone')) {
                return;
            }
            DB::table('support_threads')->where('owner_type', $type)->orderBy('id')
                ->select('id', 'owner_id')->chunkById(500, function ($threads) use ($table) {
                    $phones = DB::table($table)->whereIn('id', $threads->pluck('owner_id')->filter()->unique())->pluck('phone', 'id');
                    foreach ($threads as $t) {
                        $digits = preg_replace('/\D+/', '', (string) ($phones[$t->owner_id] ?? '')) ?? '';
                        DB::table('support_threads')->where('id', $t->id)
                            ->update(['phone' => $digits === '' ? null : substr($digits, -10)]);
                    }
                });
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_threads', 'phone')) {
            Schema::table('support_threads', function (Blueprint $table) {
                $table->dropIndex(['phone', 'status']);
                $table->dropColumn('phone');
            });
        }
    }
};
