<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

use MemberPress\GroundLevel\Insights\InsightsServiceProvider;
use MemberPress\GroundLevel\InProductNotifications\IPNServiceProvider;
use MemberPress\GroundLevel\Mothership\AbstractPluginConnection;
use MemberPress\GroundLevel\Mothership\MothershipServiceProvider;
use MemberPress\GroundLevel\Package\Bootstrap;

class MeprBootstrap extends Bootstrap
{
    /**
     * Prefix the in-product notifications package builds its hook names from.
     *
     * @var string
     */
    private const IPN_PREFIX = 'mepr';

    /**
     * Prefix the insights package builds its hook names from.
     *
     * @var string
     */
    private const INSIGHTS_PREFIX = 'mepr_insights_';

    /**
     * Bootstraps the plugin.
     */
    protected function boot(): void
    {
        $this->defines();
        $this->autoload();

        register_activation_hook(MEPR_PLUGIN_SLUG, [$this, 'setup']);
        register_deactivation_hook(MEPR_PLUGIN_SLUG, [$this, 'cleanup']);
    }

    /**
     * Initializes the plugin.
     *
     * Each registration below is guarded on its own service provider class
     * rather than registered unconditionally. A build that drops the
     * corresponding ground-level package from composer never ships the class,
     * and the container would otherwise be handed a provider that does not
     * exist. The guards are self-adjusting: they cost one class_exists() per
     * request in a build that does ship the package, and no edition-specific
     * knowledge lives here.
     *
     * The nesting states the dependency order rather than leaving it to be
     * rediscovered: IPNServiceProvider names MothershipServiceProvider in its
     * dependencies(), and Insights resolves Mothership's ProductInsights
     * request, so neither can register without Mothership.
     */
    public function init(): void
    {
        if (class_exists(MothershipServiceProvider::class)) {
            $this->container()
                // Plugin connection.
                ->singleton(AbstractPluginConnection::class, static fn() => new MeprMothershipPluginConnector())

                // Mothership.
                ->provider(MothershipServiceProvider::class);

            if (class_exists(IPNServiceProvider::class)) {
                $this->container()
                    // IPN.
                    ->parameters([
                        IPNServiceProvider::PARAM_MENU_SLUG       => 'memberpress',
                        IPNServiceProvider::PARAM_PRODUCT_SLUG    => MEPR_EDITION,
                        IPNServiceProvider::PARAM_PREFIX          => self::IPN_PREFIX,
                        IPNServiceProvider::PARAM_USER_CAPABILITY => MeprUtils::get_mepr_admin_capability(),
                        IPNServiceProvider::PARAM_RENDER_HOOK     => 'mepr_admin_header_actions',
                        IPNServiceProvider::PARAM_THEME           =>  [
                            'primaryColor'       => '#2271b1',
                            'primaryColorDarker' => '#0a4b78',
                        ],
                    ])
                    ->provider(IPNServiceProvider::class);

                if (class_exists(InsightsServiceProvider::class)) {
                    $this->container()
                        // Insights.
                        ->parameters([
                            InsightsServiceProvider::PARAM_PRODUCT_NAME => MEPR_DISPLAY_NAME,
                            InsightsServiceProvider::PARAM_PREFIX => self::INSIGHTS_PREFIX,
                            InsightsServiceProvider::PARAM_REST_NAMESPACE => 'mepr/insights',
                        ])
                        ->provider(InsightsServiceProvider::class);
                }
            }
        }
    }

