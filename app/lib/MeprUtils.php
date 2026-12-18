<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

use MemberPress\GroundLevel\Mothership\Api\Request;
use MemberPress\GroundLevel\Support\Time;

class MeprUtils
{
    public const ADDON_COURSES        = 'courses';
    public const ADDON_COURSE_QUIZZES = 'course-quizzes';
    public const ADDON_COACHKIT       = 'coachkit';
    public const ADDON_MEMBERSHIP_MCP = 'membership-mcp';

    /**
     * Gets the shared configuration for international telephone inputs.
     *
     * @return array<string, mixed> The telephone input configuration.
     */
    public static function get_phone_input_config(): array
    {
        return [
            'defaultCountry'  => strtolower((string) get_option('mepr_biz_country', '')),
            'onlyCountries'   => '',
            'i18n'            => [
                'countryChangedTo' => __('Country changed to', 'memberpress'),
                'countryCode'      => __('country code', 'memberpress'),
                'phoneNumberInput' => __('Phone number input', 'memberpress'),
                'noSearchResults'  => __('No results found', 'memberpress'),
                'oneSearchResult'  => __('1 result found', 'memberpress'),
                // Translators: %s: number of search results.
                'searchResults'    => __('%s results found', 'memberpress'),
            ],
            'uiTranslations' => [
                // Translators: ${countryName}: localized country name; ${dialCode}: country calling code.
                'selectedCountryAriaLabel' => __('Change country for phone number, currently selected ${countryName} (${dialCode})', 'memberpress'),
                'noCountrySelected'         => __('Select country for phone number', 'memberpress'),
                'countryListAriaLabel'      => __('List of countries', 'memberpress'),
                'searchPlaceholder'         => __('Search', 'memberpress'),
                'clearSearchAriaLabel'      => __('Clear search', 'memberpress'),
                'searchEmptyState'          => __('No results found', 'memberpress'),
            ],
        ];
    }

    /**
     * Get the user ID by email.
     * Maybe this should be in MeprUser?
     *
     * @param string $email The email.
     *
     * @return string The user ID.
     */
    public static function get_user_id_by_email($email)
    {
        $user = self::get_user_by('email', $email);
        if (is_object($user)) {
            return $user->ID;
        }

        return '';
    }

    /**
     * Format a Stripe currency amount.
     *
     * @param float $amount The amount to format.
     *
     * @return float The formatted amount.
     */
    public static function format_stripe_currency($amount)
    {
        // Handle zero decimal currencies in Stripe.
        $amount = (MeprStripeGateway::is_zero_decimal_currency(MeprOptions::fetch()->currency_code))
            ? MeprUtils::format_float($amount, 0)
            : MeprUtils::format_float(($amount * 100), 0);

        return $amount;
    }

    /**
     * Determines whether the user is on a MemberPress admin page.
     *
     * @return boolean
     */
    public static function is_memberpress_admin_page()
    {
        if (! is_admin()) {
            return false;
        }
        global $current_screen;
        return preg_match('/^(memberpress|mp-)/', $current_screen->post_type)
            || preg_match('/^memberpress_page_memberpress-/', $current_screen->id);
    }

    /**
     * Determines if a file is an image.
     *
     * @param string $filename The filename.
     *
     * @return boolean
     */
    public static function is_image($filename)
    {
        if (!file_exists($filename)) {
            return false;
        }

        $file_meta = @getimagesize($filename); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if (!is_array($file_meta)) {
            return false;
        }

        $image_mimes = ['image/gif', 'image/jpeg', 'image/png'];

        return in_array($file_meta['mime'], $image_mimes, true);
    }

    /**
     * Looks up month names.
     *
     * @param  boolean       $abbreviations   If true then will return month name abbreviations.
     * @param  false|integer $index           If false then will return the full array of month names, otherwise returns
     *                                        the name of the month at the supplied numeric index.
     * @param  boolean       $one_based_index If true and a numeric $index is supplied the months array will be treated
     *                                        as if the index were one based (meaning January = 1) instead of zero based.
     * @return string[]|string Returns the month name or abbreviation or the full array of month names or abbreviations
     */
    public static function month_names($abbreviations = true, $index = false, $one_based_index = false)
    {
        if ($abbreviations) {
            $months = [
                __('Jan', 'memberpress'),
                __('Feb', 'memberpress'),
                __('Mar', 'memberpress'),
                __('Apr', 'memberpress'),
                __('May', 'memberpress'),
                __('Jun', 'memberpress'),
                __('Jul', 'memberpress'),
                __('Aug', 'memberpress'),
                __('Sept', 'memberpress'),
                __('Oct', 'memberpress'),
                __('Nov', 'memberpress'),
                __('Dec', 'memberpress'),
            ];
        } else {
            $months = [
                __('January', 'memberpress'),
                __('February', 'memberpress'),
                __('March', 'memberpress'),
                __('April', 'memberpress'),
                __('May', 'memberpress'),
                __('June', 'memberpress'),
                __('July', 'memberpress'),
                __('August', 'memberpress'),
                __('September', 'memberpress'),
                __('October', 'memberpress'),
                __('November', 'memberpress'),
                __('December', 'memberpress'),
            ];
        }

        if ($index === false) {
            return $months; // No index then return the full array.
        }

        $index = $one_based_index ? $index - 1 : $index;

        return $months[$index];
    }

    /**
     * Convert days to weeks, months or years ... or leave as days.
     * Eventually we may want to make this more accurate but for now
     * it's just a quick way to more nicely format the trial days.
     *
     * @param integer $days The number of days.
     *
     * @return array The period type and count.
     */
    public static function period_type_from_days($days)
    {
        // Maybe convert to years
        // For now we don't care about leap year.
        if ($days % 365 === 0) {
            return ['years', (int) round($days / 365)];
        } elseif ($days % 30 === 0) {
            // Not as exact as we'd like but as close as it's gonna get for now.
            return ['months', (int) round($days / 30)];
        } elseif ($days % 7 === 0) {
            // Of course this is exact ... easy peasy.
            return ['weeks', (int) round($days / 7)];
        } else {
            return ['days', $days];
        }
    }

    /**
     * Get the period type name.
     *
     * @param string  $period_type The period type.
     * @param integer $count       The count.
     *
     * @return string The period type name.
     */
    public static function period_type_name($period_type, $count = 1)
    {
        $count = (int)$count;

        switch ($period_type) {
            case 'hours':
                return _n('Hour', 'Hours', $count, 'memberpress');
            case 'days':
                return _n('Day', 'Days', $count, 'memberpress');
            case 'weeks':
                return _n('Week', 'Weeks', $count, 'memberpress');
            case 'months':
                return _n('Month', 'Months', $count, 'memberpress');
            case 'years':
                return _n('Year', 'Years', $count, 'memberpress');
            default:
                return $period_type;
        }
    }

    /**
     * Get the period type name.
     *
     * @param string  $time_type The time type.
     * @param integer $count     The count.
     *
     * @return string The time type name.
     */
    public static function time_type_name($time_type, $count = 1)
    {
        $count = (int)$count;

        switch ($time_type) {
            case 'hours':
                return _n('Hour', 'Hours', $count, 'memberpress');
            case 'minutes':
                return _n('Minute', 'Minutes', $count, 'memberpress');
            case 'seconds':
                return _n('Second', 'Seconds', $count, 'memberpress');
            default:
                return $time_type;
        }
    }

    /**
     * Determines if the permalink structure is on.
     *
     * @return boolean
     */
    public static function rewriting_on()
    {
        $permalink_structure = get_option('permalink_structure');
        return ($permalink_structure and !empty($permalink_structure));
    }

    /**
     * Determines if the user is logged in and the current user is the given user ID.
     *
     * @param integer $user_id The user ID.
     *
     * @return boolean
     */
    public static function is_logged_in_and_current_user($user_id)
    {
        $current_user = self::get_currentuserinfo();

        return (self::is_user_logged_in() and (is_object($current_user) && $current_user->ID === (int) $user_id));
    }

    /**
     * Determines if the user is logged in and an admin.
     *
     * @return boolean
     */
    public static function is_logged_in_and_an_admin()
    {
        return (self::is_user_logged_in() and self::is_mepr_admin());
    }

    /**
     * Determines if the user is logged in and a subscriber.
     *
     * @return boolean
     */
    public static function is_logged_in_and_a_subscriber()
    {
        return (self::is_user_logged_in() and self::is_subscriber());
    }

    /**
     * Get the MemberPress admin capability.
     *
     * @return string The MemberPress admin capability.
     */
    public static function get_mepr_admin_capability()
    {
        return MeprHooks::apply_filters('mepr_admin_capability', 'remove_users');
    }

    /**
     * Determines if the user is a MemberPress admin.
     *
     * @param integer $user_id The user ID.
     *
     * @return boolean
     */
    public static function is_mepr_admin($user_id = null)
    {
        $mepr_cap = self::get_mepr_admin_capability();

        if (empty($user_id)) {
            return self::current_user_can($mepr_cap);
        } else {
            return user_can($user_id, $mepr_cap);
        }
    }

    /**
     * Determines if the user is a subscriber.
     *
     * @return boolean
     */
    public static function is_subscriber()
    {
        return (current_user_can('read') && !current_user_can('edit_posts'));
    }

    /**
     * Determines if the current user can a given role.
     *
     * @param string $role The role.
     *
     * @return boolean
     */
    public static function current_user_can($role)
    {
        return current_user_can($role);
    }

    /**
     * Convert minutes to seconds.
     *
     * @param integer $n The number of minutes.
     *
     * @return integer The number of seconds.
     */
    public static function minutes($n = 1)
    {
        return $n * 60;
    }

    /**
     * Convert hours to seconds.
     *
     * @param integer $n The number of hours.
     *
     * @return integer The number of seconds.
     */
    public static function hours($n = 1)
    {
        return $n * self::minutes(60);
    }

    /**
     * Convert days to seconds.
     *
     * @param integer $n The number of days.
     *
     * @return integer The number of seconds.
     */
    public static function days($n = 1)
    {
        return $n * self::hours(24);
    }

    /**
     * Convert weeks to seconds.
     *
     * @param integer $n The number of weeks.
     *
     * @return integer The number of seconds.
     */
    public static function weeks($n = 1)
    {
        return $n * self::days(7);
    }

    /**
     * Raise the PHP execution time limit to a finite number of seconds.
     *
     * The limit restarts from the moment of the call, so call this only inside the routine that
     * needs the extra time. A value below one second is replaced with one minute, so the limit is
     * never lifted entirely. Nothing happens when set_time_limit() is unavailable.
     *
     * @param integer $seconds The number of seconds the current routine may run for.
     *
     * @return void
     */
    public static function extend_time_limit(int $seconds): void
    {
        if (!function_exists('set_time_limit')) {
            return;
        }

        if ($seconds < 1) {
            $seconds = self::minutes(1);
        }

        set_time_limit($seconds); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
    }

    /**
     * Schedule a recurring event, waiting for init when called before it.
     *
     * Scheduling looks the recurrence up through wp_get_schedules(), which fires the
     * cron_schedules filter. Callbacks on that filter may translate their labels, and translating
     * before init trips _load_textdomain_just_in_time(). Nothing is scheduled when the hook
     * already has an event queued.
     *
     * @param integer $timestamp  Unix timestamp (UTC) for when to next run the event.
     * @param string  $recurrence How often the event should recur.
     * @param string  $hook       Action hook to run when the event is executed.
     * @param array   $args       Arguments to pass to the hook callback.
     *
     * @return void
     */
    public static function schedule_event_on_init($timestamp, $recurrence, $hook, $args = [])
    {
        $schedule = function () use ($timestamp, $recurrence, $hook, $args) {
            if (!wp_next_scheduled($hook, $args)) {
                wp_schedule_event($timestamp, $recurrence, $hook, $args);
            }
        };

        if (did_action('init')) {
            $schedule();
            return;
        }

        add_action('init', $schedule);
    }

