<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class WatchlistItem extends Model
{
    use HasCompany;

    protected $table = 'watchlist_items';
    protected $guarded = [];

    // name + listing date belong to the company
    public function getNameAttribute()
    {
        return $this->company->name ?? null;
    }

    public function getListingDateAttribute()
    {
        return $this->company->listing_date ?? null;
    }
}
