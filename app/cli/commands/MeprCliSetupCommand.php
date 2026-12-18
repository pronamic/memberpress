<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Bootstraps the core MemberPress settings from the command line.
 *
 * The command writes only what a flag asks for, as a MemberPress administrator, and is idempotent: a page is
 * created only when it is missing. It runs as the `--user` when given, otherwise as the lowest-ID administrator.
 * `--dry-run` reports the changes without saving them. Run `wp memberpress doctor` afterwards to see what still
 * needs attention.
 */
class MeprCliSetupCommand extends MeprCliCommand
{
    /**
     * Configures the core settings and makes sure the required pages exist.
     *
     * ## OPTIONS
     *
     * [--biz-name=<name>]
     * : The business name, shown on invoices and emails.
     *
     * [--currency=<code>]
     * : The three letter currency code, for example USD, EUR or GBP.
     *
     * [--currency-symbol=<symbol>]
     * : The currency symbol, for example $, € or £.
     *
     * [--ensure-pages]
     * : Create the login, account and thank you pages that are missing and wire them into the settings.
     *
     * [--mark-complete]
     * : Mark the initial setup as complete. Needs the login and thank you pages, which --ensure-pages creates.
     *
     * [--dry-run]
     * : Report what would change without saving anything or creating pages.
     *
     * [--format=<format>]
     * : Output format of the actions report.
     * ---
     * default: table
     * options:
     *   - table
     *   - csv
     *   - json
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     # Set the business identity and the currency
     *     $ wp memberpress setup --biz-name="Acme Co" --currency=USD --currency-symbol='$'
     *
     *     # Make sure every required page exists
     *     $ wp memberpress setup --ensure-pages
     *
     *     # Bootstrap in one call
     *     $ wp memberpress setup --biz-name="Acme Co" --currency=USD --ensure-pages
     *
     *     # See what would change without saving
     *     $ wp memberpress setup --ensure-pages --dry-run
     *
     * @param array<int, string>   $args       The positional arguments, unused.
     * @param array<string, mixed> $assoc_args The associative arguments.
     *
     * @return void
     */
    public function __invoke($args, $assoc_args)
    {
        foreach (['dry-run', 'ensure-pages', 'mark-complete'] as $flag) {
            if (array_key_exists($flag, $assoc_args) && null === $this->parse_boolean($assoc_args[$flag])) {
                $this->error(sprintf(
                    // Translators: %s: the flag name.
                    __('Invalid --%s value. Use true or false.', 'memberpress'),
                    $flag
                ));
                return;
            }
        }

        $biz_name        = $this->flag($assoc_args, 'biz-name', null);
        $currency        = $this->flag($assoc_args, 'currency', null);
        $currency_symbol = $this->flag($assoc_args, 'currency-symbol', null);
        $ensure_pages    = $this->bool_flag($assoc_args, 'ensure-pages');
        $mark_complete   = $this->bool_flag($assoc_args, 'mark-complete');
        $dry_run         = $this->bool_flag($assoc_args, 'dry-run');

        if (array_key_exists('biz-name', $assoc_args) && (!is_string($biz_name) || '' === trim($biz_name))) {
            $this->error(__('Invalid --biz-name value. Use a non-empty business name.', 'memberpress'));
            return;
        }

        if (array_key_exists('currency-symbol', $assoc_args) && !is_string($currency_symbol)) {
            $this->error(__('Invalid --currency-symbol value. Use a string, or an empty string for the default symbol.', 'memberpress')); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string.
            return;
        }

        $has_setting = null !== $biz_name || null !== $currency || null !== $currency_symbol;

        if (!$has_setting && !$ensure_pages && !$mark_complete) {
            $this->error(
                __(
                    'Nothing to do. Pass --biz-name, --currency, --currency-symbol, --ensure-pages or --mark-complete.',
                    'memberpress'
                )
            );
            return;
        }

        wp_set_current_user($this->acting_user()['user_id']);

        if (!MeprUtils::is_mepr_admin()) {
            $this->error(
                __('Setup needs a MemberPress administrator. Pass --user=<administrator>.', 'memberpress')
            );
            return;
        }

        if (MeprOptions::is_read_failed()) {
            $this->error(__('The stored settings could not be read, so nothing was changed.', 'memberpress'));
            return;
        }

        $codes = MeprOptionsHelper::currency_codes();

        if (null !== $currency && !in_array(strtoupper((string) $currency), $codes, true)) {
            $this->error(
                // Translators: %s: the rejected currency code.
                sprintf(__('"%s" is not a supported currency code.', 'memberpress'), $currency)
            );
            return;
        }

        $options = MeprOptions::fetch();
        $actions = [];

        $settings = [
            'biz_name'        => ['business_name', $biz_name],
            'currency_code'   => ['currency', null === $currency ? null : strtoupper((string) $currency)],
            'currency_symbol' => ['currency_symbol', $currency_symbol],
        ];

        foreach ($settings as $attr => $setting) {
            if (null === $setting[1]) {
                continue;
            }

            if (!$dry_run) {
                $options->set_attr($attr, $setting[1]);
            }

            // Translators: %s: the value that was set.
            $actions[] = $this->action($setting[0], sprintf(__('Set to "%s".', 'memberpress'), $setting[1]));
        }

        if ($ensure_pages) {
            $page_actions = $this->ensure_required_pages($options, $dry_run);

            if (false === $page_actions) {
                return;
            }

            $actions = array_merge($actions, $page_actions);
        }

        if ($mark_complete) {
            $pages_missing = !(int) $options->login_page_id || !(int) $options->thankyou_page_id;

            if ($pages_missing && !($dry_run && $ensure_pages)) {
                $this->error(
                    __(
                        'Setup cannot be marked complete until the login and thank you pages are set. Pass --ensure-pages.', // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string.
                        'memberpress'
                    )
                );
                return;
            }

            if (!$dry_run) {
                $options->setup_complete = 1;
            }

            $actions[] = $this->action('setup_complete', __('Marked complete.', 'memberpress'));
        }

        if (!$dry_run) {
            $options->store(false);

            if (!$this->is_stored($options)) {
                $this->error(__('The settings could not be saved.', 'memberpress'));
                return;
            }
        }

        $this->render_items($actions, $assoc_args, ['action', 'result']);

        if ('table' !== $this->flag($assoc_args, 'format', 'table')) {
            return;
        }

        $this->success(
            $dry_run
                ? __('Dry run: nothing was saved.', 'memberpress')
                : __('Setup applied. Run `wp memberpress doctor` to verify.', 'memberpress')
        );
    }