    /**
     * Defines plugin constants.
     */
    private function defines(): void
    {
        define('MEPR_PATH', dirname($this->config()->getPluginFile()));
        // Use the real folder name so a renamed plugin folder still works.
        define('MEPR_PLUGIN_SLUG', plugin_basename($this->config()->getPluginFile()));
        // Stays fixed: license options, AJAX actions and cron hooks are keyed on it.
        define('MEPR_PLUGIN_NAME', 'memberpress');
        define('MEPR_IMAGES_PATH', MEPR_PATH . '/images');
        define('MEPR_BRAND_PATH', MEPR_PATH . '/brand');
        define('MEPR_BRAND_CTRLS_PATH', MEPR_BRAND_PATH . '/controllers');
        define('MEPR_BRAND_ADDONS_PATH', MEPR_BRAND_PATH . '/add-ons');
        define('MEPR_CSS_PATH', MEPR_PATH . '/css');
        define('MEPR_JS_PATH', MEPR_PATH . '/js');
        define('MEPR_I18N_PATH', MEPR_PATH . '/i18n');
        define('MEPR_LIB_PATH', MEPR_PATH . '/app/lib');
        define('MEPR_INTEGRATIONS_PATH', MEPR_PATH . '/app/integrations');
        define('MEPR_FEATURES_PATH', MEPR_PATH . '/app/features');
        define('MEPR_INTERFACES_PATH', MEPR_PATH . '/app/lib/interfaces');
        define('MEPR_DATA_PATH', MEPR_PATH . '/app/data');
        define('MEPR_BRAND_DATA_PATH', MEPR_BRAND_PATH . '/data');
        define('MEPR_FONTS_PATH', MEPR_PATH . '/fonts');
        define('MEPR_APIS_PATH', MEPR_PATH . '/app/apis');
        define('MEPR_MODELS_PATH', MEPR_PATH . '/app/models');
        define('MEPR_BRAND_MODELS_PATH', MEPR_BRAND_PATH . '/models');
        define('MEPR_CTRLS_PATH', MEPR_PATH . '/app/controllers');
        define('MEPR_GATEWAYS_PATH', MEPR_PATH . '/app/gateways');
        define('MEPR_EMAILS_PATH', MEPR_PATH . '/app/emails');
        define('MEPR_JOBS_PATH', MEPR_PATH . '/app/jobs');
        define('MEPR_VIEWS_PATH', MEPR_PATH . '/app/views');
        define('MEPR_BRAND_VIEWS_PATH', MEPR_BRAND_PATH . '/views');
        define('MEPR_WIDGETS_PATH', MEPR_PATH . '/app/widgets');
        define('MEPR_HELPERS_PATH', MEPR_PATH . '/app/helpers');
        define('MEPR_BRAND_HELPERS_PATH', MEPR_BRAND_PATH . '/helpers');
        define('MEPR_SERVICES_PATH', MEPR_PATH . '/app/services');
        define('MEPR_EXCEPTIONS_PATH', MEPR_PATH . '/app/lib/exceptions');
        define('MEPR_URL', untrailingslashit(plugin_dir_url($this->config()->getPluginFile())));
        define('MEPR_BRAND_URL', MEPR_URL . '/brand');
        define('MEPR_VIEWS_URL', MEPR_URL . '/app/views');
        define('MEPR_IMAGES_URL', MEPR_URL . '/images');
        define('MEPR_BRAND_IMAGES_URL', MEPR_BRAND_URL . '/images');
        define('MEPR_CSS_URL', MEPR_URL . '/css');
        define('MEPR_BRAND_CSS_URL', MEPR_BRAND_URL . '/css');
        define('MEPR_JS_URL', MEPR_URL . '/js');
        define('MEPR_BRAND_JS_URL', MEPR_BRAND_URL . '/js');
        define('MEPR_GATEWAYS_URL', MEPR_URL . '/app/gateways');
        define('MEPR_FONTS_URL', MEPR_URL . '/fonts');
        define('MEPR_SCRIPT_URL', site_url('/index.php?plugin=mepr'));
        define('MEPR_OPTIONS_SLUG', 'mepr_options');
        define('MEPR_EDITION', 'memberpress-pro');
        define('MEPR_VERSION', $this->config()->getVersion());
        define('MEPR_BOOTSTRAP_VERSION', '5.3.8');
        define('MEPR_INTL_TEL_INPUT_VERSION', '29.2.3');
        define('MEPR_INTL_TEL_INPUT_CSS_VERSION', '29.2.3-1');
        define('MEPR_DISPLAY_NAME', $this->config()->getName());
        define('MEPR_AUTHOR', $this->config()->getAuthor());
        define('MEPR_AUTHOR_URI', $this->config()->getAuthorURI());
        define('MEPR_DESCRIPTION', $this->config()->getDescription());

        // Cart capability marker (always defined when the cart API ships) — add-ons gate on
        // defined('MEPR_CART') for fatal-safety. Distinct from MeprOptions::cart_enabled() (on/off status).
        define('MEPR_CART', true);
    }

