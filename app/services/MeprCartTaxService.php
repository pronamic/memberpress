<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * MeprCartTaxService — Core tax calculation engine for cart checkout.
 *
 * Returns a `tax_items` array (one row per taxed product) for checkout and
 * thank-you display parity. All downstream plans (02, 03, 04) depend on this
 * service for verified tax calculation logic.
 *
 * Hooks fired per non-exempt item:
 *   - mepr_find_tax_rate (via MeprTaxRate::find_rate) — allows TaxJar / Avalara /
 *     Quaderno / Stripe Tax integrations to override the rate.
 */
class MeprCartTaxService
{
    /**
     * Whether product prices are entered inclusive of tax (legacy tax_calc_type).
     *
     * Prefers the options object, then the mepr_tax_calc_type option (same slug
     * the Taxes settings screen persists).
     *
     * @return boolean
     */
    public static function is_inclusive()
    {
        $type = MeprOptions::fetch()->attr('tax_calc_type');
        if ($type === '' || $type === null) {
            $type = get_option('mepr_tax_calc_type', 'exclusive');
        }

        return $type === 'inclusive';
    }

    /**
     * Whether EU VAT applies: taxes and VAT are enabled and the VAT controller is part of the build.
     *
     * A build that strips the VAT controller keeps the VAT options of a site that
     * ran a build with VAT, with no screen left to turn them off, so the options
     * alone do not count.
     *
     * @return boolean
     */
    public static function vat_active(): bool
    {
        return get_option('mepr_calculate_taxes')
            && get_option('mepr_vat_enabled')
            && MeprFeatures::class_usable('MeprVatTaxCtrl');
    }

    /**
     * Calculates tax groups for an entire cart.
     *
     * Returns an array of per-product tax rows (thank-you / checkout sidebar parity).
     * VAT can differ per product, so lines are not collapsed by rate.
     *
     *   [
     *     'amount'       => float,   // tax dollars for this product line
     *     'percent'      => float,   // tax rate as a percentage
     *     'type'         => string,  // tax_desc label from MeprTaxRate
     *     'post_title'   => string,  // tax_class label
     *     'product_id'   => int,     // product post ID
     *     'product_name' => string,  // product title for multi-line labels
     *   ]
     *
     * Returns [] when:
     *   - get_option('mepr_calculate_taxes') is falsy, OR
     *   - $country is empty.
     *
     * Returns a single row ['amount' => 0.00, 'percent' => 0.0,
     * 'type' => 'Reverse Charge', 'post_title' => ''] when EU VAT reverse-
     * charge applies to any item.
     *
     * @param array         $items      Keyed by product post ID. Each entry:
     *                                  ['line_after_discount' => float, ...]
     *                                  line_after_discount = price × qty, after any coupon.
     * @param string        $country    Two-letter country code (e.g. "US", "DE").
     * @param string        $state      State/province code (e.g. "NY").
     * @param string        $city       City name.
     * @param string        $postcode   Postal / ZIP code.
     * @param MeprUser|null $user       Optional customer user object.
     * @param string        $street     Street address (legacy parity for Stripe Tax / TaxJar).
     * @param string        $currency   Charge currency (empty = active currency). Used by the Stripe Tax basket only.
     * @param boolean       $skip_cache Price the Stripe Tax basket live without caching (submit totals).
     * @param mixed         $pm         Stripe gateway to price on. Null = designated tax method.
     *
     * @return array Per-product tax rows. Empty array = no tax owed.
     */
    public static function calculate_cart_tax_items(
        array $items,
        string $country,
        string $state,
        string $city,
        string $postcode,
        $user = null,
        string $street = '',
        string $currency = '',
        $skip_cache = false,
        $pm = null
    ): array {
        // Guard: taxes disabled or no country supplied.
        if (!get_option('mepr_calculate_taxes') || empty($country)) {
            return [];
        }

        $stripe = self::price_stripe_basket(
            $items,
            $country,
            $state,
            $city,
            $postcode,
            $user,
            $street,
            $currency,
            false,
            $pm,
            $skip_cache
        );
        if (is_array($stripe)) {
            return $stripe['tax_items'];
        }

        $rows = [];

        foreach ($items as $product_id => $item_data) {
            $product_id          = (int) $product_id;
            $line_after_discount = (float) ($item_data['line_after_discount'] ?? 0.0);

            $item_tax = self::calculate_item_tax(
                $product_id,
                $line_after_discount,
                $country,
                $state,
                $city,
                $postcode,
                $user,
                $street
            );

            $rate_obj = $item_tax['rate_obj'];

            // EU VAT reverse-charge: immediately return a single zero-tax row.
            if ($rate_obj instanceof MeprTaxRate && $rate_obj->reverse_charge) {
                return [
                    [
                        'amount'       => 0.00,
                        'percent'      => 0.0,
                        'type'         => 'Reverse Charge',
                        'post_title'   => '',
                        'product_id'   => 0,
                        'product_name' => '',
                    ],
                ];
            }

            // Skip exempt or zero-rate items.
            if ($item_tax['rate'] <= 0.0 || $item_tax['amount'] <= 0.0) {
                continue;
            }

            $desc = $item_tax['desc'] ?: 'Tax';
            $rows[] = [
                'amount'       => round((float) $item_tax['amount'], 2),
                'percent'      => (float) $item_tax['rate'],
                'type'         => $desc,
                'post_title'   => ($rate_obj instanceof MeprTaxRate && !empty($rate_obj->tax_class))
                    ? $rate_obj->tax_class
                    : 'standard',
                'product_id'   => $product_id,
                'product_name' => self::product_name_for_tax_label($product_id),
            ];
        }

        return $rows;
    }

