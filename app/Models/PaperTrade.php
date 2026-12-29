<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class PaperTrade extends Model
{
    use HasCompany;

    protected $table = 'paper_trades';
    protected $guarded = [];
    public $timestamps = false;

    // timestamps are set by hand (no automatic ones), so they must be cast to come back as dates, not strings
    protected $casts = ['created_at' => 'datetime', 'updated_at' => 'datetime'];
}
