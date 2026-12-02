<?php

/**
 * Partial: a single cart-checkout custom field.
 *
 * Cart-styled wrapper (.mepr-checkout-field) around the shared field input renderer, so the
 * Account step (signup fields) and the Your-Details step (checkout fields) render identically.
 *
 * Variables:
 *   $line          (object) — the custom field definition
 *   $value         (string) — current/pre-filled value
 *   $unique_suffix (string) — id suffix to keep field ids unique per step
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}
?>
<div class="mepr-checkout-field">
    <?php if ($line->field_type !== 'checkbox') : ?>
    <label class="mepr-checkout-label" for="<?php echo esc_attr($line->field_key . $unique_suffix); ?>">
        <?php echo esc_html(stripslashes($line->field_name)); ?>
        <?php if ($line->required) : ?>
            <span class="mepr-required" aria-hidden="true">*</span>
        <?php endif; ?>
    </label>
    <?php endif; ?>
    <?php
    echo wp_kses(
        MeprUsersHelper::render_custom_field($line, $value, [], $unique_suffix),
        MeprAppHelper::kses_form_tags()
    );
    ?>
    <div class="mepr-checkout-field__error" id="<?php echo esc_attr($line->field_key); ?>-error" style="display:none;"></div>
</div>
