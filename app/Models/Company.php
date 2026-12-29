<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Central list of companies — ONE ROW PER EXCHANGE LISTING (unique exchange + symbol).
 * Everything that used to repeat a symbol (token, zerodha symbol, name, ISIN, listing date, yellow flags)
 * lives here; other tables point at it with `com_id`.
 */
class Company extends Model
{
    protected $table = 'companies';
    protected $guarded = [];
    protected $casts = ['listing_date' => 'date'];

    /** exchange:symbol => id, so a bulk import does not query once per row */
    private static array $cache = [];

    public static function clean(?string $symbol): string
    {
        return strtoupper(trim((string) $symbol));
    }

    /** the name Kite knows it by: 'NSE:INFY' using the Zerodha symbol */
    public function getKiteKeyAttribute(): string
    {
        return $this->exchange . ':' . ($this->zerodha_symbol ?: $this->symbol);
    }

    /** Find by the symbol (preferred) or by the Zerodha symbol. */
    public static function lookup(string $symbol, string $exchange = 'NSE'): ?self
    {
        $symbol = self::clean($symbol);
        if ($symbol === '') {
            return null;
        }
        return self::where('exchange', $exchange)->where('symbol', $symbol)->first()
            ?? self::where('exchange', $exchange)->where('zerodha_symbol', $symbol)->first();
    }

    /**
     * Find the company, or add it as a new one. $attrs (name, isin, instrument_token, zerodha_symbol, listing_date …)
     * only fill columns that are still empty — a known company is never overwritten by a weaker source.
     */
    public static function resolve(string $symbol, string $exchange = 'NSE', array $attrs = []): ?self
    {
        $symbol = self::clean($symbol);
        if ($symbol === '') {
            return null;
        }
        $exchange = $exchange !== '' ? $exchange : 'NSE';

        $company = self::lookup($symbol, $exchange);
        if (!$company) {
            $company = self::create(['exchange' => $exchange, 'symbol' => $symbol, 'zerodha_symbol' => $attrs['zerodha_symbol'] ?? $symbol]
                + array_filter($attrs, fn($v) => $v !== null && $v !== ''));
            self::$cache["$exchange:$symbol"] = $company->id;
            self::$byId = null;
            return $company;
        }

        $fill = [];
        foreach ($attrs as $k => $v) {
            if ($v !== null && $v !== '' && ($company->{$k} === null || $company->{$k} === '')) {
                $fill[$k] = $v;
            }
        }
        if ($fill) {
            $company->update($fill);
        }
        return $company;
    }

    /** id for exchange+symbol (creating the company when it is new) */
    public static function idFor(string $symbol, string $exchange = 'NSE', array $attrs = []): ?int
    {
        $key = ($exchange ?: 'NSE') . ':' . self::clean($symbol);
        if (isset(self::$cache[$key]) && !$attrs) {
            return self::$cache[$key];
        }
        $c = self::resolve($symbol, $exchange, $attrs);
        return $c ? (self::$cache[$key] = $c->id) : null;
    }

    /** every company by id (the table is small), so a list of rows can be shown as exchange:symbol without a query per row */
    private static ?array $byId = null;

    /** @return array<int, Company> */
    public static function byId(): array
    {
        return self::$byId ??= self::all()->keyBy('id')->all();
    }

    /** 'NSE:INFY' for a com_id (null when unknown) */
    public static function key(?int $id): ?string
    {
        $c = $id ? (self::byId()[$id] ?? null) : null;
        return $c ? $c->exchange . ':' . $c->symbol : null;
    }

    public static function flushCache(): void
    {
        self::$cache = [];
        self::$byId = null;
    }
}
