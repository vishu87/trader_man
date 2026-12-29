<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class LiveOrder extends Model
{
    use HasCompany;

    protected $table = 'live_orders';
    protected $guarded = [];
    public $timestamps = false;
}
