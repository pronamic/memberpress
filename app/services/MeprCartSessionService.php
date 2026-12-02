<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Central business logic layer for all cart operations.
 *
 * This service is the single entry point for all cart state mutations.
 * Controllers call these static methods; PHPUnit tests instantiate MeprCartSession
 * objects directly and pass them in.
 *
 * HOOK-01 action hooks fired by this service:
 *   - mepr_cart_item_added            (in add_item)
 *   - mepr_cart_item_removed          (in remove_item)
 *   - mepr_cart_item_quantity_updated (in update_quantity)
 *   - mepr_cart_emptied               (in clear)
 *   - mepr_cart_group_item_replaced   (in add_item when replacing)
 *
 * HOOK-02 filter hooks applied by this service:
 *   - mepr_cart_session_expiry        (in expiry_seconds — default 7 days)
 *   - mepr_cart_max_items             (in add_item — 0 = unlimited, >0 = enforced limit)
 */
class MeprCartSessionService
{
    const MAX_ITEM_QTY = 1000;

    /**
     * Static session cache to avoid repeated DB lookups during a single request.
     *
     * @var MeprCartSession|null
     */
    private static $cached_session = null;

    /**
     * Resolve the current cart session for the active request.
     *
     * For logged-in users: find by user_id (or create one).
     * For guests: find by mepr_cart cookie (or create one).
     *
     * Results are cached in a static variable to avoid repeated DB lookups.
     *
     * @return MeprCartSession|null
     */
    public static function current_session(): ?MeprCartSession
    {
        if (self::$cached_session !== null) {
            return self::$cached_session;
        }

        if (is_user_logged_in()) {
            $user_id  = get_current_user_id();
            $sessions = MeprCartSession::find_by_user($user_id, 'created_at DESC', '1');
            if (!empty($sessions)) {
                $row     = reset($sessions);
                $session = new MeprCartSession((array) $row);
                if ($session->is_expired()) {
                    $session->destroy();
                    $session = self::create_user_session($user_id);
                }
            } else {
                $session = self::create_user_session($user_id);
            }
        } else {
            $cookie_key = isset($_COOKIE['mepr_cart']) ? sanitize_text_field(wp_unslash($_COOKIE['mepr_cart'])) : '';
            if ($cookie_key) {
                $row = MeprCartSession::find_by_key($cookie_key);
                if ($row) {
                    $session = new MeprCartSession((array) $row);
                    if ($session->is_expired()) {
                        $session->destroy();
                        $session = self::create_guest_session();
                    }
                } else {
                    $session = self::create_guest_session();
                }
            } else {
                $session = self::create_guest_session();
            }
        }

        self::$cached_session = $session;

        return $session;
    }

    /**
     * Clear the static session cache.
     *
     * Call this after merge, clear, or in tests between test methods.
     *
     * @return void
     */
    public static function reset_session_cache(): void
    {
        self::$cached_session = null;
    }

    /**
     * Create a new guest cart session and set the mepr_cart cookie.
     *
     * @return MeprCartSession
     */
    public static function create_guest_session(): MeprCartSession
    {
        $key     = wp_generate_uuid4();
        $session = new MeprCartSession([
            'session_key' => $key,
            'user_id'     => null,
            'cart_data'   => wp_json_encode([
                'items' => (object) [],
                'currency' => MeprCurrencyService::get_cookie_or_primary_currency(),
            ]),
            'ip_address'  => self::get_client_ip(),
            'expires_at'  => MeprUtils::ts_to_mysql_date(time() + self::expiry_seconds()),
        ]);

        $id = (int) MeprCartSession::create($session);
        if ($id) {
            $session->id = $id;
        }

        // Set the cookie for future requests.
        if (!headers_sent()) {
            $cookie_options = [
                'expires'  => time() + self::expiry_seconds(),
                'path'     => COOKIEPATH ?: '/',
                'domain'   => COOKIE_DOMAIN ?: '',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ];

            if (PHP_VERSION_ID >= 70300) {
                setcookie('mepr_cart', $key, $cookie_options);
            } else {
                setcookie(
                    'mepr_cart',
                    $key,
                    $cookie_options['expires'],
                    $cookie_options['path'] . '; SameSite=Lax',
                    $cookie_options['domain'],
                    $cookie_options['secure'],
                    $cookie_options['httponly']
                );
            }
        }

        // Make the cookie available for the current request immediately.
        $_COOKIE['mepr_cart'] = $key;

        return $session;
    }

