<?php defined('ABSPATH') || exit; ?>
<div class="mp_wrapper">
<?php if (!empty($unauth->excerpt)) : ?>
  <div class="mepr-unauthorized-excerpt">
    <?php
    echo wp_kses($unauth->excerpt, MeprAppHelper::kses_allowed_tags());
    ?>
  </div>
<?php endif; ?>
<div class="mepr-paywall-overlay">
  <div class="mepr-paywall-container">
    <?php if (!empty($unauth->message)) : ?>
      <div class="mepr-unauthorized-message">
        <?php echo wp_kses_post($unauth->message); ?>
      </div>
    <?php endif; ?>
    <?php if (!MeprUtils::is_user_logged_in()) : ?>
      <div class="mepr-login-form-wrap">
        <?php if ($show_login) : ?>
            <?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Login form markup comes from the trusted login form filter. ?>
        <?php elseif (is_singular()) : // Let's not show the annoying login link on non singular pages. ?>
        <span class="mepr-login-link"><a href="<?php echo esc_url($mepr_options->login_page_url()); ?>"><?php echo esc_html(MeprHooks::apply_filters('mepr_unauthorized_login_link_text', _x('Login', 'ui', 'memberpress'))); ?></a></span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    </div>
  </div>
</div>
