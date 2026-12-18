<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * MeprCurrencyService -- Core currency resolution and formatting engine.
 *
 * Provides:
 *   - Active currency resolution: cart session > cookie > primary fallback
 *   - Symbol lookup for any ISO 4217 currency
 *   - Symbol position (before/after amount)
 *   - Zero-decimal currency detection (Stripe-aligned, HUF excluded)
 *   - Currency formatting with correct decimals and symbol placement
 *   - Locale-based currency detection from Accept-Language header
 *   - Per-product currency-specific pricing
 *
 * All methods are static, following the MeprCartTaxService pattern.
 */
class MeprCurrencyService
{
    /**
     * ISO 3166-1 country code to ISO 4217 currency code mapping.
     *
     * Covers all major Stripe-supported currencies/countries.
     *
     * @var array<string, string>
     */
    private static $country_currency_map = [
        'US' => 'USD',
        'CA' => 'CAD',
        'GB' => 'GBP',
        'AU' => 'AUD',
        'NZ' => 'NZD',
        'JP' => 'JPY',
        'CN' => 'CNY',
        'KR' => 'KRW',
        'IN' => 'INR',
        'SG' => 'SGD',
        'HK' => 'HKD',
        'TW' => 'TWD',
        'TH' => 'THB',
        'MY' => 'MYR',
        'PH' => 'PHP',
        'ID' => 'IDR',
        'VN' => 'VND',
        'MX' => 'MXN',
        'BR' => 'BRL',
        'AR' => 'ARS',
        'CL' => 'CLP',
        'CO' => 'COP',
        'PE' => 'PEN',
        'ZA' => 'ZAR',
        'NG' => 'NGN',
        'KE' => 'KES',
        'EG' => 'EGP',
        'IL' => 'ILS',
        'AE' => 'AED',
        'SA' => 'SAR',
        'QA' => 'QAR',
        'KW' => 'KWD',
        'TR' => 'TRY',
        'RU' => 'RUB',
        'UA' => 'UAH',
        'PL' => 'PLN',
        'CZ' => 'CZK',
        'HU' => 'HUF',
        'RO' => 'RON',
        'BG' => 'BGN',
        'HR' => 'EUR',
        'SE' => 'SEK',
        'NO' => 'NOK',
        'DK' => 'DKK',
        'CH' => 'CHF',
        'IS' => 'ISK',
        // Eurozone countries.
        'DE' => 'EUR',
        'FR' => 'EUR',
        'IT' => 'EUR',
        'ES' => 'EUR',
        'NL' => 'EUR',
        'BE' => 'EUR',
        'AT' => 'EUR',
        'PT' => 'EUR',
        'IE' => 'EUR',
        'FI' => 'EUR',
        'GR' => 'EUR',
        'SK' => 'EUR',
        'SI' => 'EUR',
        'EE' => 'EUR',
        'LV' => 'EUR',
        'LT' => 'EUR',
        'LU' => 'EUR',
        'MT' => 'EUR',
        'CY' => 'EUR',
    ];

    /**
     * ISO 639-1 language code to most common currency mapping.
     *
     * Fallback when Accept-Language contains language-only entries (e.g., "de" without "-DE").
     *
     * @var array<string, string>
     */
    private static $language_currency_map = [
        'de' => 'EUR',
        'fr' => 'EUR',
        'it' => 'EUR',
        'es' => 'EUR',
        'nl' => 'EUR',
        'pt' => 'EUR',
        'el' => 'EUR',
        'fi' => 'EUR',
        'sk' => 'EUR',
        'sl' => 'EUR',
        'et' => 'EUR',
        'lv' => 'EUR',
        'lt' => 'EUR',
        'mt' => 'EUR',
        'ga' => 'EUR',
        'en' => 'USD',
        'ja' => 'JPY',
        'ko' => 'KRW',
        'zh' => 'CNY',
        'hi' => 'INR',
        'ru' => 'RUB',
        'ar' => 'SAR',
        'tr' => 'TRY',
        'pl' => 'PLN',
        'cs' => 'CZK',
        'hu' => 'HUF',
        'ro' => 'RON',
        'bg' => 'BGN',
        'sv' => 'SEK',
        'no' => 'NOK',
        'nb' => 'NOK',
        'nn' => 'NOK',
        'da' => 'DKK',
        'th' => 'THB',
        'ms' => 'MYR',
        'vi' => 'VND',
        'id' => 'IDR',
    ];

