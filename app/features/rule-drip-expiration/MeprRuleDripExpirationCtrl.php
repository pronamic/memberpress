<?php

use MemberPress\GroundLevel\Support\Time;

defined('ABSPATH') || exit;

/**
 * Decides when a rule starts and stops granting access by its drip and
 * expiration settings, and owns the rule editor's Drip / Expiration box and
 * the rules list's Drip and Expiration columns.
 */
class MeprRuleDripExpirationCtrl extends MeprBaseCtrl
{
    /**
     * The order the memberships are offered in, as moments to count from.
     */
    private const MEMBERSHIP_ORDER = [
        'orderby' => 'title',
        'order'   => 'ASC',
    ];

    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        $cpt = MeprRule::$cpt;

        add_filter('mepr_rule_has_dripped', [self::class, 'has_dripped'], 10, 3);
        add_filter('mepr_rule_has_expired', [self::class, 'has_expired'], 10, 3);
        // After core's boxes, which the rule post type registers on the same action at priority 10.
        add_action("add_meta_boxes_$cpt", [self::class, 'add_meta_box'], 20);
        add_action("save_post_$cpt", [self::class, 'store_rule_meta']);
        add_filter("manage_edit-{$cpt}_columns", [self::class, 'add_columns'], 20);
        add_action("manage_{$cpt}_posts_custom_column", [self::class, 'display_column'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_editor_assets'], 20);
    }

    /**
     * Decide whether a rule has started granting access to a user.
     *
     * A rule without drip grants access from the start. Otherwise, it does once
     * the set time has passed since the user registered, since a fixed date,
     * or since the user bought one of the rule's memberships or the one named.
     * A fixed date that is missing or cannot be read never opens the rule.
     *
     * @param  boolean  $dripped Whether the rule grants access so far.
     * @param  MeprRule $rule    The rule.
     * @param  integer  $user_id The user, or 0 for a guest.
     * @return boolean
     */
    public static function has_dripped(bool $dripped, MeprRule $rule, int $user_id): bool
    {
        if (!$dripped || !$rule->drip_enabled) {
            return $dripped;
        }

        $amount = (int) $rule->drip_amount;

        if ($rule->drip_after === 'registers') {
            return self::has_time_passed(self::registered_at($user_id), $rule->drip_unit, $amount);
        }

        if ($rule->drip_after === 'fixed') {
            $fixed_ts = self::fixed_time((string) $rule->drip_after_fixed);

            if ($fixed_ts === null) {
                return false;
            }

            return (bool) MeprHooks::apply_filters(
                'mepr_rule_has_dripped_fixed',
                self::has_time_passed($fixed_ts, $rule->drip_unit, $amount, true),
                $rule
            );
        }

        foreach (self::purchase_times($rule, $rule->drip_after, $user_id) as $purchased_ts) {
            if (self::has_time_passed($purchased_ts, $rule->drip_unit, $amount)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decide whether a rule has stopped granting access to a user.
     *
     * A rule without expiration grants access for as long as the user has it.
     * Otherwise, it stops once the set time has passed since the user
     * registered or since a fixed date, or once it has passed since every
     * purchase of the rule's memberships or of the one named. A user who never
     * bought one of those memberships has no access through the rule, and a
     * fixed date that is missing or cannot be read counts as reached.
     *
     * @param  boolean  $expired Whether the rule has stopped granting access so far.
     * @param  MeprRule $rule    The rule.
     * @param  integer  $user_id The user, or 0 for a guest.
     * @return boolean
     */
    public static function has_expired(bool $expired, MeprRule $rule, int $user_id): bool
    {
        if ($expired || !$rule->expires_enabled) {
            return $expired;
        }

        $amount = (int) $rule->expires_amount;

        if ($rule->expires_after === 'registers') {
            return self::has_time_passed(self::registered_at($user_id), $rule->expires_unit, $amount);
        }

        if ($rule->expires_after === 'fixed') {
            $fixed_ts = self::fixed_time((string) $rule->expires_after_fixed);

            return $fixed_ts === null || self::has_time_passed($fixed_ts, $rule->expires_unit, $amount, true);
        }

        foreach (self::purchase_times($rule, $rule->expires_after, $user_id) as $purchased_ts) {
            if (!self::has_time_passed($purchased_ts, $rule->expires_unit, $amount)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read a fixed date.
     *
     * @param  string $date The stored date.
     * @return integer|null The timestamp, or null when the date is missing or cannot be read.
     */
    private static function fixed_time(string $date): ?int
    {
        $ts = $date === '' ? false : strtotime($date);

        return $ts === false ? null : $ts;
    }

    /**
     * Look up when a user registered.
     *
     * @param  integer $user_id The user.
     * @return integer
     */
    private static function registered_at(int $user_id): int
    {
        return (int) MeprUtils::db_date_to_ts(MeprUser::get_user_registration_date($user_id));
    }

    /**
     * Look up when a user bought the memberships a drip or expiration counts from.
     *
     * The setting names a membership, or every membership the rule grants
     * access by. Memberships that no longer exist and memberships the user
     * never bought are left out, as is everything for a guest.
     *
     * @param  MeprRule $rule    The rule.
     * @param  string   $after   The setting: a membership id, or rule-products.
     * @param  integer  $user_id The user, or 0 for a guest.
     * @return integer[]
     */
    private static function purchase_times(MeprRule $rule, string $after, int $user_id): array
    {
        if ($user_id <= 0) {
            return [];
        }

        $times = [];

        foreach (self::counted_memberships($rule, $after) as $product_id) {
            $product = new MeprProduct($product_id);

            if ((int) $product->ID <= 0) {
                continue;
            }

            $purchased_ts = MeprUtils::db_date_to_ts(MeprUser::get_user_product_signup_date($user_id, $product->ID));

            if ($purchased_ts) {
                $times[] = $purchased_ts;
            }
        }

        return $times;
    }

    /**
     * The memberships a drip or expiration counts from: the one named, or
     * every membership the rule grants access by.
     *
     * @param  MeprRule $rule  The rule.
     * @param  string   $after The setting: a membership id, or rule-products.
     * @return array<int|string> The membership ids.
     */
    private static function counted_memberships(MeprRule $rule, string $after): array
    {
        if ($after !== 'rule-products') {
            return [$after];
        }

        // Read into a local first: isset() and ?? on the magic property itself always answer that it is unset.
        $access = $rule->mepr_access;

        return $access['membership'] ?? [];
    }

    /**
     * Check whether a length of time has passed since a moment.
     *
     * A moment other than a fixed date counts from the start of its day in the
     * site's timezone, so access does not change at odd hours.
     *
     * @param  integer $ts       The moment.
     * @param  string  $unit     Days, weeks, months or years.
     * @param  integer $amount   How many of the unit.
     * @param  boolean $is_fixed Whether the moment is a fixed date.
     * @return boolean
     */
    private static function has_time_passed(int $ts, string $unit, int $amount, bool $is_fixed = false): bool
    {
        if (!$is_fixed) {
            $ts = (int) get_gmt_from_date(get_date_from_gmt(gmdate('Y-m-d H:i:s', $ts), 'Y-m-d 00:00:01'), 'U');
        }

        $elapsed = Time::now() - $ts;

        switch ($unit) {
            case 'days':
                return $elapsed > MeprUtils::days($amount);
            case 'weeks':
                return $elapsed > MeprUtils::weeks($amount);
            case 'months':
                return $elapsed > MeprUtils::months($amount, $ts);
            case 'years':
                return $elapsed > MeprUtils::years($amount, $ts);
            default:
                return false;
        }
    }

    /**
     * Add the Drip / Expiration box to the rule editor, after Content & Access.
     *
     * @return void
     */
    public static function add_meta_box(): void
    {
        add_meta_box(
            'memberpress-rule-drip',
            __('Drip / Expiration', 'memberpress'),
            [self::class, 'display_meta_box'],
            MeprRule::$cpt,
            'normal',
            'high'
        );
    }

    /**
     * Render the Drip / Expiration box.
     *
     * @param  WP_Post $post The rule being edited.
     * @return void
     */
    public static function display_meta_box(WP_Post $post): void
    {
        $rule = new MeprRule($post->ID);

        MeprView::render(
            '/admin/rules/drip-expiration',
            [
                'sections'      => [
                    MeprRuleDripExpirationSection::drip($rule),
                    MeprRuleDripExpirationSection::expiration($rule),
                ],
                'units'         => self::time_units(),
                'after_choices' => self::after_choices(),
            ],
            [__DIR__ . '/views']
        );
    }

    /**
     * The units a drip or expiration is counted in.
     *
     * @return string[] The labels, keyed by unit.
     */
    private static function time_units(): array
    {
        return [
            'days'   => __('day(s)', 'memberpress'),
            'weeks'  => __('week(s)', 'memberpress'),
            'months' => __('month(s)', 'memberpress'),
            'years'  => __('year(s)', 'memberpress'),
        ];
    }

    /**
     * The moments a drip or expiration can count from, besides buying a
     * named membership.
     *
     * @return string[] The labels, keyed by setting.
     */
    private static function after_types(): array
    {
        return [
            'registers'     => __('member registers', 'memberpress'),
            'fixed'         => __('fixed date', 'memberpress'),
            'rule-products' => __('member purchases any membership for this rule', 'memberpress'),
        ];
    }

    /**
     * Every moment a drip or expiration can count from, with buying each
     * membership, in title order.
     *
     * @return string[] The labels, keyed by setting.
     */
    private static function after_choices(): array
    {
        $choices = self::after_types();

        foreach (MeprCptModel::all('MeprProduct', false, self::MEMBERSHIP_ORDER) as $product) {
            $choices[$product->ID] = self::purchase_label($product->post_title);
        }

        return $choices;
    }

    /**
     * Save the box's settings from the rule editor.
     *
     * The settings are written only when the editor's form posted the box.
     *
     * @param  integer $post_id The rule being saved.
     * @return void
     */
    public static function store_rule_meta(int $post_id): void
    {
        if (!isset($_POST['mepr_present']['rule_drip_expiration']) || !MeprRulesCtrl::is_editor_save($post_id)) {
            return;
        }

        update_post_meta($post_id, MeprRule::$drip_enabled_str, isset($_POST[MeprRule::$drip_enabled_str]));
        update_post_meta($post_id, MeprRule::$expires_enabled_str, isset($_POST[MeprRule::$expires_enabled_str]));

        foreach (self::text_fields() as $field) {
            update_post_meta($post_id, $field, wp_slash(sanitize_text_field(wp_unslash($_POST[$field] ?? ''))));
        }
    }

    /**
     * The box's fields saved as text.
     *
     * @return string[] The meta keys, which are also the posted field names.
     */
    private static function text_fields(): array
    {
        return [
            MeprRule::$drip_amount_str,
            MeprRule::$drip_unit_str,
            MeprRule::$drip_after_str,
            MeprRule::$drip_after_fixed_str,
            MeprRule::$expires_amount_str,
            MeprRule::$expires_unit_str,
            MeprRule::$expires_after_str,
            MeprRule::$expires_after_fixed_str,
        ];
    }

    /**
     * Add the Drip and Expiration columns to the rules list, after Access.
     *
     * @param  array $columns The list's columns.
     * @return array
     */
    public static function add_columns(array $columns): array
    {
        $added = [
            'rule-drip'       => __('Drip time', 'memberpress'),
            'rule-expiration' => __('Expiration time', 'memberpress'),
        ];
        $at    = array_search('rule-products', array_keys($columns), true);

        if ($at === false) {
            return $columns + $added;
        }

        return array_slice($columns, 0, $at + 1, true) + $added + array_slice($columns, $at + 1, null, true);
    }

    /**
     * Render a rule's Drip or Expiration column.
     *
     * @param  string  $column  The column.
     * @param  integer $rule_id The rule.
     * @return void
     */
    public static function display_column(string $column, int $rule_id): void
    {
        if ($column !== 'rule-drip' && $column !== 'rule-expiration') {
            return;
        }

        $rule    = new MeprRule($rule_id);
        $section = $column === 'rule-drip'
            ? MeprRuleDripExpirationSection::drip($rule)
            : MeprRuleDripExpirationSection::expiration($rule);

        if (!$section->enabled) {
            echo '--';

            return;
        }

        echo esc_html(
            sprintf(
                // Translators: %1$s: time period, %2$s: time unit, %3$s: trigger.
                __('%1$s %2$s after %3$s', 'memberpress'),
                $section->amount,
                self::time_units()[$section->unit] ?? $section->unit,
                self::describe_after($section->after, $section->fixed)
            )
        );
    }

    /**
     * Describe the moment a drip or expiration counts from.
     *
     * @param  string $after The setting: registers, fixed, rule-products or a membership id.
     * @param  string $fixed The fixed date, for a fixed setting.
     * @return string
     */
    private static function describe_after(string $after, string $fixed): string
    {
        if ($after === 'fixed') {
            return MeprAppHelper::format_date($fixed);
        }

        $types = self::after_types();

        if (isset($types[$after])) {
            return $types[$after];
        }

        $product = new MeprProduct($after);

        return self::purchase_label(
            (int) $product->ID > 0 ? (string) $product->post_title : __('a deleted membership', 'memberpress')
        );
    }

    /**
     * Describe buying a named membership.
     *
     * @param  string $title The membership's title.
     * @return string
     */
    private static function purchase_label(string $title): string
    {
        // Translators: %s: membership title.
        return sprintf(__('member purchases %s', 'memberpress'), $title);
    }

    /**
     * Enqueue the box's stylesheet and the script that drives it on the rule editor.
     *
     * @return void
     */
    public static function enqueue_editor_assets(): void
    {
        $screen = get_current_screen();

        if (!$screen instanceof WP_Screen || $screen->post_type !== MeprRule::$cpt || $screen->base !== 'post') {
            return;
        }

        wp_register_style(
            'mepr-jquery-ui-smoothness',
            MEPR_CSS_URL . '/vendor/jquery-ui/smoothness.min.css',
            [],
            '1.13.3'
        );
        wp_register_style(
            'jquery-ui-timepicker-addon',
            MEPR_CSS_URL . '/vendor/jquery-ui-timepicker-addon.css',
            ['mepr-jquery-ui-smoothness'],
            MEPR_VERSION
        );
        wp_register_script(
            'mepr-timepicker-js',
            MEPR_JS_URL . '/vendor/jquery-ui-timepicker-addon.js',
            ['jquery-ui-datepicker'],
            MEPR_VERSION,
            true
        );
        wp_register_script(
            'mepr-date-picker-js',
            MEPR_JS_URL . '/date_picker.js',
            ['mepr-timepicker-js'],
            MEPR_VERSION,
            true
        );
        wp_enqueue_style(
            'mepr-rule-drip-expiration',
            plugins_url('css/admin-rule-drip-expiration.css', __FILE__),
            ['jquery-ui-timepicker-addon'],
            MEPR_VERSION
        );
        wp_enqueue_script(
            'mepr-rule-drip-expiration',
            plugins_url('js/admin-rule-drip-expiration.js', __FILE__),
            ['jquery', 'mepr-date-picker-js'],
            MEPR_VERSION,
            true
        );
    }
}
