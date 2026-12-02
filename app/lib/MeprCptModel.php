<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Specific base class for CPT Style models
 */
abstract class MeprCptModel extends MeprBaseModel
{
    // All inheriting classes should set -- public static $cpt (custom post type).
    /**
     * Custom post type identifier.
     * All inheriting classes should set this property.
     *
     * @var string
     */
    public static $cpt = '';

    /**
     * The days an auto-draft is kept before cleanup, so a post still being created is spared.
     */
    protected const AUTO_DRAFT_MIN_AGE_DAYS = 1;

    /**
     * The number of auto-drafts deleted per query.
     */
    protected const AUTO_DRAFT_BATCH_SIZE = 500;

    /**
     * This should only be used if the model is using a custom post type
     **/
    protected function initialize_new_cpt()
    {
        $whos_calling = get_class($this);

        if (!isset($this->attrs) or !is_array($this->attrs)) {
            $this->attrs = [];
        }

        $r = [
            'ID'           => null,
            'post_content' => '',
            'post_title'   => null,
            'post_excerpt' => '',
            'post_name'    => null,
            'post_date'    => null,
            'post_status'  => 'publish', // We'll assume this is published if not coming through the post editor.
            'post_parent'  => 0,
            'menu_order'   => 0,
            'post_type'    => MeprUtils::get_property($whos_calling, 'cpt'),
        ];

        // Initialize postmeta variables
        // Backwards compatible in case attrs has no default values.
        if (MeprUtils::is_associative_array($this->attrs)) {
            foreach ($this->attrs as $var => $default) {
                $r[$var] = $default;
            }
        } else {
            foreach ($this->attrs as $var) {
                $r[$var] = null;
            }
        }

        $this->rec = (object)$r;

        return $this->rec;
    }

