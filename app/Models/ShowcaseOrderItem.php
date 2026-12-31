<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of a Showcase order — name and price frozen as they stood when it was placed. */
class ShowcaseOrderItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'mrp' => 'decimal:2',
        'price' => 'decimal:2',
        'qty' => 'integer',
        'line_total' => 'decimal:2',
    ];

    public function order() { return $this->belongsTo(ShowcaseOrder::class, 'showcase_order_id'); }
    public function product() { return $this->belongsTo(ShowcaseProduct::class, 'showcase_product_id'); }
}
