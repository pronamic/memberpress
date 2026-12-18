<?php

defined('ABSPATH') || exit;

/**
 * Decides who can buy a membership by the purchase rules stored on it, and
 * owns the rules list in the membership editor's Permissions panel.
 */
class MeprWhoCanPurchaseCtrl extends MeprBaseCtrl
{
    /**
     * The membership choices that only make sense for a current subscription,
     * hidden from a rule that asks who had a membership.
     */
    private const CURRENT_ONLY_CHOICES = [
        'nothing',
        'subscribed-before',
        'not-subscribed-before',
        'not-subscribed-any-before',
    ];

    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_filter('mepr_can_you_buy_me', [self::class, 'can_buy'], 10, 3);
        add_action(
            'mepr_products_permissions_tab_before_cannot_purchase_message',
            [self::class, 'display_editor_section']
        );
        add_action('mepr_membership_admin_enqueue_script', [self::class, 'enqueue_editor_assets']);
        add_action('mepr_membership_save_meta', [self::class, 'store_product_meta']);
        add_filter('mepr_usage_membership_data', [self::class, 'add_usage_data'], 10, 2);
    }

    /**
     * Decide a purchase by the membership's purchase rules.
     *
     * Anyone can buy a membership without rules. Otherwise, the first rule that
     * applies to the current user decides: Everyone, and a Guests or Members
     * rule that matches, allow it; No One refuses it; a callback on
     * mepr_who_can_purchase_custom_check can decide a rule itself. When no rule
     * applies, the purchase is refused.
     *
     * @param  boolean        $can     Whether the purchase is allowed so far.
     * @param  MeprProduct    $product The membership being bought.
     * @param  MeprUser|false $user    The current user, or false for a guest.
     * @return boolean
     */
    public static function can_buy(bool $can, MeprProduct $product, $user): bool
    {
        if (!$can || empty($product->who_can_purchase)) {
            return $can;
        }

        $memberships = null;

        foreach ($product->who_can_purchase as $who) {
            // A callback returns true or false to decide the rule itself, or 'no_custom' to leave it to the rule.
            $custom = MeprHooks::apply_filters('mepr_who_can_purchase_custom_check', 'no_custom', $who, $product);

            if ($custom !== 'no_custom' && is_bool($custom)) {
                return $custom;
            }

            if ($who->user_type === 'disabled') {
                return false;
            }

            if ($who->user_type === 'everyone') {
                return true;
            }

            if ($who->user_type === 'guests' && !($user instanceof MeprUser)) {
                return true;
            }

            if ($who->user_type === 'members' && $user instanceof MeprUser) {
                $memberships = $memberships ?? self::memberships_of($user);

                if (self::member_matches($memberships, $who, (int) $product->ID)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Look up the memberships a member has now, has ever had, and had but no longer has.
     *
     * @param  MeprUser $user The member.
     * @return array{current: int[], all: int[], lapsed: int[]}
     */
    private static function memberships_of(MeprUser $user): array
    {
        $current = array_map('intval', $user->active_product_subscriptions());
        $all     = array_map('intval', $user->active_product_subscriptions('ids', true, false));

        return [
            'current' => $current,
            'all'     => $all,
            'lapsed'  => array_values(array_diff($all, $current)),
        ];
    }

    /**
     * Check a member against a Members rule.
     *
     * A rule asks either who currently has a membership or who had one. Its
     * membership is a membership id, or one of: any membership, no active
     * membership, this membership before, not this membership before, and no
     * membership before. A rule for who had a membership looks only at
     * memberships that have lapsed.
     *
     * @param  array{current: int[], all: int[], lapsed: int[]} $memberships The member's memberships.
     * @param  object                                           $who         The rule.
     * @param  integer                                          $product_id  The membership being bought.
     * @return boolean
     */
    private static function member_matches(array $memberships, object $who, int $product_id): bool
    {
        $rule_product = $who->product_id ?? '';
        $current      = $memberships['current'];
        $all          = $memberships['all'];
        $lapsed       = $memberships['lapsed'];

        if (($who->purchase_type ?? '') === 'had') {
            if ($rule_product === 'anything') {
                return $lapsed !== [];
            }

            return in_array((int) $rule_product, $lapsed, true);
        }

        switch ($rule_product) {
            case 'nothing':
                return $current === [];
            case 'anything':
                return $current !== [];
            case 'subscribed-before':
                return in_array($product_id, $all, true);
            case 'not-subscribed-before':
                return !in_array($product_id, $all, true);
            case 'not-subscribed-any-before':
                return $all === [];
            default:
                return in_array((int) $rule_product, $current, true);
        }
    }

    /**
     * Render the rules list in the membership's Permissions panel.
     *
     * A membership without rules shows one new rule, as the list always has
     * at least one row to start from.
     *
     * @param  MeprProduct $product The membership being edited.
     * @return void
     */
    public static function display_editor_section(MeprProduct $product): void
    {
        $rules = is_array($product->who_can_purchase) && $product->who_can_purchase !== []
            ? array_values($product->who_can_purchase)
            : [null];

        MeprView::render(
            '/admin/products/who-can-purchase',
            [
                'product'  => $product,
                'rules'    => $rules,
                'products' => MeprCptModel::all('MeprProduct'),
            ],
            [__DIR__ . '/views']
        );
    }

    /**
     * Render one rule of the rules list.
     *
     * @param  object|null   $who      The rule, or null for a new one.
     * @param  MeprProduct   $product  The membership being edited.
     * @param  MeprProduct[] $products Every membership, for the rule's membership choices.
     * @return void
     */
    public static function display_rule_row(?object $who, MeprProduct $product, array $products): void
    {
        MeprView::render(
            '/admin/products/who-can-purchase-rule',
            [
                'who'          => $who,
                'product'      => $product,
                'products'     => $products,
                'user_types'   => self::user_types(),
                'current_only' => self::CURRENT_ONLY_CHOICES,
            ],
            [__DIR__ . '/views']
        );
    }

    /**
     * The rule types a rule can have.
     *
     * @return string[] The labels, keyed by rule type.
     */
    private static function user_types(): array
    {
        return [
            'everyone' => __('Everyone', 'memberpress'),
            'guests'   => __('Guests', 'memberpress'),
            'members'  => __('Members', 'memberpress'),
            'disabled' => __('No One (Disabled)', 'memberpress'),
        ];
    }

    /**
     * Enqueue the rules list's stylesheet and the script that drives it.
     *
     * @return void
     */
    public static function enqueue_editor_assets(): void
    {
        wp_enqueue_style(
            'mepr-who-can-purchase',
            plugins_url('css/admin-who-can-purchase.css', __FILE__),
            [],
            MEPR_VERSION
        );
        wp_enqueue_script(
            'mepr-who-can-purchase',
            plugins_url('js/admin-who-can-purchase.js', __FILE__),
            ['jquery', 'jquery-ui-sortable'],
            MEPR_VERSION,
            true
        );
    }

    /**
     * Save the rules list from the membership editor.
     *
     * The rules are written only when the list was on the page, in the order
     * they were arranged.
     *
     * @param  MeprProduct $product The membership being saved.
     * @return void
     */
    public static function store_product_meta(MeprProduct $product): void
    {
        if (!isset($_POST['mepr_present']['who_can_purchase'])) {
            return;
        }

        $rules = self::posted_rules();

        update_post_meta($product->ID, MeprProduct::$who_can_purchase_str, $rules);
        $product->who_can_purchase = $rules;
    }

    /**
     * Read the rules the editor posted.
     *
     * A row with an unknown rule type is skipped, and a have/had value other
     * than had reads as have.
     *
     * @return object[]
     */
    private static function posted_rules(): array
    {
        $user_types     = self::posted_list(MeprProduct::$who_can_purchase_str . '-user_type');
        $product_ids    = self::posted_list(MeprProduct::$who_can_purchase_str . '-product_id');
        $purchase_types = self::posted_list(MeprProduct::$have_or_had_str . '-type');
        $rules          = [];

        foreach ($user_types as $i => $user_type) {
            if (!array_key_exists($user_type, self::user_types())) {
                continue;
            }

            $rules[] = (object) [
                'user_type'     => $user_type,
                'product_id'    => $product_ids[$i] ?? '',
                'purchase_type' => ($purchase_types[$i] ?? '') === 'had' ? 'had' : 'have',
            ];
        }

        return $rules;
    }

    /**
     * Read one posted list field, each value sanitized.
     *
     * @param  string $name The field's name.
     * @return string[]
     */
    private static function posted_list(string $name): array
    {
        return array_values(array_map('sanitize_text_field', (array) wp_unslash($_POST[$name] ?? [])));
    }

    /**
     * Add the membership's rule types to its usage entry.
     *
     * @param  array       $entry   The membership's usage entry.
     * @param  MeprProduct $product The membership.
     * @return array
     */
    public static function add_usage_data(array $entry, MeprProduct $product): array
    {
        $user_types = [];

        foreach ((array) $product->who_can_purchase as $who) {
            if (isset($who->user_type)) {
                $user_types[] = $who->user_type;
            }
        }

        $entry['who_can_purchase'] = implode(', ', $user_types);

        return $entry;
    }
}
