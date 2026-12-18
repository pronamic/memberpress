<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprUsersHelper
{
    /**
     * Gets the email vars.
     *
     * @return array
     */
    public static function get_email_vars()
    {
        return MeprHooks::apply_filters(
            'mepr_user_email_vars',
            [
                'user_id',
                'user_login',
                'username',
                'user_email',
                'user_first_name',
                'user_last_name',
                'user_full_name',
                'user_address',
                'user_register_date',
                'blog_name',
                'business_name',
                'biz_name',
                'biz_address1',
                'biz_address2',
                'biz_city',
                'biz_state',
                'biz_postcode',
                'biz_country',
                'login_page',
                'account_url',
                'login_url',
                'usermeta:*',
            ]
        );
    }

    /**
     * Gets the email params.
     *
     * @param  WP_User $usr The user.
     * @return array
     */
    public static function get_email_params($usr)
    {
        $mepr_options = MeprOptions::fetch();
        $ts           = MeprUtils::db_date_to_ts($usr->user_registered);
        $usr_date     = date_i18n(__('F j, Y, g:i a', 'memberpress'), $ts, true);

        $params = [
            'user_id'            => $usr->ID,
            'user_login'         => $usr->user_login,
            'username'           => $usr->user_login,
            'user_email'         => $usr->user_email,
            'user_first_name'    => $usr->first_name,
            'user_last_name'     => $usr->last_name,
            'user_full_name'     => $usr->full_name(),
            'user_address'       => $usr->formatted_address(),
            'user_register_date' => $usr_date,
            'blog_name'          => MeprUtils::blogname(),
            'business_name'      => $mepr_options->attr('biz_name'),
            'biz_name'           => $mepr_options->attr('biz_name'),
            'biz_address1'       => $mepr_options->attr('biz_address1'),
            'biz_address2'       => $mepr_options->attr('biz_address2'),
            'biz_city'           => $mepr_options->attr('biz_city'),
            'biz_state'          => $mepr_options->attr('biz_state'),
            'biz_postcode'       => $mepr_options->attr('biz_postcode'),
            'biz_country'        => $mepr_options->attr('biz_country'),
            'login_page'         => $mepr_options->login_page_url(),
            'account_url'        => $mepr_options->account_page_url(),
            'login_url'          => $mepr_options->login_page_url(),
        ];

        $ums = MeprUtils::get_formatted_usermeta($usr->ID);

        if (!empty($ums)) {
            foreach ($ums as $umkey => $umval) {
                $params["usermeta:{$umkey}"] = $umval;
            }
        }

        // You know we're just going to lump the user record fields in here no problem.
        foreach ((array)$usr->rec as $ukey => $uval) {
            $params["usermeta:{$ukey}"] = $uval;
        }

        $params = MeprHooks::apply_filters('mepr_user_notification_params', $params, $usr); // DEPRECATED.

        return MeprHooks::apply_filters('mepr_user_email_params', $params, $usr);
    }

    /**
     * Renders the custom field.
     *
     * @param  object $line          The line.
     * @param  string $value         The value.
     * @param  array  $classes       The classes.
     * @param  string $unique_suffix The unique suffix.
     * @return string
     */
    public static function render_custom_field($line, $value = '', $classes = [], $unique_suffix = '')
    {
        $is_required   = !empty($line->required);
        $control_attrs = [
            'placeholder' => isset($line->placeholder) ? $line->placeholder . ($is_required ? '*' : '') : null,
            'required'    => $is_required,
        ];
        $array_types   = ['multiselect', 'checkboxes']; // If we update this, we need make sure it doesn't break the {$usermeta:slug} stuff in MeprTransactionsHelper.
        $bool_types    = ['checkbox'];
        $classes       = MeprHooks::apply_filters('mepr_custom_field_classes', $classes, $line);

        // Figure out what type we have here.
        $is_array  = in_array($line->field_type, $array_types, true);
        $is_bool   = in_array($line->field_type, $bool_types, true);
        $is_string = ( !$is_array && !$is_bool );

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only prefill of the form field.
        if (isset($_REQUEST[$line->field_key])) {
            if ($is_array) {
                $value = map_deep(wp_unslash($_REQUEST[$line->field_key]), 'sanitize_text_field');
            } elseif ($is_bool) {
                $value = true;
            } elseif ($line->field_type === 'textarea') {
                $value = wp_kses_post(wp_unslash($_REQUEST[$line->field_key]));
            } else {
                $value = sanitize_text_field(wp_unslash($_REQUEST[$line->field_key]));
            }
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
        } elseif ($value === '') {
            if ($is_array && $line->field_type === 'multiselect') {
                $value = explode(',', preg_replace('/\s*,\s*/', ',', trim($line->default_value)));
            } elseif ($is_array && $line->field_type === 'checkboxes') {
                $vals = explode(',', preg_replace('/\s*,\s*/', ',', trim($line->default_value)));

                $value = [];
                for ($i = 0; $i < count($vals); $i++) {
                    $value[$vals[$i]] = 'on';
                }
            } elseif ($is_bool) {
                $current_user = MeprUtils::get_currentuserinfo();

                // We have to account for the possibility that the checkbox has been saved
                // with a value of '' instead of false so we have to formally check if the
                // value has been saved at some point in the past otherwise set as default.
                if ($current_user !== false) {
                    if (metadata_exists('user', $current_user->ID, $line->field_key)) {
                        $value = !empty($value);
                    } else { // User may have unchecked the box during signup.
                        $value = false;
                    }
                } else {
                    $value = !empty($line->default_value);
                }
            } else {
                $value = stripslashes($line->default_value);
            }
        } elseif ($is_bool) {
            $value = !empty($value);
        }

        $class = isset($classes[$line->field_type]) ? $classes[$line->field_type] : '';

        $html = MeprView::capture(static function () use ($line, $unique_suffix, $class, &$value, $control_attrs) {
            switch ($line->field_type) {
                case 'text':
                case 'email':
                    ?><input type="<?php echo esc_attr($line->field_type); ?>" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-form-input <?php echo esc_attr($class); ?>" value="<?php echo esc_attr($value); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php MeprAppHelper::render_attributes($control_attrs); ?> /><?php
                    break;

                case 'url':
                    ?><input type="<?php echo esc_attr($line->field_type); ?>" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-form-input <?php echo esc_attr($class); ?>" value="<?php echo esc_attr($value); ?>" title="<?php esc_attr_e('A URL must be prefixed with a protocol (eg. https://)', 'memberpress'); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php MeprAppHelper::render_attributes($control_attrs); ?> /><?php
                    break;

                case 'textarea':
                    // Saving with wp_kses_post() stores & as &amp;, so decode first or esc_textarea() shows "&amp;".
                    $textarea_value = wp_specialchars_decode((string) $value, ENT_QUOTES);
                    ?><textarea name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-form-textarea mepr-form-input <?php echo esc_attr($class); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php MeprAppHelper::render_attributes($control_attrs); ?>><?php echo esc_textarea($textarea_value); ?></textarea><?php
                    break;

                case 'checkbox':
                    $required = $line->required ? '*' : '';
                    ?>
        <label for="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-checkbox-field mepr-form-input <?php echo esc_attr($class); ?>" <?php MeprAppHelper::render_attributes($control_attrs); ?>>
          <input type="checkbox" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php checked($value); ?> />
                    <?php echo wp_kses(sprintf('%1$s%2$s', stripslashes($line->field_name), $required), MeprAppHelper::kses_allowed_tags()); ?>
        </label>
                    <?php
                    break;

                case 'date':
                    ?><input type="text" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" value="<?php echo esc_attr(stripslashes($value)); ?>" class="mepr-date-picker mepr-form-input <?php echo esc_attr($class); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php MeprAppHelper::render_attributes($control_attrs); ?> /><?php
                    break;

                case 'file':
                    if (self::uploaded_file_exists($value)) {
                        if (MeprUtils::is_logged_in_and_an_admin()) {
                            printf('<a href="%s" class="mepr-view-file" target="_blank">%s | </a>', esc_url($value), esc_html__('View', 'memberpress'));
                        }
                        printf('<a href="#0" id="%s" class="mepr-replace-file">%s</a>', esc_attr($line->field_key), esc_html__('Replace', 'memberpress'));
                    }
                    ?><input type="file" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" value="" class="mepr-file-uploader mepr-form-input <?php echo esc_attr($class); ?>" <?php MeprAppHelper::render_attributes($control_attrs); ?> /><?php
                    break;

                case 'tel':
                    ?><input type="tel" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" value="<?php echo esc_attr(stripslashes($value)); ?>" class="mepr-tel-input mepr-form-input <?php echo esc_attr($class); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php MeprAppHelper::render_attributes($control_attrs); ?> /><?php
                    break;

                case 'dropdown':
                case 'multiselect':
                    $is_multi    = $line->field_type === 'multiselect';
                    $ms_class    = $is_multi ? 'mepr-multi-select-field' : '';
                    $select_name = $is_multi ? "{$line->field_key}[]" : $line->field_key;

                    if ($is_multi && !is_array($value)) {
                        if ($value === '' || $value === false || $value === null) {
                            $value = [];
                        } elseif (is_string($value)) {
                            $value = explode(',', preg_replace('/\s*,\s*/', ',', trim($value)));
                            $value = array_values(array_filter($value, static function ($part) {
                                return $part !== '';
                            }));
                        } else {
                            $value = [$value];
                        }
                    }

                    ?>
        <select name="<?php echo esc_attr($select_name); ?>" id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-form-input mepr-select-field <?php echo esc_attr($ms_class); ?> <?php echo esc_attr($class); ?>" aria-describedby="<?php echo esc_attr($line->field_key); ?>_error" <?php echo $is_multi ? 'multiple="true"' : ''; ?> <?php MeprAppHelper::render_attributes($control_attrs); ?>>
                    <?php
                    foreach ($line->options as $o) {
                        if ($is_multi) {
                            ?><option value="<?php echo esc_attr($o->option_value); ?>" <?php selected(in_array($o->option_value, $value, true), true); ?>><?php echo esc_html(stripslashes($o->option_name)); ?></option><?php
                        } else {
                            ?><option value="<?php echo esc_attr($o->option_value); ?>" <?php selected($o->option_value, $value); ?>><?php echo esc_html(stripslashes($o->option_name)); ?></option><?php
                        }
                    }
                    ?>
        </select>
                    <?php
                    break;

                case 'radios':
                case 'checkboxes':
                    ?>
        <div id="<?php echo esc_attr($line->field_key . $unique_suffix); ?>" class="mepr-<?php echo esc_attr($line->field_type); ?>-field mepr-form-input" <?php MeprAppHelper::render_attributes($control_attrs); ?>>
                    <?php
                    foreach ($line->options as $o) {
                        $field_id = "{$line->field_key}-{$unique_suffix}-{$o->option_value}";
                        if ($line->field_type === 'radios') {
                            ?>
              <span class="mepr-radios-field-row">
                <input type="radio" name="<?php echo esc_attr($line->field_key); ?>" id="<?php echo esc_attr($field_id); ?>" value="<?php echo esc_attr($o->option_value); ?>" class="mepr-form-radios-input <?php echo esc_attr($class); ?>" <?php checked(esc_attr($o->option_value), esc_attr($value)); ?>>
                <label for="<?php echo esc_attr($field_id); ?>" class="mepr-form-radios-label"><?php
                    echo wp_kses(stripslashes($o->option_name), MeprAppHelper::kses_allowed_tags())
                ?></label>
              </span>
                            <?php
                        } else {
                            if (!is_array($value)) { // Suppress some errors here.
                                $value = [];
                            }

                            $value[$o->option_value] = isset($value[$o->option_value]) ? true : false;

                            ?>
              <span class="mepr-checkboxes-field-row">
                <input type="checkbox" name="<?php echo esc_attr($line->field_key); ?>[<?php echo esc_attr($o->option_value); ?>]" id="<?php echo esc_attr($field_id); ?>" class="mepr-form-checkboxes-input <?php echo esc_attr($class); ?>" <?php checked($value[$o->option_value]); ?>>
                <label for="<?php echo esc_attr($field_id); ?>" class="mepr-form-checkboxes-label"><?php
                    echo wp_kses(stripslashes($o->option_name), MeprAppHelper::kses_allowed_tags());
                ?></label>
              </span>
                            <?php
                        }
                    }
                    ?>
        </div>
                    <?php
                    break;
                case 'countries': // For now, only geolocate if the user isn't logged in.
                    echo wp_kses(MeprAppHelper::countries_dropdown($line->field_key, $value, $class, $control_attrs, !MeprUtils::is_user_logged_in(), $unique_suffix), MeprAppHelper::kses_form_tags());
                    break;
                case 'states': // For now, only geolocate if the user isn't logged in.
                    echo wp_kses(MeprAppHelper::states_dropdown($line->field_key, $value, $class, $control_attrs, !MeprUtils::is_user_logged_in(), $unique_suffix), MeprAppHelper::kses_form_tags());
                    break;
            }
        });

        return MeprHooks::apply_filters('mepr_custom_field_html', $html, $line, $value);
    }

    /**
     * Renders the address fields.
     *
     * @param  string $from_page The page context (e.g., 'account').
     * @return void
     */
    public static function render_address_fields($from_page = '')
    {
        $mepr_options  = MeprOptions::fetch();
        $unique_suffix = '';

        $logged_in = MeprUtils::is_user_logged_in();
        if ($logged_in) {
            $user = MeprUtils::get_currentuserinfo();
        }

        // Give devs a chance to re-order these if they so wish.
        $address_fields = MeprHooks::apply_filters('mepr_render_address_fields', $mepr_options->address_fields);

        foreach ($address_fields as $line) {
            // Add placeholders for account page only.
            if ($from_page === 'account' && !isset($line->placeholder)) {
                $line->placeholder = $line->field_name;
            }

            $required = $line->required ? '*' : '';
            $value    = $logged_in ? get_user_meta($user->ID, $line->field_key, true) : '';
            MeprView::render('checkout/signup_row', get_defined_vars());
        }
    }

    /**
     * Whether a custom field should appear on signup.
     *
     * Global "Show at Signup" decides this. A membership's Active Fields list has already
     * been applied upstream by MeprProduct::custom_profile_fields(), so it scopes which
     * fields reach this point without overriding the global setting.
     *
     * Filter mepr_is_signup_custom_field_visible to force a field onto a specific
     * membership's registration form while it stays hidden at signup globally.
     *
     * For cart checkout eligibility, see
     * MeprCheckoutStepsHelper::is_checkout_custom_field_visible().
     *
     * @param  object            $line    The field definition.
     * @param  MeprProduct|false $product The product, if any.
     * @return boolean
     */
    public static function is_signup_custom_field_visible($line, $product = false)
    {
        $visible = !empty($line->show_on_signup);

        return (bool) MeprHooks::apply_filters(
            'mepr_is_signup_custom_field_visible',
            $visible,
            $line,
            $product
        );
    }

    /**
     * Renders the custom fields.
     *
     * @param  MeprProduct $product       The product.
     * @param  string      $from_page     The from page.
     * @param  string      $unique_suffix The unique suffix.
     * @param  boolean     $show_address  The show address.
     * @return void
     */
    public static function render_custom_fields($product = null, $from_page = null, $unique_suffix = '', $show_address = true)
    {
        $mepr_options = MeprOptions::fetch();

        $logged_in = MeprUtils::is_user_logged_in();
        if ($logged_in) {
            $user = MeprUtils::get_currentuserinfo();
        }

        $custom_fields = self::get_custom_fields($product);

        // Maybe show the address fields too.
        $should_add_address_fields = false;

        if ($show_address) {
            if (is_null($product)) {
                // Account page: show if enabled on account and user has memberships requiring address.
                $should_add_address_fields = (
                    $mepr_options->show_address_on_account &&
                    $logged_in &&
                    $user->show_address_fields()
                );
            } else {
                // Checkout/product page: show if enabled and not disabled for this product.
                $should_add_address_fields = (
                    !$product->disable_address_fields &&
                    $mepr_options->show_address_fields
                );
            }
        }

        if ($should_add_address_fields) {
            $custom_fields = array_merge($mepr_options->address_fields, $custom_fields);
        }

        // Give devs a chance to re-order these if they so wish.
        $custom_fields = MeprHooks::apply_filters('mepr_render_custom_fields', $custom_fields);

        foreach ($custom_fields as $line) {
            if ('signup' === $from_page && !self::is_signup_custom_field_visible($line, $product)) {
                continue;
            }
            if ('checkout' === $from_page && !MeprCheckoutStepsHelper::is_checkout_custom_field_visible($line)) {
                continue;
            }

            if ('account' === $from_page && isset($line->show_in_account) && !$line->show_in_account) {
                continue;
            }

            $required = ($line->required ? '*' : '');
            $value    = ($logged_in) ? get_user_meta($user->ID, $line->field_key, true) : '';

            MeprView::render('checkout/signup_row', get_defined_vars());
        }
    }

    /**
     * Render custom field values for the design template
     *
     * @param  object  $field The field object.
     * @param  WP_User $user  WordPress User Object.
     * @return void
     */
    public static function render_pro_templates_custom_field_values($field, $user)
    {
        $value = $user ? get_user_meta($user->ID, $field->field_key, true) : '';

        $edit_label = sprintf(
            // Translators: %s: field name.
            __('Edit %s', 'memberpress'),
            stripslashes($field->field_name)
        );

        switch ($field->field_type) {
            case 'dropdown':
            case 'radios':
                $options = $field->options;
                foreach ($options as $option) {
                    if ($option->option_value === $value) {
                        $value = $option->option_name;
                    }
                }
                break;
            case 'multiselect':
            case 'checkboxes':
                $options = $field->options;
                $values  = [];
                $value   = (array) $value;
                foreach ($options as $option) {
                    if (in_array($option->option_value, $value, true) || array_key_exists($option->option_value, $value)) {
                        $values[] = $option->option_name;
                    }
                }
                $value = join(', ', $values);
                break;
            case 'file':
                $value = !empty($value) ? '<a href="' . esc_url($value) . '" target="_blank">' . esc_html__('View', 'memberpress') . '</a>' : '';
                break;
        }

        ?>

      <dt>
        <?php echo esc_html(stripslashes($field->field_name)); ?>
      <button
        data-name="<?php echo esc_attr($field->field_key) ?>"
        class="btn btn-link mepr-profile-details__button"
        data-label="<?php echo esc_attr($edit_label); ?>"
      >
        <svg width="15" height="16" viewBox="0 0 15 16" fill="none"
          xmlns="http://www.w3.org/2000/svg">
          <path
            d="M14.1578 2.99018L12.6403 1.47272C11.9097 0.74209 10.7013 0.74209 9.97069 1.47272L1.03453 10.3527L0.360107 14.5397C0.275804 14.9894 0.66922 15.3828 1.11884 15.2985L5.30591 14.624L14.1859 5.68789C14.9165 4.95726 14.9165 3.74891 14.1578 2.99018ZM5.98033 9.67825C6.09274 9.79065 6.26134 9.84685 6.42995 9.84685C6.57046 9.84685 6.73906 9.79065 6.85147 9.67825L10.1955 6.33421L11.0104 7.14915L6.26134 11.9263V10.7461H4.91249V9.39724H3.73224L8.50943 4.64815L9.32437 5.46308L5.98033 8.80711C5.72742 9.06002 5.72742 9.42534 5.98033 9.67825ZM2.6644 13.8091L1.84947 12.9942L2.21478 10.9428L2.7206 10.4089H3.90085V11.7577H5.2497V12.938L4.71578 13.4438L2.6644 13.8091ZM13.3147 4.81675L11.9378 6.19371L9.46487 3.72081L10.8418 2.34385C11.0947 2.09094 11.5163 2.09094 11.7692 2.34385L13.2866 3.86131C13.5676 4.14233 13.5676 4.56384 13.3147 4.81675Z"
            fill="#777777" />
        </svg>
      </button>
      </dt>
      <dd class="mepr-profile-details__content">
        <?php echo wp_kses_post($value); ?>
      </dd>
        <?php
    }

    /**
     * Gets the address fields.
     *
     * @param  WP_User $user The user.
     * @return array
     */
    public static function get_address_fields($user)
    {
        $mepr_options = MeprOptions::fetch();

        // Check if we should show address fields on account page.
        if ($mepr_options->show_address_on_account) {
            // Check if any memberships require address fields.
            if ($user && $user->show_address_fields()) {
                return $mepr_options->address_fields;
            }
        }

        return [];
    }

    /**
     * Gets custom fields
     *
     * @param  MeprProduct $product MemberPress Product Object.
     * @return array
     */
    public static function get_custom_fields($product = null)
    {
        $mepr_options = MeprOptions::fetch();

        $logged_in = MeprUtils::is_user_logged_in();
        if ($logged_in) {
            $user = MeprUtils::get_currentuserinfo();
        }

        // Get the right custom fields.
        if ($logged_in && is_admin() && MeprUtils::is_mepr_admin()) {
            // WP-admin member profile: show all global fields (including hidden from account).
            $custom_fields = $mepr_options->custom_fields;
        } elseif (!is_null($product) && $product instanceof MeprProduct) {
            if ($product->customize_profile_fields) {
                $custom_fields = $product->custom_profile_fields();
            } else {
                $custom_fields = $mepr_options->custom_fields;
            }
        } elseif ($logged_in) {
            $custom_fields = $user->account_custom_profile_fields();
        } else {
            $custom_fields = [];
        }

        return $custom_fields;
    }

    /**
     * Renders the actual custom fields setup by the admin user. The fields rendered here are
     * to allow admins and the users themselves to display and edit values for the custom fields.
     *
     * @param  WP_User $user The user.
     * @return void
     */
    public static function render_editable_custom_fields($user = null)
    {
        $mepr_options = MeprOptions::fetch();

        if (MeprUtils::is_mepr_admin()) { // Let admins see all fields.
            $custom_fields = $mepr_options->custom_fields;
        } elseif (!is_null($user)) {
            // Only non-MemberPress-admins reach this branch (e.g. a member on their own
            // profile.php), so the account field set applies. Must stay in sync with
            // MeprUsersCtrl::save_extra_profile_fields()/validate_extra_profile_fields().
            $mepr_user     = new MeprUser($user->ID);
            $custom_fields = $mepr_user->account_custom_profile_fields();
        } else {
            return; // If we aren't an admin and don't have a user, we have no business being here.
        }

        if ($mepr_options->show_address_on_account) {
            $custom_fields = array_merge($custom_fields, $mepr_options->address_fields); // Genius.
        }
        $custom_fields = MeprHooks::apply_filters('mepr_render_editable_custom_fields', $custom_fields);

        if (!empty($custom_fields)) {
            foreach ($custom_fields as $line) {
                $value = '';
                if (!is_null($user)) {
                    $value = get_user_meta($user->ID, $line->field_key, true);
                }
                ?>
                <tr>
                    <th>
                        <label for="<?php echo esc_attr($line->field_key); ?>">
                            <?php
                                printf(
                                    '%1$s%2$s',
                                    esc_html(stripslashes($line->field_name)),
                                    $line->required ? ' <span class="description">' . esc_html__('(required)', 'memberpress') . '</span>' : ''
                                );
                            ?>
                        </label>
                    </th>
                    <td>
                        <?php
                            echo wp_kses(
                                self::render_custom_field(
                                    $line,
                                    $value,
                                    [
                                        'text'     => 'regular-text',
                                        'email'    => 'regular-text',
                                        'url'      => 'regular-text',
                                        'textarea' => 'regular-text',
                                        'date'     => 'regular-text',
                                        'states'   => 'regular-text',
                                    ]
                                ),
                                MeprAppHelper::kses_form_tags()
                            );
                        ?>
                    </td>
                </tr>
                <?php
            }
        }
    }

    /**
     * Allowed upload file type
     *
     * @return array
     */
    public static function get_allowed_mime_types()
    {
        $mimes = [
            'jpg|jpeg|jpe'       => 'image/jpeg',
            'gif'                => 'image/gif',
            'png'                => 'image/png',
            'tiff|tif'           => 'image/tiff',
            'txt|asc|c|cc|h|srt' => 'text/plain',
            'csv'                => 'text/csv',
            'rtx'                => 'text/richtext',
            'zip'                => 'application/zip',
            'doc'                => 'application/msword',
            'pot|pps|ppt'        => 'application/vnd.ms-powerpoint',
            'xla|xls|xlt|xlw'    => 'application/vnd.ms-excel',
            'docx'               => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'pptx'               => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'odt'                => 'application/vnd.oasis.opendocument.text',
            'odp'                => 'application/vnd.oasis.opendocument.presentation',
            'ods'                => 'application/vnd.oasis.opendocument.spreadsheet',
            'pdf'                => 'application/pdf',
        ];

        return MeprHooks::apply_filters('mepr_upload_mimes', $mimes);
    }


    /**
     * The upload directory for file custom fields, relative to the uploads directory.
     *
     * @var string
     */
    const USER_FILES_SUBDIR = 'mepr/userfiles';

    /**
     * Cached listing of the user files directory, or null when not yet read.
     *
     * @var array|null
     */
    private static $user_file_names_on_disk = null;

    /**
     * Returns user file upload directory
     *
     * @param  mixed $dir The directory.
     * @return array
     */
    public static function get_upload_dir($dir)
    {
        $dir['path'] = $dir['basedir'] . '/' . self::USER_FILES_SUBDIR;
        $dir['url']  = $dir['baseurl'] . '/' . self::USER_FILES_SUBDIR;
        return $dir;
    }

    /**
     * Returns the fragment every user file URL contains, whatever the site's address.
     *
     * Matching on this rather than the whole upload URL is what still recognises a stored
     * value after the site has moved.
     *
     * @return string
     */
    public static function get_user_files_path_fragment()
    {
        return '/' . self::USER_FILES_SUBDIR . '/';
    }

    /**
     * Returns the names of the files currently in the user files directory.
     *
     * Read once per request, since the reference scans below consult it repeatedly.
     *
     * @return array
     */
    public static function get_user_file_names_on_disk()
    {
        if (self::$user_file_names_on_disk !== null) {
            return self::$user_file_names_on_disk;
        }

        $names = [];

        foreach ((array) glob(self::get_user_files_dir() . '/*') as $path) {
            if (is_file($path)) {
                $names[] = wp_basename($path);
            }
        }

        self::$user_file_names_on_disk = $names;

        return $names;
    }

    /**
     * Forgets the cached directory listing.
     *
     * Deleting a file mid-request invalidates it, so delete_user_file() clears it. Tests that
     * write files between assertions need it for the same reason.
     *
     * @return void
     */
    public static function forget_user_file_names_on_disk()
    {
        self::$user_file_names_on_disk = null;
    }

    /**
     * Returns the names of the user files a stored meta value points at.
     *
     * Compares against the files on disk instead of parsing URLs out of the value, so the match
     * holds whatever surrounds them. A deleted file therefore yields nothing, which suits
     * deciding a file's fate but not a row's -- use is_user_file_url() for that.
     *
     * @param  mixed $value The stored meta value.
     * @return array The file names the value refers to.
     */
    public static function extract_user_file_names($value)
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $fragment = self::get_user_files_path_fragment();

        if (strpos($value, $fragment) === false) {
            return [];
        }

        $names = [];

        foreach (self::get_user_file_names_on_disk() as $name) {
            if (strpos($value, $fragment . $name) !== false) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Checks whether a stored value is a user file URL and nothing else.
     *
     * Decides whether a meta row is ours to remove: one holding just the URL, not one embedding
     * it in other data. Judged from the string, never the directory, so a row whose file has
     * already gone is still cleared.
     *
     * @param  mixed $value The stored meta value.
     * @return boolean
     */
    public static function is_user_file_url($value)
    {
        if (!is_string($value)) {
            return false;
        }

        $value = trim($value);

        // Surrounding prose, or the separators a serialized value puts around its strings,
        // both mean the URL is not the whole of this row.
        if ($value === '' || preg_match('#\s#', $value) === 1) {
            return false;
        }

        $fragment = self::get_user_files_path_fragment();
        $position = strrpos($value, $fragment);

        if ($position === false) {
            return false;
        }

        $after = substr($value, $position + strlen($fragment));

        if ($after === '' || strpos($after, '/') !== false) {
            return false;
        }

        return strpbrk($after, '"\'\\<>') === false;
    }

    /**
     * Returns the absolute path of the directory holding files uploaded through file custom fields.
     *
     * Derived from get_upload_dir() so the location is only ever declared in one place.
     *
     * @return string
     */
    public static function get_user_files_dir()
    {
        $dir = self::get_upload_dir(wp_get_upload_dir());

        return untrailingslashit($dir['path']);
    }

    /**
     * Returns the URL of the directory holding files uploaded through file custom fields.
     *
     * @return string
     */
    public static function get_user_files_url()
    {
        $dir = self::get_upload_dir(wp_get_upload_dir());

        return untrailingslashit($dir['url']);
    }

    /**
     * Derives the file name a stored URL points at.
     *
     * Taking only the name keeps a tampered value inside the directory, and makes the name a
     * file's whole identity: two URLs sharing it mean the same file.
     *
     * @param  mixed $url The stored file URL.
     * @return string|false The file name, or false when the URL doesn't name one.
     */
    private static function get_user_file_name($url)
    {
        if (!is_string($url) || trim($url) === '') {
            return false;
        }

        $path = wp_parse_url(trim($url), PHP_URL_PATH);

        if (empty($path)) {
            return false;
        }

        $filename = wp_basename(rawurldecode($path));

        if ($filename === '' || $filename === '.' || $filename === '..') {
            return false;
        }

        return $filename;
    }

    /**
     * Resolves an uploaded file URL to its absolute path on disk.
     *
     * Only files that really live inside the user files directory resolve, so the return value
     * is always safe to hand to wp_delete_file().
     *
     * @param  mixed $url The stored file URL.
     * @return string|false The absolute path, or false when the URL doesn't resolve to a file there.
     */
    public static function get_user_file_path($url)
    {
        $filename = self::get_user_file_name($url);

        if ($filename === false) {
            return false;
        }

        $dir       = self::get_user_files_dir();
        $file_path = $dir . '/' . $filename;

        if (!file_exists($file_path) || !is_file($file_path)) {
            return false;
        }

        // Guard against a symlink resolving out of the directory.
        $real_dir  = realpath($dir);
        $real_file = realpath($file_path);

        if ($real_dir === false || $real_file === false) {
            return false;
        }

        if (strpos($real_file, untrailingslashit($real_dir) . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }

        return $real_file;
    }

    /**
     * Checks of uploaded file exists
     *
     * @param  mixed $url The URL.
     * @return boolean
     */
    public static function uploaded_file_exists($url)
    {
        if (!is_string($url) || trim($url) === '' || false === wp_http_validate_url($url)) {
            return false;
        }

        return false !== self::get_user_file_path($url);
    }

    /**
     * Checks whether a file is still pointed at by user meta outside of the given slot.
     *
     * Matches on file name and directory fragment, not the whole URL, so a row left with a
     * different host or prefix still counts. An import can point several users at one file.
     *
     * @param  string  $url        The file URL.
     * @param  integer $user_id    The user whose meta is being cleared.
     * @param  string  $meta_key   The custom field key being cleared.
     * @param  boolean $whole_user Whether all of this user's rows are going, in which case none
     *                             of them should keep the file alive.
     * @return boolean
     */
    public static function user_file_has_other_references($url, $user_id = 0, $meta_key = '', $whole_user = false)
    {
        global $wpdb;

        $filename = self::get_user_file_name($url);

        if ($filename === false) {
            return false;
        }

        // Unindexed, so this is a scan. LIMIT 1 would be wrong: the first row the pattern hits
        // may be a similar name, and stopping there would miss a real reference further down.
        $pattern = '%' . $wpdb->esc_like($filename) . '%';

        if ($whole_user) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $candidates = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_value LIKE %s AND user_id <> %d",
                    $pattern,
                    (int) $user_id
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $candidates = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_value LIKE %s AND NOT (user_id = %d AND meta_key = %s)",
                    $pattern,
                    (int) $user_id,
                    $meta_key
                )
            );
        }

        $embedded = self::get_user_files_path_fragment() . $filename;

        foreach ((array) $candidates as $candidate) {
            if (self::get_user_file_name($candidate) === $filename) {
                return true;
            }

            if (strpos((string) $candidate, $embedded) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the meta rows of a single user that point into the user files directory.
     *
     * Scans every row, not just the fields configured now, so a file left by a removed field is
     * still found; the lookup uses the indexed user_id. Rows come back whether or not their
     * files survive.
     *
     * @param  integer $user_id The user.
     * @return array Row objects carrying meta_key and meta_value.
     */
    public static function get_user_file_meta_rows($user_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_value LIKE %s",
                (int) $user_id,
                '%' . $wpdb->esc_like(self::get_user_files_path_fragment()) . '%'
            )
        );

        return (array) $rows;
    }

    /**
     * Deletes a file uploaded through a file custom field.
     *
     * Return false from the mepr_delete_user_file filter to keep the file on disk instead.
     *
     * @param  mixed   $url        The stored file URL.
     * @param  integer $user_id    The user the file belonged to.
     * @param  string  $meta_key   The custom field key the file was stored in.
     * @param  boolean $whole_user True when everything this user holds is going; see
     *                             user_file_has_other_references().
     * @return boolean True when the file was removed from disk.
     */
    public static function delete_user_file($url, $user_id = 0, $meta_key = '', $whole_user = false)
    {
        if (!MeprHooks::apply_filters('mepr_delete_user_file', true, $url, $user_id, $meta_key)) {
            return false;
        }

        $file_path = self::get_user_file_path($url);

        if ($file_path === false) {
            return false;
        }

        if (self::user_file_has_other_references($url, $user_id, $meta_key, $whole_user)) {
            return false;
        }

        wp_delete_file($file_path);

        // The listing the reference scans read is now out of date.
        self::forget_user_file_names_on_disk();

        return !file_exists($file_path);
    }
}