    /**
     * Price the cart through one Stripe Tax calculation.
     *
     * @param  array                  $items      Keyed by product_id with line_after_discount.
     * @param  string                 $country    Two-letter country code.
     * @param  string                 $state      State/province code.
     * @param  string                 $city       City name.
     * @param  string                 $postcode   Postal / ZIP code.
     * @param  MeprUser|null          $user       Optional customer.
     * @param  string                 $street     Street address.
     * @param  string                 $currency   Charge currency (empty = active).
     * @param  boolean                $fresh      Skip display memo; throw if tax/calculations fails (Pay Now).
     * @param  MeprStripeGateway|null $pm         Charging gateway. Default: designated tax method.
     * @param  boolean                $skip_cache Price live without caching, but degrade on failure (submit totals).
     * @return array|null                         tax_items, calculation_id, line_taxes, reverse_charge — or null.
     * @throws Exception When $fresh is true and tax/calculations throws.
     */
    public static function price_stripe_basket(
        $items,
        $country,
        $state,
        $city,
        $postcode,
        $user = null,
        $street = '',
        $currency = '',
        $fresh = false,
        $pm = null,
        $skip_cache = false
    ) {
        if (!MeprStripeGateway::use_automatic_tax()) {
            return null;
        }

        // Trimmed + uppercased before the gate: a padded or lowercase country
        // would skip pricing silently, and stray whitespace forks the cache key.
        $country = strtoupper(trim((string) $country));
        if (!preg_match('/^[A-Z][A-Z]$/', $country) || !is_array($items) || $items === []) {
            return null;
        }

        if ($currency === '') {
            $currency = MeprCurrencyService::get_active_currency();
        }

        $lines    = [];
        $removals = [];
        foreach ($items as $product_id => $item_data) {
            $product_id = (int) $product_id;
            $amount     = (float) ($item_data['line_after_discount'] ?? 0);
            if ($product_id <= 0 || $amount <= 0) {
                continue;
            }

            $removal = self::vat_removal_split(
                $product_id,
                $amount,
                $country,
                $state,
                $city,
                $postcode,
                $user,
                $street
            );
            if (is_array($removal)) {
                $removals[$product_id] = $removal;
                $amount                = (float) $removal['net_amount'];
                if ($amount <= 0) {
                    continue;
                }
            }

            $lines[] = [
                'amount'    => $amount,
                'reference' => (string) $product_id,
                'tax_code'  => MeprStripeTaxIntegration::get_product_tax_code($product_id),
            ];
        }

        if ($lines === []) {
            return null;
        }

        $basket = MeprStripeTaxIntegration::calculate_basket(
            MeprStripeTaxIntegration::stripe_address([
                'line1'       => $street,
                'postal_code' => $postcode,
                'city'        => $city,
                'state'       => $state,
                'country'     => $country,
            ]),
            $lines,
            $currency,
            $user,
            $fresh,
            $pm,
            $skip_cache
        );

        if ($basket === null || empty($basket['lines']) || empty($basket['calculation_id'])) {
            return null;
        }

        $tax_items = [];
        $line_taxes = [];
        $has_rc     = false;

        foreach ($basket['lines'] as $ref => $line) {
            $product_id = (int) $ref;
            $tax_amt    = (float) ($line['tax_amount'] ?? 0);
            $rate       = (float) ($line['rate'] ?? 0);
            $is_rc      = !empty($line['reverse_charge']);
            $desc       = (string) ($line['desc'] ?? '');

            if ($is_rc) {
                $has_rc = true;
            }

            if ($desc === '') {
                $desc = $is_rc ? __('Reverse Charge', 'memberpress') : __('Tax', 'memberpress');
            }

            $line_taxes[$product_id] = [
                'amount'         => $tax_amt,
                'rate'           => $rate,
                'desc'           => $desc,
                'class'          => (string) ($line['class'] ?? 'standard'),
                'net_amount'     => (float) ($line['amount'] ?? 0),
                'reverse_charge' => $is_rc,
            ];

            if (isset($removals[$product_id])) {
                $line_taxes[$product_id]['vat_removal']     = true;
                $line_taxes[$product_id]['reversal_amount'] = (float) $removals[$product_id]['reversal_amount'];
                $line_taxes[$product_id]['net_amount']      = (float) $removals[$product_id]['net_amount'];
            }

            if ($tax_amt <= 0.0 && !$is_rc) {
                continue;
            }

            $tax_items[] = [
                'amount'         => round($tax_amt, 2),
                'percent'        => $rate,
                'type'           => $desc,
                'post_title'     => (string) ($line['class'] ?? 'standard'),
                'product_id'     => $product_id,
                'product_name'   => self::product_name_for_tax_label($product_id),
                // Authoritative flag for display — exempt/not-collecting $0 rows are
                // NOT reverse charge and must not be labeled as such.
                'reverse_charge' => $is_rc,
            ];
        }

        // Replace, not merge: the memo is "the last basket". A merge lets a product
        // removed from the cart leave a stale row that later reads in this request.
        self::$request_line_taxes = $line_taxes;

        return [
            'tax_items'      => $tax_items,
            'calculation_id' => (string) $basket['calculation_id'],
            'line_taxes'     => $line_taxes,
            'reverse_charge' => $has_rc,
        ];
    }