    /**
     * Whether the stored options hold the values setup can change.
     *
     * @param MeprOptions $options The options that were stored.
     *
     * @return boolean
     */
    private function is_stored(MeprOptions $options): bool
    {
        $keys     = [
            'currency_code',
            'currency_symbol',
            'login_page_id',
            'account_page_id',
            'thankyou_page_id',
            'setup_complete',
        ];
        $expected = array_intersect_key((array) $options, array_flip($keys));
        $stored   = get_option(MEPR_OPTIONS_SLUG);

        // The stored values are encoded the way store() encodes them.
        MeprUtils::encode_emoji_recursive($expected);

        if (!is_array($stored)) {
            return false;
        }

        // The business name is a dynamic attribute stored in its own option.
        $biz_slug = $options->attr_slug('biz_name');

        if (stripslashes((string) get_option($biz_slug)) !== (string) $options->attr('biz_name')) {
            return false;
        }

        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $stored) || (string) $stored[$key] !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Makes sure the login, account and thank you pages exist and are wired into the options.
     *
     * A dry run reports the pages that would be created and creates none.
     *
     * @param MeprOptions $options The options, changed in place.
     * @param boolean     $dry_run Whether to leave the pages and the options untouched.
     *
     * @return array<int, array<string, string>>|false The action rows, or false on failure.
     */
    private function ensure_required_pages($options, $dry_run)
    {
        $required = [
            'login_page_id'    => [
                'title'   => __('Login', 'memberpress'),
                'content' => '',
            ],
            'account_page_id'  => [
                'title'   => __('Account', 'memberpress'),
                'content' => '',
            ],
            'thankyou_page_id' => [
                'title'   => __('Thank You', 'memberpress'),
                'content' => esc_html__('Your subscription has been set up successfully.', 'memberpress'),
            ],
        ];

        $actions = [];

        foreach ($required as $attr => $spec) {
            $page_id = (int) $options->$attr;
            $post    = $page_id > 0 ? get_post($page_id) : null;

            if ($post && 'page' === $post->post_type && 'trash' !== $post->post_status) {
                // Translators: %d: page ID.
                $actions[] = $this->action($attr, sprintf(__('Already exists (#%d).', 'memberpress'), $page_id));
                continue;
            }

            if ($dry_run) {
                // Translators: %s: page title.
                $result    = sprintf(__('Would create the "%s" page.', 'memberpress'), $spec['title']);
                $actions[] = $this->action($attr, $result);
                continue;
            }

            $new_id = MeprAppHelper::auto_add_page($spec['title'], $spec['content']);

            if (is_wp_error($new_id) || (int) $new_id <= 0) {
                $options->store(false);
                $this->error(
                    sprintf(
                        // Translators: %s: page title.
                        __('Unable to create the "%s" page.', 'memberpress'),
                        $spec['title']
                    )
                );
                return false;
            }

            $options->$attr = (int) $new_id;
            // Translators: 1: page ID, 2: page title.
            $result    = __('Created page #%1$d "%2$s".', 'memberpress');
            $actions[] = $this->action($attr, sprintf($result, (int) $new_id, $spec['title']));
        }

        return $actions;
    }

    /**
     * Builds one row of the actions report.
     *
     * @param string $action The action key.
     * @param string $result The human readable result.
     *
     * @return array<string, string>
     */
    private function action($action, $result)
    {
        return [
            'action' => $action,
            'result' => $result,
        ];
    }
}
