<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

class Trade extends Model
{
    use HasCompany;

    protected $table = 'trades';
    protected $guarded = [];
    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime', 'updated_at' => 'datetime'];

    public function bucket()
    {
        return $this->belongsTo(TradeBucket::class, 'bucket_id');
    }

    public function actions()
    {
        return $this->hasMany(TradeAction::class, 'trade_id');
    }
}