    /**
     * Autoloads plugin classes and files.
     */
    private function autoload(): void
    {
        // If __autoload is active, put it on the spl_autoload stack.
        if (is_array(spl_autoload_functions()) and in_array('__autoload', spl_autoload_functions(), true)) {
            spl_autoload_register('__autoload');
        }

        // Add the autoloader.
        spl_autoload_register([$this, 'autoloader']);

        // Load integration files.
        foreach ((array) glob(MEPR_INTEGRATIONS_PATH . '/*/Integration.php') as $mepr_file) {
            include_once $mepr_file;
        }

        // Load feature folders. Each one adds its feature through hooks, so a build without the folder lacks the feature.
        foreach (glob(MEPR_FEATURES_PATH . '/*/Feature.php') ?: [] as $mepr_file) {
            include_once $mepr_file;
        }

        // Load brand add-ons.
        if (file_exists(MEPR_BRAND_PATH . '/add-ons.php')) {
            require_once MEPR_BRAND_PATH . '/add-ons.php';
        }

        // Include other files.
        require_once MEPR_LIB_PATH . '/core-functions.php';
    }


    /**
     * Autoloads MemberPress plugin classes based on naming conventions.
     *
     * @param  string $class_name The name of the class to load.
     * @return void
     */
    private function autoloader(string $class_name): void
    {
        // Only load classes belonging to this plugin.
        if (preg_match('/^Mepr.+$/', $class_name)) {
            // Ensure DB tables are defined before any Mepr class runs (fixes third-party integrations in REST/early contexts).
            if (!class_exists('MeprDb', false)) {
                require_once MEPR_LIB_PATH . '/MeprDb.php';
            }
            MeprDb::define_tables();

            if (preg_match('/^.+Interface$/', $class_name)) { // Load interfaces first.
                $filepath = MEPR_INTERFACES_PATH . "/{$class_name}.php";
            } elseif (preg_match('/^Mepr(Base|Cpt).+$/', $class_name)) { // Base classes are in lib.
                $filepath = MEPR_LIB_PATH . "/{$class_name}.php";
            } elseif (preg_match('/^Mepr(ApiRegistry|ApiRunner|ApiSchema)$/', $class_name)) { // API classes, silent when missing.
                $filepath = MEPR_APIS_PATH . "/{$class_name}.php";
            } elseif (preg_match('/^Mepr[A-Z]\w*Operations$/', $class_name)) { // API operation classes, silent when missing.
                $filepath = MEPR_APIS_PATH . "/operations/{$class_name}.php";
            } elseif (preg_match('/^.+BrandCtrl$/', $class_name)) {
                $filepath = MEPR_BRAND_CTRLS_PATH . "/{$class_name}.php";
            } elseif (preg_match('/^.+Ctrl$/', $class_name)) {
                $filepath = MEPR_CTRLS_PATH . "/{$class_name}.php";
                // Try the brand controllers dir if file doesn't exist.
                if (!file_exists($filepath)) {
                    $filepath = MEPR_BRAND_CTRLS_PATH . "/{$class_name}.php";
                }
            } elseif (preg_match('/^.+Service$/', $class_name)) {
                $filepath = MEPR_SERVICES_PATH . "/{$class_name}.php";
                // Try the lib dir if file doesn't exist (e.g. MeprStripeFeeService).
                if (!file_exists($filepath)) {
                    $filepath = MEPR_LIB_PATH . "/{$class_name}.php";
                }
            } elseif (preg_match('/^.+Helper$/', $class_name)) {
                $filepath = MEPR_HELPERS_PATH . "/{$class_name}.php";
                // Try the brand helpers dir if file doesn't exist.
                if (!file_exists($filepath)) {
                    $filepath = MEPR_BRAND_HELPERS_PATH . "/{$class_name}.php";
                }
            } elseif (preg_match('/^.+Exception$/', $class_name)) {
                $filepath = MEPR_EXCEPTIONS_PATH . "/{$class_name}.php";
            } elseif (preg_match('/^.+Jobs$/', $class_name)) {
                $filepath = MEPR_LIB_PATH . '/MeprJobs.php';
            } elseif (preg_match('/^MeprMigrator.+$/', $class_name)) {
                $filepath = MEPR_LIB_PATH . "/migrators/{$class_name}.php";
            } elseif (preg_match('/^.+Gateway$/', $class_name)) {
                foreach (MeprGatewayFactory::paths() as $path) {
                    $filepath = $path . "/{$class_name}.php";
                    if (file_exists($filepath)) {
                        require_once($filepath);
                        return;
                    }
                }
                return;
            } elseif (preg_match('/^.+Email$/', $class_name)) {
                foreach (MeprEmailFactory::paths() as $path) {
                    $filepath = $path . "/{$class_name}.php";
                    if (file_exists($filepath)) {
                        require_once($filepath);
                        return;
                    }
                }
                return;
            } elseif (preg_match('/^.+Job$/', $class_name)) {
                foreach (MeprJobFactory::paths() as $path) {
                    $filepath = $path . "/{$class_name}.php";
                    if (file_exists($filepath)) {
                        require_once($filepath);
                        return;
                    }
                }
                return;
            } else {
                $filepath = MEPR_MODELS_PATH . "/{$class_name}.php";

                // Try the brand models dir if file doesn't exist.
                if (!file_exists($filepath)) {
                    $filepath = MEPR_BRAND_MODELS_PATH . "/{$class_name}.php";
                }

                // Now let's try the lib dir if its not a model.
                if (!file_exists($filepath)) {
                    $filepath = MEPR_LIB_PATH . "/{$class_name}.php";
                }
            }

            if (file_exists($filepath)) {
                require_once($filepath);
            }
        }
    }