    /**
     * Stripe-aligned zero-decimal currencies.
     *
     * HUF is intentionally excluded -- Stripe treats HUF as 2-decimal since 2024.
     *
     * @var array<string>
     */
    private static $zero_decimal_currencies = [
        'BIF',
        'CLP',
        'DJF',
        'GNF',
        'JPY',
        'KMF',
        'KRW',
        'MGA',
        'PYG',
        'RWF',
        'UGX',
        'VND',
        'VUV',
        'XAF',
        'XOF',
        'XPF',
    ];

    /**
     * Currency symbol lookup.
     *
     * @var array<string, string>
     */
    private static $currency_symbols = [
        'USD' => '$',
        'EUR' => "\xE2\x82\xAC",      // Euro sign.
        'GBP' => "\xC2\xA3",           // Pound sign.
        'JPY' => "\xC2\xA5",           // Yen sign.
        'CAD' => 'CA$',
        'AUD' => 'A$',
        'CHF' => 'CHF',
        'SEK' => 'kr',
        'NOK' => 'kr',
        'DKK' => 'kr',
        'PLN' => "z\xC5\x82",          // Zloty.
        'CZK' => "K\xC4\x8D",         // Kc with caron.
        'HUF' => 'Ft',
        'BRL' => 'R$',
        'MXN' => 'MX$',
        'INR' => "\xE2\x82\xB9",       // Rupee sign.
        'CNY' => "\xC2\xA5",           // Yuan/Yen sign.
        'KRW' => "\xE2\x82\xA9",       // Won sign.
        'SGD' => 'S$',
        'HKD' => 'HK$',
        'NZD' => 'NZ$',
        'ZAR' => 'R',
        'TRY' => "\xE2\x82\xBA",       // Lira sign.
        'THB' => "\xE0\xB8\xBF",       // Baht sign.
        'TWD' => 'NT$',
        'RUB' => "\xE2\x82\xBD",       // Ruble sign.
        'ILS' => "\xE2\x82\xAA",       // Shekel sign.
        'AED' => 'AED',
        'SAR' => 'SAR',
        'PHP' => "\xE2\x82\xB1",       // Peso sign.
        'IDR' => 'Rp',
        'MYR' => 'RM',
        'VND' => "\xE2\x82\xAB",       // Dong sign.
        'NGN' => "\xE2\x82\xA6",       // Naira sign.
        'EGP' => "E\xC2\xA3",          // Egyptian pound.
        'UAH' => "\xE2\x82\xB4",       // Hryvnia sign.
        'RON' => 'lei',
        'BGN' => 'лв',
        'ISK' => 'kr',
        'CLP' => 'CLP$',
        'COP' => 'COL$',
        'PEN' => 'S/',
        'ARS' => 'AR$',
        'KES' => 'KSh',
        'QAR' => 'QR',
        'KWD' => 'KD',
    ];

    /**
     * Currencies where the symbol appears after the amount.
     *
     * @var array<string>
     */
    private static $symbol_after_currencies = [
        'SEK',
        'NOK',
        'DKK',
        'PLN',
        'CZK',
        'HUF',
        'BRL',
        'TRY',
    ];

    /**
     * Resolve the active currency code for the current request.
     *
     * Priority: cart session currency > mepr_currency cookie > primary from MeprOptions.
     *
     * @return string ISO 4217 currency code.
     */
    public static function get_active_currency(): string
    {
        if (self::should_use_primary_currency()) {
            return self::get_primary_currency();
        }

        // 1. Check cart session.
        $session_currency = self::get_session_currency();
        if ($session_currency && self::is_enabled_currency($session_currency)) {
            return $session_currency;
        }

        // 2/3. Cookie, then primary.
        return self::get_cookie_or_primary_currency();
    }