    /**
     * Convert months to seconds.
     *
     * @param integer $n         The number of months.
     * @param integer $base_ts   The base timestamp.
     * @param boolean $backwards Whether to go backwards.
     * @param integer $day_num   The day number.
     *
     * @return integer The number of seconds.
     */
    public static function months($n, $base_ts = false, $backwards = false, $day_num = false)
    {
        $base_ts = empty($base_ts) ? Time::now() : $base_ts;

        $month_num  = gmdate('n', $base_ts);
        $day_num    = ( (int) $day_num < 1 || (int) $day_num > 31 ) ? gmdate('j', $base_ts) : $day_num;
        $year_num   = gmdate('Y', $base_ts);
        $hour_num   = gmdate('H', $base_ts);
        $minute_num = gmdate('i', $base_ts);
        $second_num = gmdate('s', $base_ts);

        // We're going to use the FIRST DAY of month for our calc date, then adjust the day of month when we're done
        // This allows us to get the correct target month first, then set the right day of month afterwards.
        try {
            $calc_date = new DateTime("{$year_num}-{$month_num}-1 {$hour_num}:{$minute_num}:{$second_num}", new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return 0;
        }

        if ($backwards) {
            $calc_date->modify("-{$n} month");
        } else {
            $calc_date->modify("+{$n} month");
        }

        $days_in_new_month = $calc_date->format('t');

        // Now that we have the right month, let's get the right day of month.
        if ($days_in_new_month < $day_num) {
            $calc_date->modify('last day of this month');
        } elseif ($day_num > 1) {
            // $calc_date is already at the first day of the month, so we'll minus one day here
            $add_days = ( $day_num - 1 );
            $calc_date->modify("+{$add_days} day");
        }

        // If $backwards is true, this will most likely be a negative number so we'll use abs().
        return abs($calc_date->getTimestamp() - $base_ts);
    }

    /**
     * Convert years to seconds.
     *
     * @param integer $n         The number of years.
     * @param integer $base_ts   The base timestamp.
     * @param boolean $backwards Whether to go backwards.
     * @param integer $day_num   The day number.
     * @param integer $month_num The month number.
     *
     * @return integer The number of seconds.
     */
    public static function years($n, $base_ts = false, $backwards = false, $day_num = false, $month_num = false)
    {
        $base_ts = empty($base_ts) ? Time::now() : $base_ts;

        $day_num    = ( (int) $day_num < 1 || (int) $day_num > 31 ) ? gmdate('j', $base_ts) : $day_num;
        $month_num  = ( (int) $month_num < 1 || (int) $month_num > 12 ) ? gmdate('n', $base_ts) : $month_num;
        $year_num   = gmdate('Y', $base_ts);
        $hour_num   = gmdate('H', $base_ts);
        $minute_num = gmdate('i', $base_ts);
        $second_num = gmdate('s', $base_ts);

        try {
            $calc_date = new DateTime("{$year_num}-{$month_num}-{$day_num} {$hour_num}:{$minute_num}:{$second_num}", new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return 0;
        }

        if ($backwards) {
            $calc_date->modify("-{$n} year");
        } else {
            $calc_date->modify("+{$n} year");
        }

        // If we're counting from Feb 29th on a Leap Year to a non-leap year we need to minus 1 day
        // or we'll end up with a March 1st date.
        if ((int) $day_num === 29 && (int) $month_num === 2 && (int) $calc_date->format('L') === 0) {
            $calc_date->modify('-1 day');
        }

        // If $backwards is true, this will most likely be a negative number so we'll use abs().
        return abs($calc_date->getTimestamp() - $base_ts);
    }

    /**
     * Get the whole number of days in one period of the given length, measured from $base_ts.
     *
     * Months and years are measured with self::months() and self::years(), so the period lands on
     * the same clamped day-of-month grid that MeprSubscription::get_expires_at() books access
     * against: one month from January 31st is 28 days, not the 31 that overflowing date math gives.
     *
     * The count is only valid for the $base_ts it was computed from, since the length of a month
     * depends on where it starts. Compute it at the point of use rather than caching it per product.
     *
     * Excludes the grace period, which belongs to the expiry booking rather than to the interval
     * the processor is told to wait.
     *
     * The count matches the expiry MeprSubscription::get_expires_at() books for a payment only when
     * $base_ts, the subscription's renewal_base_date, and the recorded payment all fall on the same
     * UTC day. That holds for a checkout completed in one sitting, which is where this is used. When
     * the subscription row predates the payment by a day or more, get_expires_at() derives its
     * day-of-month from the older row, and the two can differ by a day.
     *
     * @param  integer $period      The number of periods.
     * @param  string  $period_type One of days, weeks, months or years.
     * @param  integer $base_ts     The timestamp the period starts from.
     * @throws InvalidArgumentException If $period is not positive, or $period_type is not a
     *                                  recurring period type.
     * @return integer The number of whole days in the period.
     */
    public static function days_in_period(int $period, string $period_type, int $base_ts): int
    {
        if ($period < 1) {
            throw new InvalidArgumentException(
                sprintf('%d is not a positive number of periods.', (int) $period)
            );
        }

        switch ($period_type) {
            case 'days':
                $period_seconds = self::days($period);
                break;
            case 'weeks':
                $period_seconds = self::weeks($period);
                break;
            case 'months':
                $period_seconds = self::months($period, $base_ts);
                break;
            case 'years':
                $period_seconds = self::years($period, $base_ts);
                break;
            default:
                throw new InvalidArgumentException(
                    sprintf('%s is not a recurring period type.', esc_html($period_type))
                );
        }

        return (int) round($period_seconds / self::days(1));
    }

    /**
     * Convert a timestamp into approximate minutes.
     *
     * @param integer $ts The timestamp.
     *
     * @return integer The approximate minutes.
     */
    public static function tsminutes($ts)
    {
        return (int)($ts / 60);
    }

    /**
     * Convert a timestamp into approximate hours.
     *
     * @param integer $ts The timestamp.
     *
     * @return integer The approximate hours.
     */
    public static function tshours($ts)
    {
        return (int)(self::tsminutes($ts) / 60);
    }

    /**
     * Convert a timestamp into approximate days.
     *
     * @param integer $ts The timestamp.
     *
     * @return integer The approximate days.
     */
    public static function tsdays($ts)
    {
        return (int)(self::tshours($ts) / 24);
    }

    /**
     * Convert a timestamp into approximate weeks.
     *
     * @param integer $ts The timestamp.
     *
     * @return integer The approximate weeks.
     */
    public static function tsweeks($ts)
    {
        return (int)(self::tsdays($ts) / 7);
    }

    /**
     * Make a timestamp date.
     * Coupons rely on this be careful changing it
     *
     * @param integer $month  The month.
     * @param integer $day    The day.
     * @param integer $year   The year.
     * @param boolean $begin  Whether to start at the beginning of the day. Deprecated: use $hour and $minute instead.
     * @param integer $hour   Optional. The hour (0-23). Defaults to 0 for begin, 23 for end.
     * @param integer $minute Optional. The minute (0-59). Defaults to 0 for begin, 59 for end.
     *
     * @return integer The timestamp.
     */
    public static function make_ts_date($month, $day, $year, $begin = false, $hour = null, $minute = null)
    {
        // If hour and minute are provided, use them directly.
        if ($hour !== null && $minute !== null) {
            return gmmktime(
                (int) $hour,
                (int) $minute,
                $begin ? 00 : 59,
                $month,
                $day,
                $year
            );
        }

        // Fallback to legacy behavior for backward compatibility.
        if (true === $begin) {
            return gmmktime(0, 0, 0, $month, $day, $year);
        }
        return gmmktime(23, 59, 59, $month, $day, $year);
    }

    /**
     * Get a date from a timestamp.
     * Coupons rely on this be careful changing it
     *
     * @param integer $ts     The timestamp.
     * @param string  $format The format.
     *
     * @return string The date.
     */
    public static function get_date_from_ts($ts, $format = 'M d, Y')
    {
        if ($ts > 0) {
            return gmdate($format, $ts);
        } else {
            return gmdate($format, Time::now());
        }
    }

    /**
     * Convert a MySQL date to a timestamp.
     *
     * @param string $mysql_date The MySQL date to convert.
     *
     * @return integer The timestamp.
     */
    public static function db_date_to_ts($mysql_date)
    {
        return strtotime($mysql_date);
    }

    /**
     * Convert a timestamp to a MySQL date.
     *
     * @param integer $ts     The timestamp to convert.
     * @param string  $format The date format.
     *
     * @return string The MySQL date.
     */
    public static function ts_to_mysql_date($ts, $format = 'Y-m-d H:i:s')
    {
        return gmdate($format, $ts);
    }

    /**
     * Get the current date and time in MySQL format.
     *
     * @param string $format The date format.
     *
     * @return string The current date and time.
     */
    public static function db_now($format = 'Y-m-d H:i:s')
    {
        return self::ts_to_mysql_date(Time::now(), $format);
    }

    /**
     * Get the MySQL representation of a lifetime.
     *
     * @return string The lifetime representation.
     */
    public static function db_lifetime()
    {
        return '0000-00-00 00:00:00';
    }

    /**
     * Deprecated mysql* functions
     *
     * @param string $mysql_date The MySQL date to convert.
     *
     * @return integer
     */
    public static function mysql_date_to_ts($mysql_date)
    {
        return self::db_date_to_ts($mysql_date);
    }

    /**
     * Get the current date and time in MySQL format.
     *
     * @param string $format The date format.
     *
     * @return string The current date and time.
     */
    public static function mysql_now($format = 'Y-m-d H:i:s')
    {
        return self::db_now($format);
    }

    /**
     * Get the MySQL representation of a lifetime.
     *
     * @return string The lifetime representation.
     */
    public static function mysql_lifetime()
    {
        return self::db_lifetime();
    }

    /**
     * Prepare IDs for use in SQL IN clause.
     *
     * Escapes and prepares an array of IDs (integers) for safe use in SQL IN clauses.
     * Each ID is individually prepared using $wpdb->prepare() to ensure proper escaping.
     *
     * @param  array<int> $ids Array of IDs to prepare.
     * @return string Comma-separated string of prepared IDs ready for use in IN clause.
     */
    public static function prepare_ids_in_sql(array $ids): string
    {
        if (empty($ids)) {
            return '';
        }

        global $wpdb;

        return implode(',', array_map(
            function ($id) use ($wpdb) {
                return $wpdb->prepare('%d', $id);
            },
            $ids
        ));
    }

    /**
     * Validates an ORDER BY clause for use in SQL.
     *
     * Accepts a comma separated list of columns, each optionally qualified with a table alias and
     * followed by ASC or DESC, or RAND(). This is the same as sanitize_sql_orderby() plus the alias.
     * A leading ORDER BY keyword is accepted and dropped.
     *
     * @param  mixed $order_by The ORDER BY clause, with or without the ORDER BY keyword.
     * @return string The clause without the keyword when valid, otherwise an empty string.
     */
    public static function sanitize_order_by($order_by): string
    {
        if (!is_scalar($order_by)) {
            return '';
        }

        $order_by = trim((string) preg_replace('/^\s*ORDER\s+BY\s+/i', '', (string) $order_by));
        $column   = '(?:`?[a-z0-9_]+`?\.)?`?[a-z0-9_]+`?(?:\s+(?:ASC|DESC))?';

        if (preg_match("/^{$column}(?:\s*,\s*{$column})*$/i", $order_by) || preg_match('/^RAND\(\s*\)$/i', $order_by)) {
            return $order_by;
        }

        return '';
    }

    /**
     * Validates a LIMIT clause for use in SQL.
     *
     * Accepts a row count or an offset and a row count, as digits only. A leading LIMIT keyword
     * is accepted and dropped.
     *
     * @param  mixed $limit The LIMIT clause, with or without the LIMIT keyword.
     * @return string The clause without the keyword when valid, otherwise an empty string.
     */
    public static function sanitize_limit($limit): string
    {
        $limit = trim((string) preg_replace('/^\s*LIMIT\s+/i', '', (string) $limit));

        return preg_match('/^\d+(\s*,\s*\d+)?$/', $limit) ? $limit : '';
    }

    /**
     * Convert an array to a string.
     *
     * @param array   $my_array The array to convert.
     * @param boolean $debug    Whether to include debug information.
     * @param integer $level    The level of detail.
     *
     * @return string The string representation.
     */
    public static function array_to_string($my_array, $debug = false, $level = 0)
    {
        return self::object_to_string($my_array);
    }

    /**
     * Convert an object to a string.
     *
     * @param object $object The object to convert.
     *
     * @return string The string representation.
     */
    public static function object_to_string($object)
    {
        return print_r($object, true); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
    }

    /**
     * Inserts into an associative array
     *
     * @param array   $array  The array to insert into.
     * @param array   $values The values to insert.
     * @param integer $offset The offset to insert the values at.
     *
     * @return array The array with the values inserted.
     */
    public static function a_array_insert($array, $values, $offset)
    {
        return array_slice($array, 0, $offset, true) + $values + array_slice($array, $offset, null, true);
    }

    /**
     * Drop in replacement for evil eval
     *
     * @param string $content     The content to replace values in.
     * @param array  $params      The parameters to replace in the content.
     * @param string $start_token The start token.
     * @param string $end_token   The end token.
     *
     * @return string The content with the values replaced.
     */
    public static function replace_vals($content, $params, $start_token = '\\{\$', $end_token = '\\}')
    {
        if (!is_array($params)) {
            return $content;
        }

        $callback     = function ($k) use ($start_token, $end_token) {
            $k = preg_quote($k, '/');
            return "/{$start_token}" . "[^\W_]*{$k}[^\W_]*" . "{$end_token}/";
        };
        $patterns     = array_map($callback, array_keys($params));
        $replacements = array_values($params);

        // Make sure all replacements can be converted to a string yo.
        foreach ($replacements as $i => $val) {
            // The method_exists below causes a fatal error for incomplete classes.
            if ($val instanceof __PHP_Incomplete_Class) {
                $replacements[$i] = '';
                continue;
            }

            // Numbers and strings and objects with __toString are fine as is.
            if (is_string($val) || is_numeric($val) || (is_object($val) && method_exists($val, '__toString'))) {
                continue;
            }

            // Datetime's.
            if ($val instanceof DateTime && isset($val->date)) {
                $replacements[$i] = $val->date;
                continue;
            }

            // If we made it here ???
            $replacements[$i] = '';
        }

        $result = preg_replace($patterns, $replacements, $content);

        // Remove unreplaced tags.
        return preg_replace('({\$.*?})', '', $result);
    }

    /**
     * Format a tax percentage for display.
     *
     * @param float $number The tax percentage.
     *
     * @return string The formatted tax percentage.
     */
    public static function format_tax_percent_for_display($number)
    {
        $number = self::format_float($number, 3) + 0; // Number with period as decimal point - adding 0 will truncate insignificant 0's at the end.

        // How many decimal places are left?
        $num_remain_dec = strlen(substr(strrchr($number, '.'), 1));

        return number_format_i18n($number, $num_remain_dec);
    }

    /**
     * Format a float to a specified number of decimal places.
     *
     * @param float   $number       The number to format.
     * @param integer $num_decimals The number of decimal places.
     *
     * @return string The formatted number.
     */
    public static function format_float($number, $num_decimals = 2)
    {
        return number_format($number, $num_decimals, '.', '');
    }

    /**
     * Format a float and drop zero decimals.
     *
     * @param float   $n            The number to format.
     * @param integer $num_decimals The number of decimal places.
     *
     * @return string The formatted number.
     */
    public static function format_float_drop_zero_decimals($n, $num_decimals = 2)
    {
        return (
            (floor($n) === round($n, $num_decimals))
            ? number_format($n, 0, '.', '')
            : number_format($n, $num_decimals, '.', '')
        );
    }

    /**
     * Convert a value to a float.
     *
     * @param mixed $val The value to convert.
     *
     * @return float The float value.
     */
    public static function float_value($val)
    {
        $val = str_replace(',', '.', $val);
        $val = preg_replace('/\.(?=.*\.)/', '', $val);

        return floatval($val);
    }

    /**
     * Format a currency float.
     *
     * @param float|string $number       The number to format.
     * @param integer      $num_decimals The number of decimal places.
     *
     * @return string The formatted currency.
     */
    public static function format_currency_float($number, $num_decimals = 2)
    {
        if (is_string($number)) {
            $number = self::float_value($number);
        }

        if (function_exists('number_format_i18n')) {
            return number_format_i18n($number, $num_decimals); // The wp way.
        }

        return self::format_float($number, $num_decimals);
    }

    /**
     * Tells whether amounts and their sum fit the decimal(16,2) money columns, which hold
     * at most 14 whole digits.
     *
     * @param float ...$amounts The amounts.
     *
     * @return boolean
     */
    public static function money_fits(float ...$amounts): bool
    {
        foreach ($amounts as $amount) {
            if (abs($amount) >= 1e14) {
                return false;
            }
        }

        return abs(array_sum($amounts)) < 1e14;
    }

    /**
     * Parses a user-entered or locale-formatted number into a US-format float.
     *
     * Separator handling is locale-independent where possible:
     * - All characters other than digits, ".", "," and "-" are stripped first
     *   (spaces, non-breaking spaces, apostrophe-style thousands separators in
     *   any form, backslashes from slashed input, currency symbols).
     * - When both "." and "," are present, the right-most one is the decimal point.
     * - A repeated separator marks thousands groups, unless the final group has
     *   1-2 digits (malformed input like "1.234.56") - then it is a decimal point.
     * - A single separator is a decimal point, unless it has exactly 3 trailing
     *   digits, digits before it, and matches the locale's thousands separator
     *   ("1,000" in en_US, "5.000" in hr) - the one genuinely ambiguous case,
     *   which is resolved by the locale.
     *
     * @param mixed   $number       The number to parse.
     * @param integer $num_decimals The number of decimal places (only used by the
     *                              fallback when $wp_locale is unavailable).
     *
     * @return float|string Float, or a formatted string from the fallback path.
     */
    public static function format_currency_us_float($number, $num_decimals = 2)
    {
        global $wp_locale;

        if (! isset($wp_locale) || false === function_exists('number_format_i18n')) {
            return self::format_float($number, $num_decimals);
        }

        // If it's already a float or int, no processing needed - just return it.
        if (is_float($number) || is_int($number)) {
            return (float) $number;
        }

        $thousands_sep = $wp_locale->number_format['thousands_sep'];

        // Convert to string and trim whitespace.
        $number = trim((string) $number);

        // Strip everything that is not a digit, ".", "," or a sign. This removes
        // whitespace and non-breaking spaces, apostrophe-style thousands separators
        // in any form (typed ', typographic ’, or backslash-escaped input from
        // slashed superglobals), currency symbols, etc. Only "." and "," can be
        // decimal points, so anything else can never change the value.
        $number = preg_replace('/[^0-9.,-]/', '', $number);

        $last_dot   = strrpos($number, '.');
        $last_comma = strrpos($number, ',');

        if ($last_dot !== false && $last_comma !== false) {
            // Both separators present: the last one is the decimal point, regardless of
            // locale. Handles "1.234,56" and "1,234.56" in any locale.
            $decimal_pos = max($last_dot, $last_comma);
            $int_part    = str_replace(['.', ','], '', substr($number, 0, $decimal_pos));
            $frac_part   = str_replace(['.', ','], '', substr($number, $decimal_pos + 1));
            $number      = $int_part . '.' . $frac_part;
        } elseif ($last_dot !== false || $last_comma !== false) {
            $sep          = $last_dot !== false ? '.' : ',';
            $pos          = $last_dot !== false ? $last_dot : $last_comma;
            $digits_after = strlen($number) - $pos - 1;

            if (substr_count($number, $sep) > 1) {
                // Multiple occurrences are thousands separators, unless the last group
                // has 1-2 digits (e.g. "1.234.56") - then the last one is a decimal point.
                if ($digits_after >= 1 && $digits_after <= 2) {
                    $number = str_replace($sep, '', substr($number, 0, $pos)) . '.' . substr($number, $pos + 1);
                } else {
                    $number = str_replace($sep, '', $number);
                }
            } else {
                // A single occurrence is a decimal point, unless it reads as a thousands
                // separator: exactly 3 digits after, digits before, and it is the
                // locale's thousands separator ("1,000" in en_US, "5.000" in hr).
                if ($digits_after === 3 && $pos > 0 && $sep === $thousands_sep) {
                    $number = str_replace($sep, '', $number);
                } elseif ($sep === ',') {
                    $number = substr_replace($number, '.', $pos, 1);
                }
            }
        }

        return (float) $number;
    }

    /**
     * Check if the given (or active) currency is a zero decimal currency.
     *
     * @param  string|null $currency_code ISO 4217 currency code. Null uses active currency.
     * @return boolean True if zero decimal, false otherwise.
     */
    public static function is_zero_decimal_currency($currency_code = null)
    {
        if ($currency_code === null) {
            $currency_code = MeprCurrencyService::get_active_currency();
        }

        return MeprCurrencyService::is_zero_decimal($currency_code);
    }

    /**
     * Check if the current page is a product page.
     *
     * @return boolean True if a product page, false otherwise.
     */
    public static function is_product_page()
    {
        $current_post = self::get_current_post();

        return is_object($current_post) and $current_post->post_type === 'memberpressproduct';
    }

    /**
     * Get the current protocol (http or https).
     *
     * @return string The protocol.
     */
    public static function protocol()
    {
        if (
            is_ssl() ||
            ( defined('MEPR_SECURE_PROXY') && // USER must define this in wp-config.php if they're doing HTTPS between the proxy.
            isset($_SERVER['HTTP_X_FORWARDED_PROTO']) &&
            strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_PROTO']))) === 'https' )
        ) {
            return 'https';
        } else {
            return 'http';
        }
    }

    /**
     * Determines if the current protocol is SSL.
     * Less problemmatic replacement for WordPress' is_ssl() function
     *
     * @return boolean True if SSL, false otherwise.
     */
    public static function is_ssl()
    {
        return (self::protocol() === 'https');
    }

    /**
     * Get a property value from a class.
     *
     * @param string $class_name The class name.
     * @param string $property   The property name.
     *
     * @return mixed|null The property value or null if not found.
     */
    public static function get_property($class_name, $property)
    {
        if (!class_exists($class_name)) {
            return null;
        }
        if (!property_exists($class_name, $property)) {
            return null;
        }

        $vars = get_class_vars($class_name);

        return $vars[$property];
    }

    /**
     * Generate a random string.
     *
     * @param integer $length    The length of the string.
     * @param boolean $lowercase Whether to include lowercase letters.
     * @param boolean $uppercase Whether to include uppercase letters.
     * @param boolean $symbols   Whether to include symbols.
     *
     * @return string The random string.
     */
    public static function random_string($length = 10, $lowercase = true, $uppercase = false, $symbols = false)
    {
        $characters  = '0123456789';
        $characters .= $uppercase ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' : '';
        $characters .= $lowercase ? 'abcdefghijklmnopqrstuvwxyz' : '';
        $characters .= $symbols ? '@#*^%$&!' : '';
        $string      = '';
        $max_index   = strlen($characters) - 1;

        for ($p = 0; $p < $length; $p++) {
            $string .= $characters[wp_rand(0, $max_index)];
        }

        return $string;
    }

    /**
     * Sanitize a string.
     *
     * @param string $string The string to sanitize.
     *
     * @return string The sanitized string.
     */
    public static function sanitize_string($string)
    {
        // Converts "Hey there buddy-boy!" to "hey_there_buddy_boy".
        return str_replace('-', '_', sanitize_title($string));
    }

    /**
     * Turns text that may carry HTML entities into plain text.
     *
     * Exception messages are a mix of escaped and raw text, and a JSON response must carry plain text.
     *
     * @param string $text The possibly escaped text.
     *
     * @return string The text with its HTML entities decoded.
     */
    public static function decode_text($text)
    {
        return html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Flush rewrite rules.
     *
     * @return void
     */
    public static function flush_rewrite_rules()
    {
        // Load our controllers.
        $controllers = glob(MEPR_CTRLS_PATH . '/Mepr*Ctrl.php', GLOB_NOSORT);
        if (is_array($controllers)) {
            foreach ($controllers as $controller) {
                $class = preg_replace('#\.php#', '', basename($controller));

                if (preg_match('#Mepr.*Ctrl#', $class)) {
                    $obj = new $class();

                    // Only act on MeprCptCtrls.
                    if ($obj instanceof MeprCptCtrl) {
                        $obj->register_post_type();
                    }
                }
            }
        }

        flush_rewrite_rules();
    }

    /**
     * Format a protected version of a cc num from the last 4 digits
     *
     * @param string $last4 The last 4 digits of the cc num.
     *
     * @return string The protected cc num.
     */
    public static function cc_num($last4 = '****')
    {
        // If a full cc num happens to get here then it gets reduced to the last4 here.
        $last4 = substr($last4, -4);

        return "**** **** **** {$last4}";
    }

    /**
     * Prints the credit card number capture script for a payment or update-account form.
     *
     * @param string $handle_prefix The handle prefix identifying the form this script belongs to.
     *
     * @return void
     */
    public static function print_cc_number_script($handle_prefix)
    {
        $handle = wp_unique_id($handle_prefix . '-cc-number-');

        wp_register_script($handle, false, ['jquery'], MEPR_VERSION);
        wp_add_inline_script(
            $handle,
            'jQuery(document).ready(function($) {' .
            ' $(\'input.cc-number\').on(\'change blur\', function (e) {' .
            '   var num = $(this).val().replace(/ /g, \'\');' .
            '   $(\'input.mepr-cc-num\').val( num );' .
            ' });' .
            ' });'
        );
        wp_print_scripts(['jquery', $handle]);
    }

    /**
     * Prints the credit card expiration capture script for a payment or update-account form.
     *
     * @param string $handle_prefix The handle prefix identifying the form this script belongs to.
     *
     * @return void
     */
    public static function print_cc_exp_script($handle_prefix)
    {
        $handle = wp_unique_id($handle_prefix . '-cc-exp-');

        wp_register_script($handle, false, ['jquery'], MEPR_VERSION);
        wp_add_inline_script(
            $handle,
            'jQuery(document).ready(function($) {' .
            ' $(\'input.cc-exp\').on(\'change blur\', function (e) {' .
            '   var exp = $(this).payment(\'cardExpiryVal\');' .
            '   $( \'input.cc-exp-month\' ).val( exp.month );' .
            '   $( \'input.cc-exp-year\' ).val( exp.year );' .
            ' });' .
            ' });'
        );
        wp_print_scripts(['jquery', $handle]);
    }

    /**
     * Calculate proration by subscription.
     *
     * @param MeprSubscription $old_sub      The old subscription.
     * @param MeprSubscription $new_sub      The new subscription.
     * @param boolean          $reset_period Whether to reset the period.
     */
    public static function calculate_proration_by_subs($old_sub, $new_sub, $reset_period = false)
    {
        // If no money has changed hands yet then no proration.
        if ($old_sub->trial && $old_sub->trial_amount <= 0.00 && $old_sub->txn_count < 1) {
            return (object)[
                'proration' => 0.00,
                'days'      => 0,
            ];
        }

        // If the subscription has a trial and we're in that first trial payment use trial amount
        // Otherwise use regular price.
        if ($old_sub->trial && $old_sub->trial_amount > 0.00 && (int) $old_sub->txn_count === 1) {
            $old_price = $old_sub->trial_amount; // May need to be updated to trial_total when taxes in paid trials feature is in place.
        } else {
            $old_price = $old_sub->price;
        }

        $new_price          = $new_sub->price;
        $days_in_new_period = $new_sub->days_in_this_period(true);
        $trial_figure       = false;

        $coupon  = $new_sub->coupon();
        $product = $new_sub->product();
        if (
            $new_sub->trial && $new_sub->trial_amount > 0.00 ||
            ($coupon && in_array($coupon->get_discount_mode($product), ['first-payment', 'trial-override'], true))
        ) {
            $new_price          = $new_sub->trial_amount;
            $days_in_new_period = $new_sub->trial_days;
            $trial_figure       = true;
        }

        // Convert the old price from its subscription's currency into the display currency, except beside
        // a primary-currency trial or coupon figure in another display currency: leave the credit as stored.
        $old_price = MeprCurrencyService::credit_for_new_price($old_price, (string) $old_sub->currency, $trial_figure);

        $res = self::calculate_proration(
            $old_price,
            $new_price,
            $old_sub->days_in_this_period(),
            $days_in_new_period,
            $old_sub->days_till_expiration(),
            $reset_period,
            $old_sub,
            $new_sub
        );

        return $res;
    }

    /**
     * Calculate proration.
     *
     * @param float            $old_amount    The old amount.
     * @param float            $new_amount    The new amount.
     * @param string           $old_period    The old period.
     * @param string           $new_period    The new period.
     * @param string           $old_days_left The old days left.
     * @param boolean          $reset_period  Whether to reset the period.
     * @param MeprSubscription $old_sub       The old subscription.
     * @param MeprSubscription $new_sub       The new subscription.
     *
     * @return object The proration.
     */
    public static function calculate_proration(
        $old_amount,
        $new_amount,
        $old_period = 'lifetime',
        $new_period = 'lifetime',
        $old_days_left = 'lifetime',
        $reset_period = false,
        $old_sub = false, // These will be false on non auto-recurring.
        $new_sub = false  // These will be false on non auto-recurring.
    ) {
        // By default days left in the new sub are equal to the days left in the old.
        $new_days_left = $old_days_left;

        if (is_numeric($old_period) && is_numeric($new_period) && $new_sub !== false && $old_amount > 0) {
            // Recurring to recurring.
            if ($old_days_left > $new_period || $reset_period) {
                // What if the days left exceed the $new_period?
                // And the new outstanding amount is greater?
                // Days left should be reset to the new period.
                $new_days_left = $new_period;
            }

            $old_per_day_amount = $old_amount / $old_period;
            $new_per_day_amount = $new_amount / $new_period;

            $old_outstanding_amount = $old_per_day_amount * (int) $old_days_left;
            $new_outstanding_amount = $new_per_day_amount * (int) $new_days_left;

            $proration = $new_outstanding_amount - $old_outstanding_amount;

            $days = $new_days_left;
            if ($proration < 0) {
                $proration = 0;

                if ($new_per_day_amount > 0 && $old_outstanding_amount > 0) {
                    $days = $old_outstanding_amount / $new_per_day_amount;
                } else {
                    $days = ($new_amount > 0 ? ((abs($proration) + $new_amount) / $new_amount) * $new_days_left : 0);
                }
            }
        } elseif (is_numeric($old_period) && is_numeric($old_days_left) && ($new_period === 'lifetime' || $new_sub === false) && $old_amount > 0) {
            // Recurring to lifetime
            // Apply outstanding amount to lifetime purchase
            // Calculate amount of money left on old sub.
            $old_outstanding_amount = (($old_amount / $old_period) * $old_days_left);

            $proration = max($new_amount - $old_outstanding_amount, 0.00);
            $days      = 0; // We just do this thing.
        } elseif ($old_period === 'lifetime' && is_numeric($new_period) && $old_amount > 0) {
            // Lifetime to recurring.
            $proration = max($new_amount - $old_amount, 0.00);
            $days      = $new_period; // (is_numeric($old_days_left) && !$reset_period)?$old_days_left:$new_period;
        } elseif ($old_period === 'lifetime' && $new_period === 'lifetime' && $old_amount > 0) {
            // Lifetime to lifetime.
            $proration = max(($new_amount - $old_amount), 0.00);
            $days      = 0; // We be lifetime brah.
        } else {
            // Default.
            $proration = 0;
            $days      = 0;
        }

        // Don't allow amounts that are less than a dollar but greater than zero.
        $proration = (($proration > 0.00 && $proration < 1.00) ? 1.00 : $proration);
        $days      = ceil($days);
        $proration = self::format_float($proration);

        // Make sure we don't do more than 1 year on days.
        if ($days > 365) {
            $days = 365;
        }

        $prorations = (object)compact('proration', 'days');

        // $old_amount is in the display currency. A trial or coupon figure is in the primary currency: in another
        // display currency the credit is left as stored beside it.
        return MeprHooks::apply_filters('mepr_proration', $prorations, $old_amount, $new_amount, $old_period, $new_period, $old_days_left, $old_sub, $new_sub, $reset_period);
    }

    /**
     * Check if an array is associative.
     *
     * @param array $arr The array to check.
     *
     * @return boolean True if the array is associative, false otherwise.
     */
    public static function is_associative_array($arr)
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    /**
     * Get post meta with default.
     *
     * @param integer $post_id  The post ID.
     * @param string  $meta_key The meta key.
     * @param boolean $single   Whether to return a single value.
     * @param mixed   $default  The default value.
     */
    public static function get_post_meta_with_default($post_id, $meta_key, $single = false, $default = null)
    {
        $pms = get_post_custom($post_id);
        $var = get_post_meta($post_id, $meta_key, $single);

        if (($single and $var === '') or (!$single and $var === [])) {
            // Since false bools are stored as empty string ('') we need
            // to see if the meta_key is actually stored in the db and
            // it's a bool value before we blindly return default.
            if (isset($pms[$meta_key]) and is_bool($default)) {
                return false;
            } else {
                return $default;
            }
        } else {
            return $var;
        }
    }

    /**
     * Convert to plain text.
     *
     * @param string $text The text to convert.
     *
     * @return string The plain text.
     */
    public static function convert_to_plain_text($text)
    {
        $text = preg_replace('~<style[^>]*>[^<]*</style>~', '', $text);
        $text = wp_strip_all_tags($text);
        $text = trim($text);
        $text = preg_replace("~\r~", '', $text); // Make sure we're only dealing with \n's here.
        $text = preg_replace("~\n\n+~", "\n\n", $text); // Reduce 1 or more blank lines to 1.

        return $text;
    }

    /**
     * Splice an associative array.
     *
     * @param array $input       The input array.
     * @param mixed $offset      The offset to splice at.
     * @param mixed $length      The length of the splice.
     * @param array $replacement The replacement array.
     *
     * @return void
     */
    public static function array_splice_assoc(&$input, $offset, $length, $replacement)
    {
        $replacement = (array) $replacement;
        $key_indices = array_flip(array_keys($input));

        if (isset($input[$offset]) && is_string($offset)) {
            $offset = $key_indices[$offset];
        }
        if (isset($input[$length]) && is_string($length)) {
            $length = $key_indices[$length] - $offset;
        }

        $input = array_slice($input, 0, $offset, true)
            + $replacement
            + array_slice($input, $offset + $length, null, true);
    }

    /**
     * Get the post URI.
     *
     * @param integer $post_id The post ID.
     *
     * @return string The post URI.
     */
    public static function post_uri($post_id)
    {
        return preg_replace('!' . preg_quote(home_url(), '!') . '!', '', get_permalink($post_id));
    }

    /**
     * Get the sub type.
     *
     * @param mixed $sub The sub.
     *
     * @return string The sub type.
     */
    public static function get_sub_type($sub)
    {
        if ($sub instanceof MeprSubscription) {
            return 'recurring';
        } elseif ($sub instanceof MeprTransaction) {
            return 'single';
        }

        return false;
    }

    /**
     * Get the current post , and account for non-singular views
     *
     * @return WP_Post The current post.
     */
    public static function get_current_post()
    {
        global $post;

        if (in_the_loop()) {
            $post_id = get_the_ID(); // Returns false or ID.

            if ($post_id !== false && $post_id > 0) {
                $new_post = get_post($post_id); // Returns WP_Post or null.
            }
        }

        if (!isset($new_post) && isset($post) && $post instanceof WP_Post && $post->ID > 0) {
            $new_post = get_post($post->ID); // Returns WP_Post or null.
        }

        return (isset($new_post)) ? $new_post : false;
    }

    /**
     * Render a JSON response.
     *
     * @param mixed   $struct   The data structure to render.
     * @param string  $filename The filename for the response.
     * @param boolean $is_debug Whether to include debug information.
     *
     * @return void
     */
    public static function render_json($struct, $filename = '', $is_debug = false)
    {
        header('Content-Type: text/json');

        if (!$is_debug and !empty($filename)) {
            header("Content-Disposition: attachment; filename=\"{$filename}.json\"");
        }

        die(wp_json_encode($struct));
    }

    /**
     * Render an XML response.
     *
     * @param mixed   $struct   The data structure to render.
     * @param string  $filename The filename for the response.
     * @param boolean $is_debug Whether to include debug information.
     *
     * @return void
     */
    protected function render_xml($struct, $filename = '', $is_debug = false)
    {
        header('Content-Type: text/xml');

        if (!$is_debug and !empty($filename)) {
            header("Content-Disposition: attachment; filename=\"{$filename}.xml\"");
        }

        die(self::to_xml($struct)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML document, node values are escaped for XML in to_xml().
    }

    /**
     * Render a CSV response.
     *
     * @param mixed   $struct   The data structure to render.
     * @param string  $filename The filename for the response.
     * @param boolean $is_debug Whether to include debug information.
     *
     * @return void
     */
    public static function render_csv($struct, $filename = '', $is_debug = false)
    {
        if (!$is_debug) {
            header('Content-Type: text/csv');

            if (!empty($filename)) {
                header("Content-Disposition: attachment; filename=\"{$filename}.csv\"");
            }
        }

        header('Content-Type: text/plain');

        die(self::to_csv($struct)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text CSV, to_csv() always encloses headers and encloses data cells containing the delimiter, enclosure or whitespace, doubling quotes.
    }

    /**
     * Render an unauthorized response.
     *
     * @param string $message The unauthorized message.
     *
     * @return void
     */
    public static function render_unauthorized($message)
    {
        header('WWW-Authenticate: Basic realm="' . self::blogname() . '"');
        header('HTTP/1.0 401 Unauthorized');

        wp_die(
            esc_html(
                sprintf(
                    // Translators: %s: error message.
                    __('UNAUTHORIZED: %s', 'memberpress'),
                    $message
                )
            )
        );
    }

    /**
     * The main function for converting to an XML document.
     * Pass in a multi dimensional array and this recrusively loops through and builds up an XML document.
     *
     * @param  array            $data             The data to convert.
     * @param  string           $root_node_name   What you want the root node to be - defaults to data.
     * @param  SimpleXMLElement $xml              Should only be used recursively.
     * @param  string           $parent_node_name The parent node name.
     * @return string XML
     */
    public static function to_xml($data, $root_node_name = 'memberpressData', $xml = null, $parent_node_name = '')
    {
        // Turn off compatibility mode as simple xml throws a wobbly if you don't.
        // Deprecated as of PHP 5.3
        // if(ini_get('zend.ze1_compatibility_mode') == 1) {
        // ini_set('zend.ze1_compatibility_mode', 0);
        // }.
        if (is_null($xml)) {
            $xml = simplexml_load_string('<?xml version=\'1.0\' encoding=\'utf-8\'?' . '><' . $root_node_name . ' />');
        }

        // Loop through the data passed in.
        foreach ($data as $key => $value) {
            // No numeric keys in our XML please!
            if (is_numeric($key)) {
                if (empty($parent_node_name)) {
                    $key = 'unknownNode_' . (string)$key; // Make string key...
                } else {
                    $key = preg_replace('/s$/', '', $parent_node_name); // We assume that there's an 's' at the end of the string?
                }
            }

            $key = self::camelcase($key);

            // If there is another array found recursively call this function.
            if (is_array($value)) {
                $node = $xml->addChild($key);
                // Recursive call.
                self::to_xml($value, $root_node_name, $node, $key);
            } else {
                // Add single node.
                $value = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $xml->addChild($key, $value);
            }
        }

        // Pass back as string. Or simple xml object if you want!
        return $xml->asXML();
    }

    /**
     * Formats an associative array as CSV and returns the CSV as a string.
     * Can handle nested arrays, headers are named by associative array keys.
     * Adapted from http://us3.php.net/manual/en/function.fputcsv.php#87120
     *
     * @param array   $struct             The structure to convert.
     * @param string  $delimiter          The delimiter.
     * @param string  $enclosure          The enclosure.
     * @param boolean $enclose_all        Whether to enclose all fields.
     * @param string  $telescope          The telescope.
     * @param boolean $null_to_mysql_null Whether to convert null values to MySQL null.
     *
     * @return string The CSV.
     */
    public static function to_csv(
        $struct,
        $delimiter = ',',
        $enclosure = '"',
        $enclose_all = false,
        $telescope = '.',
        $null_to_mysql_null = false
    ) {
        $struct = self::deep_convert_to_associative_array($struct);

        if (self::is_associative_array($struct)) {
            $struct = [$struct];
        }

        $csv     = '';
        $headers = [];
        $lines   = [];

        foreach ($struct as $row) {
            $last_path = ''; // Tracking for the header.
            $lines[]   = self::process_csv_row(
                $row,
                $headers,
                $last_path,
                '',
                $delimiter,
                $enclosure,
                $enclose_all,
                $telescope,
                $null_to_mysql_null,
                $row
            );
        }

        // Always enclose headers.
        $header_cells = str_replace($enclosure, $enclosure . $enclosure, array_keys($headers));
        $csv         .= $enclosure . implode($enclosure . $delimiter . $enclosure, $header_cells) . $enclosure . "\n";

        foreach ($lines as $line) {
            $csv_line = array_merge($headers, $line);
            $csv     .= implode($delimiter, array_values($csv_line)) . "\n";
        }

        return $csv;
    }

    /**
     * Expects an associative array for a row of this data structure. Should
     * handle nested arrays by telescoping header values with the $telescope arg.
     *
     * @param array      $row                The row data.
     * @param array      $headers            The headers.
     * @param string     $last_path          The last path.
     * @param string     $path               The path.
     * @param string     $delimiter          The delimiter.
     * @param string     $enclosure          The enclosure.
     * @param boolean    $enclose_all        Whether to enclose all fields.
     * @param string     $telescope          The telescope.
     * @param boolean    $null_to_mysql_null Whether to convert null values to MySQL null.
     * @param array|null $source_row         The unnested row, passed to the cell filter so a
     *                                       callback can read the record a cell came from.
     *
     * @return array The processed row.
     */
    private static function process_csv_row(
        $row,
        &$headers,
        &$last_path,
        $path = '',
        $delimiter = ',',
        $enclosure = '"',
        $enclose_all = false,
        $telescope = '.',
        $null_to_mysql_null = false,
        $source_row = null
    ) {

        $output = [];

        foreach ($row as $label => $field) {
            $new_path = (empty($path) ? $label : $path . $telescope . $label);

            if (is_null($field) and $null_to_mysql_null) {
                $headers           = self::header_insert($headers, $new_path, $last_path);
                $last_path         = $new_path;
                $output[$new_path] = 'NULL';

                continue;
            }

            $field = MeprHooks::apply_filters('mepr_process_csv_cell', $field, $label, $source_row);

            if (is_array($field)) {
                $output += self::process_csv_row(
                    $field,
                    $headers,
                    $last_path,
                    $new_path,
                    $delimiter,
                    $enclosure,
                    $enclose_all,
                    $telescope,
                    $null_to_mysql_null,
                    $source_row
                );
            } else {
                // Null cells reach preg_match() and str_replace() below, which PHP 8.1 deprecates.
                // Coerced after the filter above, so a filter returning null is covered too.
                $field         = $field ?? '';
                $delimiter_esc = preg_quote($delimiter, '/');
                $enclosure_esc = preg_quote($enclosure, '/');
                $headers       = self::header_insert($headers, $new_path, $last_path);
                $last_path     = $new_path;

                // Enclose fields containing $delimiter, $enclosure or whitespace.
                if ($enclose_all or preg_match("/(?:{$delimiter_esc}|{$enclosure_esc}|\s)/", $field)) {
                          $output[$new_path] = $enclosure . str_replace($enclosure, $enclosure . $enclosure, $field) . $enclosure;
                } else {
                    $output[$new_path] = $field;
                }
            }
        }

        return $output;
    }

    /**
     * Insert a header.
     *
     * @param array  $headers   The headers.
     * @param string $new_path  The new path.
     * @param string $last_path The last path.
     *
     * @return array The headers.
     */
    private static function header_insert($headers, $new_path, $last_path)
    {
        if (!isset($headers[$new_path])) {
            $headers = self::array_insert($headers, $last_path, [$new_path => '']);
        }

        return $headers;
    }

    /**
     * Insert an array.
     *
     * @param array  $array  The array.
     * @param string $index  The index.
     * @param array  $insert The insert.
     *
     * @return array The array.
     */
    public static function array_insert($array, $index, $insert)
    {
        $pos    = array_search($index, array_keys($array), true);
        $pos    = empty($pos) ? 0 : (int)$pos;
        $before = array_slice($array, 0, $pos + 1);
        $after  = array_slice($array, $pos);
        $array  = $before + $insert + $after;

        return $array;
    }

    /**
     * Convert a snake-case string to camel case. The 'lower' parameter
     * will allow you to choose 'lower' camelCase or 'upper' CamelCase.
     *
     * @param string $str  The string to convert.
     * @param string $type The type of camel case.
     *
     * @return string The camel case string.
     */
    public static function camelcase($str, $type = 'lower')
    {
        // Level the playing field.
        $str = strtolower($str);
        // Replace dashes and/or underscores with spaces to prepare for ucwords.
        $str = preg_replace('/[-_]/', ' ', $str);
        // Ucwords bro ... uppercase the first letter of every word.
        $str = ucwords($str);
        // Now get rid of the spaces.
        $str = preg_replace('/ /', '', $str);

        if ($type === 'lower') {
            // Lowercase the first character of the string.
            $str[0] = strtolower($str[0]);
        }

        return $str;
    }

    /**
     * Convert a snake-case string to lower camel case.
     *
     * @param string $str The string to convert.
     *
     * @return string The lower camel case string.
     */
    public static function lower_camelcase($str)
    {
        return self::camelcase($str, 'lower');
    }

    /**
     * Convert a snake-case string to upper camel case.
     *
     * @param string $str The string to convert.
     *
     * @return string The upper camel case string.
     */
    public static function upper_camelcase($str)
    {
        return self::camelcase($str, 'upper');
    }

    /**
     * Convert a string to snake case.
     *
     * @param string $str   The string to convert.
     * @param string $delim The delimiter.
     *
     * @return string The snake case string.
     */
    public static function snakecase($str, $delim = '_')
    {
        // Search for '_-' then just lowercase and ensure correct delim.
        if (preg_match('/[-_]/', $str)) {
            $str = preg_replace('/[-_]/', $delim, $str);
        } else { // Assume camel case.
            $str = preg_replace('/([A-Z])/', $delim . '$1', $str);
            $str = preg_replace('/^' . preg_quote($delim) . '/', '', $str);
        }

        return strtolower($str);
    }

    /**
     * Convert a string to kebab case.
     *
     * @param string $str The string to convert.
     *
     * @return string The kebab case string.
     */
    public static function kebabcase($str)
    {
        return self::snakecase($str, '-');
    }

    /**
     * Convert a string to human case.
     *
     * @param string $str   The string to convert.
     * @param string $delim The delimiter.
     *
     * @return string The human case string.
     */
    public static function humancase($str, $delim = ' ')
    {
        $str = self::snakecase($str, $delim);
        return ucwords($str);
    }

    /**
     * Unsanitize a title.
     *
     * @param string $str The string to unsanitize.
     *
     * @return string The unsanitized string.
     */
    public static function unsanitize_title($str)
    {
        if (!is_string($str)) {
            return __('Unknown', 'memberpress');
        }

        $str = str_replace(['-', '_'], [' ', ' '], $str);
        return ucwords($str);
    }

    /**
     * Deep convert to associative array using JSON.
     * TODO: Find some cleaner way to do a deep convert to an assoc array
     *
     * @param mixed $struct The structure to convert.
     *
     * @return array The associative array.
     */
    public static function deep_convert_to_associative_array($struct)
    {
        return json_decode(json_encode($struct), true);
    }

    /**
     * Hex encode a string.
     *
     * @param string $str   The string to encode.
     * @param string $delim The delimiter.
     *
     * @return string The encoded string.
     */
    public static function hex_encode($str, $delim = '%')
    {
        $encoded = bin2hex($str);
        $encoded = chunk_split($encoded, 2, $delim);
        $encoded = $delim . substr($encoded, 0, strlen($encoded) - strlen($delim));

        return $encoded;
    }

    /**
     * Parses a CSV file and returns an associative array
     *
     * @param string $filepath    The path to the CSV file.
     * @param array  $validations The validations.
     * @param array  $mappings    The mappings.
     *
     * @return array The associative array.
     * @throws Exception If the CSV file is missing required columns.
     */
    public static function parse_csv_file($filepath, $validations = [], $mappings = [])
    {
        $assoc     = $headers = [];
        $col_count = 0;
        $row       = 1;

        try {
            $filesystem = MeprFilesystem::get();
            $content    = $filesystem->get_contents($filepath);
        } catch (Exception $e) {
            MeprUtils::debug_log($e->getMessage());
            $content = false;
        }

        if ($content !== false) {
            $delimiter = self::get_file_delimiter($filepath);

            // Check for BOM - Byte Order Mark.
            $bom = "\xef\xbb\xbf";
            if (strpos($content, $bom) === 0) {
                // Remove BOM from the beginning of the content.
                $content = substr($content, 3);
            }

            // Split the content into lines.
            $lines = explode("\n", $content);

            foreach ($lines as $line) {
                // Skip empty lines.
                if (empty(trim($line))) {
                    continue;
                }

                $data = str_getcsv($line, $delimiter);

                if ($row === 1) {
                    foreach ($data as $i => $header) {
                        if (!empty($header)) {
                            if (isset($mappings[$header])) {
                                $headers[$i] = $mappings[$header];
                            } else {
                                $headers[$i] = $header;
                            }
                        }
                        foreach ($validations as $col => $v) {
                            if (in_array('required', $v, true) && !in_array($col, $headers, true)) {
                                throw new Exception(sprintf(
                                    // Translators: %s: column name.
                                    esc_html__('Your CSV file must contain the column: %s', 'memberpress'),
                                    esc_html($col)
                                ));
                            }
                        }
                    }
                    $col_count = count($headers);
                } else {
                    if (!self::csv_row_is_blank($data)) {
                        $new_row = [];
                        for ($i = 0; $i < $col_count; $i++) {
                            $new_row[$headers[$i]] = $data[$i];
                        }
                        foreach ($validations as $col => $v) {
                            if (in_array('required', $v, true) && !in_array($col, $headers, true)) {
                                throw new Exception(sprintf(
                                    // Translators: %s: column name.
                                    esc_html__('Your CSV file must contain the column: %s', 'memberpress'),
                                    esc_html($col)
                                ));
                            }
                        }
                        $assoc[] = $new_row;
                    }
                }
                ++$row;
            }
        }

        return $assoc;
    }

    /**
     * Retrieves the file delimiter based on the first line of the provided CSV file.
     *
     * @param  string $filepath The path to the CSV file.
     * @return string The detected delimiter character.
     */
    private static function get_file_delimiter($filepath)
    {
        $delimiters = MeprHooks::apply_filters(
            'mepr_csv_tax_rate_delimiters',
            [
                ';'  => 0,
                ','  => 0,
                "\t" => 0,
                '|'  => 0,
            ],
            $filepath
        );

        try {
            $filesystem = MeprFilesystem::get();
            $content    = $filesystem->get_contents($filepath);
        } catch (Exception $e) {
            MeprUtils::debug_log($e->getMessage());
            $content = false;
        }

        if ($content !== false) {
            // Get the first line.
            $lines      = explode("\n", $content);
            $first_line = trim($lines[0]);

            // Check for BOM and remove it if present.
            $bom = "\xef\xbb\xbf";
            if (strpos($first_line, $bom) === 0) {
                $first_line = substr($first_line, 3);
            }

            foreach ($delimiters as $delimiter => &$count) {
                $count = count(str_getcsv($first_line, $delimiter));
            }

            if (max($delimiters) > 0) {
                return array_search(max($delimiters), $delimiters, true);
            }
        }

        return ','; // Default to comma.
    }

    /**
     * Check if a CSV row is blank.
     *
     * @param array $row The row data.
     *
     * @return boolean True if the row is blank, false otherwise.
     */
    private static function csv_row_is_blank($row)
    {
        foreach ($row as $i => $cell) {
            if (!empty($cell)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get countries.
     *
     * @param boolean $prioritize_my_country Whether to prioritize the user's country.
     *
     * @return array The countries.
     */
    public static function countries($prioritize_my_country = true)
    {
        $countries = require(MEPR_I18N_PATH . '/countries.php');

        if ($prioritize_my_country) {
            $country_code = get_option('mepr_biz_country');

            if (!empty($country_code) && isset($countries[$country_code])) {
                $my_country = [$country_code => $countries[$country_code]];
                unset($countries[$country_code]);
                $countries = array_merge($my_country, $countries);
            }
        }

        return MeprHooks::apply_filters(
            'mepr_countries',
            $countries,
            $prioritize_my_country
        );
    }

    /**
     * Get country name.
     *
     * @param string $code The country code.
     *
     * @return string The country name.
     */
    public static function country_name($code)
    {
        $countries = self::countries(false);
        return (isset($countries[$code]) ? $countries[$code] : $code);
    }

    /**
     * Get states.
     *
     * @return array The states.
     */
    public static function states()
    {
        $states = [];
        $sfiles = glob(MEPR_I18N_PATH . '/states/[A-Z][A-Z].php', GLOB_NOSORT);
        if (is_array($sfiles)) {
            foreach ($sfiles as $sfile) {
                $states[basename($sfile, '.php')] = require($sfile);
            }
        }

        return MeprHooks::apply_filters(
            'mepr_states',
            $states
        );
    }

    /**
     * Clean a string.
     *
     * @param string $str The string to clean.
     *
     * @return string The cleaned string.
     */
    public static function clean($str)
    {
        return sanitize_text_field($str);
    }

    /**
     * This is for converting an array that would look something like this into an SQL where clause:
     *        array(
     *          array(
     *            'var' => 'tr.id',
     *            'val' => '28'
     *          ),
     *          array(
     *            'cond' => 'OR',
     *            'var'  => 'tr.txn_type',
     *            'op'   => '<>',
     *            'val'  => 'payment'
     *          )
     *        )
     *
     *      This is mainly used with params coming in from the URL so we don't get any sql injection happening.
     *
     * @param array  $q     The query.
     * @param string $where The where clause.
     *
     * @return string The where clause.
     */
    public static function build_where_clause($q, $where = '')
    {
        global $wpdb;

        if (!empty($q)) {
            foreach ($q as $qk => $qv) {
                if (isset($qv['var']) && isset($qv['val'])) {
                    $cond  = ' ';
                    $cond .= ((isset($qv['cond']) && preg_match('/^(AND|OR)$/i', $qv['cond'])) ? $qv['cond'] : 'AND');
                    $cond .= ' %i';
                    $cond .= ((isset($qv['op']) && preg_match('/^(<>|<|>|<=|>=)$/i', $qv['op'])) ? $qv['op'] : '=');
                    $cond .= is_numeric($qv['val']) ? '%d' : '%s';
                    $var   = preg_match('/^`[\w\.]+`$/', $qv['var']) ? substr($qv['var'], 1, -1) : $qv['var'];

                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- keyword and operator come from fixed lists.
                    $where .= $wpdb->prepare($cond, $var, $qv['val']);
                }
            }
        }

        return $where;
    }

    /**
     * Compress CSS.
     *
     * @param string $buffer The buffer.
     *
     * @return string The compressed CSS.
     */
    public static function compress_css($buffer)
    {
        // Remove comments.
        $buffer = preg_replace('!/\*[^*]*\*+([^/][^*]*\*+)*/!', '', $buffer);

        // Remove tabs, spaces, newlines, etc.
        $buffer = str_replace(["\r\n", "\r", "\n", "\t", '  ', '    ', '    '], '', $buffer);

        return $buffer;
    }

    /**
     * Load price table CSS URL.
     *
     * @return string The price table CSS URL.
     */
    public static function load_price_table_css_url()
    {
        return MEPR_SCRIPT_URL . '&action=mepr_load_css&t=price_table';
    }

    /**
     * Check if an IP address is valid.
     *
     * @param string $ip The IP address.
     *
     * @return boolean True if the IP address is valid, false otherwise.
     */
    public static function is_ip($ip)
    {
        return ((bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6));
    }

    /**
     * Base36 encode.
     *
     * @param integer $base10 The base10 number.
     *
     * @return string The base36 encoded string.
     */
    public static function base36_encode($base10)
    {
        return base_convert($base10, 10, 36);
    }

    /**
     * Base36 decode.
     *
     * @param string $base36 The base36 encoded string.
     *
     * @return integer The base10 number.
     */
    public static function base36_decode($base36)
    {
        return base_convert($base36, 36, 10);
    }

    /**
     * Check if a string is a date.
     *
     * @param string $str The string to check.
     *
     * @return boolean True if the string is a date, false otherwise.
     */
    public static function is_date($str)
    {
        if (!is_string($str)) {
            return false;
        }

        // Validate date formats: YYYY-MM-DD HH:MM:SS or YYYY-MM-DD.
        if (preg_match('/\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?/', $str)) {
            return strtotime($str) !== false;
        }

        $date_format = get_option('date_format');

        // Replace d/m/Y with m/d/Y and validate.
        if ('d/m/Y' === $date_format) {
            $str = preg_replace('/(\d{1,2})\/(\d{1,2})\/(\d{4})/', '$2/$1/$3', $str);

            return strtotime($str) !== false;
        }

        $locale          = get_locale();
        $locale_date_map = require MEPR_I18N_PATH . '/locale_date_map.php';

        // Validate date formats for non-US locales.
        if (array_key_exists($locale, $locale_date_map)) {
            return MeprUtils::validate_international_date($str, $date_format, $locale_date_map[$locale]);
        }

        $d = MeprHooks::apply_filters('mepr_is_date', strtotime($str), $str);

        return ($d !== false);
    }

    /**
     * Validate an international date.
     *
     * @param string $date_str   The date string.
     * @param string $format     The format.
     * @param array  $locale_map The locale map.
     *
     * @return boolean True if the date is valid, false otherwise.
     */
    private static function validate_international_date($date_str, $format, $locale_map)
    {
        $date_str = strtolower($date_str);

        // Try to detect the locale based on month/day names.
        foreach ($locale_map['months'] as $non_english => $english) {
            if (stripos($date_str, $non_english) !== false) {
                $date_str = str_ireplace($non_english, $english, $date_str);
            }
        }
        foreach ($locale_map['days'] as $non_english => $english) {
            if (stripos($date_str, $non_english) !== false) {
                $date_str = str_ireplace($non_english, $english, $date_str);
            }
        }

        $date = DateTime::createFromFormat($format, $date_str);

        return $date && $date->format($format) === $date_str;
    }

    /**
     * Check if a string is a URL.
     *
     * @param string $str The string to check.
     *
     * @return boolean True if the string is a URL, false otherwise.
     */
    public static function is_url($str)
    {
        return preg_match('/https?:\/\/[\w-]+(\.[\w-]{2,})*(:\d{1,5})?/', $str);
    }

    /**
     * Check if a string is an email.
     *
     * @param string $str The string to check.
     *
     * @return boolean True if the string is an email, false otherwise.
     */
    public static function is_email($str)
    {
        return is_email($str);
    }

    /**
     * Check if a string is a phone number.
     *
     * @param string $str The string to check.
     *
     * @return boolean True if the string is a phone number, false otherwise.
     */
    public static function is_phone($str)
    {
        return preg_match('/\(?\d{3}\)?[- ]\d{3}-\d{4}/', $str);
    }

    /**
     * Get the delimiter for a link.
     *
     * @param string $link The link.
     *
     * @return string The delimiter.
     */
    public static function get_delim($link)
    {
        return ((preg_match('#\?#', $link)) ? '&' : '?');
    }

    /**
     * Get HTTP status codes.
     *
     * @return array The HTTP status codes.
     */
    public static function http_status_codes()
    {
        return [
            100 => 'Continue',
            101 => 'Switching Protocols',
            102 => 'Processing',
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            203 => 'Non-Authoritative Information',
            204 => 'No Content',
            205 => 'Reset Content',
            206 => 'Partial Content',
            207 => 'Multi-Status',
            300 => 'Multiple Choices',
            301 => 'Moved Permanently',
            302 => 'Found',
            303 => 'See Other',
            304 => 'Not Modified',
            305 => 'Use Proxy',
            306 => 'Switch Proxy',
            307 => 'Temporary Redirect',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            402 => 'Payment Required',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            406 => 'Not Acceptable',
            407 => 'Proxy Authentication Required',
            408 => 'Request Timeout',
            409 => 'Conflict',
            410 => 'Gone',
            411 => 'Length Required',
            412 => 'Precondition Failed',
            413 => 'Request Entity Too Large',
            414 => 'Request-URI Too Long',
            415 => 'Unsupported Media Type',
            416 => 'Requested Range Not Satisfiable',
            417 => 'Expectation Failed',
            418 => 'I\'m a teapot',
            422 => 'Unprocessable Entity',
            423 => 'Locked',
            424 => 'Failed Dependency',
            425 => 'Unordered Collection',
            426 => 'Upgrade Required',
            449 => 'Retry With',
            450 => 'Blocked by Windows Parental Controls',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            505 => 'HTTP Version Not Supported',
            506 => 'Variant Also Negotiates',
            507 => 'Insufficient Storage',
            509 => 'Bandwidth Limit Exceeded',
            510 => 'Not Extended',
        ];
    }

    /**
     * Exit with status.
     *
     * @param integer $status  The status code.
     * @param string  $message The message.
     */
    public static function exit_with_status($status, $message = '')
    {
        $codes = self::http_status_codes();
        header("HTTP/1.1 {$status} {$codes[$status]}", true, $status);
        exit(esc_html($message));
    }

    /**
     * Log an error.
     *
     * @deprecated Use MeprUtils::debug_log() instead.
     *
     * @param string $error The error.
     */
    public static function error_log($error): void
    {
        _deprecated_function(__METHOD__, '1.12.7', 'MeprUtils::debug_log()');
        self::debug_log($error);
    }

    /**
     * The path of a log file in the uploads directory that web requests cannot read.
     *
     * The directory name ends in a random suffix, so servers that ignore .htaccess cannot serve
     * it at a guessable URL. While debug logging is on, the directory, its deny rule and an
     * empty index.php are created whenever any is missing.
     *
     * @param string $file The log file name.
     *
     * @return string The absolute path.
     */
    public static function protected_log_path($file): string
    {
        $suffix = get_option('mepr_log_dir_suffix');

        if (!$suffix) {
            $suffix = wp_generate_password(16, false);
            update_option('mepr_log_dir_suffix', $suffix);
        }

        $dir = wp_upload_dir(null, false)['basedir'] . '/memberpress-logs-' . $suffix;

        if (self::debug_log_enabled() && wp_mkdir_p($dir)) {
            $guards = [
                '.htaccess' => "Require all denied\nDeny from all\n",
                'index.php' => "<?php\n// Silence is golden.\n",
            ];

            foreach ($guards as $name => $contents) {
                if (!file_exists($dir . '/' . $name)) {
                    file_put_contents($dir . '/' . $name, $contents); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                }
            }
        }

        return $dir . '/' . $file;
    }

    /**
     * Whether debug logging is on.
     *
     * @return boolean
     */
    private static function debug_log_enabled(): bool
    {
        return (bool) MeprHooks::apply_filters('mepr_debug_log_enabled', defined('WP_MEPR_DEBUG') && WP_MEPR_DEBUG);
    }

    /**
     * Debug log.
     *
     * Logging is enabled by WP_MEPR_DEBUG, and the mepr_debug_log_enabled filter can
     * override that in either direction. A throwable in $vars is written as its string
     * form, whose trace shows objects by class name and truncates string arguments.
     *
     * @param string      $message The message to log.
     * @param mixed[]     $vars    Optional array of variables to be printed in a human-readable format. Default [].
     * @param string|null $path    Optional path to log the message to. Default null.
     */
    public static function debug_log($message, $vars = [], $path = null): void
    {
        if (!self::debug_log_enabled()) {
            return;
        }

        // Calling error_log with message_type 3 (file path) does not add a timestamp.
        $timestamp = '[' . gmdate('d-M-Y H:i:s') . ' UTC] ';
        $prefix    = ($path ? $timestamp : '') . 'MemberPress: ';
        $log       = '';

        if (!empty($message)) {
            // Calling error_log with message_type 3 (file path) does not add a newline.
            $log .= ($path ? "\n" : '') . $prefix . $message;
        }

        if (!empty($vars)) {
            foreach ($vars as $var) {
                $log .= "\n" . ($var instanceof Throwable ? (string) $var : print_r($var, true)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
            }
        }

        if (empty($log)) {
            return;
        }

        $log = MeprGatewayLogRedactor::scrub($log);

        if ($path) {
            error_log($log, 3, $path); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        } else {
            error_log($log); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Check if an object is a WP_Error.
     *
     * @param mixed $obj The object to check.
     *
     * @return boolean True if the object is a WP_Error, false otherwise.
     */
    public static function is_wp_error($obj)
    {
        if (is_wp_error($obj)) {
            self::debug_log($obj->get_error_message());
            return true;
        }

        return false;
    }

    /**
     * EMAIL NOTICE METHODS
     **/
    /**
     * Send notices.
     *
     * @param mixed   $obj         The object.
     * @param string  $user_class  The user class.
     * @param string  $admin_class The admin class.
     * @param boolean $force       Whether to force the email to be sent.
     *
     * @return boolean True if the email was sent, false otherwise.
     */
    public static function send_notices($obj, $user_class = null, $admin_class = null, $force = false)
    {
        if ($obj instanceof MeprSubscription) {
            $params = MeprSubscriptionsHelper::get_email_params($obj);
        } elseif ($obj instanceof MeprTransaction) {
            $params = MeprTransactionsHelper::get_email_params($obj);
        } else {
            return false;
        }

        $usr           = $obj->user();
        $disable_email = MeprHooks::apply_filters('mepr_send_email_disable', false, $obj, $user_class, $admin_class);

        try {
            if (!is_null($user_class) && false === (bool) $disable_email) {
                $uemail     = MeprEmailFactory::fetch($user_class);
                $uemail->to = $usr->formatted_email();

                if ($force) {
                    $uemail->send($params);
                } else {
                    $uemail->send_if_enabled($params);
                }
            }

            if (!is_null($admin_class) && false === (bool) $disable_email) {
                $aemail = MeprEmailFactory::fetch($admin_class);

                if ($force) {
                    $aemail->send($params);
                } else {
                    $aemail->send_if_enabled($params);
                }
            }
        } catch (Exception $e) {
            // Fail silently for now.
        }
    }

    /**
     * Send signup notices.
     *
     * @param MeprTransaction $txn                The transaction.
     * @param boolean         $force              Whether to force the email to be sent.
     * @param boolean         $send_admin_notices Whether to send admin notices.
     *
     * @return void
     */
    public static function send_signup_notices($txn, $force = false, $send_admin_notices = true)
    {
        // Suppress welcome/signup emails for cart orders.
        // Cart orders send ONE consolidated email after all transactions complete.
        // Note: this does NOT suppress mepr_account_is_active (fires from mepr_txn_store, not here).
        if ($txn->is_cart_order()) {
            return;
        }

        $admin_one_off_class = ($send_admin_notices ? 'MeprAdminNewOneOffEmail' : null);
        $admin_class         = ($send_admin_notices ? 'MeprAdminSignupEmail' : null);
        $user                = $txn->user();

        $prd_sent = self::maybe_send_product_welcome_notices($txn, $user, false);

        // If this is a one-off send that email too.
        if (empty($txn->subscription_id)) {
            self::send_notices($txn, null, $admin_one_off_class, $force);
        }

        // Send New Signup Emails?
        if (!$user->signup_notice_sent) {
            // Don't send the MemberPress Welcome Email if the Product Welcome Email was sent instead.
            if ($prd_sent) {
                self::send_notices($txn, null, $admin_class, $force);
            } else {
                self::send_notices($txn, 'MeprUserWelcomeEmail', $admin_class, $force);
            }

            $user->signup_notice_sent = true;
            $user->store();

            // Maybe move this to the bottom of this method outside of an if statement?
            // Not sure if this should happen on each new signup, or only on a member's first signup.
            MeprEvent::record('member-signup-completed', $user, (object)$txn->rec); // Have to use ->rec here for some reason.
        }
    }

    /**
     * Send new subscription notices.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_new_sub_notices($sub)
    {
        self::send_notices($sub, null, 'MeprAdminNewSubEmail');
    }

    /**
     * Send transaction receipt notices.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public static function send_transaction_receipt_notices($txn)
    {
        // Suppress individual receipt emails for cart orders.
        // Cart orders send ONE consolidated email after all transactions complete.
        if ($txn->is_cart_order()) {
            return;
        }

        /**
   * TODO: These events should probably be moved ... but
          * 'tis very convenient to put them here for now.
*/
        MeprEvent::record('transaction-completed', $txn);

        // This is a recurring payment.
        $sub = $txn->subscription();
        if ($sub) {
            MeprEvent::record('recurring-transaction-completed', $txn);

            if ($sub->txn_count > 1) {
                MeprEvent::record('renewal-transaction-completed', $txn);
            }
        } elseif (!$sub) {
            MeprEvent::record('non-recurring-transaction-completed', $txn);
        }

        self::send_notices(
            $txn,
            'MeprUserReceiptEmail',
            'MeprAdminReceiptEmail'
        );
    }

    /**
     * Send suspended subscription notices.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_suspended_sub_notices($sub)
    {
        self::send_notices(
            $sub,
            'MeprUserSuspendedSubEmail',
            'MeprAdminSuspendedSubEmail'
        );
        MeprEvent::record('subscription-paused', $sub);
    }

    /**
     * Send resumed subscription notices.
     *
     * @param MeprSubscription $sub        The subscription.
     * @param mixed            $event_args The event arguments.
     *
     * @return void
     */
    public static function send_resumed_sub_notices($sub, $event_args = '')
    {
        // Record the event before sending the notices: gateways that charge
        // immediately on an overdue resume need the event stored before the
        // payment webhook can arrive, and the event still lands even if an
        // email throws.
        self::record_resumed_sub_event($sub, $event_args);
        self::send_resumed_sub_emails($sub);
    }

    /**
     * Record that a subscription was resumed.
     *
     * A gateway that records a resume's charge itself records this event
     * first, so an expiration derived for the charge starts from the resume.
     *
     * @param MeprSubscription $sub        The subscription.
     * @param mixed            $event_args The event arguments.
     *
     * @return void
     */
    public static function record_resumed_sub_event($sub, $event_args = '')
    {
        MeprEvent::record('subscription-resumed', $sub, $event_args);
    }

    /**
     * Send the resumed subscription emails to the member and the admin.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_resumed_sub_emails($sub)
    {
        self::send_notices(
            $sub,
            'MeprUserResumedSubEmail',
            'MeprAdminResumedSubEmail'
        );
    }

    /**
     * Send cancelled subscription notices.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_cancelled_sub_notices($sub)
    {
        self::send_notices(
            $sub,
            'MeprUserCancelledSubEmail',
            'MeprAdminCancelledSubEmail'
        );
        MeprEvent::record('subscription-stopped', $sub);
    }

    /**
     * Send upgraded transaction notices.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public static function send_upgraded_txn_notices($txn)
    {
        self::send_upgraded_sub_notices($txn);
    }

    /**
     * Send upgraded subscription notices.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_upgraded_sub_notices($sub)
    {
        self::send_notices(
            $sub,
            'MeprUserUpgradedSubEmail',
            'MeprAdminUpgradedSubEmail'
        );
    }

    /**
     * Record upgraded subscription events.
     *
     * @param mixed           $obj       The object.
     * @param MeprTransaction $event_txn The event transaction.
     *
     * @return void
     */
    public static function record_upgraded_sub_events($obj, $event_txn)
    {
        MeprEvent::record('subscription-upgraded', $obj);

        if ($event_txn instanceof MeprTransaction) {
            MeprEvent::record('subscription-changed', $event_txn, $obj->first_txn_id); // The first_txn_id works best here for Corporate Accounts.
        }

        if ($obj instanceof MeprTransaction) {
            MeprEvent::record('subscription-upgraded-to-one-time', $obj);
        } else {
            MeprEvent::record('subscription-upgraded-to-recurring', $obj);
        }
    }

    /**
     * Send downgraded transaction notices.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public static function send_downgraded_txn_notices($txn)
    {
        self::send_downgraded_sub_notices($txn);
    }

    /**
     * Send downgraded subscription notices.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     */
    public static function send_downgraded_sub_notices($sub)
    {
        self::send_notices(
            $sub,
            'MeprUserDowngradedSubEmail',
            'MeprAdminDowngradedSubEmail'
        );
    }

    /**
     * Record downgraded subscription events.
     *
     * @param mixed           $obj       The object.
     * @param MeprTransaction $event_txn The event transaction.
     *
     * @return void
     */
    public static function record_downgraded_sub_events($obj, $event_txn)
    {
        MeprEvent::record('subscription-downgraded', $obj);

        if ($event_txn instanceof MeprTransaction) {
            MeprEvent::record('subscription-changed', $event_txn, $obj->first_txn_id); // The first_txn_id works best here for Corporate Accounts.
        }

        if ($obj instanceof MeprTransaction) {
            MeprEvent::record('subscription-downgraded-to-one-time', $obj);
        } else {
            MeprEvent::record('subscription-downgraded-to-recurring', $obj);
        }
    }

    /**
     * Send refunded transaction notices.
     *
     * @param MeprTransaction $txn  The transaction.
     * @param string          $args The arguments.
     *
     * @return void
     */
    public static function send_refunded_txn_notices($txn, $args = '')
    {
        self::send_notices(
            $txn,
            'MeprUserRefundedTxnEmail',
            'MeprAdminRefundedTxnEmail'
        );

        MeprEvent::record('transaction-refunded', $txn, $args);

        // This is a recurring payment.
        $sub = $txn->subscription();
        if ($sub && $sub->txn_count > 0) {
            MeprEvent::record('recurring-transaction-refunded', $txn, $args);
        }
    }

    /**
     * Send failed transaction notices.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public static function send_failed_txn_notices($txn)
    {
        self::send_notices(
            $txn,
            'MeprUserFailedTxnEmail',
            'MeprAdminFailedTxnEmail'
        );

        MeprEvent::record('transaction-failed', $txn);

        // This is a recurring payment.
        $sub = $txn->subscription();
        if ($sub && $sub->txn_count > 0) {
            MeprEvent::record('recurring-transaction-failed', $txn);
        }
    }

    /**
     * Send CC expiration notices.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public static function send_cc_expiration_notices($txn)
    {
        $sub = $txn->subscription();

        if (
            $sub instanceof MeprSubscription &&
            $sub->cc_expiring_before_next_payment()
        ) {
            self::send_notices(
                $sub,
                'MeprUserCcExpiringEmail',
                'MeprAdminCcExpiringEmail'
            );
        }
    }

    /**
     * Maybe send product welcome notices.
     *
     * @param MeprTransaction $txn          The transaction.
     * @param MeprUser        $user         The user.
     * @param boolean         $force_global Whether to force the global welcome email.
     *
     * @return boolean True if the product welcome email was sent, false otherwise.
     */
    public static function maybe_send_product_welcome_notices($txn, $user, $force_global = true)
    {
        $sent = false;

        try {
            $params     = MeprTransactionsHelper::get_email_params($txn);
            $uemail     = MeprEmailFactory::fetch(
                'MeprUserProductWelcomeEmail',
                'MeprBaseProductEmail',
                [
                    [
                        'product_id' => $txn->product_id,
                    ],
                ]
            );
            $uemail->to = $user->formatted_email();

            if (isset($uemail->product->emails['MeprUserProductWelcomeEmail'])) {
                  $email = $uemail->product->emails['MeprUserProductWelcomeEmail'];
                if (MeprHooks::apply_filters('mepr_user_product_welcome_email_enabled', $email['enabled'], $txn, $user, $uemail)) {
                    // Don't resend the product welcome email if the subscription is resumed.
                    if ($txn->subscription_id > 0 && MeprEvent::get_count_by_event_and_evt_id_and_evt_id_type('subscription-resumed', $txn->subscription_id, 'subscriptions') > 0) {
                        return false;
                    }

                    $uemail->send(
                        $params,
                        stripslashes($email['subject']),
                        stripslashes($email['body']),
                        $email['use_template']
                    );

                    $sent = true;
                } elseif ($force_global) { // Send global Welcome.
                    $uemail     = MeprEmailFactory::fetch('MeprUserWelcomeEmail');
                    $uemail->to = $user->formatted_email();
                    $uemail->send($params);
                    $sent = true;
                }
            }
        } catch (Exception $e) {
            // Fail silently for now.
        }

        return $sent;
    }

    /**
     * Filter array keys.
     *
     * @param array $sarray The source array.
     * @param array $keys   The keys to filter.
     *
     * @return array The filtered array.
     */
    public static function filter_array_keys($sarray, $keys)
    {
        $rarray = [];
        foreach ($sarray as $key => $value) {
            if (in_array($key, $keys, true)) {
                $rarray[$key] = $value;
            }
        }
        return $rarray;
    }

    /**
     * Maybe wpautop.
     *
     * @param string $text The text.
     *
     * @return string The text.
     */
    public static function maybe_wpautop($text)
    {
        $wpautop_disabled = get_option('mepr_wpautop_disable_for_emails');

        if ($wpautop_disabled) {
            return $text;
        }

        return wpautop($text);
    }

    /**
     * Encode 4-byte characters as HTML numeric entities in every string of an array or object tree.
     *
     * A utf8/utf8mb3 column strips them after PHP serialize, which corrupts the whole blob.
     * Every character above U+FFFF is encoded, not just wp_encode_emoji()'s list.
     *
     * @param mixed $data Array, object, or scalar to encode in place.
     *
     * @return void
     */
    public static function encode_emoji_recursive(&$data): void
    {
        if (is_string($data)) {
            // 4-byte UTF-8 sequences start with a byte from F0 to F4; skip strings without one.
            if (!preg_match('/[\xF0-\xF4]/', $data)) {
                return;
            }

            $encoded = preg_replace_callback(
                '/[\x{10000}-\x{10FFFF}]/u',
                static function ($m) {
                    $b          = $m[0];
                    $code_point = ((ord($b[0]) & 0x07) << 18) | ((ord($b[1]) & 0x3F) << 12)
                        | ((ord($b[2]) & 0x3F) << 6) | (ord($b[3]) & 0x3F);

                    return '&#x' . dechex($code_point) . ';';
                },
                $data
            );

            // Null means invalid UTF-8; keep the string rather than lose it.
            if (is_string($encoded)) {
                $data = $encoded;
            }
            return;
        }

        if (is_array($data)) {
            foreach ($data as &$value) {
                self::encode_emoji_recursive($value);
            }
            unset($value);
            return;
        }

        if (is_object($data)) {
            foreach (get_object_vars($data) as $key => $value) {
                self::encode_emoji_recursive($value);
                $data->{$key} = $value;
            }
        }
    }

    /**
     * Decode the hex entities written by encode_emoji_recursive() and wp_encode_emoji().
     *
     * Only code points from U+00A0 up are decoded, so markup entities such as
     * `&#x3c;` stay encoded and the result is as safe as the input.
     *
     * @param string $text Text that may hold encoded emoji.
     *
     * @return string
     */
    public static function decode_emoji($text)
    {
        if (!is_string($text) || strpos($text, '&#x') === false) {
            return $text;
        }

        return preg_replace_callback(
            '/&#x([0-9a-f]{2,6});/i',
            static function ($m) {
                $code_point = hexdec($m[1]);

                if ($code_point < 0xA0 || $code_point > 0x10FFFF || ($code_point >= 0xD800 && $code_point <= 0xDFFF)) {
                    return $m[0];
                }

                // Not mb_chr(): mbstring is optional, and core only polyfills it from WP 7.1.
                return html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
            },
            $text
        );
    }

    /**
     * Match URI.
     *
     * @param string  $pattern              The pattern.
     * @param string  $uri                  The URI.
     * @param array   $matches              The matches.
     * @param boolean $include_query_string Whether to include the query string.
     *
     * @return boolean True if the URI matches the pattern, false otherwise.
     */
    public static function match_uri($pattern, $uri, &$matches, $include_query_string = false)
    {
        if ($include_query_string) {
            $uri = urldecode($uri);
        } else {
            // Remove query string and decode.
            $uri = preg_replace('#(\?.*)?$#', '', urldecode($uri));
        }

        // Resolve WP installs in sub-directories.
        preg_match('!^https?://[^/]*?(/.*)$!', site_url(), $m);

        $subdir = ( isset($m[1]) ? $m[1] : '' );
        $regex  = '!^' . $subdir . $pattern . '$!';
        return preg_match($regex, $uri, $matches);
    }

    /**
     * Verifies that a url parameter exists and optionally that it contains a certain value.
     *
     * @param string $name   The name of the parameter.
     * @param string $value  The value of the parameter.
     * @param string $method The method to check.
     *
     * @return boolean True if the parameter exists and optionally contains a certain value, false otherwise.
     */
    public static function valid_url_param($name, $value = null, $method = null)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing check, links carry no nonce.
        $params = $_REQUEST;
        if (!empty($method)) {
            $method = strtoupper($method);

            if ($method === 'GET') {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing check, links carry no nonce.
                $params = $_GET;
            } elseif ($method === 'POST') {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing check, no value is acted on.
                $params = $_POST;
            }
        }

        $verified = isset($params[$name]);

        if ($verified && !empty($value)) {
            $verified = ($params[$name] === $value);
        }

        return $verified;
    }

    /**
     * Returns the current request's query string with every value sanitized.
     *
     * The query string is parsed before its values are sanitized because
     * sanitize_text_field() strips percent-encoded octets: applied to the raw
     * query string it would silently drop encoded characters from legitimate
     * values. Parsing decodes them first, and the rebuild re-encodes.
     *
     * @return string The sanitized query string, empty when the request carries none.
     */
    public static function sanitized_query_string()
    {
        if (empty($_SERVER['QUERY_STRING'])) {
            return '';
        }

        $params = [];
        parse_str(wp_unslash($_SERVER['QUERY_STRING']), $params); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.

        return http_build_query(map_deep($params, 'sanitize_text_field'));
    }

    /**
     * Reads the named query string parameters, each sanitized by its own rule.
     *
     * Keys that are not in the schema are never read. A rule is either an array
     * of allowed values, 'absint' (a positive integer, anything else is invalid),
     * 'flag' (true when the key is present, even with no value, as in
     * ?include-confirmations) or the name of a sanitizing function, or a closure
     * that returns the sanitized value or an empty string when invalid. A key
     * that is missing, is not a string, or is empty or fails its rule after
     * sanitizing falls back to the default, and is left out of the result when
     * the schema gives none. A flag keeps its empty value.
     *
     * @param array $schema Parameter name => [rule] or [rule, default].
     *
     * @return array The sanitized parameters.
     */
    public static function list_params(array $schema): array
    {
        $params = [];

        foreach ($schema as $key => $definition) {
            $rule  = $definition[0];
            $value = null;

            // Read-only list filters: nothing is changed by the request, so there is no nonce to check.
            if (isset($_GET[$key]) && is_string($_GET[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $raw = sanitize_text_field(wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

                if (is_array($rule)) {
                    $value = in_array($raw, $rule, true) ? $raw : null;
                } elseif ('flag' === $rule) {
                    $value = true;
                } elseif ('absint' === $rule) {
                    $value = ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
                } else {
                    $value = $rule($raw);
                }
            }

            if (null !== $value && '' !== $value) {
                $params[$key] = $value;
            } elseif (array_key_exists(1, $definition)) {
                $params[$key] = $definition[1];
            }
        }

        return $params;
    }

    /**
     * Reads the search term and the field to search in from the query string.
     *
     * @return array The sanitized search and search-field parameters.
     */
    public static function list_search_params(): array
    {
        return self::list_params([
            'search'       => ['sanitize_text_field', ''],
            'search-field' => ['sanitize_text_field', 'any'],
        ]);
    }

    /**
     * Reads the query string parameters shared by the admin list tables.
     *
     * @param array  $sortable        The table's sortable columns, as WP_List_Table keeps them: each entry is
     *                                an orderby value or an array whose first item is the orderby value.
     * @param string $default_orderby The orderby used when the request has none or an unknown one.
     *
     * @return array The sanitized perpage, orderby, order, paged, search and search-field parameters.
     */
    public static function list_table_params(array $sortable, string $default_orderby): array
    {
        $orderby = array_map(
            static function ($column) {
                return is_array($column) ? reset($column) : $column;
            },
            $sortable
        );

        $params = array_merge(
            self::list_params([
                'perpage' => ['intval', 10],
                'orderby' => [array_values($orderby), $default_orderby],
                'order'   => [
                    static function ($order) {
                        $order = strtoupper($order);

                        return in_array($order, ['ASC', 'DESC'], true) ? $order : '';
                    },
                    'DESC',
                ],
                'paged'   => ['absint', 1],
            ]),
            self::list_search_params()
        );

        // Zero or a non-number means the default page size, a negative number the smallest one.
        $params['perpage'] = 0 === $params['perpage'] ? 10 : max(1, $params['perpage']);

        return $params;
    }

    /**
     * Build query string.
     *
     * @param array   $add_params           The additional parameters.
     * @param boolean $include_query_string Whether to include the query string.
     * @param array   $exclude_params       The parameters to exclude.
     * @param boolean $exclude_referer      Whether to exclude the referer.
     *
     * @return string The query string.
     */
    public static function build_query_string(
        $add_params = [],
        $include_query_string = false,
        $exclude_params = [],
        $exclude_referer = true
    ) {
        $query_string = '';
        if ($include_query_string) {
            $query_string = self::sanitized_query_string();
        }

        if (empty($query_string)) {
            $query_string = http_build_query($add_params);
        } else {
            $query_string = $query_string . '&' . http_build_query($add_params);
        }

        if ($exclude_referer) {
            $exclude_params[] = '_wp_http_referer';
        }

        foreach ($exclude_params as $param) {
            $query_string = preg_replace('!&?' . preg_quote($param, '!') . '=[^&]*!', '', $query_string);
        }

        return $query_string;
    }

    /**
     * Admin URL.
     *
     * @param string  $path                 The path.
     * @param array   $add_nonce            The nonce, $add_nonce = [$action,$name].
     * @param array   $add_params           The additional parameters.
     * @param boolean $include_query_string Whether to include the query string.
     * @param array   $exclude_params       The parameters to exclude.
     * @param boolean $exclude_referer      Whether to exclude the referer.
     *
     * @return string The admin URL.
     */
    public static function admin_url(
        $path,
        $add_nonce = [],
        $add_params = [],
        $include_query_string = false,
        $exclude_params = [],
        $exclude_referer = true
    ) {
        $delim = MeprUtils::get_delim($path);

        // Automatically exclude the nonce if it's present.
        if (!empty($add_nonce)) {
            $nonce_action     = $add_nonce[0];
            $nonce_name       = (isset($add_nonce[1]) ? $add_nonce[1] : '_wpnonce');
            $exclude_params[] = $nonce_name;
        }

        $url = admin_url($path . $delim . self::build_query_string($add_params, $include_query_string, $exclude_params, $exclude_referer));

        if (empty($add_nonce)) {
            return $url;
        } else {
            return html_entity_decode(wp_nonce_url($url, $nonce_action, $nonce_name));
        }
    }

    /**
     * Pretty permalinks using index.
     *
     * @return boolean True if pretty permalinks are using index, false otherwise.
     */
    public static function pretty_permalinks_using_index()
    {
        $permalink_structure = get_option('permalink_structure');
        return preg_match('!^/index.php!', $permalink_structure);
    }

    /**
     * This returns the structure for all of the gateway notify urls.
     * It can even account for folks unlucky enough to have to prepend
     * their URLs with '/index.php'.
     * NOTE: This function is only applicable if pretty permalinks are enabled.
     */
    public static function gateway_notify_url_structure()
    {
        $pre_slug_index = '';
        if (self::pretty_permalinks_using_index()) {
            $pre_slug_index = '/index.php';
        }

        return MeprHooks::apply_filters(
            'mepr_gateway_notify_url_structure',
            "{$pre_slug_index}/mepr/notify/%gatewayid%/%action%"
        );
    }

    /**
     * This modifies the gateway notify url structure to be matched against a uri.
     * By default it will generate this: /mepr/notify/([^/\?]+)/([^/\?]+)/?
     * However, this could change depending on what gateway_notify_url_structure returns
     */
    public static function gateway_notify_url_regex_pattern()
    {
        return preg_replace('!(%gatewayid%|%action%)!', '([^/\?]+)', self::gateway_notify_url_structure()) . '/?';
    }

    /**
     * Returns an array to be used with wp_remote_request
     *
     * @param string $jwt    The JWT.
     * @param string $domain The domain.
     *
     * @return array The array to be used with wp_remote_request.
     */
    public static function jwt_header($jwt, $domain)
    {
        return [
            'Authorization' => 'Bearer ' . $jwt,
            'Accept'        => 'application/json;ver=1.0',
            'Content-Type'  => 'application/json; charset=UTF-8',
            'Host'          => $domain,
        ];
    }

    /**
     * A more robust way to get a header.
     *
     * @param string $header_name The header name.
     *
     * @return string The header value.
     */
    public static function get_http_header($header_name)
    {
        $header_name        = strtoupper($header_name);
        $server_header_name = 'HTTP_' . str_replace('-', '_', $header_name);

        if (isset($_SERVER[$server_header_name])) {
            return sanitize_text_field(wp_unslash($_SERVER[$server_header_name]));
        } elseif (function_exists('getallheaders')) {
            $myheaders = getallheaders();

            $headers_upper = array_change_key_case($myheaders, CASE_UPPER);
            if (isset($headers_upper[$header_name])) {
                return $headers_upper[$header_name];
            }
        }

        return false;
    }

    // PLUGGABLE FUNCTIONS AS TO NOT STEP ON OTHER PLUGINS' CODE.
    /**
     * Get the current user info.
     *
     * @return MeprUser|false The current user object or false if not logged in.
     */
    public static function get_currentuserinfo()
    {
        $current_user = wp_get_current_user();

        if (isset($current_user->ID) && $current_user->ID > 0) {
            return new MeprUser($current_user->ID);
        } else {
            return false;
        }
    }

    /**
     * Get current user ID.
     *
     * @return integer The current user ID.
     */
    public static function get_current_user_id()
    {
        return get_current_user_id();
    }

    /**
     * Get user by field.
     *
     * @param string $field The field.
     * @param string $value The value.
     *
     * @return WP_User The user.
     */
    public static function get_user_by($field, $value)
    {
        return get_user_by($field, $value);
    }

    // Just sends to the emails configured in the plugin settings.
    /**
     * Send email to the emails configured in the plugin settings.
     *
     * @param string $subject The subject.
     * @param string $message The message.
     * @param string $headers The headers.
     *
     * @return boolean
     */
    public static function wp_mail_to_admin($subject, $message, $headers = '')
    {
        $mepr_options = MeprOptions::fetch();
        $recipient    = $mepr_options->admin_email_addresses;
        return self::wp_mail($recipient, $subject, $message, $headers);
    }

    /**
     * Send email.
     *
     * @param string $recipient   The recipient.
     * @param string $subject     The subject.
     * @param string $message     The message.
     * @param string $headers     The headers.
     * @param array  $attachments The attachments.
     *
     * @return boolean
     */
    public static function wp_mail($recipient, $subject, $message, $headers = '', $attachments = [])
    {
        // Parse shortcodes in the message body.
        $message = do_shortcode($message);

        add_filter('wp_mail_from_name', 'MeprUtils::set_mail_from_name');
        add_filter('wp_mail_from', 'MeprUtils::set_mail_from_email');
        add_action('phpmailer_init', 'MeprUtils::reset_alt_body', 5);

        // We just send individual emails.
        $recipients = explode(',', $recipient);
        $recipients = MeprHooks::apply_filters('mepr_wp_mail_recipients', $recipients, $subject, $message, $headers);
        $subject    = MeprHooks::apply_filters('mepr_wp_mail_subject', $subject, $recipients, $message, $headers);
        $message    = MeprHooks::apply_filters('mepr_wp_mail_message', $message, $recipients, $subject, $headers);
        $headers    = MeprHooks::apply_filters('mepr_wp_mail_headers', $headers, $recipients, $subject, $message, $attachments);

        if (is_array($headers)) {
            $headers = array_filter(array_map('trim', $headers));
            $headers = implode("\r\n", $headers);
        }

        MeprHooks::do_action('mepr_before_send_email', $recipients, $subject, $message, $headers, $attachments);

        $sent = false;

        foreach ($recipients as $to) {
            $to = trim($to);

            // TEMP FIX TO AVOID ALL THE SENDGRID ISSUES WE'VE BEEN SEEING IN SUPPORT LATELY
            // Let's get rid of the pretty TO's -- causing too many problems
            // mbstring?
            if (extension_loaded('mbstring')) {
                if (mb_strpos($to, '<') !== false) {
                    $to = mb_substr($to, (mb_strpos($to, '<') + 1), -1);
                }
            } else {
                if (strpos($to, '<') !== false) {
                    $to = substr($to, (strpos($to, '<') + 1), -1);
                }
            }

            $mail_sent = wp_mail($to, $subject, $message, $headers, $attachments);
            $sent      = ($sent || $mail_sent);

            /*
             * Just leaving these here as I need to debug this shiz enough, it would save me some time.
             *
                global $phpmailer;
                var_dump($phpmailer);
             */
        }

        MeprHooks::do_action('mepr_after_send_email', $recipients, $subject, $message, $headers, $attachments);

        remove_action('phpmailer_init', 'MeprUtils::reset_alt_body', 5);
        remove_filter('wp_mail_from_name', 'MeprUtils::set_mail_from_name');
        remove_filter('wp_mail_from', 'MeprUtils::set_mail_from_email');

        return $sent;
    }

    /**
     * Set the mail from name.
     *
     * @param string $name The name.
     *
     * @return string The name.
     */
    public static function set_mail_from_name($name)
    {
        $mepr_options = MeprOptions::fetch();

        // The options blob stores emoji as entities, and mail headers are plain text.
        return self::decode_emoji($mepr_options->mail_send_from_name);
    }

    /**
     * Set the mail from email.
     *
     * @param string $email The email.
     *
     * @return string The email.
     */
    public static function set_mail_from_email($email)
    {
        $mepr_options = MeprOptions::fetch();

        return $mepr_options->mail_send_from_email;
    }

    /**
     * Make sure to reset the AltBody or it can contain remnants of other emails already sent in the same request
     *
     * @param PHPMailer $phpmailer The PHPMailer object.
     */
    public static function reset_alt_body($phpmailer)
    {
        $phpmailer->AltBody = '';
    }

    /**
     * Determines if the user is logged in.
     *
     * @return boolean True if the user is logged in, false otherwise.
     */
    public static function is_user_logged_in()
    {
        return is_user_logged_in();
    }

    /**
     * Get the avatar.
     *
     * @param integer $id   The ID.
     * @param integer $size The size.
     *
     * @return string The avatar.
     */
    public static function get_avatar($id, $size)
    {
        return get_avatar($id, $size);
    }

    /**
     * Hash a password.
     *
     * @param string $password_str The password.
     *
     * @return string The hashed password.
     */
    public static function wp_hash_password($password_str)
    {
        return wp_hash_password($password_str);
    }

    /**
     * Generate a password.
     *
     * @param integer $length        The length.
     * @param boolean $special_chars Whether to include special characters.
     *
     * @return string The password.
     */
    public static function wp_generate_password($length, $special_chars) // Don't test.
    {
        return wp_generate_password($length, $special_chars);
    }

    /**
     * Get the permalink.
     * Special handling for protocol
     *
     * @param integer $id        The ID.
     * @param boolean $leavename Whether to leave the name.
     *
     * @return string|false The permalink, or false when the post does not exist.
     */
    public static function get_permalink($id = 0, $leavename = false)
    {
        $permalink = get_permalink($id, $leavename);

        if (self::is_ssl() && is_string($permalink)) {
            $permalink = preg_replace('!^https?://!', 'https://', $permalink);
        }

        return $permalink;
    }

    /**
     * Get the current request URL.
     *
     * @return string
     */
    public static function get_current_url()
    {
        return (is_ssl() ? 'https' : 'http') . '://' . sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? '')) . esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
    }

    /**
     * Get the current URL without parameters.
     *
     * @return string The current URL without parameters.
     */
    public static function get_current_url_without_params()
    {
        return explode('?', esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), 2)[0];
    }

    /**
     * Get account page URL
     *
     * @param  WP_Post $post The post object.
     * @return string
     */
    public static function get_account_url($post = null)
    {
        if (null === $post) {
            global $post;
        }

        // Permalink is empty when set to Plain (default).
        $pretty_permalink = get_option('permalink_structure');

        if (empty($pretty_permalink) && isset($post->ID) && $post->ID > 0) {
            $account_url = MeprUtils::get_permalink($post->ID);
        } else {
            $account_url = MeprUtils::get_current_url_without_params();
        }

        return $account_url;
    }

    /**
     * Redirect to a location.
     *
     * @param string  $location The location.
     * @param integer $status   The status.
     */
    public static function wp_redirect($location, $status = 302)
    {
        nocache_headers();
        wp_redirect($location, $status); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect

        exit;
    }

    /**
     * Authenticate a user.
     * Probably shouldn't use this any more to authenticate passwords - see MeprUtils::wp_check_password instead
     *
     * @param string $username The username.
     * @param string $password The password.
     *
     * @return WP_User The user.
     */
    public static function wp_authenticate($username, $password)
    {
        return wp_authenticate($username, $password);
    }

    /**
     * Check a password.
     *
     * @param WP_User $user     The user.
     * @param string  $password The password.
     *
     * @return boolean True if the password is correct, false otherwise.
     */
    public static function wp_check_password($user, $password)
    {
        return wp_check_password($password, $user->data->user_pass, $user->ID);
    }

    /**
     * Check an AJAX referer.
     *
     * @param string $slug  The slug.
     * @param string $param The parameter.
     *
     * @return boolean True if the referer is correct, false otherwise.
     */
    public static function check_ajax_referer($slug, $param)
    {
        return check_ajax_referer($slug, $param);
    }

    /**
     * Determines whether a plugin is active, loading the plugin API on demand.
     *
     * @param string $plugin_file The plugin file path relative to the plugins directory.
     *
     * @return boolean True if the plugin is active, false otherwise.
     */
    public static function is_plugin_active($plugin_file)
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return is_plugin_active($plugin_file);
    }

    /**
     * Determines whether a plugin is installed, active or not, loading the plugin API on demand.
     *
     * @param string $plugin_file The plugin file path relative to the plugins directory.
     *
     * @return boolean True if the plugin is installed, false otherwise.
     */
    public static function is_plugin_installed($plugin_file)
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return array_key_exists($plugin_file, get_plugins());
    }

    /**
     * Get the login URL.
     *
     * @return string The login URL.
     */
    public static function login_url()
    {
        $mepr_options = MeprOptions::fetch();

        if ($mepr_options->has_login_page()) {
            return $mepr_options->login_page_url();
        } else {
            return wp_login_url($mepr_options->account_page_url());
        }
    }

    /**
     * Get the logout URL.
     *
     * @return string The logout URL.
     */
    public static function logout_url()
    {
        return MeprHooks::apply_filters('mepr_logout_url', wp_logout_url(self::login_url()));
    }

    /**
     * Get the site domain.
     *
     * @return string The site domain.
     */
    public static function site_domain()
    {
        return preg_replace('#^https?://(www\.)?([^\?\/]*)#', '$2', get_option('home'));
    }

    /**
     * Check if cURL is enabled.
     *
     * @return boolean True if cURL is enabled, false otherwise.
     */
    public static function is_curl_enabled()
    {
        return function_exists('curl_version');
    }

    /**
     * Check if the request is a POST request.
     *
     * @return boolean True if the request is a POST request, false otherwise.
     */
    public static function is_post_request()
    {
        if (isset($_SERVER['REQUEST_METHOD'])) {
            return (strtolower(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'post');
        } else {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- request method detection only, no value is read.
            return !empty($_POST);
        }
    }

    /**
     * Check if the request is a GET request.
     *
     * @return boolean True if the request is a GET request, false otherwise.
     */
    public static function is_get_request()
    {
        if (isset($_SERVER['REQUEST_METHOD'])) {
            return (strtolower(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'get');
        } else {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- request method detection only, no value is read.
            return empty($_POST);
        }
    }

    /**
     * Pieces together the current url like a champ
     *
     * @return string The current URL.
     */
    public static function request_url()
    {
        $url = (self::is_ssl()) ? 'https://' : 'http://';

        if (intval($_SERVER['SERVER_PORT'] ?? 80) !== 80) {
            $url .= sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME'] ?? '')) . ':' . intval(wp_unslash($_SERVER['SERVER_PORT'] ?? '')) . esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        } else {
            $url .= sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME'] ?? '')) . esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        }

        return $url;
    }

    /**
     * Get the formatted user meta.
     *
     * @param integer $user_id The user ID.
     *
     * @return array The formatted user meta.
     */
    public static function get_formatted_usermeta($user_id)
    {
        $mepr_options    = MeprOptions::fetch();
        $ums             = get_user_meta($user_id);
        $new_ums         = [];
        $return_ugly_val = MeprHooks::apply_filters('mepr_return_ugly_usermeta_vals', false);

        if (!empty($ums)) {
            foreach ($ums as $umkey => $um) {
                // Only support first val for now and yes some of these will be serialized values.
                $val    = maybe_unserialize($um[0]);
                $strval = $val;

                if (is_array($val)) { // Multi-select / checkbox custom fields.
                    if (!empty($val)) {
                        // Null-safe: returns null when the key is not a registered option field.
                        $mepr_field = self::get_option_custom_field($mepr_options, $umkey);
                        $strval     = self::format_array_meta_value($mepr_field, $val, $return_ugly_val);
                    } else { // Convert empty array to empty string.
                        $strval = '';
                    }
                } elseif ($val === 'on') { // Single checkbox.
                    $strval = _x('Checked', 'ui', 'memberpress');
                } elseif ($return_ugly_val) { // Return the ugly value.
                    $strval = $val;
                } elseif (is_scalar($val)) { // Resolve dropdown/radio options to display labels.
                    $mepr_field = self::get_option_custom_field($mepr_options, $umkey);
                    $label      = self::match_option_label($mepr_field, $val);

                    if ($label !== null) {
                        $strval = $label;
                    }
                }
                // Non-scalar, non-array values (e.g. objects) fall through unchanged, like the original - never cast.
                $new_ums["{$umkey}"] = $strval;
            }
        }

        return $new_ums;
    }

    /**
     * Get a MemberPress option-based custom field definition by key.
     *
     * Returns the field only when it matches the requested key and actually has options,
     * so callers resolving option labels never receive a non-option field. The field_key
     * check is defensive redundancy: it keeps the lookup correct even if get_custom_field()
     * is ever changed to fall back to a non-matching field.
     *
     * @param  object|null $mepr_options The MemberPress options object (or null).
     * @param  string      $field_key    The user meta / field key.
     * @return object|null The matching option-based field, or null when not found.
     */
    private static function get_option_custom_field($mepr_options, string $field_key)
    {
        if (!$mepr_options) {
            return null;
        }

        $field = $mepr_options->get_custom_field($field_key);

        if ($field && isset($field->field_key) && $field->field_key === $field_key && !empty($field->options)) {
            return $field;
        }

        return null;
    }

    /**
     * Format an array-valued meta value (multi-select / checkboxes) as a comma-separated
     * list of display labels.
     *
     * Checkboxes store [option_value => 'on']; multiselects store [index => option_value].
     * Detection keys off the 'on' marker (not the array key type) so numeric option values
     * resolve, and falls back to the array key for associative non-'on' arrays (e.g. WP core
     * session_tokens), matching the original behaviour. Non-scalar entries are skipped, so a
     * string is always returned - never a raw array.
     *
     * @param  object|null $mepr_field      The custom field definition (or null for non-field meta).
     * @param  array       $val             The stored array value.
     * @param  boolean     $return_ugly_val Whether to return raw slugs instead of resolved labels.
     * @return string The comma-separated display value.
     */
    private static function format_array_meta_value($mepr_field, array $val, bool $return_ugly_val): string
    {
        $labels = [];

        // Storage invariant: multiselect is always indexed ([index => value]) and checkbox is
        // always [value => 'on'], so an associative non-'on' entry is foreign meta (e.g. session_tokens),
        // not an associative multiselect - hence its key is the meaningful token, never its value.
        foreach ($val as $i => $k) {
            if ($k === 'on') { // Checkbox: the key is the option value (handles numeric options).
                $option_value = $i;
            } elseif (is_int($i)) { // Multiselect: indexed array, the value is the option value.
                $option_value = $k;
            } else { // Associative non-'on' (e.g. session_tokens): render the key, like the original.
                $option_value = $i;
            }

            // Skip non-scalar entries that can't be rendered as a string.
            if (!is_scalar($option_value)) {
                continue;
            }

            $labels[] = $return_ugly_val ? (string) $option_value : self::format_option_value($mepr_field, $option_value);
        }

        return implode(', ', $labels);
    }

    /**
     * Map a single stored option value to its configured option label.
     *
     * Falls back to the prettified slug when the field or option can't be found,
     * preserving the previous behaviour for arbitrary (non-field) meta.
     *
     * @param  object|null $mepr_field   The custom field definition (or null).
     * @param  mixed       $option_value The stored option value (slug); may be int or string.
     * @return string The display label.
     */
    private static function format_option_value($mepr_field, $option_value): string
    {
        $label = self::match_option_label($mepr_field, $option_value);

        if ($label !== null) {
            return $label;
        }

        // Cast first: unsanitize_title() returns the literal "Unknown" for non-strings,
        // so numeric option values would otherwise display as "Unknown" instead of the value.
        return self::unsanitize_title((string) $option_value);
    }

    /**
     * Match a stored option value to its configured option label.
     *
     * Shared by the array (multiselect/checkbox) and scalar (dropdown/radio) paths so their
     * option matching cannot drift. Returns null when the field or option is not found, letting
     * each caller apply its own no-match fallback (scalar keeps the raw value; format_option_value()
     * prettifies).
     *
     * @param  object|null $mepr_field   The custom field definition (or null).
     * @param  mixed       $option_value The stored option value.
     * @return string|null The configured label, or null when unmatched.
     */
    private static function match_option_label($mepr_field, $option_value): ?string
    {
        if ($mepr_field && !empty($mepr_field->options)) {
            foreach ($mepr_field->options as $option) {
                if (isset($option->option_value) && (string) $option->option_value === (string) $option_value) {
                    return stripslashes($option->option_name);
                }
            }
        }

        return null;
    }

    /**
     * Send an admin signup notification.
     * purely for backwards compatibility (deprecated)
     *
     * @param array $params The parameters.
     */
    public static function send_admin_signup_notification($params)
    {
        $txn    = MeprTransaction::get_one_by_trans_num($params['trans_num']);
        $txn    = new MeprTransaction($txn->id);
        $params = MeprTransactionsHelper::get_email_params($txn); // Yeah, re-set these.
        $usr    = $txn->user();

        try {
            $aemail = MeprEmailFactory::fetch('MeprAdminSignupEmail');
            $aemail->send($params);
        } catch (Exception $e) {
            // Fail silently for now.
        }
    }

    /**
     * Send a user signup notification.
     *
     * @param array $params The parameters.
     */
    public static function send_user_signup_notification($params)
    {
        $txn    = MeprTransaction::get_one_by_trans_num($params['trans_num']);
        $txn    = new MeprTransaction($txn->id);
        $params = MeprTransactionsHelper::get_email_params($txn); // Yeah, re-set these.
        $usr    = $txn->user();

        try {
            $uemail     = MeprEmailFactory::fetch('MeprUserWelcomeEmail');
            $uemail->to = $usr->formatted_email();
            $uemail->send($params);
        } catch (Exception $e) {
            // Fail silently for now.
        }
    }

    /**
     * Send a user receipt notification.
     *
     * @param array $params The parameters.
     */
    public static function send_user_receipt_notification($params)
    {
        $txn    = MeprTransaction::get_one_by_trans_num($params['trans_num']);
        $txn    = new MeprTransaction($txn->id);
        $params = MeprTransactionsHelper::get_email_params($txn); // Yeah, re-set these.
        $usr    = $txn->user();

        try {
            $uemail     = MeprEmailFactory::fetch('MeprUserReceiptEmail');
            $uemail->to = $usr->formatted_email();
            $uemail->send($params);

            $aemail = MeprEmailFactory::fetch('MeprAdminReceiptEmail');
            $aemail->send($params);
        } catch (Exception $e) {
            // Fail silently for now.
        }
    }

    /**
     * Get the ID of the current screen
     *
     * @return string|null
     */
    public static function get_current_screen_id()
    {
        global $current_screen;

        if ($current_screen instanceof WP_Screen) {
            return $current_screen->id;
        }

        return null;
    }

    /**
     * Formats and translates a date or time
     *
     * @param  string                 $format   The format of the returned date.
     * @param  DateTimeInterface|null $date     The DateTime or DateTimeImmutable instance representing the moment of time in UTC, or null to use the current time.
     * @param  DateTimeZone|null      $timezone The timezone of the returned date, will default to the WP timezone if omitted.
     * @return string|false                     The formatted date or false if there was an error
     */
    public static function date($format, ?DateTimeInterface $date = null, ?DateTimeZone $timezone = null)
    {
        if (!$date) {
            $date = date_create('@' . time());

            if (!$date) {
                return false;
            }
        }

        $timestamp = $date->getTimestamp();

        if ($timestamp === false || !function_exists('wp_date')) {
            $timezone = $timezone ? $timezone : self::get_timezone();
            $date->setTimezone($timezone);

            return $date->format($format);
        }

        return wp_date($format, $timestamp, $timezone);
    }

    /**
     * Get the WP timezone as a DateTimeZone instance
     *
     * Duplicate of wp_timezone() for WP <5.3.
     *
     * @return DateTimeZone
     */
    public static function get_timezone()
    {
        if (function_exists('wp_timezone')) {
            return wp_timezone();
        }

        $timezone_string = get_option('timezone_string');

        if ($timezone_string) {
            return new DateTimeZone($timezone_string);
        }

        $offset  = (float) get_option('gmt_offset');
        $hours   = (int) $offset;
        $minutes = ($offset - $hours);

        $sign      = ($offset < 0) ? '-' : '+';
        $abs_hour  = abs($hours);
        $abs_mins  = abs($minutes * 60);
        $tz_offset = sprintf('%s%02d:%02d', $sign, $abs_hour, $abs_mins);

        return new DateTimeZone($tz_offset);
    }

    /**
     * Matches each symbol of PHP date format standard
     * with datepicker format
     *
     * @param  string $format PHP date format.
     * @return string reformatted string
     */
    public static function datepicker_format($format)
    {
        $supported_options = [
            'd'   => 'dd',  // Day, leading 0.
            'j'   => 'd',   // Day, no 0.
            'z'   => 'o',   // Day of the year, no leading zeroes,
            // 'D' => 'D',   // Day name short, not sure how it'll work with translations.
            'l '  => 'DD ',  // Day name full, idem before.
            'l, ' => 'DD, ',  // Day name full, idem before.
            'm'   => 'mm',  // Month of the year, leading 0.
            'n'   => 'm',   // Month of the year, no leading 0.
            // 'M' => 'M',   // Month, Short name.
            'F '  => 'MM ',  // Month, full name.
            'F, ' => 'MM, ',  // Month, full name.
            'y'   => 'y',   // Year, two digit.
            'Y'   => 'yy',  // Year, full.
            'H'   => 'HH',  // Hour with leading 0 (24 hour).
            'G'   => 'H',   // Hour with no leading 0 (24 hour).
            'h'   => 'hh',  // Hour with leading 0 (12 hour).
            'g'   => 'h',   // Hour with no leading 0 (12 hour).
            'i'   => 'mm',  // Minute with leading 0.
            's'   => 'ss',  // Second with leading 0.
            'a'   => 'tt',  // An am/pm.
            'A'   => 'TT', // AM/PM.
        ];

        foreach ($supported_options as $php => $js) {
            $format = preg_replace("~(?<!\\\\)$php~", $js, $format);
        }

        $supported_options = [
            'l' => 'DD',  // Day name full, idem before.
            'F' => 'MM',  // Month, full name.
        ];

        if (isset($supported_options[ $format ])) {
            $format = $supported_options[ $format ];
        }

        $format = preg_replace_callback('~(?:\\\.)+~', [__CLASS__, 'wrap_escaped_chars'], $format);

        return $format;
    }

    /**
     * Helper function
     *
     * @param  string $value The value to wrap/escape.
     * @return string
     */
    public static function wrap_escaped_chars($value)
    {
        return '&#39;' . str_replace('\\', '', $value[0]) . '&#39;';
    }

    /**
     * Get the site title (blogname)
     *
     * @return string
     */
    public static function blogname()
    {
        return wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);
    }

    /**
     * Get the business name for payment gateways.
     * Priority: Business Name setting -> Blog Name -> Site Domain.
     *
     * @param  string|null $context Optional context for the filter (e.g., 'google_pay').
     * @return string
     */
    public static function business_name(?string $context = null): string
    {
        $options = MeprOptions::fetch();

        // First, try the business name setting.
        $business_name = $options->attr('biz_name');

        // Fall back to the blog name.
        if (empty($business_name)) {
            $business_name = self::blogname();
        }

        // Fall back to the site domain.
        if (empty($business_name)) {
            $business_name = wp_parse_url(get_option('siteurl'), PHP_URL_HOST);
        }

        // Apply the base filter first.
        $business_name = MeprHooks::apply_filters('mepr_business_name', $business_name, $context);

        // Allow context-specific filtering.
        if (!empty($context)) {
            $business_name = MeprHooks::apply_filters("mepr_business_name_$context", $business_name);
        }

        return (string) $business_name;
    }

    /**
     * Returns the available editions of MemberPress.
     *
     * @return array
     */
    public static function get_editions()
    {
        return file_exists(MEPR_BRAND_DATA_PATH . '/editions.php') ? require(MEPR_BRAND_DATA_PATH . '/editions.php') : [];
    }

    /**
     * Returns the brand configuration array.
     *
     * @return array
     */
    public static function get_brand_config()
    {
        static $config;

        if ($config === null) {
            $file   = MEPR_BRAND_DATA_PATH . '/config.php';
            $config = file_exists($file) ? require $file : [];

            if (! is_array($config)) {
                $config = [];
            }
        }

        return $config;
    }

    /**
     * Returns a value from the brand configuration.
     *
     * @param  string $key     The configuration key.
     * @param  mixed  $default The default value if the key is not set.
     * @return mixed
     */
    public static function get_brand_config_value($key, $default = null)
    {
        $config = self::get_brand_config();

        if (array_key_exists($key, $config)) {
            return $config[$key];
        }

        return $default;
    }

    /**
     * Get the edition data from a product slug
     *
     * @param  string $product_slug The product slug.
     * @return array|null
     */
    public static function get_edition($product_slug)
    {
        $editions = self::get_editions();
        return $editions[$product_slug] ?? null;
    }

    /**
     * Determines whether or not the provided gateway is connected.
     *
     * @param  object           $gateway The gateway object.
     * @param  MeprProduct|null $product The product being purchased.
     * @return boolean
     */
    public static function is_gateway_connected($gateway, ?MeprProduct $product = null)
    {
        if (!is_object($gateway) || !isset($gateway->key)) {
            return false;
        }

        // Payment gateways such as Authorize.net and PayPal Standard require fields to be filled out,
        // so we won't worry about validating them here.
        switch ($gateway->key) {
            case 'stripe':
                return (MeprStripeGateway::is_stripe_connect($gateway->id) || MeprStripeGateway::keys_are_set($gateway->id));
            case 'paypalcommerce':
                return ($gateway->is_paypal_connected() || $gateway->is_paypal_connected_live());
            case 'square':
                return $gateway instanceof MeprSquarePaymentsGateway && $gateway->is_usable($product);
            case 'paypalvaulting':
                return $gateway instanceof MeprPayPalVaultingGateway && $gateway->is_usable();
            default:
                return true;
        }
    }

    /**
     * Returns the minimum charge amount for the currently configured currency, or false if there is no minimum.
     *
     * We are aligning with the Stripe minimum charge amounts from:
     * https://stripe.com/docs/currencies#minimum-and-maximum-charge-amounts
     *
     * @return float|integer|false
     */
    public static function get_minimum_amount()
    {
        static $minimum_amount;

        if ($minimum_amount === null) {
            $mepr_options  = MeprOptions::fetch();
            $currency_code = strtoupper(MeprHooks::apply_filters('mepr_minimum_charge_currency', $mepr_options->currency_code));

            $minimums       = require MEPR_DATA_PATH . '/minimum_charge_amounts.php';
            $minimum_amount = isset($minimums[$currency_code]) ? $minimums[$currency_code] : false;
        }

        return $minimum_amount;
    }

    /**
     * Returns the minimum amount if the given amount is above zero and below the minimum charge amount.
     *
     * @param  string|float|integer $amount The amount to round.
     * @return string|float|integer
     */
    public static function maybe_round_to_minimum_amount($amount)
    {
        if ($amount > 0) {
            $minimum_amount = self::get_minimum_amount();

            if ($minimum_amount && $amount < $minimum_amount) {
                $amount = $minimum_amount;
            }
        }

        return $amount;
    }

    /**
     * Get the HTML for the 'NEW' badge
     *
     * @return string
     */
    public static function new_badge()
    {
        return sprintf('<span class="mepr-new-badge">%s</span>', esc_html__('NEW', 'memberpress'));
    }

    /**
     * Performs a case-sensitive check indicating if needle is
     * contained in haystack.
     *
     * @param  string $haystack The string to search in.
     * @param  string $needle   The substring to search for in the `$haystack`.
     * @return boolean True if `$needle` is in `$haystack`, otherwise false.
     */
    public static function str_contains($haystack, $needle)
    {
        if ('' === $needle) {
            return true;
        }

        return false !== strpos($haystack, $needle);
    }

    /**
     * Validate a JSON request
     *
     * @param string $nonce_action The nonce action to verify.
     */
    public static function validate_json_request($nonce_action)
    {
        if (!self::is_post_request()) {
            wp_send_json_error(__('Bad request.', 'memberpress'));
        }

        if (!self::is_logged_in_and_an_admin()) {
            wp_send_json_error(__('Sorry, you don\'t have permission to do this.', 'memberpress'));
        }

        if (!check_ajax_referer($nonce_action, false, false)) {
            wp_send_json_error(__('Security check failed.', 'memberpress'));
        }
    }

    /**
     * Get the request data from a JSON request
     *
     * String values are sanitized with sanitize_text_field(); other scalar
     * types (booleans, integers, floats, null) are returned unchanged so
     * callers relying on the decoded JSON's native types are not broken.
     *
     * @param  string $nonce_action The nonce action to verify.
     * @return array
     */
    public static function get_json_request_data($nonce_action)
    {
        self::validate_json_request($nonce_action);

        if (!check_ajax_referer($nonce_action, false, false)) {
            wp_send_json_error(__('Security check failed.', 'memberpress'));
        }

        if (!isset($_POST['data']) || !is_string($_POST['data'])) {
            wp_send_json_error(__('Bad request.', 'memberpress'));
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below with map_deep().
        $data = self::decode_json_array(wp_unslash($_POST['data']));

        if ($data === null) {
            wp_send_json_error(__('Bad request.', 'memberpress'));
        }

        return map_deep(
            $data,
            function ($value) {
                return is_string($value) ? sanitize_text_field($value) : $value;
            }
        );
    }

    /**
     * Decode a JSON string into an array.
     *
     * @param  string $json The JSON string to decode.
     * @return array|null The decoded array, or null when the string is not valid JSON or does not decode to an array.
     */
    public static function decode_json_array(string $json): ?array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Formats the given content for display.
     *
     * Parses blocks, shortcodes and formats paragraphs.
     *
     * @param  string $content The content to format.
     * @return string The formatted content.
     */
    public static function format_content($content): string
    {
        return do_shortcode(shortcode_unautop(wpautop(do_blocks($content))));
    }

    /**
     * Sanitize the given name field value.
     *
     * @param  string $value The value to sanitize.
     * @return string
     */
    public static function sanitize_name_field($value): string
    {
        $value = sanitize_text_field($value);
        $value = preg_replace('/https?:\/\/\S+/', '', $value);

        return trim($value);
    }

    /**
     * Ensure the given number $x is between $min and $max inclusive.
     *
     * @param  mixed $x   The value to clamp.
     * @param  mixed $min The minimum value.
     * @param  mixed $max The maximum value.
     * @return mixed
     */
    public static function clamp($x, $min, $max)
    {
        return min(max($x, $min), $max);
    }

    /**
     * Encrypts a given value using the provided key.
     *
     * @param  string $value The plaintext value to be encrypted.
     * @param  string $key   The binary string key to be used for encryption.
     * @return string The encrypted value as a hexadecimal string.
     * @throws Random\RandomException|Exception If an appropriate source of randomness cannot be found.
     * @throws SodiumException If there is an error during sodium function calls.
     */
    public static function encrypt(string $value, string $key): string
    {
        $nonce      = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($value, $nonce, $key);

        return sodium_bin2hex($nonce . $ciphertext);
    }

    // phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
    /**
     * Decrypts an encrypted value using the provided key.
     *
     * @param  string $value The encrypted value in hexadecimal format.
     * @param  string $key   The binary string key to use for decryption.
     * @return string The decrypted plaintext value.
     * @throws InvalidArgumentException If the given value is empty.
     * @throws UnexpectedValueException If the value failed to be decrypted.
     * @throws SodiumException If there is an error during decryption.
     */
    public static function decrypt(string $value, string $key): string
    {
        if ($value === '') {
            throw new InvalidArgumentException('Invalid value to decrypt.');
        }

        $value      = sodium_hex2bin($value);
        $nonce      = mb_substr($value, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit');
        $ciphertext = mb_substr($value, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit');
        $plaintext  = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);

        if ($plaintext === false) {
            throw new UnexpectedValueException('Failed to decrypt value.');
        }

        return $plaintext;
    }
    // phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

    /**
     * Renders the row action links with proper formatting and separators.
     *
     * This method takes an array of link definitions and renders them as HTML with consistent
     * formatting, including separators between links and proper attribute escaping. Links are
     * sorted by priority before rendering.
     *
     * @param array $links Array of link definitions.
     * @type  string  $href        The URL for the link
     * @type  string  $text        The link text to display
     * @type  string  $class       CSS class(es) for the link (optional)
     * @type  string  $title       Title attribute for the link (optional)
     * @type  string  $target      Target attribute for the link (optional)
     * @type  array   $data        Array of data attributes (optional)
     * @type  string  $wrapper     CSS class for wrapper span (optional)
     * @type  string  $wrapper_id  ID for wrapper span (optional)
     * @type  integer $priority    Rendering priority - lower numbers render first (optional, default: 50)
     *
     * @return string|null HTML output of rendered links with separators, or null if no valid links
     */
    public static function render_row_action_links($links)
    {
        if (!is_array($links)) {
            return null;
        }

        // Sort links by priority.
        uasort($links, function ($a, $b) {
            $a_priority = isset($a['priority']) ? $a['priority'] : 50;
            $b_priority = isset($b['priority']) ? $b['priority'] : 50;
            return $a_priority - $b_priority;
        });

        $output = '';
        $first  = true;

        foreach ($links as $link) {
            // Skip links without priority (optional safety check).
            if (!isset($link['priority'])) {
                continue;
            }

            // Add separator.
            if (!$first) {
                $output .= ' | ';
            }

            // Open wrapper if exists.
            if (!empty($link['wrapper'])) {
                $wrapper_attrs = ['class="' . esc_attr($link['wrapper']) . '"'];
                if (!empty($link['wrapper_id'])) {
                    $wrapper_attrs[] = 'id="' . esc_attr($link['wrapper_id']) . '"';
                }
                $output .= '<span ' . implode(' ', $wrapper_attrs) . '>';
            }

            // Build attributes.
            $attributes = [];
            if (!empty($link['id'])) {
                $attributes[] = 'id="' . esc_attr($link['id']) . '"';
            }
            if (!empty($link['class'])) {
                $attributes[] = 'class="' . esc_attr($link['class']) . '"';
            }
            if (!empty($link['title'])) {
                $attributes[] = 'title="' . esc_attr($link['title']) . '"';
            }
            if (!empty($link['target'])) {
                $attributes[] = 'target="' . esc_attr($link['target']) . '"';
            }
            if (!empty($link['data'])) {
                foreach ($link['data'] as $key => $value) {
                    $attributes[] = 'data-' . $key . '="' . esc_attr($value) . '"';
                }
            }
            // Render link.
            $output .= sprintf(
                '<a href="%s" %s>%s</a>',
                esc_url($link['href']),
                implode(' ', $attributes),
                esc_html($link['text'])
            );
            // Close wrapper if exists.
            if (!empty($link['wrapper'])) {
                $output .= '</span>';
            }
            $first = false;
        }

        return $output;
    }

    /**
     * Get countries that don't typically have states/provinces
     *
     * @return array Array of country codes
     */
    public static function get_countries_without_states()
    {
        static $countries = null;

        if ($countries === null) {
            $countries = include MEPR_PATH . '/i18n/states/countries-without-states.php';
        }

        return $countries;
    }

    /**
     * Get the href/URL for a specific link slug.
     *
     * @param string $slug The link slug to retrieve.
     *
     * @return string The URL/href, or empty string if slug not found.
     */
    public static function get_link_url(string $slug): string
    {
        static $links;

        if ($links === null) {
            $links = require MEPR_BRAND_PATH . '/data/links.php';
        }

        return $links[$slug] ?? '';
    }

    /**
     * Check if an addon is active.
     *
     * Important: This function must only be called during or after the
     * `plugins_loaded` action. Calling it earlier may result in missing dependencies.
     *
     * @param string $addon The addon to check.
     */
    public static function is_addon_active(string $addon): bool
    {
        if (!did_action('plugins_loaded')) {
            _doing_it_wrong(
                __METHOD__,
                esc_html__('MeprUtils::is_addon_active() should not be called before the plugins_loaded action.', 'memberpress'),
                '1.12.7'
            );
        }

        switch ($addon) {
            case self::ADDON_COURSES:
                return defined('memberpress\courses\PATH');
            case self::ADDON_COURSE_QUIZZES:
                return defined('memberpress\quizzes\PATH');
            case self::ADDON_COACHKIT:
                return defined('memberpress\coachkit\PATH');
            case self::ADDON_MEMBERSHIP_MCP:
                return defined('MMCP_PLUGIN_VERSION');
            default:
                return false;
        }
    }

    /**
     * Registers an admin notice while a standalone add-on that is now built in is active.
     *
     * The notice links to the Plugins screen and does not deactivate anything itself.
     *
     * @param string $plugin_file The standalone plugin file, relative to the plugins directory.
     * @param string $label       The add-on name shown in the notice.
     *
     * @return boolean True when the standalone plugin is active, so the built-in copy should not load.
     */
    public static function standalone_addon_notice(string $plugin_file, string $label): bool
    {
        if (!self::is_plugin_active($plugin_file)) {
            return false;
        }

        $notice = static function () use ($label) {
            if (!current_user_can('activate_plugins')) {
                return;
            }

            $plugins_url = is_network_admin() ? network_admin_url('plugins.php') : admin_url('plugins.php');

            printf(
                '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                wp_kses_post(
                    sprintf(
                        // Translators: %1$s: the add-on name, %2$s: the Plugins screen URL.
                        __('MemberPress now includes %1$s. Please deactivate the standalone %1$s plugin on the <a href="%2$s">Plugins screen</a>.', 'memberpress'), // phpcs:ignore Generic.Files.LineLength.TooLong
                        esc_html($label),
                        esc_url($plugins_url)
                    )
                )
            );
        };

        add_action('admin_notices', $notice);
        add_action('network_admin_notices', $notice);

        return true;
    }

    /**
     * Returns true for a non-production environment or a site whose own
     * address is a dev URL, where site reports are skipped.
     *
     * The environment type is checked first because it is local, while the
     * dev-URL check may consult the licensing portal.
     *
     * @return boolean
     */
    public static function is_staging_or_dev(): bool
    {
        return !self::is_production_environment() || self::is_dev_url();
    }

    /**
     * Returns true when WordPress reports a production environment, or is too
     * old to report one.
     *
     * @return boolean
     */
    private static function is_production_environment(): bool
    {
        return !function_exists('wp_get_environment_type') || wp_get_environment_type() === 'production';
    }

    /**
     * Check if the current URL is a development URL.
     *
     * Both the network site host and the request's HTTP_HOST are checked
     * against the local development heuristics. Only the network site host is
     * ever sent to the licensing portal: HTTP_HOST is request-controlled, so
     * classifying it remotely would let any Host header trigger a lookup. An
     * alias the site is reached through (tunnel, mapped domain) is therefore
     * a development URL only if the heuristics recognize it.
     *
     * Under WP-Cron or WP-CLI only the site's own address is checked: there
     * the request's host (localhost for a server cron hitting wp-cron.php)
     * says nothing about the site.
     *
     * @return boolean
     */
    public static function is_dev_url(): bool
    {
        $site_host = wp_parse_url(network_site_url('/'), PHP_URL_HOST);
        $site_host = is_string($site_host) ? strtolower($site_host) : '';
        $hosts     = [$site_host];

        // Get host from $_SERVER['HTTP_HOST'] if available.
        if (!empty($_SERVER['HTTP_HOST']) && !wp_doing_cron() && !(defined('WP_CLI') && WP_CLI)) {
            // Remove port if present for consistency.
            $hosts[] = preg_replace(
                '/:\d+$/',
                '',
                strtolower(trim(sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST']))))
            );
        }

        foreach (array_unique(array_filter($hosts)) as $host) {
            if (self::is_host_dev_environment($host)) {
                return true;
            }
        }

        return '' !== $site_host && self::is_test_activation_type($site_host);
    }

    /**
     * Check if a given host indicates a development environment
     *
     * @param  string $host The host to check.
     * @return boolean True if host indicates development environment
     */
    private static function is_host_dev_environment(string $host): bool
    {
        if (empty($host)) {
            return false;
        }

        // Check if host is an IP address.
        if (false !== ip2long($host)) {
            if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return true;
            }
        } elseif ('localhost' === $host) {
            return true;
        }

        // Check for common development TLDs and ports.
        $tlds_to_check = ['.dev', '.local', ':8888'];
        foreach ($tlds_to_check as $tld) {
            if (false !== strpos($host, $tld)) {
                return true;
            }
        }

        // Check for development subdomains.
        if (substr_count($host, '.') > 1) {
            $subdomains_to_check = ['dev.', '*.staging.', 'beta.', 'test.'];
            foreach ($subdomains_to_check as $subdomain) {
                $subdomain = str_replace('.', '(.)', $subdomain);
                $subdomain = str_replace(['*', '(.)'], '(.*)', $subdomain);
                if (preg_match('/^(' . $subdomain . ')/', $host)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks whether the licensing portal classifies the host as a test site.
     *
     * The classification is cached for a month. Every failure (transport
     * error, rate limiting, a response without a type) is cached for an hour
     * so an unreachable portal is asked again at most hourly. A failure keeps
     * the previous classification of the same host when there is one, and
     * reads as "not a test site" otherwise.
     *
     * The cache is a site option rather than a transient: with a persistent
     * object cache installed, transients live only in that cache, and a cache
     * that is down or evicting would turn every request into a fresh portal
     * lookup. The classified host comes from the network site URL, so on
     * multisite the whole network shares one entry.
     *
     * @param  string $host The host to classify.
     * @return boolean
     */
    private static function is_test_activation_type(string $host): bool
    {
        $option = 'mepr_rp_activation_type';
        $cached = get_site_option($option);

        if (
            is_array($cached)
            && ($cached['host'] ?? '') === $host
            && (int) ($cached['expires'] ?? 0) > time()
        ) {
            return 'test' === ($cached['type'] ?? '');
        }

        try {
            $type = self::fetch_activation_type($host);
        } catch (Exception $e) {
            $type = '';
        }

        $failed = '' === $type;

        if ($failed && is_array($cached) && ($cached['host'] ?? '') === $host) {
            $type = (string) ($cached['type'] ?? '');
        }

        update_site_option($option, [
            'host'    => $host,
            'type'    => $type,
            'expires' => time() + ($failed ? HOUR_IN_SECONDS : MONTH_IN_SECONDS),
        ]);

        return 'test' === $type;
    }

    /**
     * Asks the licensing portal how a domain is classified.
     *
     * Prefers the Mothership API client, which carries the site's Basic auth
     * credentials when it has them. A build that drops the Mothership package
     * has no client and no credentials to send, so it falls back to the same
     * unauthenticated POST the client itself would issue on a site with no
     * license key and no API token.
     *
     * The classification is advisory and feeds the dev-URL check, so an
     * unreachable portal must never read as a positive result: every failure
     * path returns an empty string and the caller treats that as "not a test
     * domain".
     *
     * @param  string $host The host to classify.
     * @return string The activation type, or an empty string on any failure.
     */
    private static function fetch_activation_type(string $host): string
    {
        $endpoint = 'licenses/activations/check-type';

        if (class_exists(Request::class)) {
            $response = memberpress()->container()->get(Request::class)->post($endpoint, ['domain' => $host]);

            return $response->isSuccess() ? (string) $response->getData('type', '') : '';
        }

        $base = defined('MEPR_MOTHERSHIP_API_BASE_URL')
            ? constant('MEPR_MOTHERSHIP_API_BASE_URL')
            : 'https://licenses.caseproof.com/api/v1/';

        $response = wp_remote_post(
            trailingslashit($base) . $endpoint,
            [
                'timeout'     => 5,
                'headers'     => [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Accept'       => 'application/json',
                ],
                'body'        => wp_json_encode(['domain' => $host]),
                'data_format' => 'body',
            ]
        );

        if (is_wp_error($response)) {
            return '';
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code < 200 || $code >= 300) {
            return '';
        }

        $body = json_decode(wp_remote_retrieve_body($response));

        return is_object($body) && isset($body->type) ? (string) $body->type : '';
    }

    /**
     * Registers a throwaway script handle, attaches a JS statement to it as inline script, and
     * prints it immediately.
     *
     * Used to redirect the browser mid-render, before the rest of the page has a chance to
     * render and let the user see a flash of content they should not see.
     *
     * @param string $handle       The script handle to register and print.
     * @param string $js_statement The JS statement to run when the script prints, already
     *                             escaped and encoded by the caller.
     *
     * @return void
     */
    public static function print_inline_redirect_script(string $handle, string $js_statement): void
    {
        wp_register_script($handle, false, [], MEPR_VERSION);
        wp_add_inline_script($handle, $js_statement);
        wp_print_scripts([$handle]);
    }
}