    /**
     * Create a new user-bound cart session for the given user ID.
     *
     * @param  integer $user_id The WordPress user ID.
     * @return MeprCartSession
     */
    public static function create_user_session(int $user_id): MeprCartSession
    {
        $session = new MeprCartSession([
            'session_key' => wp_generate_uuid4(),
            'user_id'     => $user_id,
            'cart_data'   => wp_json_encode([
                'items' => (object) [],
                'currency' => MeprCurrencyService::get_cookie_or_primary_currency(),
            ]),
            'ip_address'  => self::get_client_ip(),
            'expires_at'  => MeprUtils::ts_to_mysql_date(time() + self::expiry_seconds()),
        ]);

        $id = (int) MeprCartSession::create($session);
        if ($id) {
            $session->id = $id;
        }

        return $session;
    }

    /**
     * Return the cart session expiry duration in seconds.
     *
     * Filterable via the `mepr_cart_session_expiry` filter hook (HOOK-02).
     *
     * @return integer
     */
    public static function expiry_seconds(): int
    {
        return (int) MeprHooks::apply_filters('mepr_cart_session_expiry', 30 * DAY_IN_SECONDS);
    }

    /**
     * Add a product to the cart session.
     *
     * Handles:
     * - membership type forced qty=1
     * - max_quantity cap per product
     * - mepr_cart_max_items filter enforcement (HOOK-02)
     * - group conflict rules (same-group second add is blocked)
     * - Fires mepr_cart_item_added and mepr_cart_group_item_replaced (HOOK-01)
     *
     * @param  MeprCartSession $session    The cart session to add to.
     * @param  integer         $product_id The product ID to add.
     * @param  integer         $qty        The quantity to add. Default 1.
     * @param  integer|null    $user_id    Optional user ID for subscription group rule checks.
     * @param  array           $item_meta  Extra key/value data to persist with the item (open to add-ons).
     * @return array Result: ['success' => bool, 'action' => string, 'message' => string]
     *               action values: 'added', 'replaced', 'max_items', 'max_qty', 'block'
     */
    public static function add_item(MeprCartSession $session, int $product_id, int $qty = 1, ?int $user_id = null, array $item_meta = []): array
    {
        $product = new MeprProduct($product_id);

        if (!$product->is_available()) {
            return [
                'success' => false,
                'action'  => 'unavailable',
                'message' => __('This product is not available.', 'memberpress'),
            ];
        }

        // Registration-page products are sold through their standalone signup page, not the cart.
        // The shop shows "View Details" for them; guard the action too so a crafted request can't
        // add one. (Membership-only by design — get_enable_registration_page() is false otherwise.).
        if ($product->get_enable_registration_page()) {
            return [
                'success' => false,
                'action'  => 'block',
                'message' => __('This product can only be purchased through its signup page.', 'memberpress'),
            ];
        }

        $items = self::parse_cart_data($session->cart_data);

        // Enforce membership type always qty=1.
        // Blank/missing type (pre-cart develop products) and cart-off both resolve to membership.
        $product_type = $product->effective_type();

        // HOOK: allow add-ons to sanitize / normalise item meta before it is stored.
        // Must run before purchase gates so gift_intent (and similar) is finalized first.
        $item_meta = (array) MeprHooks::apply_filters('mepr_cart_item_meta', $item_meta, $product_id, $product_type, $session);

        // Already-owned + who-can-purchase (shared with checkout / cart line checks).
        $purchase_block = self::line_purchase_block_message($product, $item_meta, $session);
        if ($purchase_block !== '') {
            return [
                'success' => false,
                'action'  => 'block',
                'message' => wp_strip_all_tags($purchase_block),
            ];
        }

        // HOOK: allow add-ons to block the addition entirely.
        // Return ['success'=>false,'action'=>'block','message'=>'...'] to prevent the add.
        $allowed = MeprHooks::apply_filters('mepr_cart_add_item_allowed', true, $session, $product_id, $items, $item_meta);
        if (true !== $allowed) {
            return is_array($allowed)
                ? $allowed
                : [
                    'success' => false,
                    'action' => 'block',
                    'message' => __('This item cannot be added to your cart.', 'memberpress'),
                ];
        }

        if (MeprProduct::TYPE_MEMBERSHIP === $product_type) {
            $qty     = 1;
            $max_qty = 1;
        } else {
            $max_qty = (int) get_post_meta($product_id, MeprProduct::$max_quantity_str, true);
            if ($max_qty <= 0) {
                $max_qty = self::MAX_ITEM_QTY;
            }
            if ($qty > $max_qty) {
                $qty = $max_qty;
            }
        }

        // Enforce mepr_cart_max_items filter (HOOK-02).
        $max_items = (int) MeprHooks::apply_filters('mepr_cart_max_items', 0);
        if ($max_items > 0 && !isset($items[(string) $product_id])) {
            $current_distinct = count($items);
            if ($current_distinct >= $max_items) {
                return [
                    'success' => false,
                    'action'  => 'max_items',
                    // Translators: %d is the maximum number of items allowed in the cart.
                    'message' => sprintf(__('Cart is limited to %d items.', 'memberpress'), $max_items),
                ];
            }
        }

        // Check group conflict.
        $conflict = self::check_group_conflict($product, $items, $user_id);

        if ('block' === $conflict['action']) {
            return [
                'success' => false,
                'action'  => 'block',
                'message' => $conflict['message'] ?? __('A higher-tier product in this group is already in your cart.', 'memberpress'),
            ];
        }

        $removed_id = null;
        if ('replace' === $conflict['action']) {
            $removed_id = $conflict['remove_id'];
            unset($items[(string) $removed_id]);
        }

        // If already in cart, update quantity instead of re-adding.
        if (isset($items[(string) $product_id])) {
            $current_qty = (int) $items[(string) $product_id]['qty'];
            if ($max_qty > 0 && $current_qty >= $max_qty) {
                return [
                    'success' => false,
                    'action'  => 'max_qty',
                    'message' => __('This product is already at its maximum quantity in your cart.', 'memberpress'),
                ];
            }
            $new_qty = $current_qty + $qty;
            if ($max_qty > 0 && $new_qty > $max_qty) {
                $new_qty = $max_qty;
            }
            $items[(string) $product_id]['qty'] = $new_qty;
        } else {
            $items[(string) $product_id] = array_merge(
                [
                    'qty' => $qty,
                    'added_at' => current_time('mysql'),
                ],
                $item_meta,
                ['product_type' => $product_type]
            );
        }

        self::save_cart_data($session, $items);

        // Fire action hooks (HOOK-01).
        MeprHooks::do_action('mepr_cart_item_added', $product_id, $qty, $session);

        $action = 'added';
        $result = [
            'success' => true,
            'action'  => $action,
            'message' => '',
        ];

        if ($removed_id !== null) {
            // Expose removed id so shop ATC AJAX can clear its in-cart button state.
            $result['action']              = 'replaced';
            $result['replaced_product_id'] = (int) $removed_id;
            MeprHooks::do_action('mepr_cart_group_item_replaced', $product_id, $removed_id, $session);
        }

        return $result;
    }