    /**
     * Charge currency for legacy signup rows: unconditionally the site primary.
     *
     * The single source for legacy row currency — MeprCheckoutCtrl sets $txn->currency from
     * this (:630, :1272) and subscription rows inherit it via $sub->currency = $txn->currency.
     * Returning a non-primary code here would not on its own make legacy multi-currency:
     * amounts are gated separately by should_use_primary_currency(), and legacy Stripe paths
     * such as create_multi_item_checkout_session() and reject_stale_mounted_amount() read
     * MeprOptions->currency_code directly rather than this method.
     *
     * @return string ISO 4217 currency code.
     */
    public static function get_signup_charge_currency()
    {
        return self::get_primary_currency();
    }

    /**
     * Whether price display should use site primary (ignore storefront session/cookie).
     *
     * Cart off (legacy signup), admin screens (non-AJAX), signup AJAX, standalone
     * registration pages, non-cart thank-you, or filter overrides.
     *
     * @return boolean
     */
    public static function should_use_primary_currency(): bool
    {
        // Cart off: every signup is legacy. Do not read or create a cart session
        // just to format invoice prices (cart-off /register/... pages).
        if (!MeprOptions::cart_enabled()) {
            return true;
        }

        if (is_admin() && !wp_doing_ajax()) {
            return true;
        }

        if (self::is_signup_ajax()) {
            return true;
        }

        if (self::is_standalone_registration_page()) {
            return true;
        }

        if (self::is_signup_thankyou()) {
            return true;
        }

        return (bool) MeprHooks::apply_filters('mepr_use_primary_currency', false);
    }

    /**
     * Signup invoice / submit AJAX (CheckoutCtrl). Cart uses mepr_cart_* instead.
     *
     * Admin-ajax.php is is_admin(), so is_standalone_registration_page() is false here.
     *
     * @return boolean
     */
    public static function is_signup_ajax()
    {
        if (!wp_doing_ajax()) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public AJAX action name.
        $action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : '';

        return in_array(
            $action,
            [
                'mepr_get_checkout_state',
                'mepr_process_signup_form',
                'mepr_process_payment_form',
            ],
            true
        );
    }

    /**
     * Shared thank-you page when the request is not a cart order.
     *
     * @return boolean
     */
    public static function is_signup_thankyou()
    {
        $options = MeprOptions::fetch();
        if (empty($options->thankyou_page_id) || !is_page((int) $options->thankyou_page_id)) {
            return false;
        }

        return !(MeprReadyLaunchCtrl::cart_thankyou_order() instanceof MeprOrder);
    }

    /**
     * Standalone registration checkout (not cart/ATC).
     *
     * Product CPT pages only count when standalone registration is enabled.
     * Cart product detail pages (registration off) stay multi-currency.
     *
     * @return boolean
     */
    public static function is_standalone_registration_page(): bool
    {
        if (is_admin() || !MeprOptions::cart_enabled()) {
            return false;
        }

        if (self::is_cart_storefront_page()) {
            return false;
        }

        $post = MeprUtils::get_current_post();
        if (!$post) {
            return false;
        }

        $product = MeprProduct::is_product_page($post);
        if ($product instanceof MeprProduct) {
            return $product->get_enable_registration_page();
        }

        if (empty($post->post_content)) {
            return false;
        }

        if (MeprHooks::has_shortcode($post->post_content, 'mepr_signup')) {
            return true;
        }

        if (function_exists('has_block') && has_block('memberpress/membership-signup', $post)) {
            return true;
        }

        return false;
    }

