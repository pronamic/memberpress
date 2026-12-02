<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * MeprExchangeRateService -- Exchange rate fetching, caching, and conversion.
 *
 * Uses open.er-api.com for live exchange rates, cached in a WordPress transient
 * for 24 hours. Provides cross-currency conversion via the base currency.
 *
 * All methods are static, following the MeprCartTaxService pattern.
 */
class MeprExchangeRateService
{
    /**
     * Transient key for cached exchange rates.
     *
     * @var string
     */
    private static $transient_key = 'mepr_exchange_rates';

    /**
     * Get the current exchange rates.
     *
     * Returns cached rates from transient. If no cache exists, fetches fresh rates.
     *
     * @return array<string, float> Associative array of currency_code => rate.
     */
    public static function get_rates(): array
    {
        $cached = get_transient(self::$transient_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        return self::fetch_and_cache();
    }

    /**
     * Convert an amount from one currency to another.
     *
     * Uses cross-rate conversion via the base currency.
     *
     * @param  float  $amount The amount to convert.
     * @param  string $from   Source ISO 4217 currency code.
     * @param  string $to     Target ISO 4217 currency code.
     * @return float The converted amount, rounded to 2 decimal places.
     */
    public static function convert(float $amount, string $from, string $to): float
    {
        $from = strtoupper($from);
        $to   = strtoupper($to);

        if ($from === $to) {
            return $amount;
        }

        $rates = self::get_rates();

        if (empty($rates) || !isset($rates[$from]) || !isset($rates[$to])) {
            return $amount;
        }

        $from_rate = (float) $rates[$from];
        $to_rate   = (float) $rates[$to];

        if ($from_rate <= 0) {
            return $amount;
        }

        // Cross-rate: amount / from_rate * to_rate.
        return round($amount / $from_rate * $to_rate, 2);
    }

    /**
     * Fetch fresh exchange rates from the API and cache them.
     *
     * Uses the primary currency as the base for the API request.
     * Stores the rates as a transient with 24-hour TTL.
     *
     * @return array<string, float> The fetched rates, or empty array on failure.
     */
    public static function fetch_and_cache(): array
    {
        $primary = \MeprOptions::fetch()->currency_code ?: 'USD';
        $primary = strtoupper($primary);

        $url = "https://open.er-api.com/v6/latest/{$primary}";

        /**
         * Filters the exchange rate API URL.
         *
         * Allows plugins to use a different exchange rate provider.
         *
         * @param string $url     The API URL.
         * @param string $primary The primary currency code.
         */
        $url = \MeprHooks::apply_filters('mepr_exchange_rate_api_url', $url, $primary);

        $response = wp_remote_get($url, [
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            return [];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return [];
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data) || empty($data['rates'])) {
            return [];
        }

        $rates = [];
        foreach ($data['rates'] as $currency_code => $rate) {
            $rates[$currency_code] = (float) $rate;
        }

        set_transient(self::$transient_key, $rates, DAY_IN_SECONDS);

        return $rates;
    }
}
