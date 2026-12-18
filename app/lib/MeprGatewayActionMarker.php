<?php

defined('ABSPATH') || exit;

/**
 * The idempotency marker of a gateway action.
 *
 * A marker is a non autoloaded option named `mepr_api_marker_<hash>`. It is
 * written before a gateway call and records the key in flight, the attempt
 * number, the first send time, the requested amount, the local state before
 * the call and the arguments a retry must reuse. It is valid for 23
 * hours because Stripe keeps an idempotency key for 24 hours. A marker with a
 * send in flight is never dropped on read: once its window ends it reports as
 * stale, which forces a retry to reconcile before it writes.
 *
 * A marker a typed failure left behind holds only the next attempt number, so
 * it is dropped once its window ends. A completed refund record, keyed by the
 * transaction and a hash of the caller key, lives under the same window so a
 * retry after a lost success response returns the original result, and is
 * dropped when the window ends. A read drops the expired row it finds.
 *
 * Callers hold the action lock around every read and write. Marker values are
 * never put in audit rows, results or errors.
 */
class MeprGatewayActionMarker
{
    public const PREFIX      = 'mepr_api_marker_';
    public const DONE_PREFIX = 'mepr_api_done_';

    /**
     * The seconds a marker stays valid: one hour short of Stripe's 24 hour key retention.
     */
    public const TTL = 82800;

    /**
     * Reads the marker of an action on a record.
     *
     * @param string  $action  The action name.
     * @param integer $subject The record id.
     * @param boolean $purge   Whether to delete a failure marker that expired. A preview passes false so it writes nothing.
     *
     * @return array<string, mixed>|null The marker with a computed `stale` flag, or null when none exists or a failure marker expired.
     *
     * @throws MeprApiException With `internal_error` when the marker cannot be read.
     */
    public static function get(string $action, int $subject, bool $purge = true): ?array
    {
        $name   = self::name($action, $subject);
        $marker = self::read($name);

        if (!is_array($marker)) {
            return null;
        }

        if (self::is_expired_marker($marker)) {
            if ($purge) {
                delete_option($name);
            }

            return null;
        }

        $marker['stale'] = self::is_stale($marker);

        return $marker;
    }

    /**
     * Stores the marker of an action on a record.
     *
     * @param string               $action  The action name.
     * @param integer              $subject The record id.
     * @param array<string, mixed> $marker  The marker.
     *
     * @return boolean Whether the stored marker matches the one given.
     */
    public static function save(string $action, int $subject, array $marker): bool
    {
        unset($marker['stale']);

        $name = self::name($action, $subject);

        update_option($name, $marker, false);

        return get_option($name) === $marker;
    }

    /**
     * Deletes the marker of an action on a record.
     *
     * @param string  $action  The action name.
     * @param integer $subject The record id.
     *
     * @return void
     */
    public static function clear(string $action, int $subject): void
    {
        delete_option(self::name($action, $subject));
    }

    /**
     * Builds a marker for a new send.
     *
     * @param integer              $attempt  The attempt number.
     * @param string               $key      The idempotency key in flight.
     * @param string               $amount   The requested amount, or an empty string.
     * @param string               $baseline The local state before the call.
     * @param array<string, mixed> $args     The arguments a retry reuses.
     *
     * @return array<string, mixed>
     */
    public static function create(int $attempt, string $key, string $amount, string $baseline, array $args = []): array
    {
        return [
            'attempt'  => $attempt,
            'key'      => $key,
            'sent_at'  => time(),
            'amount'   => $amount,
            'baseline' => $baseline,
            'args'     => $args,
        ];
    }

    /**
     * Records a typed failure: the attempt number goes up and the key in flight is dropped.
     *
     * Stripe caches a failure per key, so the next send must use a new key.
     *
     * @param array<string, mixed> $marker The marker.
     *
     * @return array<string, mixed> The marker without a key in flight, stamped with the failure time.
     */
    public static function after_failure(array $marker): array
    {
        return [
            'attempt'   => (int) $marker['attempt'] + 1,
            'key'       => null,
            'sent_at'   => null,
            'failed_at' => time(),
            'amount'    => '',
            'baseline'  => '',
            'args'      => [],
        ];
    }

    /**
     * Whether a send may still be in flight.
     *
     * @param array<string, mixed> $marker The marker.
     *
     * @return boolean
     */
    public static function is_unresolved(array $marker): bool
    {
        return !empty($marker['key']);
    }