    /**
     * Core {@see WP_Post} fields merged into CPT models (must match keys in {@see initialize_new_cpt()}).
     *
     * @return array<int, string>
     */
    protected static function cpt_core_post_field_keys(): array
    {
        return [
            'ID',
            'post_content',
            'post_title',
            'post_excerpt',
            'post_name',
            'post_date',
            'post_status',
            'post_parent',
            'menu_order',
            'post_type',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * CPT models store `$this->attrs` as an associative defaults map (meta + settings). The base
     * implementation passes that map into {@see MeprUtils::filter_array_keys()}, which uses
     * `in_array()` and therefore compares record keys to default *values* instead of attribute
     * names, yielding an empty array. We merge core post field keys with meta attribute keys.
     *
     * @return array<string, mixed>
     */
    public function get_values()
    {
        $attrs = (array) $this->attrs;

        if (MeprUtils::is_associative_array($attrs)) {
            $meta_keys = array_keys($attrs);
        } else {
            $meta_keys = $attrs;
        }

        $allowed = array_unique(array_merge(static::cpt_core_post_field_keys(), $meta_keys));

        return MeprUtils::filter_array_keys((array) $this->rec, $allowed);
    }

    /**
     * Requires defaults to be set.
     *
     * @param  integer $id    The id.
     * @param  string  $cpt   The cpt.
     * @param  array   $attrs The attrs.
     * @return void
     */
    protected function load_cpt($id, $cpt, $attrs)
    {
        $this->attrs = $attrs;

        $this->rec = get_post($id);
        if (null === $this->rec) {
            $this->initialize_new_cpt();
        } elseif ($this->post_type !== $cpt) {
            $this->initialize_new_cpt();
        } else {
            $this->load_meta($id);
        }
    }

    /**
     * Requires defaults to be set.
     *
     * @param  integer $id The id.
     * @return void
     */
    protected function load_meta($id)
    {
        $metas = get_post_custom($id);

        $rec = [];

        // Unserialize and set appropriately.
        foreach ($this->attrs as $akey => $aval) {
            $rclass = new ReflectionClass($this);
            // This requires that the static variable have the same name
            // as the attribute key with "_str" appended.
            $rkey = $rclass->getStaticPropertyValue("{$akey}_str");
            if (isset($metas[$rkey])) {
                // Always treat the meta as a single value. CPT models store
                // one row per meta key (store_meta uses update_post_meta and
                // every add_post_meta call against these keys passes
                // unique=true), so any count > 1 is corruption — never intent.
                // Hydrating multi-row state as an array here would let
                // store_meta serialize that array back into every duplicate
                // row, doubling the payload on each store() cycle and
                // amplifying a single accidental duplicate into megabytes of
                // nested data. Picking the first row keeps the property
                // shape consistent with its declared scalar default and
                // breaks the amplifier — duplicate rows in the DB stay
                // harmless until cleanup.
                $mval = $metas[$rkey][0];
                if ($mval === '' and is_bool($this->attrs[$akey])) {
                    $rec[$akey] = false;
                } else {
                    $rec[$akey] = maybe_unserialize($mval);
                }
            }
        }

        $this->rec = (object)array_merge((array)$this->rec, $this->attrs, $rec);
    }

    /**
     * Stores the model.
     *
     * @return integer
     * @throws MeprCreateException If the model couldn't be saved.
     */
    public function store()
    {
        if (isset($this->ID) and !is_null($this->ID)) {
            $id = wp_update_post((array)$this->rec);
        } else {
            $id = wp_insert_post((array)$this->rec);
        }

        if (empty($id) or is_wp_error($id)) {
            throw new MeprCreateException(esc_html__('This was unable to be saved.', 'memberpress'));
        } else {
            $this->ID = $id;
        }

        $this->store_meta();

        return $id;
    }

    /**
     * Stores the meta.
     *
     * @return void
     */
    abstract public function store_meta();

    /**
     * Saves the meta.
     *
     * @return void
     */
    public function save_meta()
    {
        $this->store_meta();
    }

    /**
     * Destroys the model.
     *
     * @return boolean
     * @throws MeprCreateException If the model couldn't be deleted.
     */
    public function destroy()
    {
        $res = wp_delete_post($this->ID, true);

        if (false === $res) {
            throw new MeprCreateException(esc_html__('This was unable to be deleted.', 'memberpress'));
        }

        return $res;
    }

    /**
     * Gets the URL.
     * Should probabaly add a delim char check to add before the args
     * similar to how I did it in MeprOptions
     *
     * @param  string $args The args.
     * @return string
     */
    public function url($args = '')
    {
        $link = MeprUtils::get_permalink($this->ID);
        return MeprHooks::apply_filters('mepr_cpt_model_url', "{$link}{$args}", $this);
    }

    /**
     * Gets all the models.
     *
     * @param  string  $class            The class.
     * @param  boolean $reset_transients The reset transients.
     * @param  boolean $extra_args       The extra args.
     * @return array
     */
    public static function all($class, $reset_transients = false, $extra_args = false)
    {
        if (empty($class)) {
            return [];
        }

        // $r = new ReflectionClass(get_called_class()); //Not possible pre PHP 5.3 so we have to pass the class name as an argument gah
        $r         = new ReflectionClass($class);
        $cpt       = $r->getStaticPropertyValue('cpt');
        $models    = [];
        $transient = 'mepr_all_models_for_class_' . strtolower($class);
        $args      = [
            'numberposts' => -1,
            'post_type'   => $cpt,
            'post_status' => 'publish',
        ];

        if ($extra_args && !empty($extra_args)) {
            $args = array_merge($args, $extra_args);
        }

        if (empty($cpt)) {
            return [];
        }

        $use_transient_cache = MeprHooks::apply_filters('mepr_cpt_all_use_transient_cache', true, $cpt, $class);

        if ($use_transient_cache === true) {
            $cached = get_transient($transient);

            if (!empty($cached) && !$reset_transients && !function_exists('pll_current_language')) { // Need to check for PolyLang plugin before returning the cache.
                return $cached; // Return the transient cached data.
            }
        }

        // Not cached? Let's load up the posts with get_posts then.
        $posts = get_posts(MeprHooks::apply_filters('mepr_cpt_all_args', $args, $cpt));

        foreach ($posts as $post) {
            if (isset($post->post_type) && $post->post_type === $cpt) {
                $models[] = $r->newInstance($post->ID);
            }
        }

        delete_transient($transient);
        if ($use_transient_cache === true) {
            set_transient($transient, $models, YEAR_IN_SECONDS); // Set a long expiration (so transients are not autoloaded) - we'll update this during MeprCptCtrl->save_post() calls.
        }

        return $models;
    }

    /**
     * Gets all the data.
     *
     * @param  string  $class   The class.
     * @param  string  $type    The type.
     * @param  string  $orderby The orderby.
     * @param  string  $order   The order.
     * @param  integer $limit   The limit.
     * @param  integer $offset  The offset.
     * @param  array   $selects The selects.
     * @param  array   $joins   The joins.
     * @param  array   $wheres  The wheres.
     * @return array
     */
    public static function get_all_data(
        $class, // The get_class relies on $this so we have to pass the name in.
        $type = OBJECT,
        $orderby = 'ID',
        $order = 'ASC',
        $limit = 100,
        $offset = 0,
        $selects = [],
        $joins = [],
        $wheres = []
    ) {
        global $wpdb;

        $rc  = new ReflectionClass($class);
        $obj = $rc->newInstance();

        // Account for associative or numeric arrays.
        if (MeprUtils::is_associative_array($obj->attrs)) {
            $meta_keys = array_keys($obj->attrs);
        } else {
            $meta_keys = $obj->attrs;
        }

        array_unshift(
            $wheres,
            $wpdb->prepare('p.post_type=%s', $rc->getStaticPropertyValue('cpt')),
            $wpdb->prepare('p.post_status=%s', 'publish')
        );

        if (empty($selects)) {
            $selects      = ['p.*'];
            $fill_selects = true;
        } else {
            $fill_selects = false;
        }

        foreach ($meta_keys as $meta_key) {
            // Static var for every attr convention.
            $meta_key_str = $rc->getStaticPropertyValue("{$meta_key}_str");

            if ($fill_selects) {
                $selects[] = "pm_{$meta_key}.meta_value AS {$meta_key}";
            }
            $joins[] = $wpdb->prepare(
                'LEFT JOIN %i AS %i ON %i.post_id=p.ID AND %i.meta_key=%s',
                $wpdb->postmeta,
                "pm_{$meta_key}",
                "pm_{$meta_key}",
                "pm_{$meta_key}",
                $meta_key_str
            );
        }

        $selects_str = join(', ', $selects);
        $joins_str   = join(' ', $joins);
        $wheres_str  = join(' AND ', $wheres);

        // The ORDER BY keywords cannot be placeholders, so only a plain column and a direction are allowed.
        if (!preg_match('/^[\w.`]+$/', (string) $orderby)) {
            $orderby = 'ID';
        }
        $order = 'DESC' === strtoupper((string) $order) ? 'DESC' : 'ASC';

        $from_str  = $wpdb->prepare('FROM %i AS p', $wpdb->posts);
        $limit_str = $wpdb->prepare('LIMIT %d OFFSET %d', $limit, $offset);

        $q = "SELECT {$selects_str} {$from_str} {$joins_str} WHERE {$wheres_str} " .
            "ORDER BY {$orderby} {$order} {$limit_str}";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The joins, wheres, limit and offset are prepared, the selects are supplied by the caller.
        $res = $wpdb->get_results($q, $type);

        // Two layer maybe_unserialize.
        for ($i = 0; $i < count($res); $i++) {
            foreach ($res[$i] as $k => $val) {
                $res[$i][$k] = maybe_unserialize($val);
            }
        }

        return $res;
    }

    /**
     * Claim the cleanup run tracked by $option, if more than $interval seconds have passed since the last one.
     *
     * The lock and a fresh read of the timestamp stop concurrent admin requests from all starting a cleanup that falls due.
     * $option also names the MeprLock, and a failed read or write skips the run, as MeprLock fails closed.
     *
     * @param  string  $option   The option that holds the last run's timestamp.
     * @param  integer $interval The minimum number of seconds between runs.
     * @return boolean Whether this request should run the cleanup.
     */
    protected static function claim_cleanup_run(string $option, int $interval): bool
    {
        global $wpdb;

        if ((time() - (int) get_option($option, 0)) <= $interval) {
            return false;
        }

        $token = MeprLock::acquire($option, MeprUtils::minutes(1));

        if ($token === null) {
            return false;
        }

        try {
            // The cached value can predate a run another request has just claimed.
            $last_run = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option)
            );

            if (!empty($wpdb->last_error)) {
                MeprUtils::debug_log("Could not read {$option}, skipping the cleanup: {$wpdb->last_error}");
                return false;
            }

            if ((time() - $last_run) <= $interval) {
                return false;
            }

            if (!update_option($option, time())) {
                MeprUtils::debug_log("Could not save {$option}, skipping the cleanup.");
                return false;
            }

            return true;
        } finally {
            MeprLock::release($option, $token);
        }
    }