    /**
     * Remove an item from the cart session.
     *
     * Fires mepr_cart_item_removed (HOOK-01) on success.
     * Add-ons may block removal via `mepr_cart_can_remove_item` (true|false|WP_Error)
     * unless `$force` is true (system cleanup, e.g. orphaned required bumps).
     *
     * @param  MeprCartSession $session    The cart session.
     * @param  integer         $product_id The product ID to remove.
     * @param  boolean         $force      Skip can-remove filters when true.
     * @return array The removed item data (for undo support), empty array if not found,
     *               or ['error' => string] when removal is blocked.
     */
    public static function remove_item(MeprCartSession $session, int $product_id, bool $force = false): array
    {
        $items = self::parse_cart_data($session->cart_data);
        $key   = (string) $product_id;

        if (!isset($items[$key])) {
            return [];
        }

        $item = $items[$key];

        if (!$force) {
            $can_remove = MeprHooks::apply_filters('mepr_cart_can_remove_item', true, $product_id, $session, $item);

            if ($can_remove instanceof WP_Error) {
                return ['error' => $can_remove->get_error_message()];
            }
            if ($can_remove === false) {
                return [
                    'error' => __('This item cannot be removed from your order.', 'memberpress'),
                ];
            }
        }

        unset($items[$key]);
        self::save_cart_data($session, $items);
        MeprHooks::do_action('mepr_cart_item_removed', $product_id, $item, $session);

        return $item;
    }

    /**
     * Merge meta onto an existing cart line without changing quantity.
     *
     * Used to tag ATC'd products as funnel bumps (e.g. bump_step_id) once the
     * parent checkout product is in the cart.
     *
     * @param  MeprCartSession $session    The cart session.
     * @param  integer         $product_id The product ID.
     * @param  array           $meta       Meta keys to merge onto the line.
     * @return boolean True if the line existed and was updated.
     */
    public static function update_item_meta(MeprCartSession $session, int $product_id, array $meta): bool
    {
        if (empty($meta) || $product_id <= 0) {
            return false;
        }

        $items = self::parse_cart_data($session->cart_data);
        $key   = (string) $product_id;

        if (!isset($items[$key])) {
            return false;
        }

        $items[$key] = array_merge($items[$key], $meta);
        self::save_cart_data($session, $items);

        return true;
    }

