<?php

defined('ABSPATH') || exit;

/**
 * Offers the Custom URI rule type and matches its rules against URLs. Owns
 * the type's field in the rule editor, its save, its rules list column and
 * the editor script. Owns the "Disable Rewrite Rules" setting and the
 * .htaccess block that sends protected files to the file guard.
 */
class MeprCustomUriCtrl extends MeprBaseCtrl
{
    /**
     * The rule type.
     */
    private const TYPE = 'custom';

    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        $cpt = MeprRule::$cpt;

        add_filter('mepr_rule_types', [self::class, 'add_type']);
        add_filter('mepr_extend_rules', [self::class, 'add_matching_rule'], 10, 3);
        add_action('mepr_rule_content_field_' . self::TYPE, [self::class, 'display_content_field'], 10, 3);
        add_action("save_post_$cpt", [self::class, 'store_rule_meta']);
        add_action("manage_{$cpt}_posts_custom_column", [self::class, 'display_column'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_editor_script'], 20);
        add_filter('mod_rewrite_rules', [self::class, 'add_rewrite_rules']);
        add_action('mepr_answer_routed_file_request', [MeprFileGuard::class, 'handle_request'], 10, 3);
        add_action('mepr_display_general_options', [self::class, 'display_options']);
        add_action('mepr_process_options', [self::class, 'store_options']);
        add_filter('mepr_usage_snapshot', [self::class, 'add_usage_data']);
    }

    /**
     * Offer the rule type.
     *
     * @param  array $types The rule types' labels, keyed by type.
     * @return array
     */
    public static function add_type(array $types): array
    {
        $types[self::TYPE] = __('Custom URI', 'memberpress');

        return $types;
    }

    /**
     * Add a Custom URI rule to the rules for a URI it matches.
     *
     * A rule matches a URI that starts with its URI, in any letter case, or
     * that its regular expression matches. An empty URI stands for the
     * current request. Posts are never matched.
     *
     * @param  MeprRule[] $rules   The rules that apply so far.
     * @param  MeprRule   $rule    The rule being checked.
     * @param  mixed      $context The URI, or the post or other context being checked.
     * @return MeprRule[]
     */
    public static function add_matching_rule(array $rules, MeprRule $rule, $context): array
    {
        if ($rule->mepr_type !== self::TYPE || !is_string($context)) {
            return $rules;
        }

        $uri = $context === '' ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')) : $context;
        $uri = html_entity_decode($uri); // Needed to decode &#038; and other html entities.

        if (
            ($rule->is_mepr_content_regexp && preg_match('~' . $rule->mepr_content . '~i', $uri)) ||
            (!$rule->is_mepr_content_regexp && stripos($uri, $rule->mepr_content) === 0)
        ) {
            $rules[] = $rule;
        }

        return $rules;
    }

    /**
     * Render the rule's URI and regular expression setting in the rule editor.
     *
     * @param  string $field_name The content field's name.
     * @param  string $content    The stored URI.
     * @param  array  $options    The field's options, holding the stored regular expression setting.
     * @return void
     */
    public static function display_content_field(string $field_name, string $content, array $options): void
    {
        $regexp_field = MeprRule::$is_mepr_content_regexp_str;

        MeprView::render(
            '/admin/rules/content-field',
            [
                'field_name'   => $field_name,
                'uri'          => MeprAppCtrl::get_param($field_name, $content),
                'regexp_field' => $regexp_field,
                // A posted form shows what it posted; otherwise the stored setting.
                'is_regexp'    => MeprAppCtrl::get_param($regexp_field, null) !== null
                    || !empty($options[$regexp_field]),
            ],
            [__DIR__ . '/views']
        );
    }

    /**
     * Save the rule's regular expression setting from the rule editor.
     *
     * The setting is written only when the editor's form posted the field.
     *
     * @param  integer $post_id The rule being saved.
     * @return void
     */
    public static function store_rule_meta(int $post_id): void
    {
        if (!isset($_POST['mepr_present']['custom_uri']) || !MeprRulesCtrl::is_editor_save($post_id)) {
            return;
        }

        $field = MeprRule::$is_mepr_content_regexp_str;

        update_post_meta($post_id, $field, isset($_POST[$field]));
    }

    /**
     * Render a Custom URI rule's URI in the rules list's Content column.
     *
     * @param  string  $column  The column.
     * @param  integer $rule_id The rule.
     * @return void
     */
    public static function display_column(string $column, int $rule_id): void
    {
        if ($column !== 'rule-content') {
            return;
        }

        $rule = new MeprRule($rule_id);

        if ($rule->mepr_type === self::TYPE) {
            echo esc_html($rule->mepr_content);
        }
    }

    /**
     * Enqueue the script that hides Unauthorized Access for a Custom URI rule
     * on the rule editor.
     *
     * @return void
     */
    public static function enqueue_editor_script(): void
    {
        $screen = get_current_screen();

        if (!$screen instanceof WP_Screen || $screen->post_type !== MeprRule::$cpt || $screen->base !== 'post') {
            return;
        }

        wp_enqueue_script(
            'mepr-custom-uri-rule',
            plugins_url('js/admin-custom-uri-rule.js', __FILE__),
            ['jquery'],
            MEPR_VERSION,
            true
        );
    }

    /**
     * Add the file guard's block to the rules WordPress writes to .htaccess,
     * unless "Disable Rewrite Rules" is on. The block follows WordPress's
     * rules, which only handle URLs that aren't real files.
     *
     * @param  string $rules The rules.
     * @return string
     */
    public static function add_rewrite_rules(string $rules): string
    {
        if (MeprOptions::fetch()->disable_mod_rewrite) {
            return $rules;
        }

        return $rules . MeprFileGuard::rewrite_rules($rules);
    }

    /**
     * Render the Rewrite Rules section of the General settings tab.
     *
     * @return void
     */
    public static function display_options(): void
    {
        MeprView::render(
            '/admin/options/rewrite-rules',
            ['mepr_options' => MeprOptions::fetch()],
            [__DIR__ . '/views']
        );
    }

    /**
     * Save the section's setting from the options form submission.
     *
     * The setting is written only when the section was on the page, so a
     * save from a form without it leaves it as it is. The options object is
     * stored by the form handler after this runs, and its rewrite flush then
     * writes or removes the block.
     *
     * @param  array $params The posted options form parameters.
     * @return void
     */
    public static function store_options(array $params): void
    {
        if (!isset($params['mepr_present']['custom_uri'])) {
            return;
        }

        $mepr_options = MeprOptions::fetch();

        $mepr_options->disable_mod_rewrite = isset($params[$mepr_options->disable_mod_rewrite_str]);
    }

    /**
     * Add the section's setting to the usage snapshot's options.
     *
     * @param  array $snapshot The usage snapshot.
     * @return array
     */
    public static function add_usage_data(array $snapshot): array
    {
        // The snapshot's options block is a list holding one array of settings.
        $snapshot['options'][0]['disable_mod_rewrite'] = MeprOptions::fetch()->disable_mod_rewrite;

        return $snapshot;
    }
}
