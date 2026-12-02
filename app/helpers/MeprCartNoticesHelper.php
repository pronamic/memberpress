<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Cart enablement admin notices.
 */
class MeprCartNoticesHelper
{
    /**
     * Show the cart notice for this install's cohort, if any.
     */
    public static function maybe_show_cart_notices()
    {
        if (!MeprUtils::is_logged_in_and_an_admin() || !MeprUtils::is_memberpress_admin_page()) {
            return;
        }

        $mepr_options  = MeprOptions::fetch();
        $cart_on       = MeprOptions::cart_enabled();
        $opt_in_cohort = !empty($mepr_options->cart_opt_in_mode);
        $user_id       = get_current_user_id();

        // Notices print before the options save runs (page callback), so a settings save
        // still reads the pre-save flag here — follow the posted toggle for this request.
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only display check.
        $saving    = MeprUtils::is_post_request() && isset($_POST['mepr_options_nonce']);
        $enabling  = $saving && isset($_POST[$mepr_options->cart_enabled_str]);
        $disabling = $saving && !isset($_POST[$mepr_options->cart_enabled_str]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $show_release = !$cart_on
            && !$enabling
            && $opt_in_cohort
            && !get_option($mepr_options->cart_opted_out_str)
            && !get_user_meta($user_id, 'mepr_dismiss_notice_cart_release', true);

        $show_default_on = false;
        if ($cart_on && !$opt_in_cohort && !$disabling) {
            $show_default_on = !get_user_meta($user_id, 'mepr_dismiss_notice_cart_default_on', true)
                && MeprOptions::can_disable_cart();
        }

        if ($show_release) {
            MeprView::render('/admin/cart_release_notice');
        }

        if ($show_default_on) {
            MeprView::render('/admin/cart_default_on_notice');
        }
    }
}
