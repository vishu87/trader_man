<?php

namespace App\Models\Concerns;

use App\Models\Company;

/**
 * For every table that points at the central `companies` list with `com_id`. The company is always loaded with the row, and
 * ->symbol / ->exchange / ->zerodha_symbol read through to it, so code that shows "NSE:INFY" keeps working.
 * Filtering and writing must use com_id (see Company::lookup / Company::resolve / Company::idFor).
 */
trait HasCompany
{
    public function initializeHasCompany(): void
    {
        $this->with[] = 'company';
    }

    public function company()
    {
        return $this->belongsTo(Company::class, 'com_id');
    }

    public function getSymbolAttribute()
    {
        return $this->company->symbol ?? null;
    }

    public function getExchangeAttribute()
    {
        return $this->company->exchange ?? null;
    }

    /** 'NSE:INFY' with the Zerodha symbol — the key Kite is asked for */
    public function getKiteKeyAttribute()
    {
        return $this->company->kite_key ?? null;
    }

    public function getZerodhaSymbolAttribute()
    {
        return $this->company->zerodha_symbol ?? null;
    }
}
