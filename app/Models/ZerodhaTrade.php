<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class ZerodhaTrade extends Model
{
    use HasCompany;

    protected $table = 'zerodha_trades';
    protected $guarded = [];
    public $timestamps = false;
}
