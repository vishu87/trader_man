<?php

namespace App\Services;

use Illuminate\Http\Request;
use App\Models\Company;

/**
 * The one place company details are validated and changed, so the Companies page and the Watchlist / Portfolio / Trades forms
 * (which edit the company behind a row, never a private copy of it) all follow the same rules.
 */
class CompanyEditor
{
    const SYMBOL_PATTERN = '/^[A-Z0-9&\-\._ ]{1,50}$/';

    /**
     * Change a company. Only the keys present in $in are touched: symbol, exchange, zerodha_symbol, name, isin, listing_date.
     * @return string|null an error message that is fine to show, or null when saved
     */
    public static function update(Company $c, array $in): ?string
    {
        $new = [];

        if (array_key_exists('symbol', $in)) {
            $symbol = Company::clean($in['symbol']);
            if (!preg_match(self::SYMBOL_PATTERN, $symbol)) return 'Symbol can only contain letters, numbers and & - . _ (and spaces)';
            $new['symbol'] = $symbol;
        }
        if (array_key_exists('exchange', $in) && $in['exchange'] !== null && $in['exchange'] !== '') {
            if (!in_array($in['exchange'], ['NSE', 'BSE'], true)) return 'Exchange must be NSE or BSE';
            $new['exchange'] = $in['exchange'];
        }
        if (array_key_exists('zerodha_symbol', $in)) {
            $z = Company::clean($in['zerodha_symbol']);
            if ($z !== '' && !preg_match(self::SYMBOL_PATTERN, $z)) return 'Zerodha symbol can only contain letters, numbers and & - . _ (and spaces)';
            $new['zerodha_symbol'] = $z !== '' ? $z : ($new['symbol'] ?? $c->symbol);   // blank = same as the symbol
        }
        if (array_key_exists('name', $in)) {
            $name = trim((string) $in['name']);
            if (mb_strlen($name) > 150) return 'Name can be at most 150 characters';
            $new['name'] = $name !== '' ? $name : null;
        }
        if (array_key_exists('isin', $in)) {
            $isin = strtoupper(trim((string) $in['isin']));
            if ($isin !== '' && !preg_match('/^[A-Z0-9]{6,20}$/', $isin)) return 'ISIN looks wrong (letters and numbers, like INE009A01021)';
            $new['isin'] = $isin !== '' ? $isin : null;
        }
        foreach (['sector', 'industry'] as $f) {
            if (array_key_exists($f, $in)) {
                $v = trim((string) $in[$f]);
                if (mb_strlen($v) > 120) return ucfirst($f) . ' can be at most 120 characters';
                $new[$f] = $v !== '' ? $v : null;
            }
        }
        if (array_key_exists('listing_date', $in)) {
            $d = trim((string) $in['listing_date']);
            if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return 'Listing date must be a date';
            $new['listing_date'] = $d !== '' ? $d : null;
        }

        $symbol   = $new['symbol'] ?? $c->symbol;
        $exchange = $new['exchange'] ?? $c->exchange;
        if (($symbol !== $c->symbol || $exchange !== $c->exchange)
            && Company::where('exchange', $exchange)->where('symbol', $symbol)->where('id', '!=', $c->id)->exists()) {
            return "{$exchange}:{$symbol} is already a company — use that one instead";
        }

        // a different instrument now → forget the old token; it is captured again with the next LTP fetch / candle sync
        if (($new['exchange'] ?? $c->exchange) !== $c->exchange || (($new['zerodha_symbol'] ?? $c->zerodha_symbol) !== $c->zerodha_symbol)) {
            $new['instrument_token'] = null;
        }

        if ($new) $c->update($new);
        Company::flushCache();
        return null;
    }

    /**
     * The company an "add" form points at: the picked one (com_id), else exchange + symbol.
     * A symbol that is not a company yet is only created when the user confirmed it (create_company = 1); otherwise
     * `confirm` carries the question to ask them.
     *
     * @return array{company: ?Company, confirm: ?string, error: ?string}
     */
    public static function forAdd(Request $request): array
    {
        if ($request->filled('com_id')) {
            $c = Company::find((int) $request->com_id);
            return $c ? ['company' => $c, 'confirm' => null, 'error' => null] : ['company' => null, 'confirm' => null, 'error' => 'That company no longer exists'];
        }

        $symbol   = Company::clean($request->symbol);
        $exchange = $request->exchange ?: 'NSE';
        if (!preg_match(self::SYMBOL_PATTERN, $symbol)) return ['company' => null, 'confirm' => null, 'error' => 'Symbol can only contain letters, numbers and & - . _ (and spaces)'];

        $c = Company::lookup($symbol, $exchange);
        if ($c) return ['company' => $c, 'confirm' => null, 'error' => null];

        if (!$request->boolean('create_company')) {
            return ['company' => null, 'error' => null, 'confirm' => "{$exchange}:{$symbol} is not in your companies list. Add it as a new company?"];
        }
        return ['company' => Company::resolve($symbol, $exchange, ['name' => trim((string) $request->name) ?: null]), 'confirm' => null, 'error' => null];
    }
}
