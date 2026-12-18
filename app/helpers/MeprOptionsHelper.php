<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprOptionsHelper
{
    /**
     * Wp pages dropdown.
     *
     * @param  string  $field_name The field name.
     * @param  integer $page_id    The page id.
     * @param  string  $auto_page  The auto page.
     * @param  boolean $blank_page The blank page.
     * @return void
     */
    public static function wp_pages_dropdown($field_name, $page_id = 0, $auto_page = '', $blank_page = false)
    {
        $pages            = get_pages() ?: [];
        $selected_page_id = MeprAppCtrl::get_param($field_name, $page_id);

        ?>
      <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" class="mepr-dropdown mepr-pages-dropdown">
        <?php if ($blank_page) : ?>
        <option value=""><?php esc_html_e('None', 'memberpress'); ?></option>
        <?php endif ?>
        <?php if (!empty($auto_page)) { ?>
        <option value="__auto_page:<?php echo esc_attr($auto_page); ?>"><?php esc_html_e('- Auto Create New Page -', 'memberpress'); ?>&nbsp;</option>
        <?php } else { ?>
        <option>&nbsp;</option>
            <?php
        }
        foreach ($pages as $page) {
            $selected = ((int) $selected_page_id === $page->ID) ? ' selected="selected"' : '';
            ?>
          <option value="<?php echo esc_attr($page->ID); ?>" <?php echo esc_attr($selected); ?>><?php echo esc_html($page->post_title); ?>&nbsp;</option>
            <?php
        }
        ?>
      </select>
        <?php

        if ($selected_page_id) {
            $permalink = MeprUtils::get_permalink($selected_page_id);
            ?>
&nbsp;<a href="<?php echo esc_url(admin_url("post.php?post={$selected_page_id}&action=edit")); ?>" target="_blank" class="button"><?php esc_html_e('Edit', 'memberpress'); ?></a>
      <a href="<?php echo esc_url($permalink); ?>" target="_blank" class="button"><?php esc_html_e('View', 'memberpress'); ?></a>
            <?php
        }
    }

    /**
     * Payment types dropdown.
     *
     * @param  string $field_name   The field name.
     * @param  string $payment_type The payment type.
     * @return void
     */
    public static function payment_types_dropdown($field_name, $payment_type)
    {
        $payment_types = [
            'paypal' => __('PayPal', 'memberpress'),
            'manual' => __('Manual', 'memberpress'),
        ];

        $field_value = MeprAppCtrl::get_param($field_name, $payment_type);

        ?>
      <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" class="mepr-dropdown mepr-payment-types-dropdown">
        <?php
        foreach ($payment_types as $curr_type => $curr_label) {
            ?>
          <option value="<?php echo esc_attr($curr_type); ?>" <?php echo ($field_value === $curr_type ? ' selected="selected"' : ''); ?>><?php echo esc_html($curr_label); ?>&nbsp;</option>
            <?php
        }
        ?>
      </select>
        <?php
    }

    /**
     * Payment currencies dropdown.
     *
     * @param  string $field_name       The field name.
     * @param  string $payment_currency The payment currency.
     * @return void
     */
    public static function payment_currencies_dropdown($field_name, $payment_currency)
    {
        $payment_currencies = MeprHooks::apply_filters('mepr_currency_symbols', ['$', 'US$', '£', '€', '¥', ' kr', 'Kn', 'R$', '฿', '₹', 'zł', ' лв', ' Ft', 'Rp', 'R', '₪', '﷼', 'CHF', ' din.', ' дин.', 'KSh', 'RM', 'Rs', 'руб', '₽', 'NT$', 'Mex$', 'P', 'lei', 'JOD', '₺', 'S/.', '₱', 'د.إ', 'Kč', '₦', '₩', 'ل.د', '₫', 'ƒ', 'GH₵', 'S$', 'K', 'CFA', 'USh', 'AED', 'د.م.', 'रु', 'UM']);

        ?>
      <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" class="mepr-dropdown mepr-payment-currencies-dropdown">
        <?php
        foreach ($payment_currencies as $curr_currency) {
            ?>
          <option value="<?php echo esc_attr($curr_currency); ?>" <?php selected(($payment_currency === $curr_currency)); ?>><?php echo esc_html($curr_currency); ?>&nbsp;</option>
            <?php
        }
        ?>
      </select>
        <?php
    }

    /**
     * The currency codes MemberPress accepts.
     *
     * @return array<int, string>
     */
    public static function currency_codes()
    {
        return MeprHooks::apply_filters(
            'mepr_currency_codes',
            [
                'USD',
                'AED',
                'AUD',
                'AWG',
                'BGN',
                'BRL',
                'BWP',
                'CAD',
                'CHF',
                'CLP',
                'CNY',
                'COP',
                'CVE',
                'CZK',
                'DKK',
                'EUR',
                'GBP',
                'GHS',
                'HKD',
                'HRK',
                'HUF',
                'HUN',
                'IDR',
                'ILS',
                'INR',
                'ISK',
                'JOD',
                'JPY',
                'KES',
                'KRW',
                'LYD',
                'MAD',
                'MMK',
                'MRU',
                'MXN',
                'MYR',
                'NGN',
                'NOK',
                'NPR',
                'NZD',
                'PEN',
                'PHP',
                'PKR',
                'PLN',
                'RON',
                'RSD',
                'RUB',
                'SAR',
                'SEK',
                'SGD',
                'THB',
                'TRY',
                'TWD',
                'UGX',
                'VND',
                'XOF',
                'ZAR',
                'ZMW',
            ]
        );
    }

    /**
     * Payment currency code dropdown.
     *
     * @param  string $field_name The field name.
     * @param  string $code       The code.
     * @return void
     */
    public static function payment_currency_code_dropdown($field_name, $code)
    {
        $codes = self::currency_codes();

        ?>
      <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" class="mepr-dropdown mepr-payment-formats-dropdown" data-saved-currency="<?php echo esc_attr($code); ?>">
        <?php
        foreach ($codes as $curr_code) {
            ?>
          <option value="<?php echo esc_attr($curr_code); ?>" <?php selected(($code === $curr_code)); ?>><?php echo esc_html($curr_code); ?>&nbsp;</option>
            <?php
        }
        ?>
      </select>
        <?php
    }

    /**
     * Payment language code dropdown.
     *
     * @param  string $field_name The field name.
     * @param  string $code       The code.
     * @return void
     */
    public static function payment_language_code_dropdown($field_name, $code)
    {
        $codes = MeprHooks::apply_filters('mepr_language_codes', ['US', 'AE', 'AR', 'AU', 'BG', 'BR', 'CH', 'CN', 'CO', 'CZ', 'DE', 'DK', 'EN', 'ES', 'ET', 'FI', 'FR', 'GB', 'HE', 'HR', 'HU', 'ID', 'IS', 'IT', 'JP', 'KR', 'MS', 'MX', 'NL', 'NO', 'NP', 'PE', 'PH', 'PL', 'PT', 'RO', 'RU', 'SE', 'SG', 'SK', 'SR', 'SW', 'TH', 'TN', 'TR', 'TW', 'VI', 'ZA']);

        ?>
      <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" class="mepr-dropdown mepr-language-code-dropdown">
        <?php
        foreach ($codes as $curr_code) {
            ?>
          <option value="<?php echo esc_attr($curr_code); ?>" <?php selected(($code === $curr_code)); ?>><?php echo esc_html($curr_code); ?>&nbsp;</option>
            <?php
        }
        ?>
      </select>
        <?php
    }

    /**
     * Gateways dropdown.
     *
     * @param  string  $field_name   The field name.
     * @param  string  $curr_gateway The current gateway.
     * @param  integer $obj_id       The object id.
     * @return void
     */
    public static function gateways_dropdown($field_name, $curr_gateway, $obj_id)
    {
        $gateways = MeprGatewayFactory::all();

        // Reorder gateways: Stripe first, PayPal Vaulting second.
        $reordered = [];

        if (isset($gateways['MeprStripeGateway'])) {
            $reordered['MeprStripeGateway'] = $gateways['MeprStripeGateway'];
            unset($gateways['MeprStripeGateway']);
        }

        if (isset($gateways['MeprPayPalVaultingGateway'])) {
            $reordered['MeprPayPalVaultingGateway'] = $gateways['MeprPayPalVaultingGateway'];
            unset($gateways['MeprPayPalVaultingGateway']);
        }

        $gateways         = array_merge($reordered, $gateways);
        $selected_gateway = MeprAppCtrl::get_param($field_name, $curr_gateway);
        ?>
        <select name="<?php echo esc_attr($field_name); ?>" id="<?php echo esc_attr($field_name); ?>" data-id="<?php echo esc_attr($obj_id); ?>" class="mepr-dropdown mepr-gateways-dropdown">
        <?php
        // Don't show these gateways anymore to new users.
        $excluded_gateways = [
            'MeprPayPalProGateway',
            'MeprPayPalGateway',
            'MeprAuthorizeGateway',
            'MeprPayPalCommerceGateway',
        ];

        foreach ($gateways as $gateway => $gateway_name) {
            if (in_array($gateway, $excluded_gateways, true)) {
                continue;
            }

            if ($gateway === 'MeprStripeGateway') {
                $gateway_name = __('Stripe (Recommended)', 'memberpress');
            }

            if ($gateway === 'MeprPayPalVaultingGateway') {
                $gateway_name = __('PayPal Complete Payments (Recommended)', 'memberpress');
            }

            if ($gateway === 'MeprPayPalStandardGateway') {
                $gateway_name = __('PayPal Standard (Legacy)', 'memberpress');
            }

            ?>
            <option value="<?php echo esc_attr($gateway); ?>" <?php echo ($selected_gateway === $gateway ? ' selected="selected"' : ''); ?>><?php echo esc_html($gateway_name); ?>&nbsp;</option>
            <?php
        }
        ?>
        </select>
        <?php
    }

    /**
     * Show existing custom fields.
     *
     * @return void
     */
    public static function show_existing_custom_fields()
    {
        $mepr_options = MeprOptions::fetch();
        $blank_line   = [
            (object)[
                'field_key'       => '',
                'field_name'      => '',
                'field_type'      => 'text',
                'default_value'   => '',
                'show_on_signup'  => false,
                'show_in_account' => true,
                'required'        => false,
                'options'         => [],
            ],
        ];

        if (empty($mepr_options->custom_fields)) {
            $mepr_options->custom_fields = $blank_line;
        }

        foreach ($mepr_options->custom_fields as $line) {
            $row_id = (string) wp_rand(1, 100000000);
            MeprView::render('/admin/options/custom-fields/row', get_defined_vars());
        }
    }

    /**
     * Radios for payment methods
     *
     * @param  MeprBaseRealGateway[] $payment_methods The payment methods.
     * @return string Radio HTML
     */
    public static function payment_methods_radios($payment_methods)
    {
        $field_name  = 'mepr_payment_method';
        $radio_html  = '';
        $first       = true;
        $selected_pm = MeprAppCtrl::get_param($field_name, null);

        foreach ($payment_methods as $payment_method) {
            $label = self::payment_method_label($payment_method, $first);

            // This will ensure that the first pm is checked by default.
            if ($first) {
                if ($selected_pm === null) {
                    $selected_pm = $payment_method->id;
                }
                $first = false;
            }

            $classes = ['mepr-form-radio'];

            if ($payment_method instanceof MeprBaseRealGateway) {
                if ($payment_method->can('order-bumps')) {
                    $classes[] = 'mepr-can-order-bumps';
                }

                if ($payment_method->can('multiple-subscriptions')) {
                    $classes[] = 'mepr-can-multiple-subscriptions';
                }
            }

            $radio_html .= MeprView::capture(static function () use ($payment_method, $field_name, $classes, $label, $selected_pm) {
                ?>
            <label class="mepr-payment-option-label payment-option-<?php echo ! empty($payment_method->key) ? esc_attr($payment_method->key) : esc_attr(str_replace(' ', '-', strtolower($payment_method->name))); ?>">
                <input
                    type="radio"
                    name="<?php echo esc_attr($field_name); ?>"
                    class="<?php echo esc_attr(join(' ', $classes)); ?>"
                    value="<?php echo esc_attr($payment_method->id); ?>"
                    data-payment-method-type="<?php echo esc_attr($payment_method->name); ?>"
                        <?php checked($selected_pm, $payment_method->id); ?>
                />
                <?php echo wp_kses($label, MeprAppHelper::kses_allowed_tags()); ?>
            </label>
                <?php
            });
        }

        return $radio_html;
    }

    /**
     * Payment method descriptions and SPC forms
     *
     * @param  MeprBaseRealGateway[] $payment_methods The payment methods.
     * @param  MeprProduct|null      $product         The product.
     * @return string Payment method descriptions and SPC forms HTML
     */
    public static function payment_methods_descriptions($payment_methods, $product = null)
    {
        $field_name   = 'mepr_payment_method';
        $desc_html    = '';
        $first        = true;
        $first_method = reset($payment_methods);
        $selected_pm  = MeprAppCtrl::get_param($field_name, $first_method ? $first_method->id : '');

        foreach ($payment_methods as $payment_method) {
            $desc = '';

            if ($payment_method->use_desc) {
                $desc = wpautop(esc_html(trim(stripslashes($payment_method->desc))));
            }

            $desc  = MeprHooks::apply_filters('mepr_signup_form_payment_description', $desc, $payment_method, $first, $product);
            $first = false;

            if (!empty($desc)) {
                $desc_hidden = $selected_pm === $payment_method->id ? '' : ' mepr-hidden';
                $desc        = MeprView::capture(static function () use (
                    $field_name,
                    $payment_method,
                    $desc_hidden,
                    $desc
                ) {
                    ?>
                <div class="mepr-payment-method <?php echo esc_attr("{$field_name}-{$payment_method->id}"); ?> mepr-payment-method-<?php echo esc_attr($payment_method->key); ?>">
                    <div class="mepr-payment-method-desc-text mp-pm-desc-<?php echo esc_attr($payment_method->id); ?> spc <?php echo esc_attr($desc_hidden); ?>">
                        <?php echo $desc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Description is filtered gateway markup built from sanitized text. ?>
                    </div>
                </div>
                    <?php
                });

                $desc_html .= $desc;
            }
        }

        return $desc_html;
    }

    /**
     * Payment methods icons
     *
     * @param  MeprBaseRealGateway[] $payment_methods The payment methods.
     * @return string Icon HTML
     */
    public static function payment_methods_icons($payment_methods)
    {
        $icons     = [];
        $icon_html = '';
        $first     = true;

        foreach ($payment_methods as $payment_method) {
            $icon = $payment_method->icon;
            $name = $payment_method->name;

            if ($payment_method->use_icon && !empty($icon)) {
                // Ensure icons are unique.
                if (in_array($icon, $icons, true)) {
                    continue;
                }
                $icons[] = $icon;

                $icon       = '<span class="mepr-payment-method-icon"><img src="' . esc_url($icon) . '" alt="' . esc_attr($name) . '" height="32px" /></span>';
                $icon_html .= MeprHooks::apply_filters('mepr_signup_form_payment_icon', $icon, $payment_method, $first);
                $first      = false;
            }
        }

        return $icon_html;
    }

    /**
     * Label for payment method
     *
     * @param  object  $payment_method The payment method.
     * @param  boolean $first          The first.
     * @return string Label HTML
     */
    private static function payment_method_label($payment_method, $first)
    {
        $label = esc_html(trim($payment_method->label));

        if ($payment_method->use_label && !empty($label)) {
            $label = '<span class="mepr-payment-method-label-text">' . esc_html($label) . '</span>';
        } else {
            $label = '';
        }

        return MeprHooks::apply_filters('mepr_signup_form_payment_label', $label, $payment_method, $first);
    }

    /**
     * Payment method description
     *
     * @param  MeprBaseRealGateway $payment_method The payment method.
     * @return string Payment method description HTML
     */
    public static function payment_method_description($payment_method)
    {
        $description = MeprView::capture(static function () use ($payment_method) {
            ?>
        <div class="mepr-payment-method <?php echo esc_attr("mepr_payment_method-$payment_method->id"); ?> mepr-payment-method-<?php echo esc_attr($payment_method->key); ?>">
            <div class="mepr-payment-method-desc-text mp-pm-desc-<?php echo esc_attr($payment_method->id); ?>">
                <?php
                    echo wp_kses(
                        wpautop(trim(wp_unslash($payment_method->desc))),
                        MeprAppHelper::kses_allowed_tags()
                    );
                ?>
            </div>
        </div>
            <?php
        });

        return $description;
    }

    /**
     * Payment methods dropdown.
     *
     * @param  string           $field_name The field name.
     * @param  array            $pms        The payment methods.
     * @param  MeprProduct|null $product    The product.
     * @return string Payment methods dropdown HTML
     */
    public static function payment_methods_dropdown($field_name, $pms = false, $product = null)
    {
        $mepr_options = MeprOptions::fetch();
        $pms          = $pms ? $pms : array_keys($mepr_options->integrations);
        $pms          = MeprHooks::apply_filters('mepr_options_helper_payment_methods', $pms, $field_name, $product);

        if (count($pms) === 0) :
            return false;
        elseif (count($pms) === 1) :
            $pm_id = array_shift($pms);
            $obj   = $mepr_options->payment_method($pm_id);

            if ($obj instanceof MeprBaseRealGateway) :
                $classes = [];

                if ($obj->can('order-bumps')) {
                    $classes[] = 'mepr-can-order-bumps';
                }

                if ($obj->can('multiple-subscriptions')) {
                    $classes[] = 'mepr-can-multiple-subscriptions';
                }
                ?>
          <input type="hidden" name="<?php echo esc_attr($field_name); ?>" value="<?php echo esc_attr($obj->id); ?>"<?php echo count($classes) ? ' class="' . esc_attr(join(' ', $classes)) . '"' : ''; ?> />
                <?php
            else :
                return false;
            endif;
        elseif (count($pms) > 1) :
            ?><div class="mp-form-row <?php echo esc_attr($field_name); ?>-wrapper"><?php
        $first       = true;
        $selected_pm = MeprAppCtrl::get_param($field_name, null);
foreach ($pms as $pm_id) :
    $obj   = $mepr_options->payment_method($pm_id);
    $label = trim($obj->label);
    $desc  = wpautop(wp_kses(trim(wp_unslash($obj->desc)), MeprAppHelper::kses_allowed_tags()));

    // This will ensure that the first pm is checked by default.
    if ($first) {
            $first = false;
        if ($selected_pm === null) {
            $selected_pm = $obj->id;
        }
    }

    if ($obj->use_icon && !empty($obj->icon)) {
        $icon = '<span class="mepr-payment-method-icon"><img src="' . esc_attr($obj->icon) . '" alt="' . esc_attr($label) . '" height="32px" /></span>';
    } else {
        $icon = '';
    }

    if ($obj->use_label && !empty($label)) {
        $label = '<span class="mepr-payment-method-label-text">' . esc_html($label) . '</span>';
    } else {
        $label = '';
    }

            $icon  = MeprHooks::apply_filters('mepr_signup_form_payment_icon', $icon, $obj, $first);
            $label = MeprHooks::apply_filters('mepr_signup_form_payment_label', $label, $obj, $first);
            $desc  = MeprHooks::apply_filters('mepr_signup_form_payment_description', $desc, $obj, $first, $product);

    if ($obj->use_desc && !empty($desc)) {
        $desc_hidden = ($selected_pm === $obj->id ? '' : ' mepr-hidden');
        $desc        = '<div class="mepr-payment-method-desc-text mp-pm-desc-' . esc_attr($obj->id . $desc_hidden) . '">' . $desc . '</div>';
    } else {
        $desc = '';
    }

    if ($obj instanceof MeprBaseRealGateway) :
        $classes = ['mepr-form-radio'];

        if ($obj->can('order-bumps')) {
                $classes[] = 'mepr-can-order-bumps';
        }

        if ($obj->can('multiple-subscriptions')) {
            $classes[] = 'mepr-can-multiple-subscriptions';
        }
        ?>
            <div class="mp-form-row mepr_payment_method">
              <div class="mepr-payment-method <?php echo esc_attr("{$field_name}-{$obj->id}"); ?>">
                <div class="mepr-payment-method-label">
                  <label class="mp-checkbox-field">
                    <input
                      type="radio"
                      name="<?php echo esc_attr($field_name); ?>"
                      class="<?php echo esc_attr(join(' ', $classes)); ?>"
                      value="<?php echo esc_attr($obj->id); ?>"
                      data-payment-method-type="<?php echo esc_attr($obj->name); ?>"
              <?php checked($selected_pm, $obj->id); ?> />
            <?php echo wp_kses($label . $icon, MeprAppHelper::kses_allowed_tags()); ?>
                  </label>
          <?php echo $desc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Description is filtered gateway markup built from sanitized text. ?>
                </div>
              </div>
            </div>
        <?php
    endif;
endforeach;
?></div><?php
        endif;
    }

    /**
     * Format plaintext email.
     *
     * @param  string $text The text.
     * @return string Formatted plaintext email HTML
     */
    public static function format_plaintext_email($text)
    {
        // Don't be alarmed, inline styles are required in emails.
        return '<div id="body" style="width: 600px; background: white; padding: 40px; margin: 0 auto; text-align: left;">' . wpautop(make_clickable($text), true) . '</div>';
    }

    /**
     * Display show excerpts dropdown.
     *
     * @param  string  $excerpt_type_str The excerpt type string.
     * @param  string  $excerpt_type     The excerpt type.
     * @param  string  $excerpt_size_str The excerpt size string.
     * @param  string  $excerpt_size     The excerpt size.
     * @param  boolean $global           The global.
     * @return void
     */
    public static function display_show_excerpts_dropdown($excerpt_type_str, $excerpt_type, $excerpt_size_str, $excerpt_size, $global = false)
    {
        ?>
    <div>
        <?php if ($global) : ?>
        <span><?php esc_html_e('Choose the excerpt type:', 'memberpress'); ?></span>
        <?php else : ?>
        <p><strong><?php esc_html_e('Excerpts:', 'memberpress'); ?></strong></p>
        <?php endif; ?>

        <?php if (!$global) : ?>
        <div class="mepr-sub-pane">
        <?php endif; ?>

        <select id="<?php echo esc_attr($excerpt_type_str); ?>" name="<?php echo esc_attr($excerpt_type_str); ?>">
          <?php if (!$global) : ?>
            <option value="default"<?php selected('default', $excerpt_type); ?>><?php esc_html_e('Default', 'memberpress'); ?></option>
            <option value="hide"<?php selected('hide', $excerpt_type); ?>><?php esc_html_e('Hide', 'memberpress'); ?></option>
          <?php endif; ?>
          <option value="more"<?php selected('more', $excerpt_type); ?>><?php esc_html_e('More Tag', 'memberpress'); ?></option>
          <option value="excerpt"<?php selected('excerpt', $excerpt_type); ?>><?php esc_html_e('Post Excerpt', 'memberpress'); ?></option>
          <option value="custom"<?php selected('custom', $excerpt_type); ?>><?php esc_html_e('Custom', 'memberpress'); ?></option>
        </select>

        <div id="<?php echo esc_attr($excerpt_type_str); ?>-size" class="mepr-hidden">
          <div>&nbsp;</div>
          <i class="mp-icon-level-down-1"></i>
          <?php
            $excerpt_size_input = MeprView::capture(static function () use ($excerpt_size_str, $excerpt_size) {
                ?>
            <input type="text" name="<?php echo esc_attr($excerpt_size_str); ?>" id="<?php echo esc_attr($excerpt_size_str); ?>" size="5" value="<?php echo esc_attr($excerpt_size); ?>" />
                <?php
            }); ?>
          <span>
              <?php
                printf(
                    // Translators: %s: excerpt size input.
                    esc_html__('Show the first %s characters of your content', 'memberpress'),
                    wp_kses($excerpt_size_input, MeprAppHelper::kses_form_tags())
                );
                ?>
          </span>
        </div>

        <?php if (!$global) : ?>
        </div>
        <?php endif; ?>

    </div>
        <?php
    }

    /**
     * Display unauth message dropdown.
     *
     * @param  string $message_type_str The message type string.
     * @param  string $message_type     The message type.
     * @param  string $message_str      The message string.
     * @param  string $message          The message.
     * @return void
     */
    public static function display_unauth_message_dropdown($message_type_str, $message_type, $message_str, $message)
    {
        ?>
    <div>
      <p><strong><?php esc_html_e('Unauthorized Message:', 'memberpress'); ?></strong></p>
      <div class="mepr-sub-pane">
        <select id="<?php echo esc_attr($message_type_str); ?>" name="<?php echo esc_attr($message_type_str); ?>">
          <option value="default"<?php selected('default', $message_type); ?>><?php esc_html_e('Default', 'memberpress'); ?></option>
          <option value="hide"<?php selected('hide', $message_type); ?>><?php esc_html_e('Hide', 'memberpress'); ?></option>
          <option value="custom"<?php selected('custom', $message_type); ?>><?php esc_html_e('Custom', 'memberpress'); ?></option>
        </select>
        <div id="<?php echo esc_attr($message_type_str); ?>-editor" class="mepr-hidden mepr-sub-pane">
          <br/>
          <p class="description"><?php esc_html_e('Enter your custom unauthorized message here:', 'memberpress'); ?></p>
          <?php wp_editor($message, $message_str); ?>
        </div>
      </div>
    </div>
        <?php
    }



    /**
     * Display unauth login dropdown.
     *
     * @param  string $login_str The login string.
     * @param  string $login     The login.
     * @return void
     */
    public static function display_unauth_login_dropdown($login_str, $login)
    {
        ?>
    <div>
      <p><strong><?php esc_html_e('Login Form:', 'memberpress'); ?></strong></p>
      <div class="mepr-sub-pane">
        <select id="<?php echo esc_attr($login_str); ?>" name="<?php echo esc_attr($login_str); ?>">
          <option value="default"<?php selected('default', $login); ?>><?php esc_html_e('Default', 'memberpress'); ?></option>
          <option value="show"<?php selected('show', $login); ?>><?php esc_html_e('Show', 'memberpress'); ?></option>
          <option value="hide"<?php selected('hide', $login); ?>><?php esc_html_e('Hide', 'memberpress'); ?></option>
        </select>
      </div>
    </div>
        <?php
    }

    /**
     * Admin privacy settings link.
     *
     * @return string Admin privacy settings link
     */
    public static function admin_privacy_settings_link()
    {
        global $wp_version;

        if (version_compare($wp_version, '5.3', '<')) {
            return is_multisite() ? network_admin_url('privacy.php') : admin_url('privacy.php');
        }

        return admin_url('options-privacy.php');
    }
}