    /**
     * Last basket line taxes in this PHP request (calculate_totals / freeze / funnel).
     *
     * @var array
     */
    private static $request_line_taxes = [];

    /**
     * Line tax from the in-request basket, if any.
     *
     * @param  integer $product_id Product id.
     * @return array|null
     */
    public static function remembered_line_tax($product_id)
    {
        $pid = (int) $product_id;

        return isset(self::$request_line_taxes[$pid]) ? self::$request_line_taxes[$pid] : null;
    }

    /**
     * Product title for tax line labels.
     *
     * Uses raw post_title (not get_the_title()) so wptexturize does not inject HTML
     * entities that double-escape at output. sanitize_text_field() strips tags; callers
     * must still esc_html() / JS-escape when rendering (sidebar + cart-checkout.js do).
     *
     * @param integer $product_id Product post ID.
     */
    public static function product_name_for_tax_label($product_id)
    {
        $title = get_post_field('post_title', (int) $product_id, 'raw');

        if (!is_string($title) || $title === '') {
            return '';
        }

        return sanitize_text_field($title);
    }

    /**
     * Calculates the tax for a single line item.
     *
     * Returns:
     *   [
     *     'amount'     => float,       // dollar tax amount for this line
     *     'rate'       => float,       // tax rate as a percentage
     *     'desc'       => string,      // tax_desc label
     *     'rate_obj'   => MeprTaxRate, // raw rate object for reversal / tax_class checks
     *     'net_amount' => float,       // exclusive net (equals $line_after_discount when exclusive)
     *   ]
     *
     * The line is split by {@see self::tax_amounts_for_rate()}, which documents
     * the inclusive and exclusive rounding.
     *
     * Returns zero tax with `net_amount` = `$line_after_discount` when exempt / zero rate.
     *
     * @param integer       $product_id          The product post ID.
     * @param float         $line_after_discount Line total after coupon/discount.
     * @param string        $country             Two-letter country code.
     * @param string        $state               State/province code.
     * @param string        $city                City name.
     * @param string        $postcode            Postal / ZIP code.
     * @param MeprUser|null $user                Optional customer user object.
     * @param string        $street              Street address (legacy parity).
     *
     * @return array
     */
    public static function calculate_item_tax(
        int $product_id,
        float $line_after_discount,
        string $country,
        string $state,
        string $city,
        string $postcode,
        $user = null,
        string $street = ''
    ): array {
        $empty = [
            'amount'     => 0.0,
            'rate'       => 0.0,
            'desc'       => '',
            'rate_obj'   => new MeprTaxRate(),
            'net_amount' => $line_after_discount,
        ];

        // Tax-exempt product: skip rate lookup entirely (no filter fired).
        if (get_post_meta($product_id, MeprProduct::$tax_exempt_str, true) === '1') {
            return $empty;
        }

        // Fires mepr_found_tax_rate + mepr_find_tax_rate (once per call).
        $rate_obj = MeprTaxRate::find_rate([
            'country'  => $country,
            'state'    => $state,
            'city'     => $city,
            'postcode' => $postcode,
            'street'   => $street,
            'prd_id'   => $product_id,
            'user'     => $user,
        ]);

        // Return the rate_obj even for zero/null rates so reversal can be checked.
        if (!$rate_obj instanceof MeprTaxRate) {
            return $empty;
        }

        // Reverse charge (legacy parity): charge $0 tax, but keep the VAT rate/desc and
        // store the amount that would have been charged in reversal_amount.
        if ($rate_obj->reverse_charge) {
            $rate            = (float) $rate_obj->tax_rate;
            $reversal_amount = 0.0;
            if ($rate > 0.0 && $line_after_discount > 0.0) {
                $reversal_amount = self::tax_amounts_for_rate($line_after_discount, $rate)['amount'];
            }

            return [
                'amount'           => 0.0,
                'rate'             => $rate,
                'desc'             => (string) ($rate_obj->tax_desc ?: __('Reverse Charge', 'memberpress')),
                'rate_obj'         => $rate_obj,
                'net_amount'       => $line_after_discount,
                'reversal_amount'  => $reversal_amount,
                'vat_removal'      => !empty($rate_obj->vat_removal) && $rate_obj->customer_type === 'business',
            ];
        }

        if ((float) $rate_obj->tax_rate <= 0.0) {
            return array_merge($empty, ['rate_obj' => $rate_obj]);
        }

        $split = self::tax_amounts_for_rate($line_after_discount, (float) $rate_obj->tax_rate);

        return [
            'amount'     => $split['amount'],
            'rate'       => (float) $rate_obj->tax_rate,
            'desc'       => (string) $rate_obj->tax_desc,
            'rate_obj'   => $rate_obj,
            'net_amount' => $split['net_amount'],
        ];
    }

