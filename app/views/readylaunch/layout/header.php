<?php
defined('ABSPATH') || exit;

/**
 * The layout for authenticated or guest pages
 *
 * @package memberpress-pro-template
 */

?>
<!doctype html>
<html <?php language_attributes(); ?>>

<head>
  <meta charset="<?php bloginfo('charset'); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="profile" href="https://gmpg.org/xfn/11">

  <?php
    MeprHooks::do_action('mepr_rl_enqueue_scripts');
    wp_head(); ?>
</head>

<body <?php body_class(isset($body_classes) ? $body_classes : 'mepr-pro-template mepr-app-layout'); ?>>
  <?php wp_body_open(); ?>
  <div id="page" class="site app-layout">
    <header id="masthead" class="site-header <?php echo isset($is_account_page) ? 'account-header' : '' ?>">
      <div class="site-branding">
        <?php if (! empty($logo)) : ?>
          <a href="<?php echo esc_url(home_url()); ?>"><img class="site-branding__logo"
              src="<?php echo esc_url($logo); ?>" alt="<?php echo esc_attr($logo_alt); ?>" /></a>
        <?php else : ?>
          <a class="site-branding__title" href="<?php echo esc_url(home_url()); ?>"><?php echo esc_html(get_bloginfo('name', 'display')); ?></a>
        <?php endif; ?>
      </div><!-- .site-branding -->

      <div class="mepr-header-actions">
        <?php if (MeprOptions::cart_enabled()) : ?>
            <?php MeprView::render('/readylaunch/layout/currency-switcher'); ?>
            <?php MeprView::render('/readylaunch/layout/cart-icon', get_defined_vars()); ?>
        <?php endif; ?>

        <?php if ($user) : ?>
          <div class="profile-menu">
            <div class="profile-menu__button-group">
              <button type="button" class="profile-menu__button --is-tablet" id="user-menu-button"
                aria-expanded="false" aria-haspopup="true">
                <img class="profile-menu__avatar"
                  src="<?php echo esc_url(get_avatar_url($user->ID, ['size' => '51'])) ?>"
                  alt="">

                <div class="profile-menu__text">
                  <span>
                    <?php echo esc_html($user->full_name()); ?>
                  </span>
                  <span class="profile-menu__text--small"><?php echo esc_html($user->user_email); ?></span>
                </div>

                <svg class="profile-menu__arrow_down" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"
                  fill="currentColor" aria-hidden="true">
                  <path fill-rule="evenodd"
                    d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                    clip-rule="evenodd"></path>
                </svg>
              </button>

              <button class="profile-menu__button --is-mobile">
                <svg xmlns="http://www.w3.org/2000/svg" class="profile-menu__hamburger" fill="none" viewBox="0 0 24 24"
                  stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                </svg>
              </button>

              <div class="profile-menu__dropdown dropdown">
                <a class="profile-menu__dropdown-item dropdown__item"
                  href="<?php echo esc_url($account_url); ?>"><?php echo esc_html_x('Account', 'ui', 'memberpress'); ?></a>
                <a class="profile-menu__dropdown-item dropdown__item"
                  href="<?php echo esc_url($change_password_url); ?>"><?php echo esc_html_x('Change Password', 'ui', 'memberpress'); ?></a>
                <a class="profile-menu__dropdown-item dropdown__item"
                  href="<?php echo esc_url($logout_url); ?>"><?php echo esc_html_x('Logout', 'ui', 'memberpress'); ?></a>
              </div>

            </div>
          </div>
        <?php else : ?>
            <?php $login_url = isset($mepr_options) ? $mepr_options->login_page_url() : wp_login_url(); ?>
          <a href="<?php echo esc_url($login_url); ?>" class="mepr-header-login-link">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
              <circle cx="12" cy="7" r="4"/>
            </svg>
            <span><?php echo esc_html_x('Log In', 'ui', 'memberpress'); ?></span>
          </a>
        <?php endif; ?>
      </div><!-- .mepr-header-actions -->

    </header><!-- #masthead -->