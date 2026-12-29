<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasCompany;

/**
 * When a symbol's chart was last viewed in the chart popup. One row per company (com_id), so the same chart counts as
 * viewed whether it was opened from the Portfolio or from a Watchlist. Dates are in the app timezone (Asia/Kolkata).
 */
class ChartView extends Model
{
    use HasCompany;

    protected $table = 'chart_views';
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['last_viewed_at' => 'datetime'];

    /** @return array<string, string> 'NSE:INFY' => '2026-11-07' (the DATE it was last viewed) */
    public static function lastViewedMap(): array
    {
        return static::all()->mapWithKeys(fn ($v) => [Company::key($v->com_id) => $v->last_viewed_at->toDateString()])->all();
    }
}
