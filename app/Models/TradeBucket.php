<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A named group of trades (replaces the old active / archived split). */
class TradeBucket extends Model
{
    protected $table = 'trade_buckets';
    protected $guarded = [];

    public function trades()
    {
        return $this->hasMany(Trade::class, 'bucket_id');
    }
}