    /**
     * Update the quantity of an item already in the cart.
     *
     * Enforces membership type (always qty=1) and max_quantity limits.
     * Fires mepr_cart_item_quantity_updated (HOOK-01).
     *
     * @param  MeprCartSession $session    The cart session.
     * @param  integer         $product_id The product ID.
     * @param  integer         $qty        The new quantity (must be >= 1).
     * @return array Result: ['success' => bool, 'qty' => int]
     */
    public static function update_quantity(MeprCartSession $session, int $product_id, int $qty): array
    {
        if ($qty < 1) {
            $qty = 1;
        }

        // Enforce membership type always qty=1 (blank/missing type ⇒ membership).
        $product = new MeprProduct($product_id);
        if (MeprProduct::TYPE_MEMBERSHIP === $product->effective_type()) {
            $qty = 1;
        }

        // Enforce max_quantity per product.
        $max_qty = (int) get_post_meta($product_id, MeprProduct::$max_quantity_str, true);
        if ($max_qty <= 0) {
            $max_qty = self::MAX_ITEM_QTY;
        }
        if ($qty > $max_qty) {
            $qty = $max_qty;
        }

        $items = self::parse_cart_data($session->cart_data);
        $key   = (string) $product_id;

        if (isset($items[$key])) {
            $items[$key]['qty'] = $qty;
            self::save_cart_data($session, $items);
            MeprHooks::do_action('mepr_cart_item_quantity_updated', $product_id, $qty, $session);
        }

        // Calculate line total for AJAX response.
        $price      = (float) get_post_meta($product_id, MeprProduct::$price_str, true);
        $line_total = $price * $qty;

        return [
            'success'    => true,
            'qty'        => $qty,
            'line_total' => $line_total,
        ];
    }

    /**
     * Check for a group conflict between the given product and existing cart items.
     *
     * Cart vs cart:
     *   - Another product from the same group is already in the cart: block the add.
     *     The existing line stays; the shopper must remove it first.
     *
     * Active membership (signup parity — D1/D2/D3/D4):
     *   - Downgrade allowed; no price-based deny. Completion uses shared detectors.
     *   - Already-owned / can_you_buy_me stay gated earlier via
     *     line_purchase_block_message().
     *
     * @param  MeprProduct  $product The product being added.
     * @param  array        $items   Current cart items (keyed by product_id).
     * @param  integer|null $user_id Optional user ID for subscription lookup.
     * @return array ['action' => 'none'|'replace'|'block', 'remove_id' => int|null, 'message' => string]
     */
    public static function check_group_conflict(MeprProduct $product, array $items, ?int $user_id = null): array
    {
        $group_id = (int) get_post_meta($product->ID, MeprProduct::$group_id_str, true);

        // No group — no conflict possible.
        if (!$group_id) {
            return ['action' => 'none'];
        }

        foreach ($items as $cart_product_id => $item_data) {
            $cart_product_id = (int) $cart_product_id;

            // Same product is a qty update, not a group conflict.
            if ($cart_product_id === (int) $product->ID) {
                continue;
            }

            $cart_group_id = (int) get_post_meta($cart_product_id, MeprProduct::$group_id_str, true);

            if ($cart_group_id !== $group_id) {
                continue;
            }

            return [
                'action'  => 'block',
                'message' => sprintf(
                    // phpcs:ignore Squiz.Commenting.BlockComment.SingleLine -- WP translators comment
                    /* translators: 1: plan already in the cart, 2: plan being added */
                    __('"%1$s" is already in your cart. Please remove it before adding "%2$s".', 'memberpress'),
                    get_the_title($cart_product_id),
                    get_the_title($product->ID)
                ),
            ];
        }

        return ['action' => 'none'];
    }

