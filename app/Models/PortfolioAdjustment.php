<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class PortfolioAdjustment extends Model
{
    use HasCompany;

    protected $table = 'portfolio_adjustments';
    protected $guarded = [];
    public $timestamps = false;
}
