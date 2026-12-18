<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprMembersCtrl extends MeprBaseCtrl
{
    /**
     * Loads hooks for various actions and filters related to members.
     *
     * @return void
     */
    public function load_hooks()
    {
        // Screen Options.
        $hook = 'memberpress_page_memberpress-members';
        add_action("load-{$hook}", [$this,'add_screen_options']);
        add_filter('set_screen_option_mepr_members_perpage', [$this,'setup_screen_options'], 10, 3);
        add_filter("manage_{$hook}_columns", [$this, 'get_columns'], 0);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);

        // Update listing meta.
        add_action('mepr_txn_store', [$this, 'update_txn_meta']);
        add_action('mepr_txn_destroy', [$this, 'update_txn_meta']);
        add_action('mepr_event_store', [$this, 'update_event_meta']);
        add_action('mepr_event_destroy', [$this, 'update_event_meta']);
        add_action('user_register', [$this, 'update_member_meta']);
        add_action('profile_update', [$this, 'update_member_meta']);
        add_action('delete_user', [$this, 'delete_member_meta']);
        add_action('mepr_table_controls_search', [$this, 'table_search_box']);
        add_action('mepr_subscription_deleted', [$this, 'update_member_data_from_subscription']);
        add_action('mepr_subscription_status_cancelled', [$this, 'update_member_data_from_subscription']);
        add_action('mepr_subscription_status_suspended', [$this, 'update_member_data_from_subscription']);
        add_action('mepr_subscription_status_pending', [$this, 'update_member_data_from_subscription']);
        add_action('mepr_subscription_status_active', [$this, 'update_member_data_from_subscription']);
        add_action('mepr_transaction_expired', [$this, 'update_txn_meta'], 11, 2);

        if (is_multisite()) {
            add_action('add_user_to_blog', [$this, 'update_member_meta']);
            add_action('remove_user_from_blog', [$this, 'delete_member_meta']);
        }

        // Export members.
        add_action('wp_ajax_mepr_members', [$this, 'csv']);
        add_action('mepr_control_table_footer', [$this, 'export_footer_link'], 10, 3);

        // Keeping members up to date.
        add_filter('cron_schedules', [$this, 'intervals']);
        add_action('mepr_member_data_updater_worker', [$this, 'ensure_sync_job_queued']);

        MeprUtils::schedule_event_on_init(
            time() + MeprUtils::minutes(10),
            'mepr_member_data_updater_interval',
            'mepr_member_data_updater_worker'
        );
    }

    /**
     * Adds custom intervals for cron schedules.
     *
     * @param array $schedules The existing schedules.
     *
     * @return array The modified schedules.
     */
    public function intervals($schedules)
    {
        $schedules['mepr_member_data_updater_interval'] = [
            'interval' => MeprUtils::minutes(10),
            'display'  => 'MemberPress Member Data Update Interval',
        ];

        return $schedules;
    }

    /**
     * Unschedules the member data heartbeat.
     *
     * @return void
     */
    public static function unschedule_events()
    {
        wp_clear_scheduled_hook('mepr_member_data_updater_worker');
    }

    /**
     * Ensures a member data sync job is queued.
     *
     * The job itself batches, paces, and re-queues its own work; this
     * heartbeat only restores it when the queue holds no copy, so the
     * recurring sweep survives lost or failed job rows.
     *
     * @return void
     */
    public function ensure_sync_job_queued()
    {
        $jobs = new MeprJobs();

        if ($jobs->is_job_queued(MeprMemberDataSyncJob::class)) {
            return;
        }

        $jobs->enqueue(MeprMemberDataSyncJob::class, [], 'now', MeprMemberDataSyncJob::PRIORITY);
    }

    /**
     * Enqueues scripts and styles for the members page.
     *
     * @param string $hook The current admin page hook.
     *
     * @return void
     */
    public function enqueue_scripts($hook)
    {
        if ($hook === 'memberpress_page_memberpress-members' || $hook === 'memberpress_page_memberpress-new-member') {
            wp_register_script('mepr-table-controls-js', MEPR_JS_URL . '/table_controls.js', ['jquery'], MEPR_VERSION);
            wp_register_script('mepr-timepicker-js', MEPR_JS_URL . '/vendor/jquery-ui-timepicker-addon.js', ['jquery-ui-datepicker']);
            wp_register_script('mepr-date-picker-js', MEPR_JS_URL . '/date_picker.js', ['mepr-timepicker-js'], MEPR_VERSION);
            wp_register_script('mphelpers', MEPR_JS_URL . '/mphelpers.js', ['suggest'], MEPR_VERSION);
            wp_enqueue_script(
                'mepr-members-js',
                MEPR_JS_URL . '/admin_members.js',
                ['mepr-table-controls-js','jquery','mphelpers','mepr-date-picker-js','mepr-settings-table-js'],
                MEPR_VERSION
            );

            wp_register_style('mepr-jquery-ui-smoothness', MEPR_CSS_URL . '/vendor/jquery-ui/smoothness.min.css', [], '1.13.3');
            wp_register_style('jquery-ui-timepicker-addon', MEPR_CSS_URL . '/vendor/jquery-ui-timepicker-addon.css', ['mepr-jquery-ui-smoothness'], MEPR_VERSION);
            wp_enqueue_style('mepr-members-css', MEPR_CSS_URL . '/admin-members.css', ['mepr-settings-table-css','jquery-ui-timepicker-addon'], MEPR_VERSION);
        }
    }

    /**
     * Handles the listing of members, including creating new members.
     *
     * @return void
     */
    public function listing()
    {
        $action = MeprAppCtrl::get_param('action', false);
        if ($action === 'new') {
            $this->new_member();
        } elseif (MeprUtils::is_post_request() && $action === 'create') {
            $this->create_member();
        } else {
            $this->display_list();
        }
    }

    /**
     * Retrieves the columns for the members list table.
     *
     * @return array The columns for the members list table.
     */
    public function get_columns()
    {
        $cols = [
            'col_id'                   => __('Id', 'memberpress'),
            // 'col_photo' => __('Photo'),
            'col_username'             => __('Username', 'memberpress'),
            'col_email'                => __('Email', 'memberpress'),
            'col_status'               => __('Status', 'memberpress'),
            'col_name'                 => __('Name', 'memberpress'),
            'col_sub_info'             => __('Subscriptions', 'memberpress'),
            'col_txn_info'             => __('Transactions', 'memberpress'),
            // 'col_info' => __('Info', 'memberpress'),
            // 'col_txn_count' => __('Transactions', 'memberpress'),
            // 'col_expired_txn_count' => __('Expired Transactions'),
            // 'col_active_txn_count' => __('Active Transactions'),
            // 'col_sub_count' => __('Subscriptions', 'memberpress'),
            // 'col_pending_sub_count' => __('Pending Subscriptions'),
            // 'col_active_sub_count' => __('Enabled Subscriptions'),
            // 'col_suspended_sub_count' => __('Paused Subscriptions'),
            // 'col_cancelled_sub_count' => __('Stopped Subscriptions'),
            'col_memberships'          => __('Memberships', 'memberpress'),
            'col_inactive_memberships' => __('Inactive Memberships', 'memberpress'),
            'col_last_login_date'      => __('Last Login', 'memberpress'),
            'col_login_count'          => __('Logins', 'memberpress'),
            'col_total_spent'          => __('Value', 'memberpress'),
            'col_registered'           => __('Registered', 'memberpress'),
        ];

        return MeprHooks::apply_filters('mepr_admin_members_cols', $cols);
    }

    /**
     * Displays the list of members.
     *
     * @param string $message Optional message to display.
     * @param array  $errors  Optional array of errors to display.
     *
     * @return void
     */
    public function display_list($message = '', $errors = [])
    {
        $screen = get_current_screen();

        $list_table = new MeprMembersTable($screen, $this->get_columns());
        $list_table->prepare_items();

        MeprView::render('/admin/members/list', compact('message', 'list_table'));
    }

    /**
     * Displays the form for creating a new member.
     *
     * @param MeprUser        $member      Optional member object.
     * @param MeprTransaction $transaction Optional transaction object.
     * @param string          $errors      Optional errors to display.
     * @param string          $message     Optional message to display.
     *
     * @return void
     */
    public function new_member($member = null, $transaction = null, $errors = '', $message = '')
    {
        $mepr_options = MeprOptions::fetch();

        if (empty($member)) {
            $member                    = new MeprUser();
            $member->send_notification = true;
            $member->password          = wp_generate_password(24);
        }

        if (empty($transaction)) {
            $transaction               = new MeprTransaction();
            $transaction->status       = MeprTransaction::$complete_str; // Default this to complete in this case.
            $transaction->send_welcome = true;
        }

        MeprView::render('/admin/members/new_member', compact('mepr_options', 'member', 'transaction', 'errors', 'message'));
    }

    /**
     * Creates a new member based on form input.
     *
     * @return mixed
     */
    public function create_member()
    {
        check_admin_referer('mepr_create_member', 'mepr_members_nonce');

        $mepr_options = MeprOptions::fetch();
        $errors       = $this->validate_new_member();
        $message      = '';

        $member = new MeprUser();
        $member->load_from_array(array_map('sanitize_text_field', wp_unslash($_POST['member'] ?? [])));
        $member->send_notification = isset($_POST['member']['send_notification']);

        // Just here in case things fail so we can show the same password when the new_member page is re-displayed.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept slashed like core wp_signon()/edit_user(), which hash the slashed value.
        $member->password   = $_POST['member']['user_pass'] ?? '';
        $member->user_email = sanitize_email(wp_unslash($_POST['member']['user_email'] ?? ''));

        $transaction = new MeprTransaction();
        $transaction->load_from_array(array_map('sanitize_text_field', wp_unslash($_POST['transaction'] ?? [])));
        $transaction->send_welcome      = isset($_POST['transaction']['send_welcome']);
        $_POST['transaction']['amount'] = MeprUtils::format_currency_us_float(sanitize_text_field(wp_unslash($_POST['transaction']['amount'] ?? ''))); // Don't forget this, or the members page and emails will have $0.00 for amounts.
        if ($transaction->total <= 0) {
            $transaction->total = sanitize_text_field(wp_unslash($_POST['transaction']['amount'])); // Don't forget this, or the members page and emails will have $0.00 for amounts.
        }

        if (count($errors) <= 0) {
            try {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept slashed like core wp_signon()/edit_user(), which hash the slashed value.
                $member->set_password($_POST['member']['user_pass'] ?? '');
                $member->store();

                // Needed for autoresponders - call before storing txn.
                MeprHooks::do_action('mepr_signup_user_loaded', $member);

                if ($member->send_notification) {
                      $member->send_password_notification('new');
                }

                $transaction->user_id = $member->ID;
                $transaction->store();

                // Trigger the right events here yo.
                MeprEvent::record('transaction-completed', $transaction);
                MeprEvent::record('non-recurring-transaction-completed', $transaction);

                // Run the signup hooks.
                MeprHooks::do_action('mepr_non_recurring_signup', $transaction);
                MeprHooks::do_action('mepr_signup', $transaction);

                if ($transaction->send_welcome) {
                    MeprUtils::send_signup_notices($transaction);
                } else { // Trigger the event for this yo, as it's normally triggered in send_signup_notices.
                    MeprEvent::record('member-signup-completed', $member, (object)$transaction->rec); // Have to use ->rec here for some reason.
                }

                $message = __('Your new member was created successfully.', 'memberpress');

                return $this->display_list($message);
            } catch (Exception $e) {
                $errors[] = $e->getMessage();
            }
        }

        $this->new_member($member, $transaction, $errors, $message);
    }

    /**
     * Adds screen options for the members page.
     *
     * @return void
     */
    public function add_screen_options()
    {
        add_screen_option('layout_columns');

        $option = 'per_page';

        $args = [
            'label'   => __('Members', 'memberpress'),
            'default' => 10,
            'option'  => 'mepr_members_perpage',
        ];

        add_screen_option($option, $args);
    }

    /**
     * Sets up screen options for the members page.
     *
     * @param mixed  $status The current status.
     * @param string $option The option name.
     * @param mixed  $value  The option value.
     *
     * @return mixed The modified status or value.
     */
    public function setup_screen_options($status, $option, $value)
    {
        if ('mepr_members_perpage' === $option) {
            return $value;
        }

        return $status;
    }

    /**
     * Updates transaction metadata.
     * This is purely for performance ... we don't want to do these queries during a listing
     *
     * @param MeprTransaction $txn        The transaction object.
     * @param boolean         $sub_status Optional subscription status.
     *
     * @return void
     */
    public function update_txn_meta($txn, $sub_status = false)
    {
        $u = $txn->user();
        $u->update_member_data();
    }

    /**
     * Updates event metadata.
     *
     * @param MeprEvent $evt The event object.
     *
     * @return void
     */
    public function update_event_meta($evt)
    {
        if ($evt->evt_id_type === MeprEvent::$users_str && $evt->event === MeprEvent::$login_event_str) {
            $u = $evt->get_data();
            $u->update_member_data();
        }
    }

    /**
     * Updates member metadata.
     *
     * @param integer $user_id The user ID.
     *
     * @return void
     */
    public function update_member_meta($user_id)
    {
        $u = new MeprUser($user_id);
        $u->update_member_data();
    }

    /**
     * Updates member data from a subscription.
     *
     * @param MeprSubscription $subscription The subscription object.
     *
     * @return void
     */
    public function update_member_data_from_subscription($subscription)
    {
        $member = $subscription->user();
        $member->update_member_data();
    }

    /**
     * Deletes member metadata.
     *
     * @param integer $user_id The user ID.
     *
     * @return void
     */
    public function delete_member_meta($user_id)
    {
        $u = new MeprUser($user_id);
        $u->delete_member_data();
    }

    /**
     * Validates the input for creating a new member.
     *
     * @return array An array of validation errors.
     */
    public function validate_new_member()
    {
        check_admin_referer('mepr_create_member', 'mepr_members_nonce');

        $errors = [];
        $usr    = new MeprUser();

        if (!isset($_POST['member']['user_login']) || empty($_POST['member']['user_login'])) {
            $errors[] = __('The username field can\'t be blank.', 'memberpress');
        }

        if (username_exists(sanitize_user(wp_unslash($_POST['member']['user_login'])))) {
            $errors[] = __('This username is already taken.', 'memberpress');
        }

        if (!validate_username(sanitize_user(wp_unslash($_POST['member']['user_login'])))) {
            $errors[] = __('The username must be valid.', 'memberpress');
        }

        if (!isset($_POST['member']['user_email']) || empty($_POST['member']['user_email'])) {
            $errors[] = __('The email field can\'t be blank.', 'memberpress');
        }

        if (email_exists(sanitize_email(wp_unslash($_POST['member']['user_email'])))) {
            $errors[] = __('This email is already being used by another user.', 'memberpress');
        }

        if (!is_email(sanitize_email(wp_unslash($_POST['member']['user_email'])))) {
            $errors[] = __('A valid email must be entered.', 'memberpress');
        }

        // Check password length.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept slashed like core wp_signon()/edit_user(), which hash the slashed value.
        if (isset($_POST['member']['user_pass']) && ! MeprUser::validate_password_length($_POST['member']['user_pass'])) {
            $errors[] = __('Password is too long.', 'memberpress');
        }

        // Simple validation here.
        if (!isset($_POST['transaction']['amount']) || empty($_POST['transaction']['amount'])) {
            $errors[] = __('The transaction amount must be set.', 'memberpress');
        }

        if (preg_match('/[^0-9., ]/', sanitize_text_field(wp_unslash($_POST['transaction']['amount'])))) {
            $errors[] = __('The transaction amount must be a number.', 'memberpress');
        }

        if (empty($_POST['transaction']['trans_num']) || preg_match('#[^a-zA-z0-9_\-]#', sanitize_text_field(wp_unslash($_POST['transaction']['trans_num'])))) {
            $errors[] = __('The Transaction Number is required, and must contain only letters, numbers, underscores and hyphens.', 'memberpress');
        }

        return $errors;
    }

    /**
     * Renders the search box for the members table.
     *
     * @return void
     */
    public function table_search_box()
    {
        if (MeprAppCtrl::get_param('page') === 'memberpress-members') {
            $membership = MeprAppCtrl::get_param('membership', false);
            $status     = MeprAppCtrl::get_param('status', 'all');
            $prds       = MeprProduct::memberships_only(MeprCptModel::all('MeprProduct', false, [
                'orderby' => 'title',
                'order'   => 'ASC',
            ]));
            MeprView::render('/admin/members/search_box', compact('membership', 'status', 'prds'));
        }
    }

    /**
     * Exports members data to a CSV file.
     *
     * @return void
     */
    public function csv()
    {
        check_ajax_referer('export_members', 'mepr_members_nonce');

        if (!MeprUtils::is_mepr_admin()) {
            MeprUtils::exit_with_status(403, __('Forbidden', 'memberpress'));
        }

        $filename = 'members-' . time();

        // Since we're running WP_List_Table headless we need to do this.
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $GLOBALS['hook_suffix'] = false;

        $screen = get_current_screen();
        $tab    = new MeprMembersTable($screen, $this->get_columns());

        // Both export branches need this; render_csv() exits, so it stays request scoped.
        add_filter('mepr_process_csv_cell', [$this,'process_membership_ids'], 10, 2);

        if (isset($_REQUEST['all']) && !empty($_REQUEST['all'])) {
            $params       = MeprUtils::list_search_params();
            $search       = $params['search'];
            $search_field = $tab->db_search_cols[$params['search-field']] ?? 'any';

            $all = MeprUser::list_table(
                'user_login',
                'ASC',
                '',
                $search,
                $search_field,
                '',
                null,
                true
            );

            add_filter('mepr_process_csv_cell', [$this,'process_custom_field'], 10, 3);
            MeprUtils::render_csv($all['results'], $filename);
        } else {
            $tab->prepare_items();
            MeprUtils::render_csv($tab->get_items(), $filename);
        }
    }

    /**
     * Processes custom fields for CSV export.
     *
     * @param mixed             $field The field value.
     * @param string            $label The field label.
     * @param array|object|null $row   The row the cell came from. Re-reading the stored value
     *                                 needs an `ID` key or property on it.
     *
     * @return mixed The processed field value.
     */
    public function process_custom_field($field, $label, $row = null)
    {
        $mepr_options = MeprOptions::fetch();

        // Pull out our serialized custom field values.
        if (is_serialized($field)) {
            $field_settings = $mepr_options->get_custom_field($label);

            if (empty($field_settings)) {
                return $field;
            }

            if ($field_settings->field_type === 'multiselect' || $field_settings->field_type === 'checkboxes') {
                $value = maybe_unserialize($field);

                // Only a cut on a token boundary reaches this - is_serialized() rejects the
                // rest above - so the re-read is a backstop, not the truncation fix.
                if (!is_array($value)) {
                    $value = self::stored_custom_field_value($row, $label);
                }

                // Broken meta unserializes to false, so export it raw rather than fatal.
                if (!is_array($value)) {
                    MeprUtils::debug_log("Unreadable serialized value for custom field {$label}; exported raw.");
                    return $field;
                }

                $value = $field_settings->field_type === 'checkboxes' ? array_keys($value) : $value;

                return implode(',', array_filter($value, 'is_scalar'));
            }
        }

        return $field;
    }

    /**
     * Formats the membership ID columns for CSV export.
     *
     * The IDs are stored comma separated, which spreadsheets read as one number
     * once the cell is inside a comma delimited CSV, so the list is rejoined with
     * a separator they leave alone. Storage is untouched - filtering relies on it.
     *
     * @param mixed  $field The field value.
     * @param string $label The column key.
     *
     * @return mixed The processed field value.
     */
    public function process_membership_ids($field, $label)
    {
        if (!in_array($label, ['memberships', 'inactive_memberships'], true) || !is_string($field)) {
            return $field;
        }

        $ids = array_filter(array_map('trim', explode(',', $field)), 'strlen');

        // Keep the space: process_csv_row() only quotes a cell holding the delimiter,
        // the enclosure or whitespace, and an unquoted ';' splits a cell in some locales.
        return implode('; ', $ids);
    }

    /**
     * Reads a member's custom field straight from usermeta.
     *
     * @param  array|object $row   The member row the cell came from.
     * @param  string       $label The field label, which is also the meta key.
     * @return mixed The stored value, or false when the row carries no member ID.
     */
    private static function stored_custom_field_value($row, $label)
    {
        $user_id = 0;

        if (is_array($row) && isset($row['ID'])) {
            $user_id = (int) $row['ID'];
        } elseif (is_object($row) && isset($row->ID)) {
            $user_id = (int) $row->ID;
        }

        if ($user_id < 1) {
            return false;
        }

        return get_user_meta($user_id, $label, true);
    }

    /**
     * Adds a footer link for exporting members.
     *
     * @param string  $action     The action name.
     * @param integer $totalitems The total number of items.
     * @param integer $itemcount  The number of items to export.
     *
     * @return void
     */
    public function export_footer_link($action, $totalitems, $itemcount)
    {
        if ($action === 'mepr_members') {
            MeprAppHelper::export_table_link($action, 'export_members', 'mepr_members_nonce', $itemcount);
            ?> | <?php
      MeprAppHelper::export_table_link($action, 'export_members', 'mepr_members_nonce', $totalitems, true);
            $exports = [
                'mepr-export-users-csv'          => __('Export users CSV', 'memberpress'),
                'mepr-export-inactive-users-csv' => __('Export inactive users CSV', 'memberpress'),
            ];
            foreach ($exports as $param => $label) {
                $url = wp_nonce_url(admin_url('admin.php?page=memberpress-options&' . $param), 'mepr_export_users_csv');
                ?> | <a href="<?php echo esc_url($url); ?>"><?php echo esc_html($label); ?></a><?php
            }
        }
    }
}
