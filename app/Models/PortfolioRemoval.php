<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class PortfolioRemoval extends Model
{
    use HasCompany;

    protected $table = 'portfolio_removals';
    protected $guarded = [];
}
