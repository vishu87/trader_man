<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class LivePosition extends Model
{
    use HasCompany;

    protected $table = 'live_positions';
    protected $guarded = [];
    public $timestamps = false;
}