    /**
     * Merge a guest cart session into the user's cart.
     *
     * User cart wins on group conflict: if both guest and user have items from the same
     * group, the user's item is kept and the guest's is discarded.
     * Non-conflicting guest items are added to the user cart.
     * Guest session is destroyed after a successful merge.
     *
     * @param  MeprCartSession $guest_session The guest session to merge from.
     * @param  integer         $user_id       The user ID to merge into.
     * @return MeprCartSession The updated user session.
     */
    public static function merge_guest_into_user(MeprCartSession $guest_session, int $user_id): MeprCartSession
    {
        // Find or create user session.
        $user_sessions = MeprCartSession::find_by_user($user_id, 'created_at DESC', '1');
        if (!empty($user_sessions)) {
            $row = reset($user_sessions);
            // Convert stdClass to array so MeprBaseModel::initialize() handles it correctly.
            $user_session = new MeprCartSession((array) $row);
        } else {
            $user_session = self::create_user_session($user_id);
        }

        $guest_items = self::parse_cart_data($guest_session->cart_data);
        $user_items  = self::parse_cart_data($user_session->cart_data);

        // Build a map of group_id => product_id for user cart items.
        $user_groups = [];
        foreach (array_keys($user_items) as $uid) {
            $uid = (int) $uid;
            $g   = (int) get_post_meta($uid, MeprProduct::$group_id_str, true);
            if ($g) {
                $user_groups[$g] = $uid;
            }
        }

        // Add guest items that don't conflict with user's groups.
        foreach ($guest_items as $guest_product_id => $item_data) {
            $guest_product_id = (int) $guest_product_id;
            $g                = (int) get_post_meta($guest_product_id, MeprProduct::$group_id_str, true);

            if ($g && isset($user_groups[$g])) {
                // Same group exists in user cart — user wins, skip guest item.
                continue;
            }

            // No conflict — add guest item to user cart.
            $user_items[(string) $guest_product_id] = $item_data;
        }

        self::save_cart_data($user_session, $user_items);

        // Destroy guest session.
        $guest_session->destroy();

        // Reset cache so next current_session() call picks up the user session.
        self::reset_session_cache();

        return $user_session;
    }

    /**
     * Get all items from a cart session.
     *
     * @param  MeprCartSession $session The cart session.
     * @return array Items array keyed by product_id.
     */
    public static function get_items(MeprCartSession $session): array
    {
        $items = self::parse_cart_data($session->cart_data);

        // HOOK: allow add-ons to validate or correct item meta against live product state.
        // Runs once per read — add-ons may write corrections back to the session here.
        $items = (array) MeprHooks::apply_filters('mepr_cart_items', $items, $session);

        return $items;
    }

    /**
     * Return the total number of items (sum of all quantities) in the cart.
     *
     * @param  MeprCartSession $session The cart session.
     * @return integer
     */
    public static function item_count(MeprCartSession $session): int
    {
        $items = self::parse_cart_data($session->cart_data);
        $count = 0;
        foreach ($items as $item) {
            $count += (int) ($item['qty'] ?? 1);
        }
        return $count;
    }

    /**
     * Calculate the subtotal (sum of price * qty for all items) as a raw float.
     *
     * Prices are fetched live from the product meta to always reflect current pricing.
     * This is catalog / list pricing (plus trial amount when applicable) — not U/D
     * prorated due-today. Checkout uses calculate_totals(..., $user) for proration.
     * Do not call MeprAppHelper::format_currency() here — that is for display only.
     *
     * @param  MeprCartSession $session The cart session.
     * @return float
     */
    public static function subtotal(MeprCartSession $session): float
    {
        $items    = self::parse_cart_data($session->cart_data);
        $subtotal = 0.0;
        $currency = MeprCurrencyService::get_active_currency();
        foreach ($items as $product_id => $item) {
            $pid     = (int) $product_id;
            $product = new MeprProduct($pid);
            $price   = MeprCartCheckoutService::line_unit_price($product, $currency);

            $qty       = (int) ($item['qty'] ?? 1);
            $subtotal += $price * $qty;
        }
        return $subtotal;
    }

    /**
     * Calculate the shipping total for all physical items in the cart.
     *
     * Sums (shipping_cost * qty) for every item where requires_shipping is truthy.
     *
     * @param  MeprCartSession $session The cart session.
     * @return float
     */
    public static function shipping_total(MeprCartSession $session): float
    {
        $items = self::parse_cart_data($session->cart_data);
        $total = 0.0;
        foreach ($items as $product_id => $item) {
            $requires_shipping = get_post_meta((int) $product_id, MeprProduct::$requires_shipping_str, true);
            if ($requires_shipping) {
                $shipping_cost = (float) get_post_meta((int) $product_id, MeprProduct::$shipping_cost_str, true);
                $qty           = (int) ($item['qty'] ?? 1);
                $total        += $shipping_cost * $qty;
            }
        }
        return $total;
    }

