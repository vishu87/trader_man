<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class LiveSignal extends Model
{
    use HasCompany;

    protected $table = 'live_signals';
    protected $guarded = [];
    public $timestamps = false;
}
