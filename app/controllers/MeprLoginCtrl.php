<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprLoginCtrl extends MeprBaseCtrl
{
    /**
     * Loads the hooks for the login controller.
     *
     * @return void
     */
    public function load_hooks()
    {
        MeprHooks::add_shortcode('mepr_logout_link', [$this,'logout_link']);
        MeprHooks::add_shortcode('mepr_login_link', [$this,'logout_link']);
        MeprHooks::add_shortcode('logout_link', [$this,'logout_link']); // DEPRECATED.
        MeprHooks::add_shortcode('mepr_login_form', [$this,'render_login_form']);

        // WP Login Customizations.
        add_action('wp_logout', [$this,'logout_redirect_override'], 99999);
        add_filter('init', [$this,'override_wp_login_url_init']);
        add_action('init', [$this, 'process_reset_password_form']);

        // Print each form's nonce from its hook so templates overridden by a theme still carry one.
        add_action('mepr_login_form_before_submit', [$this, 'render_login_nonce_field']);
        add_action('mepr_forgot_password_form', [$this, 'render_forgot_password_nonce_field']);
        add_action('mepr_reset_password_after_password_fields', [$this, 'render_reset_password_nonce_field']);
    }

    /**
     * Prints the login form nonce field.
     *
     * @return void
     */
    public function render_login_nonce_field()
    {
        wp_nonce_field('mepr_login', 'mepr_login_nonce');
    }

    /**
     * Prints the forgot password form nonce field.
     *
     * @return void
     */
    public function render_forgot_password_nonce_field()
    {
        wp_nonce_field('mepr_forgot_password', 'mepr_forgot_password_nonce');
    }

    /**
     * Prints the reset password form nonce field.
     *
     * @return void
     */
    public function render_reset_password_nonce_field()
    {
        wp_nonce_field('mepr_reset_password', 'mepr_reset_password_nonce');
    }

    /**
     * Renders the logout link.
     *
     * @param  array $atts The attributes.
     * @return string
     */
    public function logout_link($atts)
    {
        $mepr_options   = MeprOptions::fetch();
        $atts           = shortcode_atts([
            'use_redirect' => 'false',
        ], $atts);
        $permalink      = home_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));
        $redirect_param = '';
        if ($atts['use_redirect'] !== 'true' && !empty($permalink)) {
            $redirect_param = 'redirect_to=' . urlencode($permalink);
        }

        $link = MeprView::capture(static function () use ($mepr_options, $redirect_param) {
            if (MeprUtils::is_user_logged_in()) {
                ?>
      <a href="<?php echo esc_url(MeprHooks::apply_filters('mepr_logout_url', wp_logout_url($mepr_options->login_page_url($redirect_param)))); ?>"><?php esc_html_e('Logout', 'memberpress'); ?></a>
                <?php
            } else {
                ?>
      <a href="<?php echo esc_url($mepr_options->login_page_url($redirect_param)); ?>"><?php esc_html_e('Login', 'memberpress'); ?></a>
                <?php
            }
        });

        return $link;
    }

    /**
     * Grabs a string of the login form.
     *
     * @param  array   $atts      The attributes.
     * @param  string  $content   The content.
     * @param  boolean $shortcode Whether the shortcode is being used.
     * @return string
     */
    public function render_login_form($atts = [], $content = '', $shortcode = true)
    {
        global $post;
        $mepr_options = MeprOptions::fetch();

        if (isset($atts['redirect_to']) && !empty($atts['redirect_to'])) {
            // Security fix. Restrict redirect_to param to safe URLs PT#154812459.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $_REQUEST['redirect_to'] = wp_validate_redirect($atts['redirect_to'], apply_filters('wp_safe_redirect_fallback', home_url(), 302));
        }

        $form = MeprView::capture(function () use ($shortcode, $atts) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing parameters; state changes verify their own nonce.
            if (
                $shortcode && isset($_REQUEST['action']) &&
                $_REQUEST['action'] !== 'mepr_unauthorized' &&
                $_REQUEST['action'] !== 'bpnoaccess' && // BuddyPress fix.
                !defined('DOING_AJAX')
            ) {
                // Don't do this if it's an ajax request. Probably loading up the form shortcode via AJAX
                // Need to check for this POST first.
                if (
                    $_REQUEST['action'] === 'mepr_process_reset_password_form'
                    && MeprRequestErrors::has('reset_password')
                ) {
                    $this->display_reset_password_form_errors(MeprRequestErrors::get('reset_password'));
                } elseif ($_REQUEST['action'] === 'forgot_password') {
                    $this->display_forgot_password_form();
                } elseif ($_REQUEST['action'] === 'reset_password') {
                    $this->display_reset_password_form(sanitize_text_field(wp_unslash($_REQUEST['mkey'] ?? '')), sanitize_text_field(wp_unslash($_REQUEST['u'] ?? '')));
                } else {
                    $this->display_login_form(
                        $shortcode,
                        (isset($atts['use_redirect']) && $atts['use_redirect'] === 'true'),
                        '',
                        $atts
                    );
                }
            } else {
                if (! is_user_logged_in() || ! isset($atts['show_logged_in']) || $atts['show_logged_in'] !== 'false') {
                    $this->display_login_form(
                        $shortcode,
                        (isset($atts['use_redirect']) && $atts['use_redirect'] === 'true'),
                        '',
                        $atts
                    );
                }
            }
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
        });

        return $form;
    }

    /**
     * Whether login, forgot-password, and reset-password views use ReadyLaunch markup (boxed layout, mepro-form).
     *
     * Aligns with {@see MeprLoginCtrl::display_login_form()} so FSE pages with the pro-login-form block
     * (classic login template off) still use ReadyLaunch templates for forgot/reset flows, not only the main form.
     *
     * @return boolean
     */
    private function uses_readylaunch_login_chrome(): bool
    {
        return MeprReadyLaunchCtrl::template_enabled('login')
            || MeprReadyLaunchCtrl::template_enabled('account')
            || MeprAppHelper::has_block('memberpress/pro-login-form');
    }

    /**
     * Outputs the login form.
     *
     * @param boolean $shortcode                Whether the shortcode is being used.
     * @param boolean $widget_use_redirect_urls Whether the widget is using redirect URLs.
     * @param string  $message                  The message.
     * @param array   $atts                     The attributes.
     */
    public function display_login_form($shortcode = false, $widget_use_redirect_urls = false, $message = '', $atts = [])
    {
        $current_post  = MeprUtils::get_current_post();
        $mepr_options  = MeprOptions::fetch();
        $login_page_id = (!empty($mepr_options->login_page_id) && $mepr_options->login_page_id > 0) ? $mepr_options->login_page_id : 0;
        $is_login_page = (is_page($login_page_id) || $widget_use_redirect_urls);

        // Initially set redirect_to to the default.
        $redirect_to = $mepr_options->resolved_login_redirect_url();

        // If redirect_to is set then set it to the query param.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect target, validated before use.
        if (isset($_REQUEST['redirect_to']) && !empty($_REQUEST['redirect_to'])) {
            $redirect_to = esc_url_raw(wp_unslash($_REQUEST['redirect_to']));
            // Security fix. Restrict redirect_to param to safe URLs PT#154812459.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $redirect_to = wp_validate_redirect($redirect_to, apply_filters('wp_safe_redirect_fallback', home_url(), 302));
        }

        // If we're on a page other than the login page and we're in a shortcode.
        if (
            (!isset($_REQUEST['redirect_to']) || empty($_REQUEST['redirect_to'])) &&
            false !== $shortcode && !is_page($login_page_id) && false === $widget_use_redirect_urls
        ) {
            // $redirect_to = MeprUtils::get_permalink($current_post->ID);
            $redirect_to = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        }

        // Check if we've got an unauth page set here
        // Is this even used here??? I don't think so, but leaving it here just in case.
        if (isset($_REQUEST['mepr-unauth-page']) && !isset($_REQUEST['redirect_to'])) {
            $redirect_to = MeprUtils::get_permalink(intval(wp_unslash($_REQUEST['mepr-unauth-page'])));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $redirect_to = MeprHooks::apply_filters('mepr_login_redirect_url', $redirect_to);

        if ($mepr_options->has_login_page()) {
            $login_url           = $mepr_options->login_page_url();
            $login_delim         = MeprAppCtrl::get_param_delimiter_char($login_url);
            $forgot_password_url = "{$login_url}{$login_delim}action=forgot_password";
        } else {
            $login_url           = wp_login_url();
            $forgot_password_url = wp_lostpassword_url();
        }

        if (MeprUtils::is_user_logged_in()) {
            global $user_ID;

            $wp_user = get_user_by('id', $user_ID);

            // Need to override $redirect_to here if a per-membership login redirect URL is set (but do not track a login event).
            $redirect_to = MeprProductsCtrl::track_and_override_login_redirect_mepr($redirect_to, $wp_user, true, false);
            $redirect_to = urlencode($redirect_to);

            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/login/form', get_defined_vars());
            } else {
                MeprView::render('/login/form', get_defined_vars());
            }
            return;
        }

        $uses_readylaunch_login_form = $this->uses_readylaunch_login_chrome();

        // Classic login form has no error partial; ReadyLaunch form renders errors inside the template.
        if (
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display condition.
            !empty($_REQUEST['mepr_process_login_form'])
            && MeprRequestErrors::has('login')
            && !$uses_readylaunch_login_form
        ) {
            $errors = array_map('wp_kses_post', MeprRequestErrors::get('login'));
            if (MeprReadyLaunchCtrl::template_enabled('login')) {
                MeprView::render('/readylaunch/shared/errors', get_defined_vars());
            } else {
                MeprView::render('/shared/errors', get_defined_vars());
            }
        }

        if ($this->uses_readylaunch_login_chrome()) {
            MeprView::render('/readylaunch/login/form', get_defined_vars());
        } else {
            MeprView::render('/login/form', get_defined_vars());
        }
    }

    /**
     * Returns the error shown when a form is submitted with a missing or invalid nonce.
     *
     * @return string
     */
    private function nonce_failure_message(): string
    {
        return __('Security check failed. Please try again.', 'memberpress');
    }

    /**
     * Processes the login form.
     *
     * @return void
     */
    public function process_login_form()
    {
        $nonce = sanitize_text_field(wp_unslash($_POST['mepr_login_nonce'] ?? ''));

        if (!wp_verify_nonce($nonce, 'mepr_login')) {
            MeprRequestErrors::set('login', [$this->nonce_failure_message()]);
            return;
        }

        $mepr_options = MeprOptions::fetch();

        $errors = MeprHooks::apply_filters(
            'mepr_validate_login',
            MeprUser::validate_login($_POST, [])
        );

        $login = stripcslashes(sanitize_text_field(wp_unslash($_POST['log'] ?? ''))); // Have to do this for apostrophes in emails, cuz apparently that is a thing.

        if (is_email($login)) {
            $user = get_user_by('email', $login);

            if ($user !== false) {
                $login = $user->user_login;
            }
        }

        if (!empty($errors)) {
            $login_error = new WP_Error('mepr_login_failed', $errors[0]);
            do_action('wp_login_failed', $login, $login_error); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            MeprRequestErrors::set('login', $errors);
            return;
        }

        $wp_user = wp_signon(
            [
                'user_login'    => $login,
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- kept slashed like core wp_signon()/edit_user(), which hash the slashed value.
                'user_password' => $_POST['pwd'] ?? '', // Do not need to sanitize here - it causes issues with passwords like test%12test (the %12 is stripped out).
                'remember'      => isset($_POST['rememberme']),
            ],
            MeprUtils::is_ssl() // May help with the users getting logged out when going between http and https.
        );

        if (is_wp_error($wp_user)) {
            MeprRequestErrors::set('login', $wp_user->get_error_messages());
            return;
        }

        $redirect_to = '';

        if (isset($_POST['redirect_to'])) {
            $redirect_to = wp_sanitize_redirect(esc_url_raw(wp_unslash($_POST['redirect_to'])));
            // Security fix. Restrict redirect_to param to safe URLs PT#154812459.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $redirect_to = wp_validate_redirect($redirect_to, apply_filters('wp_safe_redirect_fallback', home_url(), 302));
        }

        if (empty($redirect_to)) {
            $redirect_to = $mepr_options->resolved_login_redirect_url();
        }

        $redirect_to = MeprHooks::apply_filters(
            'mepr_process_login_redirect_url',
            $redirect_to,
            $wp_user
        );

        MeprUtils::wp_redirect($redirect_to);
    }

    /**
     * Alters the default logout redirect.
     *
     * @return void
     */
    public function logout_redirect_override()
    {
        $mepr_options = MeprOptions::fetch();

        if (isset($mepr_options->logout_redirect_url) && !empty($mepr_options->logout_redirect_url)) {
            MeprUtils::wp_redirect(MeprHooks::apply_filters('mepr_process_logout_redirect_url', $mepr_options->logout_redirect_url));
            exit;
        }
    }

    /**
     * This needs to be done in init as before then it seems to cause conflicts with Shield Security plugin.
     *
     * @return void
     */
    public function override_wp_login_url_init()
    {
        add_filter('login_url', [$this, 'override_wp_login_url'], 999999, 2);
    }

    /**
     * Override the default WordPress login URL.
     *
     * @param  string $url         The URL.
     * @param  string $redirect_to The redirect URL.
     * @return string
     */
    public function override_wp_login_url($url, $redirect_to)
    {
        $mepr_options = MeprOptions::fetch();
        $redirect_to  = urldecode($redirect_to); // Might not be urlencoded, but let's do this just in case before we call urlencode below.

        if (
            is_admin()
            || !$mepr_options->force_login_page_url
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for a substring, never output.
            || strpos(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), 'wp-login.php') !== false
            || !$mepr_options->has_login_page()
        ) {
            return $url;
        }

        if (!empty($redirect_to)) {
            $new_login_url = $mepr_options->login_page_url('redirect_to=' . urlencode($redirect_to));
        } else {
            $new_login_url = $mepr_options->login_page_url();
        }

        return $new_login_url;
    }

    /**
     * Displays the forgot password form.
     *
     * @return void
     */
    public function display_forgot_password_form()
    {
        $mepr_options = MeprOptions::fetch();
        $mepr_blogurl = home_url();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill of the form field.
        $mepr_user_or_email = sanitize_text_field(wp_unslash($_REQUEST['user_or_email'] ?? ''));

        $process = MeprAppCtrl::get_param('mepr_process_forgot_password_form', '');

        if (empty($process)) {
            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/login/forgot_password', get_defined_vars());
            } else {
                MeprView::render('/login/forgot_password', get_defined_vars());
            }
        } else {
            $this->process_forgot_password_form();
        }
    }

    /**
     * Processes the forgot password form.
     *
     * @return void
     */
    public function process_forgot_password_form()
    {
        $mepr_options = MeprOptions::fetch();

        $nonce = sanitize_text_field(wp_unslash($_POST['mepr_forgot_password_nonce'] ?? ''));

        if (!wp_verify_nonce($nonce, 'mepr_forgot_password')) {
            $errors = [$this->nonce_failure_message()];
        } else {
            $errors = MeprHooks::apply_filters(
                'mepr_validate_forgot_password',
                MeprUser::validate_forgot_password($_POST, [])
            );
        }

        $mepr_user_or_email = isset($_POST['mepr_user_or_email'])
            ? sanitize_text_field(wp_unslash($_POST['mepr_user_or_email']))
            : '';

        if (empty($errors)) {
            $is_email    = (is_email($mepr_user_or_email) and email_exists($mepr_user_or_email));
            $is_username = username_exists($mepr_user_or_email);

            // If the username & email are not found then let's display a generic message.
            if (!$is_email && !$is_username) {
                if ($this->uses_readylaunch_login_chrome()) {
                    MeprView::render('/readylaunch/login/forgot_password_requested', get_defined_vars());
                } else {
                    MeprView::render('/login/forgot_password_requested', get_defined_vars());
                }
                return;
            }

            $user = new MeprUser();

            // If the username & email are identical then let's rely on it as a username first and foremost.
            if ($is_username) {
                $user->load_user_data_by_login($mepr_user_or_email);
            } elseif ($is_email) {
                $user->load_user_data_by_email($mepr_user_or_email);
            }

            if ($user->ID) {
                $user->send_password_notification('reset');

                if ($this->uses_readylaunch_login_chrome()) {
                    MeprView::render('/readylaunch/login/forgot_password_requested', get_defined_vars());
                } else {
                    MeprView::render('/login/forgot_password_requested', get_defined_vars());
                }
            } else {
                MeprView::render('/shared/unknown_error', get_defined_vars());
            }
        } else {
            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/shared/errors', get_defined_vars());
                MeprView::render('/readylaunch/login/forgot_password', get_defined_vars());
            } else {
                MeprView::render('/shared/errors', get_defined_vars());
                MeprView::render('/login/forgot_password', get_defined_vars());
            }
        }
    }

    /**
     * Displays the reset password form.
     *
     * @param  string $mepr_key        The key.
     * @param  string $mepr_screenname The screenname.
     * @return void
     */
    public function display_reset_password_form($mepr_key, $mepr_screenname)
    {
        $user = new MeprUser();
        $user->load_user_data_by_login($mepr_screenname);

        $is_key_valid = $user->reset_form_key_is_valid($mepr_key);
        if ($user->ID && $is_key_valid) {
            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/login/reset_password', get_defined_vars());
            } else {
                MeprView::render('/login/reset_password', get_defined_vars());
            }
        } elseif ($user->ID && ($user->reset_form_key_has_expired($mepr_key) || ! $is_key_valid)) {
            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/shared/expired_password_reset', get_defined_vars());
            } else {
                MeprView::render('/shared/expired_password_reset', get_defined_vars());
            }
        } else {
            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/shared/unauthorized', get_defined_vars());
            } else {
                MeprView::render('/shared/unauthorized', get_defined_vars());
            }
        }
    }

    /**
     * Displays the reset password form errors.
     *
     * @param  array $errors The errors.
     * @return void
     */
    public function display_reset_password_form_errors($errors)
    {
        if (!empty($errors)) {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only redisplay of submitted values.
            $mepr_screenname = sanitize_user(wp_unslash($_POST['mepr_screenname'] ?? ''));
            $mepr_key        = sanitize_text_field(wp_unslash($_POST['mepr_key'] ?? ''));
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            if ($this->uses_readylaunch_login_chrome()) {
                MeprView::render('/readylaunch/login/reset_password', get_defined_vars());
            } else {
                MeprView::render('/shared/errors', get_defined_vars());
                MeprView::render('/login/reset_password', get_defined_vars());
            }
        }
    }

    /**
     * Processes the reset password form.
     *
     * @return void
     */
    public function process_reset_password_form()
    {
        // Log user out when clicking a reset password link whose key is valid.
        if (MeprUtils::is_user_logged_in()) {
            if (isset($_GET['action']) && $_GET['action'] === 'reset_password' && isset($_GET['mkey']) && !isset($_GET['loggedout'])) {
                $reset_key  = sanitize_text_field(wp_unslash($_GET['mkey']));
                $reset_user = new MeprUser();
                $reset_user->load_user_data_by_login(sanitize_text_field(wp_unslash($_GET['u'] ?? '')));

                if ($reset_user->ID && $reset_user->reset_form_key_is_valid($reset_key)) {
                    wp_destroy_current_session();
                    wp_clear_auth_cookie();

                    // Redirect to same page to flush login cookies; an off-site target falls back to the login page.
                    $redirect_to = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')) . '&loggedout=true';
                    MeprUtils::wp_redirect(wp_validate_redirect($redirect_to, MeprOptions::fetch()->login_page_url()));
                }
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing key only; the nonce is verified below.
        if (isset($_POST['action']) && $_POST['action'] === 'mepr_process_reset_password_form') {
            $nonce = sanitize_text_field(wp_unslash($_POST['mepr_reset_password_nonce'] ?? ''));

            if (!wp_verify_nonce($nonce, 'mepr_reset_password')) {
                MeprRequestErrors::set('reset_password', [$this->nonce_failure_message()]);
                return;
            }

            $mepr_options = MeprOptions::fetch();

            $errors = MeprUser::validate_reset_password($_POST, []);
            $errors = MeprHooks::apply_filters('mepr_validate_reset_password', $errors);
            MeprRequestErrors::set('reset_password', $errors);

            if (empty($errors)) {
                $mepr_screenname    = isset($_POST['mepr_screenname']) ? sanitize_user(wp_unslash($_POST['mepr_screenname'])) : '';
                $mepr_user_password = isset($_POST['mepr_user_password']) ? $_POST['mepr_user_password'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- kept slashed like core wp_signon()/edit_user(), which hash the slashed value.
                $mepr_key           = isset($_POST['mepr_key']) ? sanitize_text_field(wp_unslash($_POST['mepr_key'])) : '';

                $user = new MeprUser();
                $user->load_user_data_by_login($mepr_screenname);

                if ($user->ID) {
                    $user->set_password_and_send_notifications($mepr_key, $mepr_user_password);

                    if (MeprHooks::apply_filters('mepr_auto_login', true, null, $user)) {
                        if (!MeprUtils::is_user_logged_in()) {
                            $wp_user = wp_signon(
                                [
                                    'user_login'    => $mepr_screenname,
                                    'user_password' => $mepr_user_password,
                                ],
                                MeprUtils::is_ssl()
                            );

                            if (!is_wp_error($wp_user)) {
                                MeprUtils::wp_redirect(
                                    MeprHooks::apply_filters(
                                        'mepr_process_login_redirect_url',
                                        $mepr_options->resolved_login_redirect_url(),
                                        $wp_user
                                    )
                                );
                            } else {
                                MeprRequestErrors::set('reset_password', [$wp_user->get_error_message()]);
                            }
                        }
                    }
                } else {
                    MeprRequestErrors::set('reset_password', [__('An Unknown Error Occurred', 'memberpress')]);
                }
            }
        }
    }
}