    /**
     * Clear all items from the cart session.
     *
     * Resets cart_data to empty JSON, updates the session, fires mepr_cart_emptied (HOOK-01),
     * and resets the static session cache.
     *
     * @param  MeprCartSession $session The cart session to clear.
     * @return void
     */
    public static function clear(MeprCartSession $session): void
    {
        $session->cart_data = '{"items":{}}';
        MeprCartSession::update($session);
        MeprHooks::do_action('mepr_cart_emptied', $session);
        self::reset_session_cache();
    }

    /**
     * Return items in the cart whose underlying product can no longer be purchased through the cart.
     *
     * Covers two cases: the product is unavailable (post_status other than 'publish', e.g. 'trash',
     * or permanently deleted), or it is still published but no longer cart-eligible — e.g. it was
     * switched to a registration-page membership, which is sold via its own signup page. Either way
     * the checkout must block and prompt the buyer to remove the item.
     *
     * @param  array $items Cart items keyed by product_id (from get_items()).
     * @return array        Flat array of ['product_id' => int, 'name' => string] entries.
     */
    public static function get_unavailable_items(array $items): array
    {
        $unavailable = [];
        foreach ($items as $product_id => $item) {
            $pid     = (int) $product_id;
            $product = new MeprProduct($pid);

            // Unavailable when trashed/deleted (is_available()), or still published but no longer
            // cart-eligible — e.g. switched to a registration-page membership sold via its signup page.
            if (!$product->is_available() || $product->get_enable_registration_page()) {
                $unavailable[] = [
                    'product_id' => $pid,
                    'name'       => get_the_title($pid) ?: __('(deleted product)', 'memberpress'),
                ];
            }
        }
        return $unavailable;
    }

    /**
     * Core can_you_buy_me() rules with mepr_can_you_buy_me_override suppressed.
     *
     * Cart shop/product ATC and add_item must not treat gifting's blanket force-true as
     * self-purchase permission. Gift lines use gift_intent + mepr_cart_item_can_purchase.
     *
     * @param  MeprProduct $product Product to evaluate.
     * @return boolean
     */
    public static function core_can_you_buy_me(MeprProduct $product)
    {
        $suppress = static function () {
            return null;
        };

        add_filter('mepr_can_you_buy_me_override', $suppress, 1000);
        $can = (bool) $product->can_you_buy_me();
        remove_filter('mepr_can_you_buy_me_override', $suppress, 1000);

        return $can;
    }

    /**
     * Whether the current user may purchase this product for themselves (non-gift).
     *
     * Combines already_subscribed_block_message() with core who-can-purchase rules.
     * Ignores gifting's mepr_can_you_buy_me_override. Pass gift_intent in $item_meta only
     * when evaluating an explicit gift line.
     *
     * @param  MeprProduct $product   Product to evaluate.
     * @param  array       $item_meta Cart line meta (may include gift_intent).
     * @return boolean
     */
    public static function can_self_purchase(MeprProduct $product, array $item_meta = [])
    {
        if (self::already_subscribed_block_message($product, $item_meta) !== '') {
            return false;
        }

        return self::core_can_you_buy_me($product);
    }

    /**
     * Shared ATC / checkout gate for one product line.
     *
     * Returns the block message when the buyer cannot purchase (already subscribed or
     * who-can-purchase / mepr_cart_item_can_purchase), or empty string when allowed.
     * Message may include HTML anchors; AJAX callers should wp_strip_all_tags().
     *
     * @param  MeprProduct          $product   Product to evaluate.
     * @param  array                $item_meta Cart line meta (may include gift_intent).
     * @param  MeprCartSession|null $session   Optional session for mepr_cart_item_can_purchase.
     * @return string
     */
    public static function line_purchase_block_message(MeprProduct $product, array $item_meta = [], $session = null)
    {
        $owned_block = self::already_subscribed_block_message($product, $item_meta);
        if ($owned_block !== '') {
            return $owned_block;
        }

        $can_purchase = (bool) MeprHooks::apply_filters(
            'mepr_cart_item_can_purchase',
            self::core_can_you_buy_me($product),
            $product,
            $item_meta,
            $session
        );

        if ($can_purchase) {
            return '';
        }

        return (string) MeprHooks::apply_filters(
            'mepr_membership_cant_purchase_string',
            $product->cannot_purchase_message,
            $product
        );
    }

