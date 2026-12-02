<?php

/**
 * Checkout step: Account
 *
 * For guests: email, password, confirm password fields plus inline login prompt on collision.
 * For logged-in users: read-only account info display.
 *
 * Variables (from form.php $step_vars):
 *   $step          (array)   — step config including 'label'
 *   $step_data     (array)   — persisted data for this step: ['email' => ..., 'first_name' => ..., etc.]
 *   $is_first_step (bool)
 *   $is_last_step  (bool)
 *   $step_index    (int)
 *   $total_steps   (int)
 *   $checkout_mode (string)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$is_logged_in = MeprUtils::is_user_logged_in();
$mepr_checkout_user = $is_logged_in ? wp_get_current_user() : null;
$saved_email  = isset($step_data['email']) ? $step_data['email'] : '';
$saved_fname  = isset($step_data['first_name']) ? $step_data['first_name'] : '';
$saved_lname  = isset($step_data['last_name']) ? $step_data['last_name'] : '';
$step_label   = isset($step['label']) ? $step['label'] : __('Your details', 'memberpress');

$mepr_options                     = MeprOptions::fetch();
$disable_checkout_password_fields = (bool) $mepr_options->disable_checkout_password_fields;
?>

<div class="mepr-checkout-step__inner">

    <h2 class="mepr-checkout-step__title"><?php echo esc_html($step_label); ?></h2>

    <?php if ($is_logged_in && $mepr_checkout_user) : ?>
        <!-- Logged-in state: read-only -->
        <div class="mepr-checkout-account--logged-in">
            <p class="mepr-checkout-account__logged-in-msg">
                <?php
                printf(
                    // Translators: %s: the user's display name.
                    esc_html__('Logged in as %s', 'memberpress'),
                    '<strong>' . esc_html($mepr_checkout_user->display_name) . '</strong>'
                );
                ?>
            </p>
            <div class="mepr-checkout-field mepr-checkout-field--readonly">
                <label class="mepr-checkout-label"><?php esc_html_e('Email', 'memberpress'); ?></label>
                <div class="mepr-checkout-readonly-value"><?php echo esc_html($mepr_checkout_user->user_email); ?></div>
                <input type="hidden" name="account[email]" value="<?php echo esc_attr($mepr_checkout_user->user_email); ?>" />
            </div>
            <div class="mepr-checkout-field mepr-checkout-field--readonly">
                <label class="mepr-checkout-label"><?php esc_html_e('Name', 'memberpress'); ?></label>
                <div class="mepr-checkout-readonly-value">
                    <?php echo esc_html(trim($mepr_checkout_user->first_name . ' ' . $mepr_checkout_user->last_name) ?: $mepr_checkout_user->display_name); ?>
                </div>
                <input type="hidden" name="account[first_name]" value="<?php echo esc_attr($mepr_checkout_user->first_name); ?>" />
                <input type="hidden" name="account[last_name]" value="<?php echo esc_attr($mepr_checkout_user->last_name); ?>" />
            </div>
        </div>

    <?php else : ?>
        <!-- Guest state: email, password, confirm password -->
        <div class="mepr-checkout-account--guest">

            <?php
            // Name fields honor the legacy "Name Fields" settings: Show displays them,
            // Require makes them mandatory (require implies show, matching the signup form).
            $mepr_show_names    = $mepr_options->show_fname_lname || $mepr_options->require_fname_lname;
            $mepr_require_names = (bool) $mepr_options->require_fname_lname;
            ?>
            <?php if ($mepr_show_names) : ?>
            <div class="mepr-checkout-field">
                <label class="mepr-checkout-label" for="mepr-account-first-name">
                    <?php esc_html_e('First Name', 'memberpress'); ?><?php echo $mepr_require_names ? ' <span class="mepr-required" aria-hidden="true">*</span>' : ''; ?>
                </label>
                <input
                    type="text"
                    id="mepr-account-first-name"
                    name="account[first_name]"
                    class="mepr-checkout-input"
                    value="<?php echo esc_attr($saved_fname); ?>"
                    autocomplete="given-name"
                    <?php echo $mepr_require_names ? 'required' : ''; ?>
                />
                <div class="mepr-checkout-field__error" id="mepr-account-first-name-error" style="display:none;"></div>
            </div>

            <div class="mepr-checkout-field">
                <label class="mepr-checkout-label" for="mepr-account-last-name">
                    <?php esc_html_e('Last Name', 'memberpress'); ?><?php echo $mepr_require_names ? ' <span class="mepr-required" aria-hidden="true">*</span>' : ''; ?>
                </label>
                <input
                    type="text"
                    id="mepr-account-last-name"
                    name="account[last_name]"
                    class="mepr-checkout-input"
                    value="<?php echo esc_attr($saved_lname); ?>"
                    autocomplete="family-name"
                    <?php echo $mepr_require_names ? 'required' : ''; ?>
                />
                <div class="mepr-checkout-field__error" id="mepr-account-last-name-error" style="display:none;"></div>
            </div>
            <?php endif; ?>

            <div class="mepr-checkout-field">
                <label class="mepr-checkout-label" for="mepr-account-email">
                    <?php esc_html_e('Email', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
                </label>
                <input
                    type="email"
                    id="mepr-account-email"
                    name="account[email]"
                    class="mepr-checkout-input"
                    value="<?php echo esc_attr($saved_email); ?>"
                    autocomplete="email"
                    required
                />
                <div class="mepr-checkout-field__error" id="mepr-account-email-error" style="display:none;"></div>
            </div>

            <?php if (!$disable_checkout_password_fields) : ?>
            <div class="mepr-checkout-field">
                <label class="mepr-checkout-label" for="mepr-account-password">
                    <?php esc_html_e('Password', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
                </label>
                <div class="mepr-checkout-password-wrap">
                    <input
                        type="password"
                        id="mepr-account-password"
                        name="account[password]"
                        class="mepr-checkout-input mepr-password"
                        autocomplete="new-password"
                        minlength="6"
                        required
                    />
                    <button
                        type="button"
                        class="mepr-checkout-toggle-pw"
                        aria-label="<?php esc_attr_e('Toggle password visibility', 'memberpress'); ?>"
                        data-target="mepr-account-password"
                    >
                        <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                    </button>
                </div>
                <div class="mepr-checkout-field__hint"><?php esc_html_e('Minimum 6 characters', 'memberpress'); ?></div>
                <?php
                // The strength meter subscribes to this action when a minimum strength is
                // configured (legacy MeprZxcvbnCtrl) — same hook the signup form fires.
                MeprHooks::do_action('mepr_after_password_fields');
                ?>
                <div class="mepr-checkout-field__error" id="mepr-account-password-error" style="display:none;"></div>
            </div>

            <div class="mepr-checkout-field">
                <label class="mepr-checkout-label" for="mepr-account-password-confirm">
                    <?php esc_html_e('Confirm Password', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
                </label>
                <div class="mepr-checkout-password-wrap">
                    <input
                        type="password"
                        id="mepr-account-password-confirm"
                        name="account[password_confirm]"
                        class="mepr-checkout-input"
                        autocomplete="new-password"
                        required
                    />
                    <button
                        type="button"
                        class="mepr-checkout-toggle-pw"
                        aria-label="<?php esc_attr_e('Toggle password visibility', 'memberpress'); ?>"
                        data-target="mepr-account-password-confirm"
                    >
                        <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                    </button>
                </div>
                <div class="mepr-checkout-field__error" id="mepr-account-password-confirm-error" style="display:none;"></div>
            </div>
            <?php endif; // !$disable_checkout_password_fields ?>

            <?php if ($mepr_options->enable_math_captcha) : ?>
                <?php // Anti-bot guard for guest account creation — the same math captcha as the legacy signup form. ?>
            <div class="mepr-checkout-field mepr-checkout-captcha">
                <?php MeprCtrlFactory::fetch('MeprMathCaptchaCtrl')->render_field(); ?>
                <div class="mepr-checkout-field__error" id="mepr_math_quiz-error" style="display:none;"></div>
            </div>
            <?php endif; ?>

            <!-- Inline login prompt — shown via JS when email collision is detected -->
            <div class="mepr-checkout-login-prompt" id="mepr-checkout-login-prompt" style="display:none;" role="alert">
                <div class="mepr-checkout-login-prompt__inner">
                    <p class="mepr-checkout-login-prompt__msg">
                        <?php esc_html_e('An account with this email already exists. Please log in to continue.', 'memberpress'); ?>
                    </p>
                    <div class="mepr-checkout-field">
                        <label class="mepr-checkout-label" for="mepr-inline-login-email">
                            <?php esc_html_e('Email', 'memberpress'); ?>
                        </label>
                        <input
                            type="email"
                            id="mepr-inline-login-email"
                            name="login[email]"
                            class="mepr-checkout-input"
                            autocomplete="email"
                        />
                    </div>
                    <div class="mepr-checkout-field">
                        <label class="mepr-checkout-label" for="mepr-inline-login-password">
                            <?php esc_html_e('Password', 'memberpress'); ?>
                        </label>
                        <input
                            type="password"
                            id="mepr-inline-login-password"
                            name="login[password]"
                            class="mepr-checkout-input"
                            autocomplete="current-password"
                        />
                    </div>
                    <div class="mepr-checkout-field__error" id="mepr-inline-login-error" style="display:none;"></div>
                    <button
                        type="button"
                        class="mepr-btn mepr-btn--primary mepr-checkout-inline-login-btn"
                        id="mepr-inline-login-btn"
                    >
                        <?php esc_html_e('Log In', 'memberpress'); ?>
                    </button>
                </div>
            </div>

        </div><!-- /.mepr-checkout-account--guest -->

    <?php endif; ?>

</div><!-- /.mepr-checkout-step__inner -->

<?php if ($checkout_mode !== 'single') : ?>
<!-- Step navigation -->
<div class="mepr-checkout-step__nav">
    <?php if (!$is_first_step) : ?>
    <button type="button" class="mepr-btn mepr-btn--secondary mepr-checkout-back">
        <?php esc_html_e('Back', 'memberpress'); ?>
    </button>
    <?php endif; ?>

    <button type="button" class="mepr-btn mepr-btn--primary mepr-checkout-next">
        <?php esc_html_e('Continue', 'memberpress'); ?>
    </button>
</div>
<?php endif; ?>
