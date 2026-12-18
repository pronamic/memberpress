<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Reports the health and configuration of the MemberPress install.
 *
 * The command is read-only. Each check is reported as ok, warning or error, so an agent can learn the
 * state of a site before it acts.
 */
class MeprCliDoctorCommand extends MeprCliCommand
{
    /**
     * The check statuses.
     */
    public const STATUS_OK      = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_ERROR   = 'error';

    /**
     * The accumulated check rows.
     *
     * @var array<int, array<string, string>>
     */
    private $checks = [];

    /**
     * Runs every check and reports the result.
     *
     * Exits with a non-zero status when any check is an error.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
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
     *     # Human readable health report
     *     $ wp memberpress doctor
     *
     *     # Machine readable report for agents and CI
     *     $ wp memberpress doctor --format=json
     *
     * @param array<int, string>   $args       The positional arguments, unused.
     * @param array<string, mixed> $assoc_args The associative arguments.
     *
     * @return void
     */
    public function __invoke($args, $assoc_args)
    {
        $options      = MeprOptions::fetch();
        $this->checks = [];

        $this->check_setup($options);
        $this->check_business($options);
        $this->check_pages($options);
        $this->check_gateways($options);
        $this->check_memberships();
        $this->check_coupons();
        $this->check_namespaces();

        if ('json' === $this->flag($assoc_args, 'format', 'table')) {
            $this->line((string) wp_json_encode(['checks' => $this->checks]));
        } else {
            $this->render_items($this->checks, $assoc_args, ['name', 'status', 'message']);
        }

        $errors   = $this->count_status(self::STATUS_ERROR);
        $warnings = $this->count_status(self::STATUS_WARNING);

        if ('table' === $this->flag($assoc_args, 'format', 'table')) {
            $this->log('');
            $this->log(
                sprintf(
                    // Translators: 1: error count, 2: warning count.
                    __('%1$d error(s), %2$d warning(s).', 'memberpress'),
                    $errors,
                    $warnings
                )
            );
        }

        if ($errors > 0) {
            $this->halt(1);
        }
    }

    /**
     * Counts the checks with a status.
     *
     * @param string $status The status.
     *
     * @return integer
     */
    private function count_status($status)
    {
        return count(
            array_filter(
                $this->checks,
                static function ($check) use ($status) {
                    return $check['status'] === $status;
                }
            )
        );
    }

    /**
     * Records one check result.
     *
     * @param string $check  The check name.
     * @param string $status One of the STATUS constants.
     * @param string $detail The human readable detail.
     *
     * @return void
     */
    private function add($check, $status, $detail)
    {
        $this->checks[] = [
            'name'    => $check,
            'status'  => $status,
            'message' => $detail,
        ];
    }

    /**
     * Checks that the initial setup completed.
     *
     * @param MeprOptions $options The options.
     *
     * @return void
     */
    private function check_setup($options)
    {
        if (!empty($options->setup_complete)) {
            $this->add('setup', self::STATUS_OK, __('Initial setup is complete.', 'memberpress'));
            return;
        }

        $this->add(
            'setup',
            self::STATUS_WARNING,
            __('Setup has not completed. Run `wp memberpress setup`.', 'memberpress')
        );
    }

    /**
     * Checks the business name and the currency.
     *
     * @param MeprOptions $options The options.
     *
     * @return void
     */
    private function check_business($options)
    {
        $name = (string) $options->attr('biz_name');

        if ('' !== $name) {
            $this->add('business_name', self::STATUS_OK, $name);
        } else {
            $this->add(
                'business_name',
                self::STATUS_WARNING,
                __('No business name is set. It is used on invoices and emails.', 'memberpress')
            );
        }

        $currency = sprintf('%s (%s)', $options->currency_code, $options->currency_symbol);

        $this->add('currency', self::STATUS_OK, $currency);
    }