    /**
     * Whether a marker outlived its validity window.
     *
     * @param array<string, mixed> $marker The marker.
     *
     * @return boolean
     */
    public static function is_stale(array $marker): bool
    {
        return self::is_unresolved($marker) && (time() - (int) ($marker['sent_at'] ?? 0)) > self::TTL;
    }

    /**
     * Derives an idempotency key. Only a hash reaches the gateway.
     *
     * @param array<int, mixed> $parts The values that identify the request.
     *
     * @return string
     */
    public static function key(array $parts): string
    {
        return 'mepr_' . substr(hash('sha256', implode('|', $parts)), 0, 40);
    }

    /**
     * Reads the completed refund record of a transaction and caller key hash.
     *
     * @param integer $subject     The transaction id.
     * @param string  $caller_hash The sha256 hash of the caller supplied idempotency key.
     *
     * @return array<string, mixed>|null The record, or null when none exists or it expired.
     *
     * @throws MeprApiException With `internal_error` when the record cannot be read.
     */
    public static function get_done(int $subject, string $caller_hash): ?array
    {
        $name = self::done_name($subject, $caller_hash);
        $done = self::read($name);

        if (!is_array($done)) {
            return null;
        }

        if (self::is_expired_done($done)) {
            delete_option($name);

            return null;
        }

        return $done;
    }

    /**
     * Stores the completed refund record of a transaction and caller key hash.
     *
     * @param integer              $subject     The transaction id.
     * @param string               $caller_hash The sha256 hash of the caller supplied idempotency key.
     * @param string               $amount      The refunded amount.
     * @param array<string, mixed> $result      The result returned to the caller.
     * @param string               $link        The subscription link of the transaction at the send.
     *
     * @return boolean Whether the stored record matches the one given.
     */
    public static function save_done(
        int $subject,
        string $caller_hash,
        string $amount,
        array $result,
        string $link
    ): bool {
        $name = self::done_name($subject, $caller_hash);
        $done = [
            'at'     => time(),
            'amount' => $amount,
            'result' => $result,
            'link'   => $link,
        ];

        update_option($name, $done, false);

        return get_option($name) === $done;
    }

    /**
     * Reads a stored marker or completed refund record.
     *
     * @param string $name The option name.
     *
     * @return mixed The stored value, or null when none exists.
     *
     * @throws MeprApiException With `internal_error` when the read fails.
     */
    private static function read(string $name)
    {
        global $wpdb;

        /*
         * The row is read from the database, as a failed option read can be cached as a missing option.
         * A failed read must not look like a missing record, or the action is sent again under a new key.
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $value = $wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name)
        );

        if ('' !== $wpdb->last_error) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message.
            throw new MeprApiException(
                MeprApiException::INTERNAL_ERROR,
                'The action record could not be read, so it was not sent.'
            );
            // phpcs:enable
        }

        return null === $value ? null : maybe_unserialize($value);
    }

    /**
     * Whether a marker is a failure marker that outlived its validity window.
     *
     * A marker with a send in flight never expires: it goes stale instead.
     *
     * @param array<string, mixed> $marker The marker.
     *
     * @return boolean
     */
    private static function is_expired_marker(array $marker): bool
    {
        return !self::is_unresolved($marker) && (time() - (int) ($marker['failed_at'] ?? 0)) > self::TTL;
    }

    /**
     * Whether a completed refund record outlived its validity window.
     *
     * @param array<string, mixed> $done The completed refund record.
     *
     * @return boolean
     */
    private static function is_expired_done(array $done): bool
    {
        return (time() - (int) ($done['at'] ?? 0)) > self::TTL;
    }

    /**
     * The option name of a marker.
     *
     * @param string  $action  The action name.
     * @param integer $subject The record id.
     *
     * @return string
     */
    private static function name(string $action, int $subject): string
    {
        return self::PREFIX . md5("$action:$subject");
    }

    /**
     * The option name of a completed refund record.
     *
     * @param integer $subject     The transaction id.
     * @param string  $caller_hash The sha256 hash of the caller supplied idempotency key.
     *
     * @return string
     */
    private static function done_name(int $subject, string $caller_hash): string
    {
        return self::DONE_PREFIX . md5($subject . ':' . $caller_hash);
    }
}