    /**
     * Split a line into tax + net using a known rate (no find_rate).
     *
     * Used for live calc after rate lookup, and to re-apply a frozen rate at
     * completion when the line charge changes (qty) without re-querying providers.
     *
     * Inclusive (`tax_calc_type=inclusive`): the unrounded net is
     * `price / (1 + rate/100)` and the tax on it rounds half down, the same
     * carve as `MeprUser::calculate_tax_from_gross()`. The net is then
     * recomposed from the rounded parts, so `net_amount + amount` may differ
     * from the listed line by a penny on awkward figures.
     *
     * Exclusive: the tax on the line rounds half up, the same as
     * `MeprUser::calculate_tax()`, as Stripe rounds the tax on an exclusive price.
     *
     * Both round through {@see MeprTaxRate::blended_tax()}.
     *
     * @param float $line_after_discount Line total after coupon/discount.
     * @param float $rate                Tax rate percentage.
     *
     * @return array{amount: float, net_amount: float}
     */
    public static function tax_amounts_for_rate($line_after_discount, $rate)
    {
        $line_after_discount = (float) $line_after_discount;
        $rate                = (float) $rate;

        if ($rate <= 0.0 || $line_after_discount <= 0.0) {
            return [
                'amount'     => 0.0,
                'net_amount' => $line_after_discount,
            ];
        }

        if (self::is_inclusive()) {
            // The half-down carve of MeprUser::calculate_tax_from_gross(),
            // with the net recomposed from the rounded parts.
            $net_raw    = $line_after_discount / (1 + ($rate / 100.0));
            $amount     = MeprTaxRate::blended_tax($net_raw, $rate, 2, PHP_ROUND_HALF_DOWN);
            $total      = (float) MeprUtils::format_float($net_raw + $amount, 2);
            $net_amount = (float) MeprUtils::format_float($total - $amount, 2);
        } else {
            $net_amount = $line_after_discount;
            $amount     = MeprTaxRate::blended_tax($line_after_discount, $rate, 2, PHP_ROUND_HALF_UP);
        }

        return [
            'amount'     => $amount,
            'net_amount' => $net_amount,
        ];
    }