    /**
     * Catalog UI flags for shop cards / product page (self-purchase vs gift paths).
     *
     * @param  MeprProduct $product Product to evaluate.
     * @return array Keys: self_purchase_block, can_self_purchase, is_giftable, is_gift_only,
     *               show_cant_purchase, show_view_details.
     */
    public static function product_catalog_gate(MeprProduct $product)
    {
        $self_purchase_block = self::already_subscribed_block_message($product, []);
        $can_self_purchase   = self::can_self_purchase($product);
        $is_giftable         = $product->is_giftable();
        $is_gift_only        = $product->is_gift_only();

        return [
            'self_purchase_block' => $self_purchase_block,
            'can_self_purchase'   => $can_self_purchase,
            'is_giftable'         => $is_giftable,
            'is_gift_only'        => $is_gift_only,
            'show_cant_purchase'  => !$can_self_purchase && !$is_giftable,
            'show_view_details'   => $product->get_enable_registration_page()
                || (!$can_self_purchase && !$is_gift_only),
        ];
    }

    /**
     * Return a block message when classic registration would refuse this self-purchase —
     * or empty string when the purchase is allowed.
     *
     * Two gates (gift_intent opts out of both):
     *   A) Enabled-subscription parity with MeprAccountCtrl::maybe_show_broken_sub_message —
     *      get_enabled_product_ids + !simultaneous_subscriptions. No admin bypass. Respects
     *      maybe_show_broken_sub_message_override / mepr_maybe_show_broken_sub_message
     *      (gifting hides this for gift-only products).
     *   B) Complete-txn ownership parity with validate_signup / can_you_buy_me —
     *      is_already_subscribed_to + !simultaneous + !allow_renewal. Admin bypass matches
     *      can_you_buy_me().
     *
     * Runs outside can_you_buy_me() so mepr_can_you_buy_me_override (gifting) cannot bypass
     * a non-gift repurchase. Callers that need plain text (AJAX) should wp_strip_all_tags().
     *
     * @param  MeprProduct $product   Product being added or checked.
     * @param  array       $item_meta Cart line meta (may include gift_intent).
     * @return string Empty when purchase is allowed; otherwise an error (may include HTML anchors).
     */
    public static function already_subscribed_block_message(MeprProduct $product, array $item_meta = [])
    {
        if (!empty($item_meta['gift_intent'])) {
            return '';
        }

        if (!(int) $product->ID) {
            return '';
        }

        $user = MeprUtils::get_currentuserinfo();
        if (!($user instanceof MeprUser)) {
            return '';
        }

        $mepr_options = MeprOptions::fetch();

        // A) Enabled subscription gate — same conditions + filters as maybe_show_broken_sub_message.
        // Do NOT admin-bypass: registration does not.
        if (!$product->simultaneous_subscriptions) {
            $enabled_prd_ids = $user->get_enabled_product_ids($product->ID);

            if (!empty($enabled_prd_ids)) {
                $show_broken_sub_message = apply_filters_deprecated(
                    'maybe_show_broken_sub_message_override',
                    [true, $product],
                    '1.12.12',
                    'mepr_maybe_show_broken_sub_message'
                );

                $show_broken_sub_message = MeprHooks::apply_filters(
                    'mepr_maybe_show_broken_sub_message',
                    $show_broken_sub_message,
                    $product
                );

                if ($show_broken_sub_message) {
                    return sprintf(
                        // Translators: %1$s: opening anchor tag, %2$s: closing anchor tag.
                        _x('You already have a subscription to this Membership. Please %1$supdate your payment details%2$s on the existing subscription instead of purchasing again.', 'ui', 'memberpress'),
                        '<a href="' . esc_url($mepr_options->account_page_url('action=subscriptions')) . '">',
                        '</a>'
                    );
                }
            }
        }

        // B) Complete-txn ownership — validate_signup / can_you_buy_me parity (admin bypass).
        if (MeprUtils::is_logged_in_and_an_admin()) {
            return '';
        }

        if ($product->simultaneous_subscriptions || $product->allow_renewal) {
            return '';
        }

        if (!$user->is_already_subscribed_to($product->ID)) {
            return '';
        }

        $subs_url = add_query_arg(['action' => 'subscriptions'], $mepr_options->account_page_url());

        return sprintf(
            // Translators: %1$s: product name, %2$s: open link tag, %3$s: close link tag.
            __('You are already subscribed to %1$s, %2$sclick here%3$s to view your subscriptions.', 'memberpress'),
            $product->post_title,
            '<a href="' . esc_url($subs_url) . '">',
            '</a>'
        );
    }