    /**
     * Checks that the required pages exist and are published.
     *
     * @param MeprOptions $options The options.
     *
     * @return void
     */
    private function check_pages($options)
    {
        $pages = [
            'login_page'    => $options->login_page_id,
            'account_page'  => $options->account_page_id,
            'thankyou_page' => $options->thankyou_page_id,
        ];

        foreach ($pages as $label => $page_id) {
            $page_id = (int) $page_id;
            $post    = $page_id > 0 ? get_post($page_id) : null;

            if ($page_id <= 0) {
                $this->add($label, self::STATUS_ERROR, __('Not configured.', 'memberpress'));
            } elseif (!$post || 'page' !== $post->post_type) {
                // Translators: %d: page ID.
                $detail = __('Page ID %d does not exist.', 'memberpress');

                $this->add($label, self::STATUS_ERROR, sprintf($detail, $page_id));
            } elseif ('publish' !== $post->post_status) {
                // Translators: 1: page ID, 2: post status.
                $detail = __('Page %1$d is not published (%2$s).', 'memberpress');

                $this->add($label, self::STATUS_WARNING, sprintf($detail, $page_id, $post->post_status));
            } else {
                $this->add($label, self::STATUS_OK, sprintf('#%d %s', $page_id, get_the_title($page_id)));
            }
        }
    }

    /**
     * Checks the configured payment gateways and their modes.
     *
     * @param MeprOptions $options The options.
     *
     * @return void
     */
    private function check_gateways($options)
    {
        $methods = (array) $options->payment_methods(false);

        if (empty($methods)) {
            $this->add(
                'gateways',
                self::STATUS_WARNING,
                __('No payment gateway is configured. Paid memberships cannot be sold.', 'memberpress')
            );
            return;
        }

        $names = [];
        $live  = false;

        foreach ($methods as $method) {
            $is_test = method_exists($method, 'is_test_mode') ? (bool) $method->is_test_mode() : false;
            $names[] = sprintf('%s (%s)', $method->name, $is_test ? 'test' : 'live');
            $live    = $live || !$is_test;
        }

        $this->add('gateways', self::STATUS_OK, implode(', ', $names));

        if (!$live) {
            $this->add('gateway_mode', self::STATUS_WARNING, __('Every gateway is in test mode.', 'memberpress'));
        }
    }

    /**
     * Checks that published memberships exist.
     *
     * @return void
     */
    private function check_memberships()
    {
        $count = count(MeprProduct::all('MeprProduct', true, ['post_status' => 'publish']));

        if (0 === $count) {
            $this->add('memberships', self::STATUS_WARNING, __('No published memberships exist yet.', 'memberpress'));
            return;
        }

        // Translators: %d: membership count.
        $this->add('memberships', self::STATUS_OK, sprintf(__('%d published membership(s).', 'memberpress'), $count));
    }

    /**
     * Checks for published coupons that can never apply.
     *
     * A coupon with no valid memberships never applies. The check is skipped when the build ships no
     * coupons.
     *
     * @return void
     */
    private function check_coupons()
    {
        // Strip-safe: mepr:coupon-surface.
        if (!MeprFeatures::active('coupons')) {
            return;
        }

        $coupons = MeprCoupon::all('MeprCoupon', true, ['post_status' => 'publish']);
        $broken  = [];

        foreach ($coupons as $coupon) {
            if (empty($coupon->valid_products) || !is_array($coupon->valid_products)) {
                $broken[] = $coupon->post_title;
            }
        }

        if (empty($coupons)) {
            $this->add('coupons', self::STATUS_OK, __('No published coupons.', 'memberpress'));
        } elseif (!empty($broken)) {
            $this->add(
                'coupons',
                self::STATUS_ERROR,
                sprintf(
                    // Translators: %s: comma separated coupon codes.
                    __('Published coupon(s) with no valid memberships, which never apply: %s', 'memberpress'),
                    implode(', ', $broken)
                )
            );
        } else {
            // Translators: %d: coupon count.
            $detail = __('%d published coupon(s).', 'memberpress');

            $this->add('coupons', self::STATUS_OK, sprintf($detail, count($coupons)));
        }
    }

    /**
     * Lists the resources that have commands on the cli surface, named as on the command line.
     *
     * @return void
     */
    private function check_namespaces()
    {
        $namespaces = [];

        foreach (MeprApiRegistry::all(['surface' => 'cli']) as $definition) {
            $namespaces[MeprCliGenerator::resource_slug($definition)] = true;
        }

        $this->add('cli_namespaces', self::STATUS_OK, implode(', ', array_keys($namespaces)));
    }
}