    /**
     * Performs setup actions on plugin activation.
     */
    public function setup(): void
    {
        $mepr_options = MeprOptions::fetch();

        if (!$mepr_options->setup_complete) {
            if (!is_numeric($mepr_options->thankyou_page_id) || $mepr_options->thankyou_page_id === 0) {
                $mepr_options->thankyou_page_id = MeprAppHelper::auto_add_page(__('Thank You', 'memberpress'), esc_html__('Your subscription has been set up successfully.', 'memberpress'));
            }

            if (!is_numeric($mepr_options->account_page_id) || $mepr_options->account_page_id === 0) {
                $mepr_options->account_page_id = MeprAppHelper::auto_add_page(__('Account', 'memberpress'));
            }

            if (!is_numeric($mepr_options->login_page_id) || $mepr_options->login_page_id === 0) {
                $mepr_options->login_page_id = MeprAppHelper::auto_add_page(__('Login', 'memberpress'));
            }

            // Enable Pro Mode Templates.
            if (! filter_var($mepr_options->design_enable_checkout_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_checkout_template = true;
            }

            if (! filter_var($mepr_options->design_enable_login_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_login_template = true;
            }

            if (! filter_var($mepr_options->design_enable_courses_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_courses_template = true;
            }

            if (! filter_var($mepr_options->design_enable_thankyou_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_thankyou_template = true;
            }

            if (! filter_var($mepr_options->design_enable_pricing_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_pricing_template = true;
            }

            if (! filter_var($mepr_options->design_enable_account_template, FILTER_VALIDATE_BOOLEAN)) {
                $mepr_options->design_enable_account_template = true;
            }

            $mepr_options->setup_complete                  = 1;
            $mepr_options->activated_timestamp             = time();
            $mepr_options->proactive_support_fresh_install = true;
        } else {
            // Re-activation or edition switch: restart the proactive support delay clock
            // so the failed-onboarding trigger 3-day window begins from this activation.
            $mepr_options->activated_timestamp = time();
        }

        if (empty(get_option('mepr_db_version', 0))) {
            $this->enable_cart_on_fresh_install($mepr_options);
        }

        // Cart/Shop/Checkout pages are only needed when the cart is on (qa#362).
        if (MeprOptions::cart_enabled()) {
            MeprAppHelper::ensure_cart_pages($mepr_options);
        }

        $mepr_options->store(false);

        update_option('mepr_flush_rewrite_rules', true);
    }

    /**
     * Force-enable the cart on a first-time install: flags and timestamp only.
     *
     * Does not create pages or persist the options blob; the caller does that.
     *
     * @param MeprOptions $mepr_options The options instance being set up.
     *
     * @return void
     */
    private function enable_cart_on_fresh_install($mepr_options)
    {
        $mepr_options->cart_enabled     = true;
        $mepr_options->cart_opt_in_mode = false;
        update_option($mepr_options->cart_enabled_str, 1);
        update_option($mepr_options->cart_opt_in_mode_str, 0);
        add_option($mepr_options->cart_default_on_str, MeprUtils::db_now(), '', false);
    }

    /**
     * Performs cleanup actions on plugin deactivation.
     */
    public function cleanup(): void
    {
        MeprHtaccess::leave_out_section();

        MeprUtils::flush_rewrite_rules();

        // Remove wp-cron general purpose jobs.
        $jobs = new MeprJobs();
        $jobs->unschedule_events();

        // Remove wp-cron transaction jobs.
        MeprTransactionsCtrl::unschedule_events();

        // Remove the wp-cron member data heartbeat.
        MeprMembersCtrl::unschedule_events();

        $reminders_controller = new MeprRemindersCtrl();
        $reminders_controller->unschedule_reminders();

        // Remove wp-cron proactive support event, named here so deactivation loads no class a build may strip.
        wp_clear_scheduled_hook('mepr_proactive_support_process');

        // Remove wp-cron cart session cleanup and exchange rate refresh events.
        MeprOptionsCtrl::clear_cart_crons();

        // Remove wp-cron summary email event.
        MeprSummaryEmailCtrl::unschedule_events();

        // Remove wp-cron usage snapshot event (memberpress-lite strips MeprUsageCtrl).
        wp_clear_scheduled_hook('mepr_snapshot_worker');

        // Remove wp-cron Stripe site report event.
        wp_clear_scheduled_hook(MeprStripeSiteReportService::CRON_HOOK);

        $this->unschedule_package_events();
    }

    /**
     * Clears the recurring events scheduled by the bundled ground-level packages.
     *
     * The hook names are derived from the prefixes passed to each package in init(). Clearing
     * runs whether or not a package ships, since an unscheduled hook is a no-op.
     *
     * @return void
     */
    private function unschedule_package_events(): void
    {
        $hooks = [
            MEPR_PLUGIN_NAME . '_check_license_activation_status_event',
            self::IPN_PREFIX . '_ipn_clean',
            self::IPN_PREFIX . '_ipn_remote_fetch',
            self::INSIGHTS_PREFIX . 'nps_check',
        ];

        foreach ($hooks as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    /**
     * Performs any additional actions after the plugin is loaded and the container is booted.
     */
    public function loaded(): void
    {
        // Define database tables immediately (before controllers load).
        MeprDb::define_tables();

        // Add any tables from mepr_db_tables filter once MeprHooks is available.
        add_action('init', [MeprDb::class, 'define_extra_tables_from_filter'], 0);

        // Re-define tables when switching blogs in multisite to ensure correct prefix.
        if (is_multisite()) {
            add_action('switch_blog', [MeprDb::class, 'define_tables'], 1);
            add_action('switch_blog', [MeprDb::class, 'define_extra_tables_from_filter'], 1);
        }

        // Instantiate all controllers.
        MeprCtrlFactory::all();

        // Setup screens.
        MeprAppCtrl::setup_menus();

        // Start Job Processor / Scheduler.
        new MeprJobs();
    }
}