    /**
     * Inclusive B2B net price: strip the VAT from a listed (gross) line, same as
     * MeprVatTaxCtrl::maybe_apply_vat_removal() on signup.
     *
     * @param  integer       $product_id          Product post ID.
     * @param  float         $line_after_discount Listed line total after coupon.
     * @param  string        $country             Two-letter country code.
     * @param  string        $state               State/province code.
     * @param  string        $city                City name.
     * @param  string        $postcode            Postal / ZIP code.
     * @param  MeprUser|null $user                Optional customer.
     * @param  string        $street              Street address.
     * @return array|null                         net_amount, reversal_amount, rate — or null.
     */
    public static function vat_removal_split(
        $product_id,
        $line_after_discount,
        $country,
        $state,
        $city,
        $postcode,
        $user = null,
        $street = ''
    ) {
        if (
            !get_option('mepr_calculate_taxes')
            || !get_option('mepr_vat_enabled')
            || !self::is_inclusive()
            || !MeprTransactionsHelper::is_charging_business_net_price()
        ) {
            return null;
        }

        $line_after_discount = (float) $line_after_discount;
        if ($line_after_discount <= 0.0) {
            return null;
        }

        $item_tax = self::calculate_item_tax(
            (int) $product_id,
            $line_after_discount,
            (string) $country,
            (string) $state,
            (string) $city,
            (string) $postcode,
            $user,
            (string) $street
        );

        $rate_obj = $item_tax['rate_obj'] ?? null;
        if (
            !$rate_obj instanceof MeprTaxRate
            || empty($rate_obj->vat_removal)
            || $rate_obj->customer_type !== 'business'
        ) {
            return null;
        }

        $split = self::tax_amounts_for_rate($line_after_discount, (float) $rate_obj->tax_rate);

        return [
            'net_amount'      => $split['net_amount'],
            'reversal_amount' => $split['amount'],
            'rate'            => (float) $rate_obj->tax_rate,
            'vat_removal'     => true,
        ];
    }
}
