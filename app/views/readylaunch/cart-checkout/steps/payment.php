<?php

/**
 * Checkout step: Payment
 *
 * Variables (injected by MeprCartCheckoutCtrl::maybe_render_cart_checkout):
 *   $step_data            (array)
 *   $grand_total          (float)
 *   $totals               (array)
 *   $is_first_step        (bool)
 *   $is_last_step         (bool)
 *   $step_index           (int)
 *   $total_steps          (int)
 *   $checkout_mode        (string)
 *   $options              (MeprOptions)
 *   $items                (array)
 *   $order_bumps          (array)
 *   $mandatory_bump_ids   (array)
 *   $is_logged_in         (bool)   — pre-computed by controller
 *   $has_recurring        (bool)   — pre-computed by controller
 *   $saved_methods        (array)  — pre-computed by controller
 *   $default_method       (array|null)
 *   $currency_symbol      (string)
 *   $available_gateways   (array)  — [{id, key, label, stripe_key, manually_complete, offline_payment_desc}]
 *   $free_without_gateway (bool)   — no gateway is configured and the cart is free (nothing due now or at renewal)
 *   $signup_fields_html   (string) — pre-rendered by controller; email add-on opt-in markup (trusted hook output, printed unescaped)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$has_multiple_gateways  = count($available_gateways) > 1;
$no_gateways            = empty($available_gateways);
$default_gateway        = !$no_gateways ? $available_gateways[0] : null;
$total_formatted        = MeprAppHelper::format_currency($grand_total, true, false, false, MeprCurrencyService::get_active_currency());
$purchase_blocked       = !empty($unpurchasable_message);
$free_without_gateway   = $no_gateways && !empty($free_without_gateway);
$can_manage_payments    = current_user_can('manage_options');
?>

<div class="mepr-checkout-step__inner"
    data-default-gateway-id="<?php echo esc_attr($default_gateway ? $default_gateway['id'] : ''); ?>"
    data-default-gateway-key="<?php echo esc_attr($default_gateway ? $default_gateway['key'] : ''); ?>"
    <?php echo $no_gateways ? 'data-no-gateways="1"' : ''; ?>
>

    <h2 class="mepr-checkout-step__title"><?php esc_html_e('Payment', 'memberpress'); ?></h2>

    <?php if ($no_gateways) : ?>
    <!-- No cart-supported gateway configured. Hidden while the cart is free; JS toggles it when the total changes. -->
    <div class="mepr-payment-notice" id="mepr-no-gateway-notice" <?php echo $free_without_gateway ? 'style="display:none;"' : ''; ?>>
        <div class="mepr-payment-notice__icon" aria-hidden="true">
            <svg width="15" height="13" viewBox="0 0 15 13" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
                <path d="M8.87886e-05 12.2727L7.2231 -2.30074e-05L14.4461 12.2727H8.87886e-05ZM7.2231 10.8984C7.49654 10.8984 7.72914 10.8025 7.9209 10.6108C8.11621 10.4155 8.21387 10.1811 8.21387 9.90765C8.21387 9.63421 8.11621 9.40161 7.9209 9.20985C7.72914 9.01454 7.49654 8.91688 7.2231 8.91688C6.94966 8.91688 6.71529 9.01454 6.51998 9.20985C6.32821 9.40161 6.23233 9.63421 6.23233 9.90765C6.23233 10.1811 6.32821 10.4155 6.51998 10.6108C6.71529 10.8025 6.94966 10.8984 7.2231 10.8984ZM6.57324 7.71305H7.87296L7.96884 4.09089H6.47736L6.57324 7.71305Z" fill="currentColor"/>
            </svg>
        </div>
        <div class="mepr-payment-notice__body">
            <?php if ($can_manage_payments) : ?>
            <p class="mepr-payment-notice__title">
                <?php esc_html_e('No payment method available', 'memberpress'); ?>
            </p>
            <p class="mepr-payment-notice__message">
                <?php
                printf(
                    // Translators: %1$s: opening link tag to the Payments settings, %2$s: closing link tag.
                    esc_html__('No payment method is set up for cart checkout, so visitors cannot pay. %1$sAdd a payment method in the Payments settings%2$s. To try checkout without a live processor, add the Offline Payment gateway for testing.', 'memberpress'),
                    '<a href="' . esc_url(admin_url('admin.php?page=memberpress-options#mepr-integration')) . '">',
                    '</a>'
                );
                ?>
            </p>
            <?php else : ?>
            <p class="mepr-payment-notice__message">
                <?php esc_html_e("Payments aren't available right now. Please contact the site owner.", 'memberpress'); ?>
            </p>
            <?php endif; ?>
        </div>
    </div>
    <?php else : ?>
    <!-- Gateway selector — shown only when multiple methods are configured -->
        <?php if ($has_multiple_gateways) : ?>
    <div class="mepr-gateway-selector" id="mepr-gateway-selector">
        <h3 class="mepr-gateway-selector__heading"><?php esc_html_e('Payment Method', 'memberpress'); ?></h3>
        <div class="mepr-gateway-selector__options">
            <?php foreach ($available_gateways as $i => $gw) : ?>
            <label class="mepr-gateway-option">
                <input
                    type="radio"
                    name="mepr_gateway_id"
                    class="mepr-gateway-radio"
                    value="<?php echo esc_attr($gw['id']); ?>"
                    data-gateway-key="<?php echo esc_attr($gw['key']); ?>"
                    <?php checked($i === 0); ?>
                />
                <span class="mepr-gateway-option__label"><?php echo esc_html($gw['label']); ?></span>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
        <?php endif; ?>

    <!-- Saved payment methods (Stripe only — returning users with saved cards) -->
        <?php
        $show_saved_initially = !empty($saved_methods) && $default_gateway && $default_gateway['key'] === 'stripe';
        ?>
        <?php if (!empty($saved_methods)) : ?>
    <div id="mepr-saved-methods-wrapper" <?php echo $show_saved_initially ? '' : 'style="display:none;"'; ?>>
    <div class="mepr-saved-methods" id="mepr-saved-payment-methods">
        <h3 class="mepr-saved-methods__heading"><?php esc_html_e('Saved Card', 'memberpress'); ?></h3>

            <?php if ($default_method) : ?>
        <div class="mepr-saved-method-default" id="mepr-saved-method-default">
            <span class="mepr-card-brand"><?php echo esc_html(ucfirst($default_method['brand'])); ?></span>
            <span class="mepr-card-last4">
                <?php
                // Translators: %s: card last-4 digits.
                printf(esc_html__('ending in %s', 'memberpress'), esc_html($default_method['last4']));
                ?>
            </span>
            <span class="mepr-card-exp"><?php echo esc_html($default_method['exp']); ?></span>
            <a href="#" class="mepr-change-payment-method" id="mepr-change-payment-method">
                <?php esc_html_e('Change', 'memberpress'); ?>
            </a>
        </div>
            <?php endif; ?>

        <div class="mepr-saved-methods-list" id="mepr-saved-methods-list" style="display:none;">
            <?php foreach ($saved_methods as $method) : ?>
            <label class="mepr-saved-method-option">
                <input type="radio" name="saved_payment_method" value="<?php echo esc_attr($method['token']); ?>" <?php checked($method['is_default']); ?> />
                <span class="mepr-card-brand"><?php echo esc_html(ucfirst($method['brand'])); ?></span>
                <span class="mepr-card-last4">
                    <?php
                    // Translators: %s: card last-4 digits.
                    printf(esc_html__('ending in %s', 'memberpress'), esc_html($method['last4']));
                    ?>
                </span>
                <span class="mepr-card-exp"><?php echo esc_html($method['exp']); ?></span>
            </label>
            <?php endforeach; ?>
            <label class="mepr-saved-method-option mepr-saved-method-option--new">
                <input type="radio" name="saved_payment_method" value="new" />
                <span><?php esc_html_e('Use a new payment method', 'memberpress'); ?></span>
            </label>
        </div>
    </div>
    </div><!-- /#mepr-saved-methods-wrapper -->
        <?php endif; ?>

    <!-- Per-gateway UI panels — JS shows the selected one -->
        <?php foreach ($available_gateways as $gw) :
            $is_stripe  = $gw['key'] === 'stripe';
            $is_offline = $gw['key'] === 'offline';
            $is_first   = $default_gateway && $gw['id'] === $default_gateway['id'];
            ?>
    <div
        class="mepr-gateway-panel"
        id="mepr-gateway-panel-<?php echo esc_attr($gw['id']); ?>"
        data-gateway-id="<?php echo esc_attr($gw['id']); ?>"
            <?php echo $is_first ? '' : 'style="display:none;"'; ?>
    >
            <?php if ($is_stripe) : ?>
                <?php $save_card_id = 'mepr-save-payment-method-' . $gw['id']; ?>
        <!-- Stripe Payment Element container — class (not id) so two Stripe accounts can each mount. -->
        <div
            class="mepr-checkout-payment-element-wrap"
                <?php echo empty($saved_methods) ? '' : 'style="display:none;"'; ?>
        >
            <div class="mepr-stripe-payment-element">
                <div class="mepr-checkout-payment-loading">
                    <span class="mepr-checkout-spinner" aria-hidden="true"></span>
                    <span><?php esc_html_e('Loading payment form...', 'memberpress'); ?></span>
                </div>
            </div>
        </div>

        <!-- Save card checkbox -->
                <?php if ($is_logged_in) : ?>
        <div class="mepr-checkout-field mepr-checkout-field--checkbox mepr-checkout-save-card" style="display:none">
                    <?php if ($has_recurring) : ?>
            <input type="hidden" name="payment[save_card]" value="1" />
            <p class="mepr-save-card-note"><em><?php esc_html_e('Your card will be saved for subscription billing.', 'memberpress'); ?></em></p>
                    <?php else : ?>
            <label class="mepr-checkout-checkbox-label" for="<?php echo esc_attr($save_card_id); ?>">
                <input type="checkbox" id="<?php echo esc_attr($save_card_id); ?>" name="payment[save_card]" class="mepr-checkout-checkbox" value="1" checked />
                        <?php esc_html_e('Save this card for future purchases', 'memberpress'); ?>
            </label>
                    <?php endif; ?>
        </div>
                <?php endif; ?>

            <?php elseif ($is_offline && !empty($gw['offline_payment_desc'])) : ?>
        <!-- Offline gateway: render the admin-configured Description only (mirrors legacy
             spc_payment_fields()). No hardcoded copy — if the admin leaves the Description
             empty, nothing is shown. -->
        <div class="mepr-checkout-offline-desc">
                <?php echo wp_kses_post($gw['offline_payment_desc']); ?>
        </div>
            <?php endif; ?>
    </div>
        <?php endforeach; ?>

    <?php endif; // End else (gateways available). ?>

    <!-- Payment errors -->
    <div id="mepr-cart-payment-errors" class="mepr-alert mepr-alert--error" style="display:none;" role="alert" aria-live="assertive"></div>

    <?php if ($no_gateways) : ?>
    <!-- Shown only while the cart is free; the free checkout still enforces consents server-side. -->
    <div id="mepr-free-checkout-fields" <?php echo $free_without_gateway ? '' : 'style="display:none;"'; ?>>
    <?php endif; ?>

    <!-- Order bumps -->
    <?php if (!empty($order_bumps)) : ?>
    <div id="mepr-cart-order-bumps">
        <h3><?php esc_html_e('Add to your order', 'memberpress'); ?></h3>
            <?php foreach ($order_bumps as $bump) :
                $is_mandatory = in_array((int) $bump->ID, $mandatory_bump_ids, true);
                MeprView::render('/readylaunch/cart-checkout/order-bump-card', [
                    'bump_product' => $bump,
                    'is_mandatory' => $is_mandatory,
                    'is_checked'   => $is_mandatory,
                ]);
            endforeach; ?>
    </div>
    <?php else : ?>
    <div id="mepr-cart-order-bumps"></div>
    <?php endif; ?>

    <?php do_action('mepr_cart_checkout_payment_fields', $step_data); ?>

    <?php
    // Terms of Service / Privacy Policy acceptance — same settings and field names as the
    // legacy registration form, enforced server-side before any charge.
    $mepr_consent_options = MeprOptions::fetch();
    $mepr_privacy_link    = MeprAppHelper::privacy_policy_page_link();
    ?>
    <?php if ($mepr_consent_options->require_tos) : ?>
    <div class="mepr-checkout-field mepr-checkout-field--checkbox mepr-checkout-consent">
      <label class="mepr-checkout-checkbox-label" for="mepr_agree_to_tos">
        <input type="checkbox" id="mepr_agree_to_tos" name="mepr_agree_to_tos" class="mepr-checkout-checkbox" value="1" />
        <span><a href="<?php echo esc_url(stripslashes($mepr_consent_options->tos_url)); ?>" target="_blank" rel="noopener noreferrer"><?php echo wp_kses_post(stripslashes($mepr_consent_options->tos_title)); ?></a> <span class="mepr-required" aria-hidden="true">*</span></span>
      </label>
    </div>
    <?php endif; ?>

    <?php if ($mepr_consent_options->require_privacy_policy && $mepr_privacy_link) : ?>
    <div class="mepr-checkout-field mepr-checkout-field--checkbox mepr-checkout-consent">
      <label class="mepr-checkout-checkbox-label" for="mepr_agree_to_privacy_policy">
        <input type="checkbox" id="mepr_agree_to_privacy_policy" name="mepr_agree_to_privacy_policy" class="mepr-checkout-checkbox" value="1" />
        <span><?php echo wp_kses_post(preg_replace('/%(.*)%/', '<a href="' . esc_url($mepr_privacy_link) . '" target="_blank">$1</a>', $mepr_consent_options->privacy_policy_title)); ?> <span class="mepr-required" aria-hidden="true">*</span></span>
      </label>
    </div>
    <?php endif; ?>

    <?php if (!empty($signup_fields_html)) : // Email add-on opt-ins, after the consents as on the registration form. ?>
    <div class="mepr-checkout-signup-fields">
        <?php
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-on opt-in fields are trusted hook markup.
        echo $signup_fields_html;
        ?>
    </div>
    <?php endif; ?>

    <?php if ($no_gateways) : ?>
    </div><!-- /#mepr-free-checkout-fields -->
    <?php endif; ?>

</div><!-- /.mepr-checkout-step__inner -->

<div class="mepr-checkout-step__nav">
    <?php if (!$is_first_step && $checkout_mode !== 'single') : ?>
    <button type="button" class="mepr-btn mepr-btn--secondary mepr-checkout-back">
        <?php esc_html_e('Back', 'memberpress'); ?>
    </button>
    <?php endif; ?>

    <?php if (!$no_gateways) : ?>
    <button
        type="button"
        id="mepr-cart-place-order"
        class="mepr-btn mepr-btn--primary mepr-btn--place-order"
        <?php if ($purchase_blocked) : ?>
        disabled
        aria-disabled="true"
        <?php endif; ?>
    >
        <?php esc_html_e('Pay', 'memberpress'); ?>
        <span class="mepr-cart-total-amount"><?php echo esc_html($total_formatted); ?></span>
    </button>
    <?php else : ?>
    <!-- Free cart without a gateway: the built-in free checkout. Hidden until the server confirms a free total. -->
    <button
        type="button"
        id="mepr-free-checkout-btn"
        class="mepr-btn mepr-btn--primary mepr-free-checkout-btn"
        <?php echo $free_without_gateway ? '' : 'style="display:none;"'; ?>
        <?php if ($purchase_blocked) : ?>
        disabled
        aria-disabled="true"
        <?php endif; ?>
    >
        <?php esc_html_e('Complete Order', 'memberpress'); ?>
    </button>
    <?php endif; ?>
</div>