    /**
     * Return cart items the current buyer is not allowed to purchase.
     *
     * Uses line_purchase_block_message() so checkout/cart match add_item(). Guests who later
     * log in to an account that already owns a line item are blocked here even though ATC
     * allowed the add while logged out.
     *
     * @param  array                $items   Cart items keyed by product_id (from get_items()).
     * @param  MeprCartSession|null $session Optional session passed through to the purchase filter.
     * @return array Flat array of ['product_id' => int, 'name' => string, 'message' => string].
     */
    public static function get_unpurchasable_items(array $items, $session = null)
    {
        $unpurchasable = [];

        foreach ($items as $product_id => $item_meta) {
            $pid     = (int) $product_id;
            $product = new MeprProduct($pid);

            if (!(int) $product->ID) {
                continue;
            }

            $block = self::line_purchase_block_message(
                $product,
                is_array($item_meta) ? $item_meta : [],
                $session
            );
            if ($block === '') {
                continue;
            }

            $unpurchasable[] = [
                'product_id' => $pid,
                'name'       => get_the_title($pid) ?: __('(deleted product)', 'memberpress'),
                'message'    => wp_strip_all_tags($block),
            ];
        }

        return $unpurchasable;
    }

    /**
     * Map of product_id => plain-text unpurchasable reason for cart line rendering.
     *
     * @param  array                $items   Cart items keyed by product_id.
     * @param  MeprCartSession|null $session Optional session.
     * @return array<int, string>
     */
    public static function unpurchasable_messages_by_product_id(array $items, $session = null)
    {
        $by_id = [];
        foreach (self::get_unpurchasable_items($items, $session) as $blocked) {
            $by_id[(int) $blocked['product_id']] = $blocked['message'];
        }

        return $by_id;
    }

    /**
     * First plain-text unpurchasable reason, or false when every line is purchasable.
     *
     * @param  array                $items   Cart items keyed by product_id.
     * @param  MeprCartSession|null $session Optional session.
     * @return string|false
     */
    public static function first_unpurchasable_message(array $items, $session = null)
    {
        $blocked = self::get_unpurchasable_items($items, $session);
        if (empty($blocked)) {
            return false;
        }

        $first = $blocked[0];
        if (!empty($first['message'])) {
            return $first['message'];
        }

        return __('You are not allowed to purchase one or more items in your cart. Please remove them and try again.', 'memberpress');
    }

    /**
     * Whether checkout must stay disabled — trashed/deleted or unpurchasable lines.
     *
     * Uses is_available() (not get_unavailable_items) so registration-page memberships
     * that somehow remain in-session are handled by their own ATC gate, matching cart UI.
     *
     * @param  array                $items   Cart items keyed by product_id.
     * @param  MeprCartSession|null $session Optional session.
     * @return boolean
     */
    public static function cart_blocks_checkout(array $items, $session = null)
    {
        foreach (array_keys($items) as $product_id) {
            $product = new MeprProduct((int) $product_id);
            if (!$product->is_available()) {
                return true;
            }
        }

        return !empty(self::get_unpurchasable_items($items, $session));
    }

    /**
     * Shared copy for AJAX/checkout when cart lines are trashed or deleted.
     *
     * @return string
     */
    public static function unavailable_cart_items_message()
    {
        return __('One or more items in your cart are no longer available. Please return to your cart and remove them.', 'memberpress');
    }

    /**
     * Delete all expired cart sessions from the database.
     *
     * Uses a direct $wpdb query (same pattern as MeprDbMigrations.php for raw wpdb usage).
     *
     * @return integer Number of rows deleted.
     */
    public static function cleanup_expired(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->mepr_cart_sessions} WHERE expires_at < %s",
                current_time('mysql')
            )
        );

        return (int) $deleted;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Parse cart_data JSON into a PHP array.
     *
     * The cart_data format: {"items": {"<product_id>": {"qty": 1, "added_at": "..."}}}
     *
     * @param  string $cart_data_json The JSON string stored in the session.
     * @return array Associative array of product_id => item_data.
     */
    private static function parse_cart_data(string $cart_data_json): array
    {
        $data = json_decode($cart_data_json, true);
        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
            return [];
        }
        return $data['items'];
    }

    /**
     * Save items array back to the session's cart_data and persist via MeprCartSession::update().
     *
     * @param  MeprCartSession $session The session to update.
     * @param  array           $items   Items keyed by product_id.
     * @return void
     */
    private static function save_cart_data(MeprCartSession $session, array $items): void
    {
        $data = json_decode($session->cart_data, true);
        if (!is_array($data)) {
            $data = [];
        }
        $data['items']      = $items;
        $session->cart_data = wp_json_encode($data);
        MeprCartSession::update($session);
    }

    /**
     * Get the client's IP address.
     *
     * @return string
     */
    private static function get_client_ip(): string
    {
        $ip = '';
        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['HTTP_CLIENT_IP']));
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']));
        } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }
        return $ip;
    }
}
