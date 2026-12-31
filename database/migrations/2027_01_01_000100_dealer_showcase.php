<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dealer Showcase (New Year announcement 2027, point 8; user 2027-01-01).
 *
 * Brochures, brand materials, jewellery shop kits, calendars, diaries, L-BOX, B-BOX … that a
 * DEALER buys from Head Office. Not the e-com catalogue: these products are seen in the dealer
 * login only.
 *
 *  showcase_products     what Head Office offers: name, category, MRP, offer, selling price,
 *                        image, description
 *  showcase_orders       a dealer's order. Nothing is paid when it is placed: Head Office adds
 *                        the transport charge and approves, and only THEN the total is taken
 *                        from the branch's Digi cash or cash stock (the dealer's choice)
 *  showcase_order_items  the lines, with the name and price as they stood on the order
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('showcase_products')) {
            Schema::create('showcase_products', function (Blueprint $t) {
                $t->id();
                $t->string('name', 160);
                $t->string('category', 80)->nullable()->index();
                $t->text('description')->nullable();
                $t->string('image_path')->nullable();
                $t->decimal('mrp', 12, 2)->default(0);
                $t->string('offer', 120)->nullable();           // e.g. "20 % off", "New Year offer"
                $t->decimal('selling_price', 12, 2)->default(0);
                $t->boolean('is_active')->default(true)->index();
                $t->integer('sort')->default(100);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('showcase_orders')) {
            Schema::create('showcase_orders', function (Blueprint $t) {
                $t->id();
                $t->string('order_no', 30)->unique();
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
                // pending → approved → dispatched → delivered · rejected · cancelled · refunded
                $t->string('status', 20)->default('pending')->index();
                $t->string('pay_from', 20);                     // digi_cash | cash_stock
                $t->unsignedInteger('items_count')->default(0);
                $t->decimal('items_total', 14, 2)->default(0);
                $t->decimal('transport_charge', 12, 2)->nullable();   // entered by Head Office on approval
                $t->decimal('grand_total', 14, 2)->default(0);
                $t->decimal('paid_amount', 14, 2)->default(0);        // what was actually taken from the branch
                $t->string('delivery_address', 500)->nullable();
                $t->string('note', 500)->nullable();
                $t->string('admin_note', 500)->nullable();
                $t->string('courier', 120)->nullable();
                $t->string('tracking_no', 120)->nullable();
                $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('decided_at')->nullable();
                $t->timestamp('dispatched_at')->nullable();
                $t->timestamp('delivered_at')->nullable();
                $t->timestamps();
                $t->index(['branch_id', 'status']);
            });
        }

        if (! Schema::hasTable('showcase_order_items')) {
            Schema::create('showcase_order_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('showcase_order_id')->constrained('showcase_orders')->cascadeOnDelete();
                $t->foreignId('showcase_product_id')->nullable()->constrained('showcase_products')->nullOnDelete();
                $t->string('name', 160);
                $t->string('category', 80)->nullable();
                $t->decimal('mrp', 12, 2)->default(0);
                $t->decimal('price', 12, 2)->default(0);
                $t->unsignedInteger('qty')->default(1);
                $t->decimal('line_total', 14, 2)->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('showcase_order_items');
        Schema::dropIfExists('showcase_orders');
        Schema::dropIfExists('showcase_products');
    }
};