    /**
     * Shop / cart / cart-checkout pages where the currency switcher stays available.
     *
     * @return boolean
     */
    public static function is_cart_storefront_page(): bool
    {
        $options = MeprOptions::fetch();
        $page_ids = array_filter([
            (int) ($options->shop_page_id ?? 0),
            (int) ($options->cart_page_id ?? 0),
            (int) ($options->cart_checkout_page_id ?? 0),
        ]);

        foreach ($page_ids as $page_id) {
            if ($page_id > 0 && is_page($page_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the currency switcher should render on the current request.
     *
     * Shown on shop/cart/cart-checkout, group pricing pages, and on single product
     * pages that are cart-enabled (standalone registration disabled). Hidden on
     * registration-only product pages and everywhere else.
     *
     * @return boolean
     */
    public static function should_show_currency_switcher()
    {
        if (is_admin() || !MeprOptions::cart_enabled()) {
            return false;
        }

        if (self::is_cart_storefront_page()) {
            return true;
        }

        $post = MeprUtils::get_current_post();
        if (!$post) {
            return false;
        }

        // Group pricing pages share the cart header (icon + switcher); match cart flow.
        if (MeprGroup::is_group_page($post) instanceof MeprGroup) {
            return true;
        }

        $product = MeprProduct::is_product_page($post);
        if ($product instanceof MeprProduct) {
            return !$product->get_enable_registration_page();
        }

        return (bool) MeprHooks::apply_filters('mepr_should_show_currency_switcher', false);
    }

    /**
     * Currency for price display: primary in back-office, else active (cart/storefront).
     *
     * @return string ISO 4217 currency code.
     */
    public static function get_display_currency(): string
    {
        if (self::should_use_primary_currency()) {
            return self::get_primary_currency();
        }

        return self::get_active_currency();
    }

    /**
     * Converts an amount between two currencies, where '' means the primary currency.
     *
     * Returns the amount unchanged, same type, when there is nothing to convert; otherwise a float.
     *
     * @param  float|string $amount The amount.
     * @param  string       $from   Source currency code ('' = primary).
     * @param  string       $to     Target currency code ('' = primary).
     * @return float|string
     */
    public static function convert_amount($amount, string $from, string $to)
    {
        $primary = self::get_primary_currency();
        $from    = strtoupper($from ?: $primary);
        $to      = strtoupper($to ?: $primary);

        if ((float) $amount <= 0 || $from === $to) {
            return $amount;
        }

        return MeprExchangeRateService::convert((float) $amount, $from, $to);
    }

    /**
     * Converts a stored amount into the display currency, the one MeprProduct::adjusted_price() prices in.
     *
     * With the cart off, returns the amount unchanged: legacy flows stay as they are.
     *
     * @param  float|string $amount The amount, in its row's currency.
     * @param  string       $from   The row's currency code ('' = primary, as rows from before multi-currency store it).
     * @return float|string
     */
    public static function to_display_currency($amount, string $from)
    {
        if (!MeprOptions::cart_enabled()) {
            return $amount;
        }

        return self::convert_amount($amount, $from, self::get_display_currency());
    }

    /**
     * Converts the credit of a current plan into the currency of the new price it is subtracted from.
     *
     * The new price is in the display currency, except a trial or coupon figure, which is in the primary
     * currency. In another display currency the credit is left as stored: converting only the credit would
     * subtract one currency from the other.
     *
     * @param  float|string $amount              The credit, in its row's currency.
     * @param  string       $from                The row's currency code ('' = primary).
     * @param  boolean      $new_is_trial_figure Whether the new price is a trial or coupon figure.
     * @return float|string
     */
    public static function credit_for_new_price($amount, string $from, bool $new_is_trial_figure)
    {
        if ($new_is_trial_figure && strtoupper(self::get_display_currency()) !== self::get_primary_currency()) {
            return $amount;
        }

        return self::to_display_currency($amount, $from);
    }

    /**
     * Resolve the currency WITHOUT the session leg: mepr_currency cookie > logged-in
     * preference (_mepr_preferred_currency, set on explicit switch — GAP-MC-5) > primary.
     *
     * Session creation must use this — get_active_currency() reads the current session,
     * which auto-creates one and would recurse.
     *
     * @return string ISO 4217 currency code.
     */
    public static function get_cookie_or_primary_currency(): string
    {
        if (!empty($_COOKIE['mepr_currency'])) {
            $cookie_currency = strtoupper(sanitize_text_field(wp_unslash($_COOKIE['mepr_currency'])));
            if (self::is_enabled_currency($cookie_currency)) {
                return $cookie_currency;
            }
        }

        if (MeprUtils::is_user_logged_in()) {
            $preferred = strtoupper((string) get_user_meta(get_current_user_id(), '_mepr_preferred_currency', true));
            if ($preferred !== '' && self::is_enabled_currency($preferred)) {
                return $preferred;
            }
        }

        return self::get_primary_currency();
    }

    /**
     * Get the currency symbol for a given currency code.
     *
     * The site's primary currency uses the saved Currency Symbol option.
     * Secondary currencies use the hardcoded lookup and fall back to the code.
     *
     * @param  string $currency_code ISO 4217 currency code.
     * @return string The currency symbol.
     */
    public static function get_symbol(string $currency_code): string
    {
        $code   = strtoupper($currency_code);
        $symbol = '';

        if ($code === self::get_primary_currency()) {
            // Unslashed like MeprTransactionsHelper does for receipts, so the two never
            // diverge. MeprOptions::update() only strips on the settings-form path, not on
            // a value written by an import or a direct update_option().
            $symbol = stripslashes((string) \MeprOptions::fetch()->currency_symbol);
        }

        if ($symbol === '') {
            $symbol = self::$currency_symbols[$code] ?? $code;
        }

        /**
         * Filters the symbol rendered for a currency.
         *
         * Only the primary currency has a saved symbol option, so secondary currencies fall
         * back to a built-in table. This is the hook for supplying one per currency.
         *
         * Return a non-empty string. An empty string is ignored along with non-strings, so
         * it cannot be used to hide the symbol: pass $show_symbol = false to
         * MeprAppHelper::format_currency() for that.
         *
         * @param string $symbol The resolved symbol.
         * @param string $code   The uppercased ISO 4217 currency code.
         */
        $filtered = MeprHooks::apply_filters('mepr_currency_symbol', $symbol, $code);

        // A non-string return would print "Array" or fatal on an object, so ignore it.
        return is_string($filtered) && $filtered !== '' ? $filtered : $symbol;
    }

    /**
     * Check if the currency symbol should appear after the amount.
     *
     * The site's primary currency uses the saved Symbol After Amount option.
     * Secondary currencies use the hardcoded list.
     *
     * @param  string $currency_code ISO 4217 currency code.
     * @return boolean True if symbol goes after the amount.
     */
    public static function is_symbol_after(string $currency_code): bool
    {
        $code = strtoupper($currency_code);

        if ($code === self::get_primary_currency()) {
            $after = (bool) \MeprOptions::fetch()->currency_symbol_after;
        } else {
            $after = in_array($code, self::$symbol_after_currencies, true);
        }

        /**
         * Filters whether a currency's symbol follows the amount.
         *
         * Only the primary currency has a saved placement option, so secondary currencies
         * fall back to a built-in list. This is the hook for setting one per currency.
         *
         * Return a real boolean. Any scalar is cast, so the strings "false" and "no" are
         * truthy and would move the symbol after the amount.
         *
         * @param boolean $after Whether the symbol follows the amount.
         * @param string  $code  The uppercased ISO 4217 currency code.
         */
        $filtered = MeprHooks::apply_filters('mepr_currency_symbol_after', $after, $code);

        // An array or object casts to true, which would silently flip the placement.
        return is_scalar($filtered) ? (bool) $filtered : $after;
    }

    /**
     * Check if a currency is a zero-decimal currency.
     *
     * Stripe-aligned list. HUF is intentionally excluded (treated as 2-decimal since 2024).
     *
     * @param  string $currency_code ISO 4217 currency code.
     * @return boolean True if zero-decimal.
     */
    public static function is_zero_decimal(string $currency_code): bool
    {
        return in_array(strtoupper($currency_code), self::$zero_decimal_currencies, true);
    }

    /**
     * Round an amount to the currency's smallest unit: whole units for a zero-decimal currency
     * (as the gateway charges and refunds it), cents otherwise. An empty code means the primary
     * currency.
     *
     * @param  float  $amount        The amount.
     * @param  string $currency_code ISO 4217 currency code.
     * @return float
     */
    public static function round_amount(float $amount, string $currency_code): float
    {
        $currency_code = $currency_code !== '' ? $currency_code : self::get_primary_currency();

        return round($amount, self::is_zero_decimal($currency_code) ? 0 : 2);
    }

    /**
     * Split an amount across weights in the currency's unit so the parts add up to exactly the
     * amount: each part is its weight's share of what's still unsplit (a running remainder), so the
     * last one takes the rest. Splitting ¥733 across two ¥366.30 lines gives ¥367 and ¥366. Weights
     * must not be negative; when they add up to zero there is nothing to split by and every part is 0.
     *
     * @param  float                    $amount        The amount to split.
     * @param  array<int|string, float> $weights       Weights, keyed as the caller wants the parts back.
     * @param  string                   $currency_code ISO 4217 currency code.
     * @return array<int|string, float> The parts, keyed like the weights.
     */
    public static function split_amount(float $amount, array $weights, string $currency_code): array
    {
        $left   = self::round_amount($amount, $currency_code);
        $weight = round(array_sum($weights), 2);
        $parts  = [];
        foreach ($weights as $key => $part_weight) {
            $part         = $weight > 0.0 ? self::round_amount($left * $part_weight / $weight, $currency_code) : 0.0;
            $part         = max(0.0, min($part, $left));
            $parts[$key]  = $part;
            $left         = self::round_amount($left - $part, $currency_code);
            $weight       = round($weight - $part_weight, 2);
        }

        return $parts;
    }

    /**
     * Check if a currency is enabled (primary or in the enabled secondary list).
     *
     * @param  string $currency_code ISO 4217 currency code.
     * @return boolean True if enabled.
     */
    public static function is_enabled_currency(string $currency_code): bool
    {
        $code = strtoupper($currency_code);
        return in_array($code, self::get_enabled_currencies(), true);
    }

    /**
     * Get all enabled currencies (primary + secondary).
     *
     * @return array<string> Array of ISO 4217 currency codes.
     */
    public static function get_enabled_currencies(): array
    {
        $primary    = self::get_primary_currency();
        $secondary  = self::get_options_currencies();
        $currencies = array_merge([$primary], $secondary);
        return array_values(array_unique($currencies));
    }

    /**
     * Format an amount in the given currency.
     *
     * Negative amounts are shown in parentheses: ($19.99).
     *
     * @param  float   $amount        The amount to format.
     * @param  string  $currency_code ISO 4217 currency code.
     * @param  boolean $show_symbol   Whether to show the currency symbol.
     * @return string Formatted currency string.
     */
    public static function format(float $amount, string $currency_code, bool $show_symbol = true): string
    {
        $code     = strtoupper($currency_code);
        $negative = $amount < 0;
        $amount   = abs($amount);

        $decimals  = self::is_zero_decimal($code) ? 0 : 2;
        $formatted = number_format($amount, $decimals, '.', ',');

        if ($show_symbol) {
            $symbol = self::get_symbol($code);
            if (self::is_symbol_after($code)) {
                $formatted = $formatted . $symbol;
            } else {
                $formatted = $symbol . $formatted;
            }
        }

        if ($negative) {
            $formatted = '(' . $formatted . ')';
        }

        return $formatted;
    }

    /**
     * Detect the currency from the Accept-Language header.
     *
     * Parses all entries in the Accept-Language header (sorted by q-value),
     * tries country-code lookup first, then language-only fallback.
     *
     * @return string|null ISO 4217 currency code, or null if not detected/enabled.
     */
    public static function detect_from_locale(): ?string
    {
        if (empty($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            return null;
        }

        $header = sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE']));

        // Parse Accept-Language entries sorted by q-value (descending).
        $entries = self::parse_accept_language($header);

        foreach ($entries as $locale) {
            // Strategy 1: full locale with country code (e.g., de-DE).
            if (preg_match('/^([a-zA-Z]{2})-([a-zA-Z]{2})$/', $locale, $matches)) {
                $country = strtoupper($matches[2]);
                if (isset(self::$country_currency_map[$country])) {
                    $currency = self::$country_currency_map[$country];
                    if (self::is_enabled_currency($currency)) {
                        return $currency;
                    }
                }
            }

            // Strategy 2: language-only fallback (e.g., "de").
            $lang = strtolower(substr($locale, 0, 2));
            if (isset(self::$language_currency_map[$lang])) {
                $currency = self::$language_currency_map[$lang];
                if (self::is_enabled_currency($currency)) {
                    return $currency;
                }
            }
        }

        return null;
    }

    /**
     * Parse an Accept-Language header into locale strings sorted by q-value.
     *
     * @param  string $header The raw Accept-Language header value.
     * @return array<string> Locale strings sorted by q-value descending.
     */
    private static function parse_accept_language(string $header): array
    {
        $entries = [];

        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (empty($part)) {
                continue;
            }

            // Split on semicolon to get locale and q-value.
            $segments = explode(';', $part);
            $locale   = trim($segments[0]);
            $q        = 1.0;

            if (isset($segments[1]) && preg_match('/q\s*=\s*([0-9.]+)/', $segments[1], $qm)) {
                $q = (float) $qm[1];
            }

            $entries[] = [
                'locale' => $locale,
                'q'      => $q,
            ];
        }

        // Sort by q-value descending (stable sort preserves order for equal q).
        usort($entries, function ($a, $b) {
            return $b['q'] <=> $a['q'];
        });

        return array_column($entries, 'locale');
    }

    /**
     * Get the price for a product in a specific currency.
     *
     * When $currency_code is the site primary, returns _mepr_product_price.
     * Otherwise uses _mepr_product_price_{CODE}, then exchange-rate conversion.
     *
     * @param  integer $product_id    The product post ID.
     * @param  string  $currency_code ISO 4217 currency code.
     * @return float The price.
     */
    public static function get_product_price(int $product_id, string $currency_code): float
    {
        $code          = strtoupper($currency_code);
        $primary_price = (float) get_post_meta($product_id, \MeprProduct::$price_str, true);
        $primary_code  = strtoupper(\MeprOptions::fetch()->currency_code ?: 'USD');

        // Primary lives on _mepr_product_price. Ignore leftover _mepr_product_price_{PRIMARY}
        // from when that code was a secondary (auto-converted) override.
        if ($code === $primary_code) {
            return $primary_price;
        }

        $meta_key = '_mepr_product_price_' . $code;
        $specific = get_post_meta($product_id, $meta_key, true);

        if ($specific !== '' && $specific !== false) {
            return (float) $specific;
        }

        return \MeprExchangeRateService::convert($primary_price, $primary_code, $code);
    }

    /**
     * Get the trial amount for a product in a specific currency.
     *
     * Checks for currency-specific meta key _mepr_product_trial_amount_{CODE}
     * (the per-product Currencies tab override), falls back to converting the
     * primary trial amount via exchange rates — mirrors get_product_price().
     *
     * @param  integer $product_id    The product post ID.
     * @param  string  $currency_code ISO 4217 currency code.
     * @return float The trial amount.
     */
    public static function get_product_trial_amount(int $product_id, string $currency_code): float
    {
        $code          = strtoupper($currency_code);
        $primary_trial = (float) get_post_meta($product_id, \MeprProduct::$trial_amount_str, true);
        $primary_code  = strtoupper(\MeprOptions::fetch()->currency_code ?: 'USD');

        // Same as get_product_price(): primary trial is _mepr_product_trial_amount, not a leftover override.
        if ($code === $primary_code) {
            return $primary_trial;
        }

        $meta_key = '_mepr_product_trial_amount_' . $code;
        $specific = get_post_meta($product_id, $meta_key, true);

        if ($specific !== '' && $specific !== false) {
            return (float) $specific;
        }

        return \MeprExchangeRateService::convert($primary_trial, $primary_code, $code);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Get the primary currency code from MeprOptions.
     *
     * @return string ISO 4217 currency code.
     */
    public static function get_primary_currency(): string
    {
        $options = \MeprOptions::fetch();
        return strtoupper($options->currency_code ?: 'USD');
    }

    /**
     * Read enabled secondary currencies from mepr_options.
     *
     * @return array<string> Array of currency codes.
     */
    private static function get_options_currencies(): array
    {
        $options = get_option(MEPR_OPTIONS_SLUG);
        if (is_array($options) && !empty($options['enabled_currencies'])) {
            return array_map('strtoupper', (array) $options['enabled_currencies']);
        }
        return [];
    }

    /**
     * Read the currency from the current cart session's cart_data.
     *
     * @return string|null Currency code, or null if not set.
     */
    private static function get_session_currency(): ?string
    {
        $session = \MeprCartSessionService::current_session();
        if (!$session || empty($session->cart_data)) {
            return null;
        }

        $data = json_decode($session->cart_data, true);
        if (is_array($data) && !empty($data['currency'])) {
            return strtoupper($data['currency']);
        }

        return null;
    }
}
