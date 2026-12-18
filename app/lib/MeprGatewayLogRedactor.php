<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols -- direct access guard.

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Strips what a gateway log must not hold.
 *
 * Class N and Class P values and every string a gateway or customer wrote are replaced with a marker,
 * so a log line keeps its shape, its status codes and its numbers. A JSON body logged as a string is
 * decoded and redacted the same way.
 */
class MeprGatewayLogRedactor
{
    /**
     * The keys whose short machine values are kept, such as a status or an event type.
     */
    private const CODE_KEYS = [
        'status',
        'state',
        'payment_status',
        'event_type',
        'error_code',
    ];

    /**
     * The fixed messages the gateways log, which are kept as they are.
     */
    private const KNOWN_MESSAGES = [
        'Sending to pp plan',
        'IPN received',
        'Webhook received',
        'Processing recurring payment',
        'Payment confirmed',
    ];

    /**
     * The patterns of the credentials a log line or a debug email must not hold, each with its replacement.
     */
    private const SECRET_PATTERNS = [
        // An Authorization header or field holding a token-shaped value, whatever its scheme.
        // phpcs:ignore Generic.Files.LineLength.TooLong -- Regex literal.
        '/(authorization["\']?\]?\s*(?:=>|:|=)\s*["\']?)(?:(?:basic|bearer)\s+)?[A-Za-z0-9+\/=._~-]{16,}/i' => '$1[redacted]',
        // A Basic or Bearer credential on its own, such as the base64 of a client id and secret.
        '/\b(basic|bearer)\s+[A-Za-z0-9+\/=._~-]{16,}/i' => '$1 [redacted]',
        // An HMAC signature in a header value or a labelled field.
        '/\b(sha256|sha512|v0|v1)=[A-Fa-f0-9]{32,}/i'    => '$1=[redacted]',
        // A Stripe secret or restricted key, or a webhook signing secret.
        '/\b(?:(?:sk|rk)_(?:live|test)_|whsec_)[A-Za-z0-9]{8,}/' => '[redacted]',
        // A labelled token, secret or key value, in a JSON body, a print_r dump or a query string.
        // phpcs:ignore Generic.Files.LineLength.TooLong -- Regex literal.
        '/((?:\w*secret_key|\w*client_secret|access_token|refresh_token|api_key)["\']?\]?\s*(?:=>|:|=)\s*["\']?)[^\s"\',}&]+/i' => '$1[redacted]',
    ];

    /**
     * Replaces the credentials a log line or a debug email must not hold.
     *
     * @param string $text The text to log or send.
     *
     * @return string The text with its Authorization values, HMAC signatures, keys, secrets and tokens replaced.
     */
    public static function scrub(string $text): string
    {
        return (string) preg_replace(array_keys(self::SECRET_PATTERNS), array_values(self::SECRET_PATTERNS), $text);
    }

    /**
     * Redacts a value for a gateway log.
     *
     * @param mixed  $data The value to log.
     * @param string $key  The enclosing field name.
     *
     * @return mixed The value with its sensitive parts replaced.
     */
    public static function redact($data, string $key = '')
    {
        if ($data instanceof WP_Error) {
            return ['error_code' => $data->get_error_code()];
        }

        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        if (is_string($data)) {
            return self::redact_string($data, $key);
        }

        if (!is_array($data)) {
            return $data;
        }

        $out = [];

        foreach ($data as $name => $value) {
            $withheld   = is_string($name)
                && (MeprApiSchema::is_class_n_name($name) || MeprApiSchema::is_class_p_name($name));
            $out[$name] = $withheld ? MeprApiSchema::REDACTED : self::redact($value, (string) $name);
        }

        return $out;
    }

    /**
     * Redacts a string: a JSON body is decoded and redacted, a code or a known message is kept.
     *
     * @param string $data The string.
     * @param string $key  The enclosing field name.
     *
     * @return mixed The redacted string, or the redacted structure of a JSON body.
     */
    private static function redact_string(string $data, string $key)
    {
        $decoded = json_decode($data, true);

        if (is_array($decoded)) {
            return self::redact($decoded);
        }

        if (in_array(strtolower($key), self::CODE_KEYS, true) && preg_match('/^[A-Za-z][A-Za-z_.-]{0,63}$/D', $data)) {
            return $data;
        }

        return in_array($data, self::KNOWN_MESSAGES, true) ? $data : MeprApiSchema::REDACTED;
    }
}
