<?php

/**
 * Cart checkout outer wrapper — wizard or single-page mode.
 *
 * Variables available:
 *   $session        (MeprCartSession)
 *   $items          (array)   — cart items keyed by product_id
 *   $steps          (array)   — active step array from get_checkout_steps()
 *   $checkout_mode  (string)  — 'wizard' or 'single'
 *   $current_step_id (string) — ID of step to restore to
 *   $checkout_data  (array)   — persisted checkout form data
 *   $subtotal       (float)
 *   $shipping_total (float)
 *   $grand_total    (float)
 *   $stripe_key     (string)
 *   $nonce          (string)
 *   $cart_url       (string)
 *   $thankyou_url   (string)
 *   $options        (MeprOptions)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$has_unavailable_items = $has_unavailable_items ?? false;
$unpurchasable_message = $unpurchasable_message ?? false;
$purchase_blocked      = (bool) $unpurchasable_message;

// Trashed/deleted products: checkout cannot continue — full-page notice only.
if ($has_unavailable_items) {
    echo wp_kses(
        MeprView::get_string('/readylaunch/cart-checkout/unavailable-notice', ['cart_url' => $cart_url]),
        MeprAppHelper::kses_form_tags()
    );
    return;
}

$is_wizard          = ( $checkout_mode !== 'single' );
$step_ids           = array_column($steps, 'id');
$current_step_index = array_search($current_step_id, $step_ids, true);
if ($current_step_index === false) {
    $current_step_index = 0;
}

$mode_class = $is_wizard ? 'mepr-cart-checkout--wizard' : 'mepr-cart-checkout--single';

// Encode checkout_data for JS restoration.
$checkout_data_json = wp_json_encode($checkout_data);
?>

<div
    id="mepr-cart-checkout-form"
    class="mepr-cart-checkout <?php echo esc_attr($mode_class); ?>"
    data-steps="<?php echo esc_attr(implode(',', $step_ids)); ?>"
    data-mode="<?php echo esc_attr($checkout_mode); ?>"
    data-current-step="<?php echo esc_attr($current_step_index); ?>"
    data-checkout='<?php echo esc_attr($checkout_data_json); ?>'
    data-nonce="<?php echo esc_attr($nonce); ?>"
    data-cart-url="<?php echo esc_url($cart_url); ?>"
    data-thankyou-url="<?php echo esc_url($thankyou_url); ?>"
    <?php if ($purchase_blocked) : ?>
    data-purchase-blocked="1"
    <?php endif; ?>
>

    <h1 class="mepr-checkout-sr-only"><?php esc_html_e('Checkout', 'memberpress'); ?></h1>

    <?php if ($is_wizard && !empty($steps)) : ?>
    <!-- Progress bar — wizard mode only -->
    <div class="mepr-checkout-progress" role="navigation" aria-label="<?php esc_attr_e('Checkout steps', 'memberpress'); ?>">
        <?php foreach ($steps as $index => $step) :
            $step_class = 'mepr-checkout-progress__step';
            if ($index < $current_step_index) {
                $step_class .= ' is-complete';
            } elseif ($index === $current_step_index) {
                $step_class .= ' is-active';
            }
            ?>
        <div class="<?php echo esc_attr($step_class); ?>"
             data-step-id="<?php echo esc_attr($step['id']); ?>"
             data-step-index="<?php echo esc_attr($index); ?>"
             <?php if ($index === $current_step_index) : ?>
             aria-current="step"
             <?php endif; ?>
             <?php if ($index < $current_step_index) :
                    ?>role="button" tabindex="0" aria-label="<?php
                    // Translators: %s: checkout step label.
                    echo esc_attr(sprintf(__('%s, completed — click to go back', 'memberpress'), $step['label']));
?>"<?php
             endif; ?>>
            <span class="mepr-checkout-progress__number" aria-hidden="true"><?php echo esc_html($index + 1); ?></span>
            <span class="mepr-checkout-progress__label"><?php echo esc_html($step['label']); ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($purchase_blocked) : ?>
    <div class="mepr-checkout-purchase-blocked" role="alert">
        <div class="mepr-checkout-purchase-blocked__icon" aria-hidden="true">
            <svg width="15" height="13" viewBox="0 0 15 13" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
                <path d="M8.87886e-05 12.2727L7.2231 -2.30074e-05L14.4461 12.2727H8.87886e-05ZM7.2231 10.8984C7.49654 10.8984 7.72914 10.8025 7.9209 10.6108C8.11621 10.4155 8.21387 10.1811 8.21387 9.90765C8.21387 9.63421 8.11621 9.40161 7.9209 9.20985C7.72914 9.01454 7.49654 8.91688 7.2231 8.91688C6.94966 8.91688 6.71529 9.01454 6.51998 9.20985C6.32821 9.40161 6.23233 9.63421 6.23233 9.90765C6.23233 10.1811 6.32821 10.4155 6.51998 10.6108C6.71529 10.8025 6.94966 10.8984 7.2231 10.8984ZM6.57324 7.71305H7.87296L7.96884 4.09089H6.47736L6.57324 7.71305Z" fill="currentColor"/>
            </svg>
        </div>
        <div class="mepr-checkout-purchase-blocked__body">
            <p class="mepr-checkout-purchase-blocked__title">
                <?php esc_html_e('Unable to complete purchase', 'memberpress'); ?>
            </p>
            <p class="mepr-checkout-purchase-blocked__message">
                <?php
                echo wp_kses(
                    sprintf(
                        // Translators: %1$s: opening anchor tag, %2$s: closing anchor tag.
                        __('One or more items in your cart cannot be purchased. Please %1$sreturn to your cart%2$s and remove them before proceeding.', 'memberpress'),
                        '<a href="' . esc_url($cart_url) . '">',
                        '</a>'
                    ),
                    [
                        'a' => [
                            'href' => true,
                        ],
                    ]
                );
                ?>
            </p>
        </div>
    </div>
    <?php endif; ?>

    <!-- Checkout layout: form steps + sidebar -->
    <div class="mepr-checkout-layout">

        <!-- Step containers -->
        <div class="mepr-checkout-steps">

            <?php foreach ($steps as $index => $step) :
                $visible = !$is_wizard || ( $index === $current_step_index );
                ?>
            <div
                class="mepr-checkout-step"
                data-step="<?php echo esc_attr($step['id']); ?>"
                data-step-index="<?php echo esc_attr($index); ?>"
                data-step-view="<?php echo esc_attr($step['view']); ?>"
                data-validate-action="<?php echo esc_attr($step['validate_action'] ?? ''); ?>"
                <?php echo $visible ? '' : 'style="display:none;"'; ?>
            >
                <?php
                $step_vars = array_merge(get_defined_vars(), [
                    'step'          => $step,
                    'step_index'    => $index,
                    'total_steps'   => count($steps),
                    'is_first_step' => ( $index === 0 ),
                    'is_last_step'  => ( $index === count($steps) - 1 ),
                    'step_data'     => isset($checkout_data[$step['id']]) ? $checkout_data[$step['id']] : [],
                ]);
                MeprView::render('/readylaunch/cart-checkout/steps/' . $step['view'], $step_vars);
                ?>
            </div>
            <?php endforeach; ?>

        </div>

        <!-- Invoice sidebar -->
        <?php MeprView::render('/readylaunch/cart-checkout/sidebar', get_defined_vars()); ?>

    </div><!-- /.mepr-checkout-layout -->

    <!-- Step-level error area (above progress bar, for global errors) -->
    <div id="mepr-checkout-step-error" class="mepr-alert mepr-alert--error" style="display:none;" role="alert"></div>

</div><!-- #mepr-cart-checkout-form -->
