<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Keeps wpDiscuz from serving or taking comments on rule-locked posts.
 *
 * The plugin swaps the comments template after MemberPress does, and it reads and writes comments through its own
 * admin-ajax actions and REST route, some of them with their own SQL.
 */
class MeprWpDiscuzIntegration
{
    /**
     * The wpDiscuz ajax actions that are let through for locked posts, since they do not read or add comments.
     *
     * @var string[]
     */
    public const ALLOWED_AJAX_ACTIONS = ['wpdGetNonce', 'wpdGuestAction', 'wpdUnsubscribe'];

    /**
     * Constructor
     */
    public function __construct()
    {
        add_filter('is_load_wpdiscuz', [$this, 'skip_locked_post'], 10, 2);
        add_action('init', [$this, 'block_locked_post_ajax'], 20);
        add_filter('rest_request_before_callbacks', [$this, 'block_locked_post_live_update'], 10, 3);
    }

    /**
     * Keeps wpDiscuz off a locked post, so it does not replace MemberPress's empty comments template.
     *
     * @param boolean       $load Whether wpDiscuz loads on the post.
     * @param \WP_Post|null $post The post.
     *
     * @return boolean
     */
    public function skip_locked_post($load, $post = null)
    {
        if (!$load || !$post instanceof WP_Post || !MeprRule::is_locked($post)) {
            return $load;
        }

        // The plugin decides on the wp hook, before the_content. Run the same pre-content check rule_content() runs,
        // so every pre-content filter has decided for this post before mepr_rule_comments is read.
        $uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        MeprHooks::apply_filters('mepr_pre_run_rule_content', true, $post, $uri);

        return MeprRulesCtrl::is_comment_access_blocked($post) ? false : $load;
    }

    /**
     * Stops a wpDiscuz ajax request about a locked post before wpDiscuz handles it.
     *
     * Runs on init after wpDiscuz registers its actions (priority 11), and before admin-ajax.php or wpDiscuz's own
     * ajax endpoint runs the action.
     * Reads the IDs the way wpDiscuz does, so both resolve the same post.
     * Sends the same error wpDiscuz sends when the visitor cannot access the post.
     *
     * @return void
     */
    public function block_locked_post_ajax()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access check, wpDiscuz verifies its nonces.
        $action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : '';

        if (
            !wp_doing_ajax() ||
            in_array($action, self::ALLOWED_AJAX_ACTIONS, true) ||
            !$this->is_wpdiscuz_action($action)
        ) {
            return;
        }

        $comment_id = $this->get_posted_id('commentId');
        $comment    = $comment_id > 0 ? get_comment($comment_id) : null;
        $post_ids   = [
            $this->get_posted_id('postId'),
            $comment instanceof WP_Comment ? (int) $comment->comment_post_ID : 0,
            $this->get_inline_form_post_id($this->get_posted_id('inline_form_id')),
        ];

        foreach (array_filter($post_ids) as $post_id) {
            if (MeprRulesCtrl::is_comment_access_blocked($post_id)) {
                wp_send_json_error('wc_msg_post_not_found');
            }
        }
    }

    /**
     * Refuses the wpDiscuz live update REST route for a locked post.
     *
     * The route returns new comment IDs and, for the bubble, the newest comment's author, link and text.
     *
     * @param mixed            $response The response so far, or null.
     * @param array            $handler  The route handler.
     * @param \WP_REST_Request $request  The request.
     *
     * @return mixed
     */
    public function block_locked_post_live_update($response, $handler, $request)
    {
        $callback = $handler['callback'] ?? null;

        // Matched by its handler, since WordPress matches REST routes without regard to case.
        if (
            is_wp_error($response) ||
            !$request instanceof WP_REST_Request ||
            !is_array($callback) ||
            !$callback[0] instanceof WpdiscuzRest ||
            'checkNewComments' !== $callback[1]
        ) {
            return $response;
        }

        if (MeprRulesCtrl::is_comment_access_blocked(absint($request->get_param('postId')))) {
            return new WP_Error(
                'rest_cannot_read',
                __('Sorry, you are not allowed to read these comments.', 'memberpress'),
                ['status' => rest_authorization_required_code()]
            );
        }

        return $response;
    }

    /**
     * Whether an ajax action is wpDiscuz's, so other plugins' actions are left alone.
     *
     * Every action sent to wpDiscuz's own endpoint is its, including those it registers only there or only as
     * wp_ajax_* hooks when a setting is on. On admin-ajax.php, the action must have a wp_ajax_* hook from wpDiscuz.
     *
     * @param string $action The ajax action.
     *
     * @return boolean
     */
    private function is_wpdiscuz_action($action)
    {
        global $wp_filter;

        if ($action === '' || !class_exists('WpdiscuzCore')) {
            return false;
        }

        foreach (["wp_ajax_{$action}", "wp_ajax_nopriv_{$action}"] as $hook) {
            if (empty($wp_filter[$hook]->callbacks)) {
                continue;
            }

            foreach ($wp_filter[$hook]->callbacks as $callbacks) {
                foreach ($callbacks as $callback) {
                    $function = $callback['function'];

                    if (
                        is_array($function) &&
                        is_object($function[0]) &&
                        stripos(get_class($function[0]), 'wpdiscuz') === 0
                    ) {
                        return true;
                    }
                }
            }
        }

        // Checked last, since it scans every included file.
        return $this->is_wpdiscuz_endpoint();
    }

    /**
     * Whether the request came in through wpDiscuz's own ajax endpoint rather than admin-ajax.php.
     *
     * The endpoint only ever runs as the requested script, so it is among the included files only on its own requests.
     * It is not always the first one: under CGI and FPM, an auto_prepend_file (such as a firewall) comes first.
     *
     * @return boolean
     */
    private function is_wpdiscuz_endpoint()
    {
        if (!defined('WPDISCUZ_DIR_PATH')) {
            return false;
        }

        $endpoint = realpath(WPDISCUZ_DIR_PATH . '/utils/ajax/wpdiscuz-ajax.php');

        if ($endpoint === false) {
            return false;
        }

        $endpoint = strtolower(wp_normalize_path($endpoint));

        foreach (get_included_files() as $file) {
            if (strtolower(wp_normalize_path($file)) === $endpoint) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads an ID from the POST body exactly as wpDiscuz does (FILTER_SANITIZE_NUMBER_INT keeps digits and signs).
     *
     * @param string $field The POST field.
     *
     * @return integer The ID, or 0 if it is missing.
     */
    private function get_posted_id($field)
    {
        return (int) filter_input(INPUT_POST, $field, FILTER_SANITIZE_NUMBER_INT);
    }

    /**
     * Gets the post an inline feedback form belongs to.
     *
     * @param integer $form_id The inline form ID.
     *
     * @return integer The post ID, or 0 if it cannot be found.
     */
    private function get_inline_form_post_id($form_id)
    {
        global $wpdiscuz;

        if (!$form_id || !is_object($wpdiscuz) || !isset($wpdiscuz->dbManager)) {
            return 0;
        }

        $form = $wpdiscuz->dbManager->getFeedbackForm($form_id);

        return is_object($form) && isset($form->post_id) ? (int) $form->post_id : 0;
    }
}

new MeprWpDiscuzIntegration();