    /**
     * Delete this post type's auto-drafts older than a day, along with their meta.
     *
     * The IDs are selected first so the DELETEs use indexes: a DELETE with an IN (subquery)
     * scans all of postmeta on MariaDB < 11.1 and MySQL < 8.0.21. A post published between the
     * SELECT and the meta DELETE loses its meta; that window is milliseconds and accepted.
     *
     * @return boolean False when a query failed and the cleanup stopped.
     */
    protected static function delete_auto_drafts(): bool
    {
        global $wpdb;

        $last_id = 0;
        $cutoff  = wp_date('Y-m-d H:i:s', time() - MeprUtils::days(static::AUTO_DRAFT_MIN_AGE_DAYS));

        do {
            // The ID cursor ends the loop even if a DELETE leaves its rows in place.
            $ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->prepare(
                    "SELECT ID FROM %i
                     WHERE post_type = %s AND post_status = 'auto-draft' AND post_date < %s AND ID > %d
                     ORDER BY ID ASC
                     LIMIT %d",
                    $wpdb->posts,
                    static::$cpt,
                    $cutoff,
                    $last_id,
                    static::AUTO_DRAFT_BATCH_SIZE
                )
            );

            if (!empty($wpdb->last_error)) {
                MeprUtils::debug_log('Could not select ' . static::$cpt . " auto-drafts: {$wpdb->last_error}");
                return false;
            }

            if (empty($ids)) {
                return true;
            }

            $ids = array_map('intval', $ids);

            // Deleting the posts only after their meta is gone leaves no orphaned meta behind.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery
            $deleted = $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE post_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
                    array_merge([$wpdb->postmeta], $ids)
                )
            );
            if ($deleted !== false) {
                $deleted = $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM %i WHERE ID IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')'
                        . " AND post_status = 'auto-draft'",
                        array_merge([$wpdb->posts], $ids)
                    )
                );
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery

            if ($deleted === false) {
                MeprUtils::debug_log('Could not delete ' . static::$cpt . " auto-drafts: {$wpdb->last_error}");
                return false;
            }

            $last_id = (int) end($ids);
        } while (count($ids) === static::AUTO_DRAFT_BATCH_SIZE);

        return true;
    }
}
