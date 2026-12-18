<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprUsersCtrl extends MeprBaseCtrl
{
    /**
     * The custom field types for which a submitted "0" is a value to store.
     *
     * Date, email, URL and file fields are validated as non-empty values, so
     * a "0" for them takes the same path as an empty submission.
     *
     * @var string[]
     */
    public const ZERO_VALUE_FIELD_TYPES = [
        'text',
        'tel',
        'textarea',
        'dropdown',
        'radios',
        'checkboxes',
        'multiselect',
    ];

    /**
     * User IDs whose billing details were saved this request and need a gateway sync,
     * flushed once on shutdown via mepr_user_billing_details_changed.
     *
     * @var array<int,bool>
     */
    private static array $users_needing_billing_sync = [];

    /**
     * Whether the shutdown flush for billing syncs has been registered this request.
     *
     * @var boolean
     */
    private static bool $billing_sync_flush_registered = false;

    /**
     * Load the necessary hooks for user management.
     *
     * @return void
     */
    public function load_hooks()
    {
        // Admin User Profile login meta box.
        add_action('add_meta_boxes', 'MeprUsersCtrl::login_page_meta_box');
        add_action('save_post', 'MeprUsersCtrl::save_postdata');

        // Admin User Profile customizations.
        add_action('admin_init', 'MeprUsersCtrl::maybe_redirect_member_from_admin');
        add_action('register_post', 'MeprUsersCtrl::maybe_disable_wp_registration_form', 10, 3);
        add_action('init', 'MeprUsersCtrl::maybe_disable_admin_bar', 3);
        add_action('wp_ajax_mepr_resend_welcome_email', 'MeprUsersCtrl::resend_welcome_email_callback');
        add_action('delete_user', 'MeprUsersCtrl::nullify_records_on_delete');
        add_action('delete_user', 'MeprUsersCtrl::delete_user_files');

        // Flag a billing sync when the member's email changes — front-end account
        // saves and wp-admin profile edits both route email through wp_update_user.
        add_action('profile_update', 'MeprUsersCtrl::detect_email_billing_change', 10, 2);
        add_action('admin_enqueue_scripts', 'MeprUsersCtrl::enqueue_scripts');

        // The bbPress profiles apparently pull this in on the front-end, so let's stop that.
        if (is_admin()) {
            // Profile fields show/save.
            add_action('show_user_profile', 'MeprUsersCtrl::extra_profile_fields');
            add_action('edit_user_profile', 'MeprUsersCtrl::extra_profile_fields');
            add_action('personal_options_update', 'MeprUsersCtrl::save_extra_profile_fields');
            add_action('edit_user_profile_update', 'MeprUsersCtrl::save_extra_profile_fields');

            // Purely for showing the errors in the users profile when saving -- it doesn't prevent the saving.
            add_action('user_profile_update_errors', 'MeprUsersCtrl::validate_extra_profile_fields', 10, 3);

            // Phone input script.
            add_action('admin_enqueue_scripts', 'MeprUsersCtrl::enqueue_admin_scripts');
        }

        // User page extra columns.
        add_filter('manage_users_columns', 'MeprUsersCtrl::add_extra_user_columns');
        add_filter('manage_users_sortable_columns', 'MeprUsersCtrl::sortable_extra_user_columns');
        add_filter('manage_users_custom_column', 'MeprUsersCtrl::manage_extra_user_columns', 10, 3);
        add_action('pre_user_query', 'MeprUsersCtrl::extra_user_columns_query_override');
        add_action('wp_ajax_mepr_user_search', 'MeprUsersCtrl::user_search');
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_mepr_data_eraser'], 10);

        // Shortcodes.
        MeprHooks::add_shortcode('mepr_list_subscriptions', 'MeprUsersCtrl::list_users_subscriptions');
        MeprHooks::add_shortcode('mepr_user_file', 'MeprUsersCtrl::show_user_file');
        MeprHooks::add_shortcode('mepr_user_active_membership_titles', 'MeprUsersCtrl::get_user_active_membership_titles');
    }

    /**
     * Admin scripts for the user profile page
     *
     * @param string $hook Page hook.
     *
     * @return void
     */
    public static function enqueue_admin_scripts($hook)
    {

        if (! in_array($hook, ['user-edit.php', 'profile.php'], true)) {
            return;
        }

        $mepr_options = MeprOptions::fetch();

        $has_phone = false;

        if (! empty($mepr_options->custom_fields)) {
            foreach ($mepr_options->custom_fields as $field) {
                // The admin profile renders every global custom field regardless of the "Show at Signup"
                // flag, so detect any phone field by type alone to ensure the library is enqueued.
                if ('tel' === $field->field_type) {
                    $has_phone = true;
                    break;
                }
            }
        }

        // Check if there's a phone field.
        if ($has_phone) {
            wp_enqueue_style('mepr-phone-css', MEPR_CSS_URL . '/vendor/intlTelInput.min.css', [], MEPR_INTL_TEL_INPUT_CSS_VERSION);
            wp_enqueue_style('mepr-tel-config-css', MEPR_CSS_URL . '/tel_input.css', [], MEPR_VERSION);
            wp_enqueue_script('mepr-phone-js', MEPR_JS_URL . '/vendor/intlTelInput.js', [], MEPR_INTL_TEL_INPUT_VERSION, true);
            wp_enqueue_script('mepr-tel-config-js', MEPR_JS_URL . '/tel_input.js', ['mepr-phone-js'], MEPR_VERSION, true);
            wp_localize_script('mepr-tel-config-js', 'meprTel', MeprHooks::apply_filters('mepr_phone_input_config', MeprUtils::get_phone_input_config()));
        }
    }

    /**
     * Register the data eraser for MemberPress.
     *
     * @param  array $erasers The existing data erasers.
     * @return array The modified data erasers.
     */
    public static function register_mepr_data_eraser($erasers)
    {
        $erasers[MEPR_PLUGIN_NAME] = [
            'eraser_friendly_name' => MEPR_PLUGIN_NAME,
            'callback'             => ['MeprUsersCtrl', 'erase_pii'],
        ];

        return $erasers;
    }

    /**
     * Erase personally identifiable information (PII) for a user.
     *
     * @param  string  $email The user's email address.
     * @param  integer $page  The page number for pagination.
     * @return array          Array of the erasure process result.
     */
    public static function erase_pii($email, $page = 1)
    {
        $user = get_user_by('email', $email);
        if (!$user) {
            return [
                'items_removed'  => false,
                'items_retained' => false,
                'messages'       => [],
                'done'           => true,
            ];
        }

        delete_user_meta($user->ID, 'mepr_vat_number');
        delete_user_meta($user->ID, 'mepr-geo-country');
        delete_user_meta($user->ID, 'mepr-address-one');
        delete_user_meta($user->ID, 'mepr-address-two');
        delete_user_meta($user->ID, 'mepr-address-city');
        delete_user_meta($user->ID, 'mepr-address-state');
        delete_user_meta($user->ID, 'mepr-address-zip');
        delete_user_meta($user->ID, 'mepr-address-country');

        // These live outside the media library, so nothing else will ever remove them. Covers
        // retired fields too, whose files sit at a guessable public URL.
        self::remove_user_files($user->ID, true);

        return [
            'items_removed'  => true,
            'items_retained' => false,
            'messages'       => [],
            'done'           => true,
        ];
    }

    /**
     * Display the unauthorized page.
     *
     * @return void
     */
    public static function display_unauthorized_page()
    {
        if (MeprUtils::is_user_logged_in()) {
            MeprView::render('/shared/member_unauthorized', get_defined_vars());
        } else {
            MeprView::render('/shared/unauthorized', get_defined_vars());
        }
    }

    /**
     * Resend the welcome email to a user.
     *
     * @return void
     */
    public static function resend_welcome_email_callback()
    {
        $ajax_nonce   = sanitize_text_field(wp_unslash($_REQUEST['nonce'] ?? ''));
        $mepr_options = MeprOptions::fetch();

        if (wp_verify_nonce($ajax_nonce, 'mepr_resend_welcome_email')) {
            if (MeprUtils::is_logged_in_and_an_admin()) {
                $usr = new MeprUser(intval(wp_unslash($_REQUEST['uid'] ?? 0)));

                // Get the most recent transaction.
                $txns = MeprTransaction::get_all_complete_by_user_id(
                    $usr->ID,
                    'created_at DESC', // $order_by=''
                    '1', // $limit=''
                    false, // $count=false
                    false, // $exclude_expired=false
                    true // $include_confirmations=false
                );

                if (count($txns) <= 0) {
                    wp_die(esc_html__('This user hasn\'t purchased any memberships - so no email will be sent.', 'memberpress'));
                }

                $txn    = new MeprTransaction($txns[0]->id);
                $params = MeprTransactionsHelper::get_email_params($txn);
                $usr    = $txn->user();

                try {
                    $uemail     = MeprEmailFactory::fetch('MeprUserWelcomeEmail');
                    $uemail->to = $usr->formatted_email();
                    $uemail->send($params);
                    wp_die(esc_html__('Message Sent', 'memberpress'));
                } catch (Exception $e) {
                    wp_die(esc_html__('There was an issue sending the email', 'memberpress'));
                }
            }
            wp_die(esc_html__('Why you creepin\'?', 'memberpress'));
        }
        wp_die(esc_html__('Cannot resend message', 'memberpress'));
    }

    /**
     * Nullify records associated with a user upon deletion.
     *
     * @param  integer $id The user ID.
     * @return integer The user ID.
     */
    public static function nullify_records_on_delete($id)
    {
        MeprTransaction::nullify_user_id_on_delete($id);
        MeprSubscription::nullify_user_id_on_delete($id);

        return $id;
    }

    /**
     * Deletes the files uploaded through file custom fields when a user is deleted.
     *
     * Hooked on delete_user rather than deleted_user so the meta holding the file URLs can
     * still be read.
     *
     * @param  integer $id The ID of the user being deleted.
     * @return integer
     */
    public static function delete_user_files($id)
    {
        self::remove_user_files($id, false);

        return $id;
    }

    /**
     * Removes every user file a single user's meta points at.
     *
     * None of the user's own rows keeps their file alive, so one held in two of their fields
     * still goes; only another member's reference spares it.
     *
     * @param  integer $user_id    The user whose files are being removed.
     * @param  boolean $clear_meta Whether to clear the rows too. Needed on erasure, where the
     *                             user survives; a deleted user loses all their meta anyway.
     * @return void
     */
    private static function remove_user_files($user_id, $clear_meta)
    {
        $deleted = [];

        foreach (MeprUsersHelper::get_user_file_meta_rows($user_id) as $row) {
            foreach (MeprUsersHelper::extract_user_file_names($row->meta_value) as $name) {
                if (isset($deleted[$name])) {
                    continue;
                }

                $deleted[$name] = true;

                MeprUsersHelper::delete_user_file(
                    MeprUsersHelper::get_user_files_url() . '/' . $name,
                    $user_id,
                    $row->meta_key,
                    true
                );
            }

            // Only a bare URL row came from a file field; one embedding it in other data would
            // lose that data with it, so there the file goes and the row stays.
            if ($clear_meta && MeprUsersHelper::is_user_file_url($row->meta_value)) {
                delete_user_meta($user_id, $row->meta_key);
            }
        }
    }

    // Not needed
    // public static function unschedule_email_users_with_expiring_transactions()
    // {
    // if($t = wp_next_scheduled('mepr_schedule_renew_emails'))
    // wp_unschedule_event($t, 'mepr_schedule_renew_emails');
    // }.

    /**
     * Enqueue scripts for the user profile page.
     *
     * @param  string $hook The current page hook.
     * @return void
     */
    public static function enqueue_scripts($hook)
    {
        if ($hook === 'user-edit.php' || $hook === 'profile.php') {
            wp_enqueue_style('mepr-jquery-ui-smoothness', MEPR_CSS_URL . '/vendor/jquery-ui/smoothness.min.css', [], '1.13.3');
            wp_enqueue_style('jquery-ui-timepicker-addon', MEPR_CSS_URL . '/vendor/jquery-ui-timepicker-addon.css', ['mepr-jquery-ui-smoothness'], MEPR_VERSION);

            wp_register_script('mepr-timepicker-js', MEPR_JS_URL . '/vendor/jquery-ui-timepicker-addon.js', ['jquery-ui-datepicker'], MEPR_VERSION);
            wp_enqueue_script('mepr-date-picker-js', MEPR_JS_URL . '/date_picker.js', ['mepr-timepicker-js'], MEPR_VERSION);
            wp_enqueue_script('mp-i18n', MEPR_JS_URL . '/i18n.js', ['jquery'], MEPR_VERSION);
            wp_localize_script('mp-i18n', 'MeprI18n', ['states' => MeprUtils::states()]);
            wp_enqueue_script('mp-edit-user', MEPR_JS_URL . '/admin_profile.js', ['jquery', 'suggest', 'mp-i18n'], MEPR_VERSION);
        }
    }

    /**
     * Display extra profile fields on the user profile page.
     *
     * @param  WP_User $wpuser The WordPress user object.
     * @return void
     */
    public static function extra_profile_fields($wpuser)
    {
        $mepr_options = MeprOptions::fetch();
        $user         = new MeprUser($wpuser->ID);

        MeprView::render('/admin/users/extra_profile_fields', get_defined_vars());
    }

    /**
     * Gets the submitted form data for the profile field handlers.
     *
     * Every caller verifies a nonce first or only validates input:
     * - core profile hooks, after check_admin_referer('update-user_{id}') in user-edit.php;
     * - MeprCheckoutCtrl::handle_signup_form() and process_signup_form_ajax(), after the logged_in_purchase nonce;
     * - MeprAccountCtrl::home() and save_profile_fields(), after the update_account and mepr_account_update nonces;
     * - MeprCartCheckoutCtrl's custom fields step, after the mepr_cart_checkout_nonce nonce;
     * - MeprUser::validate_signup() and MeprReadyLaunchCtrl::validate_account_fields(), which only validate.
     *
     * @return array The submitted form data.
     */
    private static function submitted_fields()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- reached only after the calling handler verifies its nonce, or for validation only.
        return $_POST;
    }

    /**
     * Gets the submitted files for the profile field handlers.
     *
     * Same callers and guarantees as submitted_fields().
     *
     * @return array The submitted files.
     */
    private static function submitted_files()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- reached only after the calling handler verifies its nonce, or for validation only.
        return $_FILES;
    }

    /**
     * Save extra profile fields for a user.
     *
     * @param  integer           $user_id   The user ID.
     * @param  boolean           $validated Whether the fields have been validated.
     * @param  MeprProduct|false $product   The product object.
     * @param  boolean           $is_signup Whether this is during signup.
     * @param  array             $selected  The selected fields to save.
     * @return boolean
     */
    public static function save_extra_profile_fields($user_id, $validated = false, $product = false, $is_signup = false, $selected = [])
    {
        $mepr_options = MeprOptions::fetch();
        $errors       = [];
        $user         = new MeprUser($user_id);
        $posted       = self::submitted_fields();

        if (isset($posted[MeprUser::$user_message_str])) {
            update_user_meta($user_id, MeprUser::$user_message_str, wp_slash(wp_kses_post(wp_unslash($posted[MeprUser::$user_message_str]))));
        }

        // Get the right custom fields.
        // WP-admin member profile: admins may edit all global fields (including those hidden from account).
        if (is_admin() && MeprUtils::is_mepr_admin()) {
            $custom_fields = $mepr_options->custom_fields;
        } elseif ($product !== false) {
            if ($product->customize_profile_fields) {
                $custom_fields = $product->custom_profile_fields();
            } else {
                $custom_fields = $mepr_options->custom_fields;
            }
        } else {
            $custom_fields = $is_signup ? $user->custom_profile_fields() : $user->account_custom_profile_fields();
        }

        // Since we use user_* for these, we need to artifically set the $_POST keys correctly for this to work.
        if (empty($posted['first_name'])) {
            $_POST['first_name'] = (isset($posted['user_first_name']))
                ? MeprUtils::sanitize_name_field(sanitize_text_field(wp_unslash($posted['user_first_name'])))
                : '';
        }

        if (empty($posted['last_name'])) {
            $_POST['last_name'] = (isset($posted['user_last_name']))
                ? MeprUtils::sanitize_name_field(sanitize_text_field(wp_unslash($posted['user_last_name'])))
                : '';
        }

        $custom_fields[] = (object)[
            'field_key'  => 'first_name',
            'field_type' => 'text',
        ];
        $custom_fields[] = (object)[
            'field_key'  => 'last_name',
            'field_type' => 'text',
        ];

        // For signup, use show_address_fields (controls registration forms)
        // For account/admin editing, use show_address_on_account.
        $should_include_address = $is_signup ? $mepr_options->show_address_fields : $mepr_options->show_address_on_account;

        if ($should_include_address) {
            if (!$product || !$product->disable_address_fields) {
                $custom_fields = array_merge($mepr_options->address_fields, $custom_fields);
            }
        }

        if ($mepr_options->require_privacy_policy && isset($posted['mepr_agree_to_privacy_policy'])) {
            update_user_meta($user_id, 'mepr_agree_to_privacy_policy', true);
        }

        if ($mepr_options->require_tos && isset($posted['mepr_agree_to_tos'])) {
            update_user_meta($user_id, 'mepr_agree_to_tos', true);
        }

        // Even though the validate_extra_profile_fields function will show an error on the
        // dashboard profile. It doesn't prevent the profile from saved because
        // user_profile_update_errors is called after the account has been saved which is really lame
        // So let's take care of that here. $validated should ALWAYS be true, except in this one case.
        if (!$validated) {
            $errors = self::validate_extra_profile_fields();
        }

        if (empty($errors)) {
            // TODO: move this somewhere it makes more sense.
            if (isset($posted['mepr-geo-country'])) {
                update_user_meta($user_id, 'mepr-geo-country', wp_slash(sanitize_text_field(wp_unslash($posted['mepr-geo-country']))));
            }

            foreach ($custom_fields as $line) {
                // Allows fields to be selectively saved.
                if (! empty($selected) && ! in_array($line->field_key, $selected, true)) {
                    continue;
                }

                // Don't do anything if this field isn't shown during signup, and this is a signup.
                if ($is_signup && !MeprUsersHelper::is_signup_custom_field_visible($line, $product)) {
                    continue;
                }
                // Only allow admin to update if it is not shown in account.
                if (!is_admin() && !$is_signup && isset($line->show_in_account) && !$line->show_in_account) {
                    continue;
                }

                self::save_custom_field_value($user_id, $line);
            }

            if (!$is_signup) {
                MeprEvent::record('member-account-updated', $user);

                // A profile save that covers a billing field flags the member for the
                // once-per-request billing sync, even when nothing changed, so re-saving
                // pushes the saved details to a gateway customer that lacks them. A full
                // save always covers one, since first_name and last_name are always in
                // the saved fields.
                if (
                    empty($selected) ||
                    !empty(array_intersect($selected, self::billing_detail_meta_keys($mepr_options)))
                ) {
                    self::mark_billing_sync_needed($user_id);
                }
            }

            MeprHooks::do_action('mepr_user_account_saved', $user);

            return true;
        }

        return false;
    }

    /**
     * Persist one custom field's value from $_POST/$_FILES to user meta, type-aware.
     *
     * Single source of truth for custom-field persistence. Handles array fields (checkboxes,
     * multiselect), textarea, file uploads (via wp_upload_bits) and scalars, plus empty-value
     * defaults. Field selection (which fields, signup vs account vs cart) is the caller's job.
     *
     * @param  integer $user_id The user to save to.
     * @param  object  $line    The custom field definition.
     * @return void
     */
    public static function save_custom_field_value($user_id, $line)
    {
        $posted = self::submitted_fields();
        $files  = self::submitted_files();

        $submitted = isset($posted[$line->field_key]) && (
            !empty($posted[$line->field_key])
            || ('0' === $posted[$line->field_key] && in_array($line->field_type, self::ZERO_VALUE_FIELD_TYPES, true))
        );

        if ($submitted) {
            $value = self::normalize_custom_field_value(wp_unslash($posted[$line->field_key]), $line->field_type);
            update_user_meta($user_id, $line->field_key, wp_slash($value));
        } else {
            if ($line->field_type === 'file') {
                if (isset($files[$line->field_key]['error']) && (int) $files[$line->field_key]['error'] !== UPLOAD_ERR_NO_FILE) {
                      $file = map_deep($files[$line->field_key], 'sanitize_text_field');

                    if (!empty($file['name']) && !empty($file['size']) && !empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])) {
                        // Kept so the file being replaced can be removed once the new one is stored.
                        $previous_url = get_user_meta($user_id, $line->field_key, true);

                        add_filter('upload_dir', 'MeprUsersHelper::get_upload_dir');
                        add_filter('upload_mimes', 'MeprUsersHelper::get_allowed_mime_types');

                        $pathinfo = pathinfo($file['name']);
                        $filename = sanitize_file_name($pathinfo['filename'] . '_' . uniqid() . '.' . $pathinfo['extension']);
                        $contents = @file_get_contents($file['tmp_name']);

                        if ($contents !== false) {
                                $file = wp_upload_bits($filename, null, $contents);

                            if (isset($file['url'])) {
                                $new_url = esc_url_raw($file['url']);
                                $stored  = update_user_meta($user_id, $line->field_key, $new_url);

                                // Remove the now-unreachable old file, but only once the new URL is
                                // stored, or a failed write would strand the meta on a deleted file.
                                if ($stored !== false && !empty($previous_url) && $previous_url !== $new_url) {
                                    MeprUsersHelper::delete_user_file($previous_url, $user_id, $line->field_key);
                                }
                            }
                        }

                        remove_filter('upload_mimes', 'MeprUsersHelper::get_allowed_mime_types');
                        remove_filter('upload_dir', 'MeprUsersHelper::get_upload_dir');
                    }
                }
            } else {
                update_user_meta($user_id, $line->field_key, self::normalize_custom_field_value('', $line->field_type));
            }
        }
    }

    /**
     * Normalizes an unslashed custom field value for profile persistence.
     *
     * Keeps a "0" for every type except the single checkbox, which is on or
     * off. Callers decide which types may store a "0" at all (see
     * ZERO_VALUE_FIELD_TYPES). A scalar list value becomes a one item list,
     * and list items that are not scalars or sanitize to empty are dropped.
     *
     * @param string|array $value      The submitted value.
     * @param string       $field_type The registered field type.
     *
     * @return string|array|boolean The normalized value.
     */
    public static function normalize_custom_field_value($value, string $field_type)
    {
        if (in_array($field_type, ['checkboxes', 'multiselect'], true)) {
            $items = array_map('sanitize_text_field', array_filter((array) $value, 'is_scalar'));

            return array_filter($items, static fn($item) => '' !== $item);
        }

        $blank = null === $value || false === $value || '' === $value || [] === $value;

        if ($blank || ('checkbox' === $field_type && empty($value))) {
            return 'checkbox' === $field_type ? false : '';
        }

        return 'textarea' === $field_type ? wp_kses_post($value) : sanitize_text_field($value);
    }

    /**
     * Tells whether a value is a valid URL for a custom field of the url type.
     *
     * @param mixed $value The unslashed value.
     *
     * @return boolean
     */
    public static function is_valid_custom_field_url($value): bool
    {
        return is_string($value) && (bool) preg_match(
            '/(https?:\/\/)?(www\.)?[-a-zA-Z0-9@:%._\+~#=]{2,256}\.[a-z]{2,6}\b([-a-zA-Z0-9@:%_\+.~#()?&\/\/=]*)/',
            sanitize_url($value)
        );
    }

    /**
     * The user-meta keys that make up a member's billing details for gateway sync.
     *
     * Covers the address fields, the VAT number, and the name fields that a
     * gateway's customer record is built from.
     *
     * @param  MeprOptions $mepr_options The options instance.
     * @return string[]
     */
    public static function billing_detail_meta_keys($mepr_options): array
    {
        $address_keys = array_map(
            fn($field) => $field->field_key,
            $mepr_options->address_fields
        );

        return array_merge($address_keys, ['mepr_vat_number', 'first_name', 'last_name']);
    }

    /**
     * Flag a member's billing details as needing a gateway sync, registering the
     * shutdown flush on first use so the sync fires exactly once per request
     * however many times the member is flagged.
     *
     * @param  integer $user_id The user ID.
     * @return void
     */
    public static function mark_billing_sync_needed(int $user_id): void
    {
        self::$users_needing_billing_sync[$user_id] = true;

        if (!self::$billing_sync_flush_registered) {
            add_action('shutdown', 'MeprUsersCtrl::flush_billing_sync');
            self::$billing_sync_flush_registered = true;
        }
    }

    /**
     * Detect a member email change and flag a billing sync. Hooked to
     * profile_update, which fires for front-end account saves and wp-admin
     * profile edits alike (both route email through wp_update_user).
     *
     * @param  integer $user_id       The user ID.
     * @param  WP_User $old_user_data The user record from before the update.
     * @return void
     */
    public static function detect_email_billing_change(int $user_id, WP_User $old_user_data): void
    {
        $user = get_userdata($user_id);

        if ($user && $old_user_data->user_email !== $user->user_email) {
            self::mark_billing_sync_needed($user_id);
        }
    }

    /**
     * Fire mepr_user_billing_details_changed once for each member flagged this
     * request: a member whose email or VAT details changed, or whose profile was
     * saved on the account page or in the admin with any billing field, even
     * when no value changed. Listeners (e.g. the Stripe gateway) re-push the
     * whole customer, so the event carries only the member — not which fields
     * changed, and not whether any did.
     *
     * @return void
     */
    public static function flush_billing_sync(): void
    {
        foreach (array_keys(self::$users_needing_billing_sync) as $user_id) {
            MeprHooks::do_action('mepr_user_billing_details_changed', new MeprUser($user_id));
        }

        self::$users_needing_billing_sync = [];
    }

    /**
     * Validate a file custom field against the submitted files.
     *
     * Shared by the signup, account and cart checkout validators.
     *
     * @param  object     $line       The custom field definition.
     * @param  string     $field_name The field name shown in messages.
     * @param  array|null $files      The submitted files, or null to use the current request's.
     * @return string The error message, or an empty string when the field is valid.
     */
    public static function validate_file_custom_field($line, $field_name, $files = null)
    {
        $files         = $files ?? self::submitted_files();
        $upload_error  = $files[$line->field_key]['error'] ?? UPLOAD_ERR_NO_FILE;
        $file_provided = (int) $upload_error !== UPLOAD_ERR_NO_FILE;

        if (!$file_provided) {
            // No new upload: a required field is met by a file already stored for the user.
            if ($line->required && empty(get_user_meta(get_current_user_id(), $line->field_key, true))) {
                // Translators: %s: field name.
                return sprintf(__('%s is required.', 'memberpress'), $field_name);
            }

            return '';
        }

        $file = map_deep($files[$line->field_key], 'sanitize_text_field');

        if (empty($file['tmp_name']) || empty($file['name']) || empty($file['size'])) {
            // Translators: %s: field name.
            return $line->required ? sprintf(__('%s is required.', 'memberpress'), $field_name) : '';
        }

        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            // Translators: %s: field name.
            return sprintf(__('%s could not be uploaded.', 'memberpress'), $field_name);
        }

        add_filter('upload_mimes', 'MeprUsersHelper::get_allowed_mime_types');
        $wp_filetype = wp_check_filetype($file['name']);
        remove_filter('upload_mimes', 'MeprUsersHelper::get_allowed_mime_types');

        if (!$wp_filetype['ext'] && !current_user_can('unfiltered_upload')) {
            // Translators: %s: field name.
            return sprintf(__('%s file type not allowed.', 'memberpress'), $field_name);
        }

        return '';
    }

    /**
     * Validate extra profile fields for a user.
     * Should be moved to the Model eventually
     * This should be run before MeprUsersCtrl::save_extra_profile_fields is run
     *
     * @param  WP_Error|null  $errors    WP_Error object to add errors to.
     * @param  boolean|null   $update    Whether this is an update or a new user.
     * @param  WP_User|null   $user      The user object.
     * @param  boolean        $is_signup Whether this is during signup.
     * @param  object|boolean $product   The product object.
     * @param  array          $selected  The selected fields to validate.
     * @return array                     Array of validation errors.
     */
    public static function validate_extra_profile_fields(
        $errors = null,
        $update = null,
        $user = null,
        $is_signup = false,
        $product = false,
        $selected = []
    ) {
        $mepr_options = MeprOptions::fetch();
        $errs         = [];
        $posted       = self::submitted_fields();
        $files        = self::submitted_files();

        // Prevent checking when adding a new user via WP's New User system
        // or if an admin is editing the profile in the dashboard.
        if ($update === false || ($update !== false && MeprUtils::is_mepr_admin() && is_admin())) {
            return $errs;
        }

        // Get the right custom fields.
        if ($is_signup && $product !== false) {
            if ($product->customize_profile_fields) {
                $custom_fields = $product->custom_profile_fields();
            } else {
                $custom_fields = $mepr_options->custom_fields;
            }
        } elseif (!is_null($user)) {
            $mepr_user     = new MeprUser($user->ID);
            $custom_fields = $is_signup ? $mepr_user->custom_profile_fields() : $mepr_user->account_custom_profile_fields();
        } else {
            $custom_fields = $mepr_options->custom_fields;
        }

        // If the address line is set in POST then we should validate it.
        if (isset($posted['mepr-address-one'])) {
            $custom_fields = array_merge($mepr_options->address_fields, $custom_fields);
        }

        foreach ($custom_fields as $line) {
            // Error text can reach plain-text outputs, so emoji stored as entities are decoded.
            $field_name = MeprUtils::decode_emoji(stripslashes($line->field_name));

            // Allows fields to be selectively validated.
            if (! empty($selected) && ! in_array($line->field_key, $selected, true)) {
                continue;
            }

            // If we're processing a signup and the custom field is not set
            // to show on signup we need to make sure it isn't required.
            if ($is_signup && $line->required && !MeprUsersHelper::is_signup_custom_field_visible($line, $product)) {
                $line->required = false;
            } elseif (!$is_signup && !is_admin() && isset($line->show_in_account) && !$line->show_in_account) {
                // Account page shouldn't show errors if the fields have been hidden from the account page.
                $line->required = false;
            }

            // Special handling for state/province field - not required for countries without states.
            if ($line->field_key === 'mepr-address-state' && isset($posted['mepr-address-country'])) {
                $country = sanitize_text_field(wp_unslash($posted['mepr-address-country']));
                if (in_array($country, MeprUtils::get_countries_without_states(), true)) {
                    $line->required = false;
                }
            }

            if (
                $line->required && 'file' !== $line->field_type && (
                    !isset($posted[$line->field_key]) || (
                        empty($posted[$line->field_key]) && (
                            '0' !== $posted[$line->field_key]
                            || !in_array($line->field_type, self::ZERO_VALUE_FIELD_TYPES, true)
                        )
                    )
                )
            ) {
                $errs[$line->field_key] = sprintf(
                    // Translators: %s: field name.
                    __('%s is required.', 'memberpress'),
                    $field_name
                );

                // This allows us to run this on dashboard profile fields as well as front end.
                if (is_object($errors)) {
                    $errors->add($line->field_key, sprintf(
                        // Translators: %s: field name.
                        __('%s is required.', 'memberpress'),
                        $field_name
                    ));
                }
            }

            if ('file' === $line->field_type) {
                $file_error = self::validate_file_custom_field($line, $field_name, $files);

                if ('' !== $file_error) {
                    $errs[$line->field_key] = $file_error;
                }
            }

            if ($line->required && 'email' === $line->field_type && !empty($posted[$line->field_key])) {
                if (!is_email(stripcslashes(sanitize_email(wp_unslash($posted[$line->field_key]))))) {
                    $errs[$line->field_key] = sprintf(
                        // Translators: %s: field name.
                        __('%s is not a valid email address.', 'memberpress'),
                        $field_name
                    );
                }
            }

            if ($line->required && 'url' === $line->field_type && !empty($posted[$line->field_key])) {
                if (!self::is_valid_custom_field_url(wp_unslash($posted[$line->field_key]))) {
                    $errs[$line->field_key] = sprintf(
                        // Translators: %s: field name.
                        __('%s is not a valid URL.', 'memberpress'),
                        $field_name
                    );
                }
            }

            if ('date' === $line->field_type && !empty($posted[$line->field_key])) {
                if (!MeprUtils::is_date(sanitize_text_field(wp_unslash($posted[$line->field_key])))) {
                    $errs[$line->field_key] = sprintf(
                        // Translators: %s: field name.
                        __('%s is not a valid date.', 'memberpress'),
                        $field_name
                    );
                }
            }
        }

        return $errs;
    }

    /**
     * Search for users via AJAX.
     *
     * @return void
     */
    public static function user_search()
    {
        if (!MeprUtils::is_mepr_admin()) {
            die('-1');
        }

        // The jQuery suggest plugin has already trimmed and escaped user input (\ becomes \\)
        // so we just need to sanitize the username.
        $s = sanitize_user(MeprAppCtrl::get_param('q'));

        if (strlen($s) < 2) {
            die; // Require 2 characters for matching.
        }

        $users = get_users(['search' => "*$s*"]);

        MeprView::render('/admin/users/search', get_defined_vars());
        die();
    }

    /**
     * Add extra columns to the WordPress Users list table.
     *
     * @param  array $columns The existing columns.
     * @return array          The modified columns.
     */
    public static function add_extra_user_columns($columns)
    {
        $columns['mepr_products']   = __('Active Memberships', 'memberpress');
        $columns['mepr_registered'] = __('Registered', 'memberpress');
        $columns['mepr_last_login'] = __('Last Login', 'memberpress');
        $columns['mepr_num_logins'] = __('# Logins', 'memberpress');

        return $columns;
    }

    /**
     * Define which columns should be sortable in the Users list table.
     *
     * @param  array $cols The sortable columns.
     * @return array       The modified sortable columns.
     */
    public static function sortable_extra_user_columns($cols)
    {
        $cols['mepr_registered'] = 'user_registered';
        $cols['mepr_last_login'] = 'last_login';
        $cols['mepr_num_logins'] = 'num_logins';

        return $cols;
    }

    /**
     * Modify the user query to enable sorting by custom columns.
     *
     * @param  WP_User_Query $query The user query object.
     * @return void
     */
    public static function extra_user_columns_query_override($query)
    {
        global $wpdb;
        $vars    = $query->query_vars;
        $mepr_db = new MeprDb();

        if (isset($vars['orderby']) && $vars['orderby'] === 'last_login') {
            $query->query_fields .= ", (SELECT e.created_at FROM {$mepr_db->events} AS e WHERE {$wpdb->users}.ID = e.evt_id AND e.evt_id_type='" . MeprEvent::$users_str . "' AND e.event = '" . MeprEvent::$login_event_str . "' ORDER BY e.created_at DESC LIMIT 1) AS last_login";
            $query->query_orderby = "ORDER BY last_login {$vars['order']}";
        }

        if (isset($vars['orderby']) && $vars['orderby'] === 'num_logins') {
            $query->query_fields .= ", (SELECT count(*) FROM {$mepr_db->events} AS e WHERE {$wpdb->users}.ID = e.evt_id AND e.evt_id_type='" . MeprEvent::$users_str . "' AND e.event = '" . MeprEvent::$login_event_str . "') AS num_logins";
            $query->query_orderby = "ORDER BY num_logins {$vars['order']}";
        }
    }

    /**
     * Display the content for the custom columns in the Users list table.
     *
     * @param  string  $value       The column value.
     * @param  string  $column_name The name of the column.
     * @param  integer $user_id     The user ID.
     * @return string               The column content.
     */
    public static function manage_extra_user_columns($value, $column_name, $user_id)
    {
        $user = new MeprUser($user_id);

        if ($column_name === 'mepr_registered') {
            $registered = $user->user_registered;
            return MeprAppHelper::format_date($registered, __('Unknown', 'memberpress'), 'M j, Y') . '<br/>' . MeprAppHelper::format_date($registered, __('Unknown', 'memberpress'), 'g:i A');
        }

        if ($column_name === 'mepr_products') {
            $titles = $user->get_active_subscription_titles('<br/>');

            if (!empty($titles)) {
                return $titles;
            } else {
                return __('None', 'memberpress');
            }
        }

        if ($column_name === 'mepr_last_login') {
            $login = $user->get_last_login_data();

            if (!empty($login)) {
                return MeprAppHelper::format_date($login->created_at, __('Never', 'memberpress'), 'M j, Y') . '<br/>' . MeprAppHelper::format_date($login->created_at, __('Never', 'memberpress'), 'g:i A');
            } else {
                return __('Never', 'memberpress');
            }
        }

        if ($column_name === 'mepr_num_logins') {
            return (int)$user->get_num_logins();
        }

        return $value;
    }

    /**
     * Redirect members from the admin area if necessary.
     *
     * @return void
     */
    public static function maybe_redirect_member_from_admin()
    {
        $mepr_options = MeprOptions::fetch();

        // Don't mess up AJAX requests.
        if (wp_doing_ajax()) {
            return;
        }

        // Don't mess up admin_post.php requests.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect check.
        if (strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), 'admin-post.php') !== false && isset($_REQUEST['action'])) {
            return;
        }

        if ($mepr_options->lock_wp_admin && !current_user_can('delete_posts')) {
            MeprUtils::wp_redirect($mepr_options->resolved_login_redirect_url());
        }
    }

    /**
     * Disable the WordPress registration form if necessary.
     *
     * @param  string   $login  The login name.
     * @param  string   $email  The email address.
     * @param  WP_Error $errors The WP_Error object.
     * @return void
     */
    public static function maybe_disable_wp_registration_form($login, $email, $errors)
    {
        $mepr_options = MeprOptions::fetch();

        if ($mepr_options->disable_wp_registration_form) {
            $message = __('You cannot register with this form. Please use the registration page found on the website instead.', 'memberpress');
            $errors->add('mepr_disabled_error', $message);
        }
    }

    /**
     * Disable the WordPress admin bar if necessary.
     *
     * @return void
     */
    public static function maybe_disable_admin_bar()
    {
        $mepr_options = MeprOptions::fetch();

        if (!current_user_can('delete_posts') && $mepr_options->disable_wp_admin_bar) {
            show_admin_bar(false);
        }
    }

    /**
     * Add a meta box to the login page.
     *
     * @return void
     */
    public static function login_page_meta_box()
    {
        global $post;

        $mepr_options = MeprOptions::fetch();

        if (isset($post) && $post instanceof WP_Post && $post->ID === $mepr_options->login_page_id) {
            add_meta_box('mepr_login_page_meta_box', __('MemberPress Settings', 'memberpress'), 'MeprUsersCtrl::show_login_page_meta_box', 'page', 'normal', 'high');
        }
    }

    /**
     * Show the login page meta box.
     *
     * @return void
     */
    public static function show_login_page_meta_box()
    {
        global $post;

        $mepr_options = MeprOptions::fetch();

        if (isset($post) && $post->ID) {
            $manual_login_form = get_post_meta($post->ID, '_mepr_manual_login_form', true);

            MeprView::render('/admin/users/login_page_meta_box', get_defined_vars());
        }
    }

    /**
     * Save post data for the login page.
     *
     * @param  integer $post_id The post ID.
     * @return integer|void
     */
    public static function save_postdata($post_id)
    {
        $post         = get_post($post_id);
        $mepr_options = MeprOptions::fetch();

        if (!wp_verify_nonce((isset($_POST[MeprUser::$nonce_str])) ? sanitize_text_field(wp_unslash($_POST[MeprUser::$nonce_str])) : '', MeprUser::$nonce_str . wp_salt())) {
            return $post_id; // Nonce prevents meta data from being wiped on move to trash.
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return $post_id;
        }

        if (defined('DOING_AJAX')) {
            return;
        }

        if (!empty($post) && $post->ID === $mepr_options->login_page_id) {
            $manual_login_form = (isset($_POST['_mepr_manual_login_form']));
            update_post_meta($post->ID, '_mepr_manual_login_form', $manual_login_form);
        }
    }

    /**
     * List a user's subscriptions.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function list_users_subscriptions($atts, $content = '')
    {
        $user          = MeprUtils::get_currentuserinfo();
        $active_rows   = [];
        $inactive_rows = [];
        $alt_row       = 'mp_users_subscriptions_list_alt';

        if (!$user) {
            return '';
        }

        $status = (isset($atts['status'])) ? $atts['status'] : 'all';

        $all_ids    = $user->current_and_prior_subscriptions(); // Returns an array of Product ID's the user has ever been subscribed to.
        $active_ids = $user->active_product_subscriptions('ids');

        foreach ($all_ids as $id) {
            $prd        = new MeprProduct($id);
            $created_at = MeprUser::get_user_product_signup_date($user->ID, $id);

            if (in_array((int) $id, array_map('intval', $active_ids), true) && $status !== 'expired') {
                $expiring_txn = MeprUser::get_user_product_expires_at_date($user->ID, $id, true);
                $renewal_link = '';
                $expires_at   = _x('Unknown', 'ui', 'memberpress');

                if ($expiring_txn instanceof MeprTransaction) {
                    $renewal_link = MeprHooks::apply_filters('mepr_list_subscriptions_renewal_link', $user->renewal_link($expiring_txn->id), $expiring_txn);
                    $expires_at   = MeprAppHelper::format_date($expiring_txn->expires_at, _x('Never', 'ui', 'memberpress'));
                }

                $active_rows[] = (object)[
                    'membership'   => $prd->post_title,
                    'expires'      => $expires_at,
                    'renewal_link' => $renewal_link,
                    'access_url'   => $prd->access_url,
                    'created_at'   => $created_at,
                ];
            } elseif (!in_array((int) $id, array_map('intval', $active_ids), true) && in_array($status, ['expired', 'all'], true)) {
                $inactive_rows[] = (object)[
                    'membership'    => $prd->post_title,
                    'purchase_link' => $prd->url(),
                    'created_at'    => $created_at,
                ];
            }
        }

        // Sorting active subs.
        if (!empty($active_rows) && isset($atts['orderby']) && in_array($atts['orderby'], ['date', 'title'], true)) {
            if ($atts['orderby'] === 'date') {
                if ($atts['order'] === 'asc') {
                    usort($active_rows, function ($a, $b) {
                        return $a->created_at <=> $b->created_at;
                    });
                } else {
                    usort($active_rows, function ($a, $b) {
                        return $b->created_at <=> $a->created_at;
                    });
                }
            }
            if ($atts['orderby'] === 'title') {
                if ($atts['order'] === 'desc') {
                    usort($active_rows, function ($a, $b) {
                        return $b->membership <=> $a->membership;
                    });
                } else {
                    usort($active_rows, function ($a, $b) {
                        return $a->membership <=> $b->membership;
                    });
                }
            }
        }

        // Sorting inactive subs.
        if (!empty($inactive_rows) && isset($atts['orderby']) && in_array($atts['orderby'], ['date', 'title'], true)) {
            if ($atts['orderby'] === 'date') {
                if ($atts['order'] === 'asc') {
                    usort($inactive_rows, function ($a, $b) {
                        return $a->created_at <=> $b->created_at;
                    });
                } else {
                    usort($inactive_rows, function ($a, $b) {
                        return $b->created_at <=> $a->created_at;
                    });
                }
            }
            if ($atts['orderby'] === 'title') {
                if ($atts['order'] === 'desc') {
                    usort($inactive_rows, function ($a, $b) {
                        return $b->membership <=> $a->membership;
                    });
                } else {
                    usort($inactive_rows, function ($a, $b) {
                        return $a->membership <=> $b->membership;
                    });
                }
            }
        }

        $view_vars = get_defined_vars();
        $output    = MeprView::capture(static function () use ($view_vars) {
            MeprView::render('/shortcodes/list_users_subscriptions', $view_vars);
        });
        return $output;
    }

    /**
     * Adds shortcode for displaying user files
     *
     * @param  mixed $atts    The shortcode attributes.
     * @param  mixed $content The content of the shortcode.
     * @return mixed
     */
    public static function show_user_file($atts, $content = '')
    {
        $key    = (isset($atts['slug'])) ? sanitize_text_field($atts['slug']) : '';
        $userid = (isset($atts['userid'])) ? intval($atts['userid']) : get_current_user_id();

        $mepr_options  = MeprOptions::fetch();
        $custom_fields = (array) $mepr_options->custom_fields;

        $field = array_filter($custom_fields, function ($field) use ($key) {
            return $field->field_key === $key && $field->field_type === 'file';
        });

        if (empty($field)) {
            return;
        }

        $download = get_user_meta($userid, $key, true);

        if (false === MeprUsersHelper::uploaded_file_exists($download)) {
            return;
        }

        $view_vars = get_defined_vars();
        $output    = MeprView::capture(static function () use ($view_vars) {
            MeprView::render('/shortcodes/user_files', $view_vars);
        });
        return $output;
    }

    /**
     * Get the active membership titles for a user.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string|void
     */
    public static function get_user_active_membership_titles($atts, $content = '')
    {
        $userid = (isset($atts['userid']) && !empty($atts['userid'])) ? (int)trim($atts['userid']) : get_current_user_id();

        if (!$userid) {
            return;
        }

        $user    = new MeprUser($userid);
        $message = (isset($atts['message']) && !empty($atts['message'])) ? wp_kses_post($atts['message']) : '';
        $titles  = esc_attr(trim($user->get_active_subscription_titles()));

        return ('' !== $titles) ? $titles : $message;
    }
}
