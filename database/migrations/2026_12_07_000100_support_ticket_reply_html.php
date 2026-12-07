<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-07: ticket replies are written with a rich-text editor. `body` stays the plain
 * text (push notification, search, exports); `body_html` is what the desk formatted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('support_ticket_replies', 'body_html')) {
            Schema::table('support_ticket_replies', function (Blueprint $table) {
                $table->longText('body_html')->nullable()->after('body');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_ticket_replies', 'body_html')) {
            Schema::table('support_ticket_replies', function (Blueprint $table) {
                $table->dropColumn('body_html');
            });
        }
    }
};
