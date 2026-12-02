<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Holds the error messages produced while processing the current request.
 *
 * Controllers store their errors here and views read them back, so messages
 * never travel through the request superglobals. An error that has to survive
 * a redirect is kept server side in a short-lived transient, and the redirect
 * URL carries only the opaque key that restores it once.
 */
class MeprRequestErrors
{
    /**
     * The error messages for this request, keyed by context.
     *
     * @var array<string,array>
     */
    private static array $errors = [];

    /**
     * The prefix of the transient that carries errors across a redirect.
     *
     * @var string
     */
    private const TRANSIENT_PREFIX = 'mepr_errors_';

    /**
     * The URL argument that carries the key to restore kept errors.
     *
     * @var string
     */
    public const QUERY_ARG = 'mepr_error_key';

    /**
     * Stores the error messages for a context, replacing any already stored.
     *
     * @param  string $context The context, such as login or checkout.
     * @param  array  $errors  The error messages.
     * @return void
     */
    public static function set(string $context, array $errors): void
    {
        self::$errors[$context] = $errors;
    }

    /**
     * Returns the error messages stored for a context.
     *
     * @param  string $context The context.
     * @return array
     */
    public static function get(string $context): array
    {
        return self::$errors[$context] ?? [];
    }

    /**
     * Whether any error messages are stored for a context.
     *
     * @param  string $context The context.
     * @return boolean
     */
    public static function has(string $context): bool
    {
        return !empty(self::$errors[$context]);
    }

    /**
     * Keeps the error messages of a context and returns the URL that restores them.
     *
     * The messages stay on the server in a short-lived transient. The returned URL carries
     * only a random key, so a request can never supply message text.
     *
     * @param  string $context The context.
     * @param  array  $errors  The error messages.
     * @param  string $url     The URL the user is redirected to.
     * @return string The URL with the restore key added.
     */
    public static function keep(string $context, array $errors, string $url): string
    {
        $key = wp_generate_uuid4();

        set_transient(self::transient_key($context, $key), $errors, MINUTE_IN_SECONDS);

        return add_query_arg(self::QUERY_ARG, $key, $url);
    }

    /**
     * Restores, once, the error messages kept for the key in the current URL.
     *
     * Errors already stored for the current request take precedence over the kept ones.
     * Restoring is best effort: a key restores at most the one set of messages it was
     * issued for, and only within the lifetime of the transient.
     *
     * @param  string $context The context.
     * @return void
     */
    public static function restore(string $context): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the argument is only an opaque lookup key; the messages are held server side.
        $key = isset($_GET[self::QUERY_ARG]) ? sanitize_key(wp_unslash($_GET[self::QUERY_ARG])) : '';

        if ($key === '') {
            return;
        }

        $transient = self::transient_key($context, $key);
        $errors    = get_transient($transient);

        if (is_array($errors)) {
            delete_transient($transient);

            if (!self::has($context)) {
                self::set($context, $errors);
            }
        }
    }

    /**
     * Returns the name of the transient that holds the errors of a context for a key.
     *
     * @param  string $context The context.
     * @param  string $key     The restore key.
     * @return string
     */
    private static function transient_key(string $context, string $key): string
    {
        return self::TRANSIENT_PREFIX . $context . '_' . $key;
    }
}
