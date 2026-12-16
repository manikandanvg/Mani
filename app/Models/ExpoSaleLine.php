<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpoSaleLine extends Model
{
    protected $guarded = [];

    protected $casts = ['net_weight' => 'decimal:4', 'amount' => 'decimal:2'];
}
