<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprReportsCtrl extends MeprBaseCtrl
{
    /**
     * Load hooks for the reports functionality.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_action('admin_enqueue_scripts', 'MeprReportsCtrl::enqueue_scripts');
        add_action('wp_ajax_mepr_export_report', 'MeprReportsCtrl::csv');
        add_action('wp_ajax_mepr_pie_report', 'MeprReportsCtrl::load_pie');
        add_action('wp_ajax_mepr_month_report', 'MeprReportsCtrl::load_monthly');
        add_action('wp_ajax_mepr_year_report', 'MeprReportsCtrl::load_yearly');
        add_action('wp_ajax_mepr_widget_report', 'MeprReportsCtrl::load_widget');
        add_action('wp_ajax_mepr_overall_info_blocks', 'MeprReportsCtrl::load_overall_info');
        add_action('wp_ajax_mepr_month_info_blocks', 'MeprReportsCtrl::load_month_info_blocks');
        add_action('wp_ajax_mepr_month_info_table', 'MeprReportsCtrl::load_month_info_table');
        add_action('wp_ajax_mepr_year_info_blocks', 'MeprReportsCtrl::load_year_info_blocks');
        add_action('wp_ajax_mepr_year_info_table', 'MeprReportsCtrl::load_year_info_table');
        add_action('wp_ajax_mepr_all_time_info_blocks', 'MeprReportsCtrl::load_all_time_info_blocks');
    }

    /**
     * Verify the nonce and the capabilities of the user for a reports AJAX request.
     *
     * Reports expose revenue and customer data, so every AJAX endpoint here must
     * be limited to admins. A nonce alone is not an authorization check: any
     * logged-in user can generate a valid one for their own session.
     *
     * @param string $action The nonce action.
     * @param string $param  The request parameter holding the nonce.
     *
     * @return void
     */
    private static function verify_ajax_request($action = 'mepr_reports', $param = 'report_nonce')
    {
        check_ajax_referer($action, $param);

        if (!MeprUtils::is_mepr_admin()) {
            MeprUtils::exit_with_status(403, __('Forbidden', 'memberpress'));
        }
    }

    /**
     * Main function to render the reports page.
     *
     * @return void
     */
    public static function main()
    {
        $mepr_options = MeprOptions::fetch();

        if (
            (isset($_GET['month']) || isset($_GET['year']) || isset($_GET['product'])) &&
            !check_admin_referer('mepr_customize_report', 'mepr_reports_nonce')
        ) {
            MeprView::render('/admin/unauthorized', get_defined_vars());
            return;
        }

        $curr_month   = (isset($_GET['month']) && !empty($_GET['month'])) ? sanitize_text_field(wp_unslash($_GET['month'])) : gmdate('n');
        $curr_year    = (isset($_GET['year']) && !empty($_GET['year'])) ? sanitize_text_field(wp_unslash($_GET['year'])) : gmdate('Y');
        $curr_product = (isset($_GET['product']) && !empty($_GET['product'])) ? sanitize_text_field(wp_unslash($_GET['product'])) : 'all';

        MeprView::render('/admin/reports/main', get_defined_vars());
    }

    /**
     * Enqueue scripts and styles for the reports page.
     *
     * @param string $hook The current admin page hook.
     *
     * @return void
     */
    public static function enqueue_scripts($hook)
    {
        $local_data = [
            'report_nonce' => wp_create_nonce('mepr_reports'),
        ];
        if ($hook === 'memberpress_page_memberpress-reports') {
            wp_enqueue_script('mepr-google-jsapi', MEPR_JS_URL . '/vendor/google_charts.min.js', [], MEPR_VERSION);
            wp_enqueue_script('mepr-reports-js', MEPR_JS_URL . '/admin_reports.js', ['jquery', 'mepr-google-jsapi'], MEPR_VERSION, true);
            wp_enqueue_style('mepr-reports-css', MEPR_CSS_URL . '/admin-reports.css', [], MEPR_VERSION);

            wp_localize_script('mepr-reports-js', 'MeprReportData', $local_data);
        }
    }

    /**
     * Handle CSV export for reports.
     *
     * @return void
     */
    public static function csv()
    {
        self::verify_ajax_request('export_report', 'mepr_reports_nonce');

        $export        = MeprAppCtrl::get_param('export');
        $valid_exports = ['widget', 'yearly', 'monthly'];
        if (in_array($export, $valid_exports, true)) {
            call_user_func("MeprReportsCtrl::export_{$export}");
        }
    }

    /**
     * Export widget data to CSV.
     *
     * @return void
     */
    public static function export_widget()
    {
        $start_date = date_i18n('Y-m-d', time() - MeprUtils::days(6), true);
        $end_date   = date_i18n('Y-m-d', time(), true);
        $filename   = "memberpress-report-{$start_date}-to-{$end_date}";
        $txns       = MeprReports::get_widget_data('transactions');
        $amts       = MeprReports::get_widget_data('amounts');
        $results    = self::format_for_csv($txns, $amts);
        MeprUtils::render_csv($results, $filename);
    }

    /**
     * Load widget data for reports.
     *
     * @return void
     */
    public static function load_widget()
    {
        self::verify_ajax_request();

        $mepr_options    = MeprOptions::fetch();
        $currency_symbol = $mepr_options->currency_symbol;
        $results         = MeprReports::get_widget_data();
        $chart_data      =
        [
            'cols' =>
            [
                [
                    'label' => __('Date', 'memberpress'),
                    'type'  => 'string',
                ],
                [
                    'label' => __('Completed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Pending', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Failed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Refunded', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
            ],
        ];

        foreach ($results as $r) {
            $tooltip_date = date_i18n('M j, Y', mktime(0, 0, 0, gmdate('n', strtotime($r->date)), gmdate('j', strtotime($r->date)), gmdate('Y', strtotime($r->date))), true);

            $chart_data['rows'][] =
            [
                'c' =>
                [
                    [
                        'v' => date_i18n('M j', mktime(0, 0, 0, gmdate('n', strtotime($r->date)), gmdate('j', strtotime($r->date)), gmdate('Y', strtotime($r->date))), true),
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Completed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Pending:', 'memberpress') . ' ' . $currency_symbol . (float)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Failed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->r,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Refunded:', 'memberpress') . ' ' . $currency_symbol . (float)$r->r,
                        'f' => null,
                    ],
                ],
            ];
        }

        echo wp_json_encode($chart_data);
        die();
    }

    /**
     * Load pie chart data for reports.
     *
     * @return void
     */
    public static function load_pie()
    {
        self::verify_ajax_request();

        $year    = MeprAppCtrl::get_param('year', false);
        $month   = MeprAppCtrl::get_param('month', false);
        $results = MeprReports::get_pie_data($year, $month);

        $chart_data =
        [
            'cols' =>
            [
                [
                    'label' => __('Product', 'memberpress'),
                    'type'  => 'string',
                ],
                [
                    'label' => __('Transactions', 'memberpress'),
                    'type'  => 'number',
                ],
            ],
        ];

        foreach ($results as $result) {
            $product              = ($result->product) ? $result->product : __('Other', 'memberpress');
            $chart_data['rows'][] =
            [
                'c' =>
                [
                    [
                        'v' => $product,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$result->transactions,
                        'f' => null,
                    ],
                ],
            ];
        }

        echo wp_json_encode($chart_data);
        die();
    }

    /**
     * Export monthly data to CSV.
     *
     * @return void
     */
    public static function export_monthly()
    {
        self::monthly_table(true);
    }

    /**
     * Load monthly data for reports.
     *
     * @return void
     */
    public static function load_monthly()
    {
        self::verify_ajax_request();
        self::monthly_table();
    }

    /**
     * Generate monthly table data for reports.
     *
     * @param boolean $export Whether to export the data.
     *
     * @return void
     */
    public static function monthly_table($export = false)
    {
        $mepr_options    = MeprOptions::fetch();
        $type            = MeprAppCtrl::get_param('type') ?: 'amounts';
        $currency_symbol = ($type === 'amounts') ? $mepr_options->currency_symbol : '';
        $month           = MeprAppCtrl::get_param('month') ?: gmdate('n');
        $year            = MeprAppCtrl::get_param('year') ?: gmdate('Y');
        $product         = MeprAppCtrl::get_param('product') ?: 'all';
        $q               = MeprAppCtrl::get_param('q');
        $q               = in_array($q, ['', '0', 'none'], true) ? [] : $q;

        if ($export) {
            $txns     = MeprReports::get_monthly_dataset('transactions', $month, $year, $product, $q);
            $amts     = MeprReports::get_monthly_dataset('amounts', $month, $year, $product, $q);
            $filename = "memberpress-monthly-{$month}-{$year}-{$type}-for-{$product}";
            $results  = self::format_for_csv($txns, $amts);
            MeprUtils::render_csv(array_values($results), $filename);
        }

        $results = MeprReports::get_monthly_dataset($type, $month, $year, $product);

        $chart_data =
        [
            'cols' =>
            [
                [
                    'label' => MeprUtils::period_type_name('days'),
                    'type'  => 'string',
                ],
                [
                    'label' => __('Completed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Pending', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Failed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Refunded', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
            ],
        ];

        foreach ($results as $r) {
            $tooltip_date = date_i18n('M j, Y', mktime(0, 0, 0, $month, $r->day, $year), true);

            $chart_data['rows'][] =
            [
                'c' =>
                [
                    [
                        'v' => $r->day,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Completed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Pending:', 'memberpress') . ' ' . $currency_symbol . (float)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Failed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->r,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Refunded:', 'memberpress') . ' ' . $currency_symbol . (float)$r->r,
                        'f' => null,
                    ],
                ],
            ];
        }

        echo wp_json_encode($chart_data);
        die();
    }

    /**
     * Export yearly data to CSV.
     *
     * @return void
     */
    public static function export_yearly()
    {
        self::yearly_table(true);
    }

    /**
     * Load yearly data for reports.
     *
     * @return void
     */
    public static function load_yearly()
    {
        self::verify_ajax_request();
        self::yearly_table();
    }

    /**
     * Generate yearly table data for reports.
     *
     * @param boolean $export Whether to export the data.
     *
     * @return void
     */
    public static function yearly_table($export = false)
    {
        $mepr_options    = MeprOptions::fetch();
        $type            = MeprAppCtrl::get_param('type') ?: 'amounts';
        $currency_symbol = ($type === 'amounts') ? $mepr_options->currency_symbol : '';
        $year            = MeprAppCtrl::get_param('year') ?: gmdate('Y');
        $product         = MeprAppCtrl::get_param('product') ?: 'all';
        $q               = MeprAppCtrl::get_param('q');
        $q               = in_array($q, ['0', 'none'], true) ? '' : $q;

        if ($export) {
            $filename = "memberpress-yearly-{$year}-{$type}-for-{$product}";
            $txns     = MeprReports::get_yearly_dataset('transactions', $year, $product, $q);
            $amts     = MeprReports::get_yearly_dataset('amounts', $year, $product, $q);
            $results  = self::format_for_csv($txns, $amts);
            MeprUtils::render_csv($results, $filename);
        }

        $results = MeprReports::get_yearly_dataset($type, $year, $product);

        $chart_data =
        [
            'cols' =>
            [
                [
                    'label' => MeprUtils::period_type_name('months'),
                    'type'  => 'string',
                ],
                [
                    'label' => __('Completed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Pending', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Failed', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
                [
                    'label' => __('Refunded', 'memberpress'),
                    'type'  => 'number',
                ],
                [
                    'role' => 'tooltip',
                    'type' => 'string',
                    'p'    => ['role' => 'tooltip'],
                ],
            ],
        ];

        foreach ($results as $r) {
            $tooltip_date         = date_i18n('M, Y', mktime(0, 0, 0, $r->month, 15, $year), true);
            $chart_data['rows'][] =
            [
                'c' =>
                [
                    [
                        'v' => MeprUtils::month_names(true, $r->month, true),
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Completed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->c,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Pending:', 'memberpress') . ' ' . $currency_symbol . (float)$r->p,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Failed:', 'memberpress') . ' ' . $currency_symbol . (float)$r->f,
                        'f' => null,
                    ],
                    [
                        'v' => (int)$r->r,
                        'f' => null,
                    ],
                    [
                        'v' => $tooltip_date . "\n" . __('Refunded:', 'memberpress') . ' ' . $currency_symbol . (float)$r->r,
                        'f' => null,
                    ],
                ],
            ];
        }

        echo wp_json_encode($chart_data);
        die();
    }

    /**
     * Format data for CSV export.
     *
     * @param array $txns The transaction data.
     * @param array $amts The amounts data.
     *
     * @return array The formatted CSV data.
     */
    public static function format_for_csv($txns, $amts)
    {
        $tmap = [
            'date'  => 'date',
            'day'   => 'day',
            'month' => 'month',
            'p'     => 'pending.count',
            'f'     => 'failed.count',
            'c'     => 'complete.count',
            'r'     => 'refunded.count',
        ];

        $amap = [
            'p' => 'pending.amount',
            'f' => 'failed.amount',
            't' => 'collected.amount',
            'r' => 'refunded.amount',
            'x' => 'tax.amount',
            'c' => 'complete.amount',
        ];

        $valid_cols = array_keys($tmap);
        $ta_cols    = array_keys($amap);
        $a_cols     = array_diff($ta_cols, $valid_cols);

        $txns = array_values($txns);
        $amts = array_values($amts);

        $csv = [];
        for ($i = 0; $i < count($txns); $i++) {
            $csv[$i] = [];

            // Go through the columns that have txn and amt columns.
            foreach ($txns[$i] as $label => $value) {
                if (in_array($label, $valid_cols, true)) {
                    $csv[$i][$tmap[$label]] = $value ? $value : 0;

                    if (in_array($label, $ta_cols, true)) {
                        $csv[$i][$amap[$label]] = $amts[$i]->{$label} ? $amts[$i]->{$label} : 0.00;
                    }
                }
            }

            // Pickup all the amount only variables.
            foreach ($a_cols as $index => $label) {
                if (in_array($label, $ta_cols, true)) {
                    $csv[$i][$amap[$label]] = $amts[$i]->{$label} ? $amts[$i]->{$label} : 0.00;
                }
            }
        }

        return $csv;
    }

    /**
     * Load overall info blocks for reports.
     *
     * @return void
     */
    public static function load_overall_info()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/overall_info_blocks'),
        ]);
    }

    /**
     * Get common variables for reports.
     *
     * @return array The common variables.
     */
    protected static function do_common_vars()
    {
        $curr_month   = MeprAppCtrl::get_param('month') ?: gmdate('n');
        $curr_year    = MeprAppCtrl::get_param('year') ?: gmdate('Y');
        $curr_product = MeprAppCtrl::get_param('product') ?: 'all';

        return [
            'curr_month'   => $curr_month,
            'curr_year'    => $curr_year,
            'curr_product' => $curr_product,
        ];
    }

    /**
     * Load month info blocks for reports.
     *
     * @return void
     */
    public static function load_month_info_blocks()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/month_info_blocks', self::do_common_vars()),
        ]);
    }

    /**
     * Load month info table for reports.
     *
     * @return void
     */
    public static function load_month_info_table()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/month_table', self::do_common_vars()),
        ]);
    }

    /**
     * Load year info blocks for reports.
     *
     * @return void
     */
    public static function load_year_info_blocks()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/year_info_blocks', self::do_common_vars()),
        ]);
    }

    /**
     * Load year info table for reports.
     *
     * @return void
     */
    public static function load_year_info_table()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/year_table', self::do_common_vars()),
        ]);
    }

    /**
     * Load all-time info blocks for reports.
     *
     * @return void
     */
    public static function load_all_time_info_blocks()
    {
        self::verify_ajax_request();
        wp_send_json_success([
            'output' => MeprView::get_string('/admin/reports/all_time_info_blocks', self::do_common_vars()),
        ]);
    }
}
