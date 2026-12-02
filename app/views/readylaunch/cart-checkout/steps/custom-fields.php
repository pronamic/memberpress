<?php

/**
 * Checkout step: Custom Fields (Your Details / admin-configured custom step)
 *
 * Renders checkout-visible custom fields assigned to this step.
 *
 * Variables (from form.php $step_vars):
 *   $step          (array)   — step config including 'label' and optional 'field_keys'
 *   $step_data     (array)   — persisted data for this step
 *   $is_first_step (bool)
 *   $is_last_step  (bool)
 *   $step_index    (int)
 *   $total_steps   (int)
 *   $checkout_mode (string)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$step_label   = isset($step['label']) ? $step['label'] : __('Your Details', 'memberpress');
$field_keys   = isset($step['field_keys']) && is_array($step['field_keys']) ? $step['field_keys'] : [];
$mepr_options = MeprOptions::fetch();

// Determine the current user for pre-filling saved values.
$logged_in = MeprUtils::is_user_logged_in();
$user      = $logged_in ? MeprUtils::get_currentuserinfo() : null;

$unique_suffix = '-checkout';

// Collect checkout-visible fields for this step (Show at Checkout / show_on_signup).
$fields_to_render = [];
foreach ($mepr_options->custom_fields as $line) {
    if (!MeprCheckoutStepsHelper::is_checkout_custom_field_visible($line)) {
        continue;
    }

    // If field_keys are specified, only render fields in this step's assignment.
    if (!empty($field_keys) && !in_array($line->field_key, $field_keys, true)) {
        continue;
    }

    $fields_to_render[] = $line;
}
?>

<div class="mepr-checkout-step__inner">

    <?php if ($checkout_mode !== 'single') : ?>
    <h2 class="mepr-checkout-step__title"><?php echo esc_html($step_label); ?></h2>
    <?php endif; ?>

    <?php foreach ($fields_to_render as $line) : ?>
        <?php
        // Pre-fill from persisted step data, then from usermeta for logged-in users.
        if (isset($step_data[$line->field_key]) && $step_data[$line->field_key] !== '') {
            $value = $step_data[$line->field_key];
        } elseif ($user) {
            $value = get_user_meta($user->ID, $line->field_key, true);
        } else {
            $value = '';
        }
        MeprView::render('/readylaunch/cart-checkout/partials/custom-field', compact('line', 'value', 'unique_suffix'));
        ?>
    <?php endforeach; ?>

    <?php if (empty($fields_to_render)) : ?>
    <p class="mepr-checkout-step__empty"><?php esc_html_e('No additional information required.', 'memberpress'); ?></p>
    <?php endif; ?>

    <?php MeprHooks::do_action('mepr_cart_checkout_custom_fields', $step, $step_data); ?>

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
