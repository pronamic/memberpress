<?php

defined('ABSPATH') || exit;

/**
 * Maps what a gateway throws during an action to a typed API error.
 *
 * Gateway text never leaves the runner: the errors carry fixed messages and
 * the gateway's machine code only. Only the gateway action service calls this,
 * and every call it makes to a gateway is a write, so a failure that cannot
 * rule out that the write was applied is `outcome_unknown`.
 */
class MeprGatewayErrorMapper
{
    /**
     * The gateway codes that mean the gateway refused the request.
     */
    private const DECLINED_CODES = [
        'card_declined',
        'insufficient_funds',
        'charge_disputed',
        'authentication_required',
    ];

    /**
     * The gateway codes that mean the payment is already refunded.
     */
    private const ALREADY_REFUNDED_CODES = [
        'charge_already_refunded',
        'TRANSACTION_ALREADY_REFUNDED',
        'CAPTURE_FULLY_REFUNDED',
    ];

    /**
     * Maps a throwable.
     *
     * @param Throwable            $e         The throwable.
     * @param string               $gateway   The gateway label.
     * @param string               $action    The action name.
     * @param array<string, mixed> $reconcile The `reconcile` hint of an `outcome_unknown` error.
     *
     * @return MeprApiException|null The typed error, or null when the throwable is not a gateway failure.
     */
    public static function map(Throwable $e, string $gateway, string $action, array $reconcile): ?MeprApiException
    {
        if ($e instanceof MeprApiException) {
            return $e;
        }

        if ($e instanceof MeprGatewayRequiresActionException) {
            return self::error(
                MeprApiException::CUSTOMER_ACTION_REQUIRED,
                'The customer must complete an action.',
                ['next_action' => 'authenticate'],
                $e
            );
        }

        if ($e instanceof MeprGatewayLockedException) {
            return self::error(MeprApiException::CONFLICT, 'Another request is changing this record.', [
                'reason'    => 'locked',
                'retryable' => true,
            ], $e);
        }

        if ($e instanceof MeprGatewayStateException) {
            return self::error(
                MeprApiException::CONFLICT,
                'The record is already in the requested state.',
                ['reason' => 'already_in_state'],
                $e
            );
        }

        if ($e instanceof MeprHttpException) {
            return $e->is_write
                ? self::unknown($gateway, $action, $reconcile, $e)
                : self::error(
                    MeprApiException::GATEWAY_UNAVAILABLE,
                    'The gateway could not be reached.',
                    ['retryable' => true],
                    $e
                );
        }

        if ($e instanceof MeprRemoteException) {
            return self::from_remote($e, $gateway, $action, $reconcile);
        }

        if ($e instanceof MeprGatewayException) {
            return self::error(
                MeprApiException::GATEWAY_ERROR,
                'The gateway could not complete the action.',
                ['retryable' => false],
                $e
            );
        }

        return null;
    }

    /**
     * Builds the `outcome_unknown` error.
     *
     * @param string               $gateway   The gateway label.
     * @param string               $action    The action name.
     * @param array<string, mixed> $reconcile The `reconcile` hint.
     * @param Throwable|null       $previous  The cause.
     *
     * @return MeprApiException
     */
    public static function unknown(
        string $gateway,
        string $action,
        array $reconcile,
        ?Throwable $previous = null
    ): MeprApiException {
        return self::error(
            MeprApiException::OUTCOME_UNKNOWN,
            'The gateway may have applied the action. Read the record before retrying.',
            [
                'gateway'   => $gateway,
                'action'    => $action,
                'reconcile' => $reconcile,
                'committed' => null,
            ],
            $previous
        );
    }

    /**
     * Maps a failure the remote API answered.
     *
     * @param MeprRemoteException  $e         The exception.
     * @param string               $gateway   The gateway label.
     * @param string               $action    The action name.
     * @param array<string, mixed> $reconcile The `reconcile` hint.
     *
     * @return MeprApiException
     */
    private static function from_remote(
        MeprRemoteException $e,
        string $gateway,
        string $action,
        array $reconcile
    ): MeprApiException {
        $status = $e->get_http_status();
        $code   = $e->get_error_code();

        // Stripe answers a key reused with other parameters with 400 and no code, only the error type.
        if ($status >= 500 || 409 === $status || 0 === $status || 'idempotency_error' === $code) {
            return self::unknown($gateway, $action, $reconcile, $e);
        }

        if (429 === $status) {
            return self::error(
                MeprApiException::GATEWAY_ERROR,
                'The gateway is rate limiting requests.',
                ['retryable' => true],
                $e
            );
        }

        if (in_array($code, self::DECLINED_CODES, true)) {
            return self::error(
                MeprApiException::DECLINED,
                'The gateway refused the request.',
                ['gateway_code' => $code],
                $e
            );
        }

        if (in_array($code, self::ALREADY_REFUNDED_CODES, true)) {
            return self::error(
                MeprApiException::CONFLICT,
                'The record is already in the requested state.',
                ['reason' => 'already_in_state'],
                $e
            );
        }

        return self::error(
            MeprApiException::GATEWAY_ERROR,
            'The gateway could not complete the action.',
            ['retryable' => false],
            $e
        );
    }

    /**
     * Builds a typed error.
     *
     * @param string               $type     The error type.
     * @param string               $message  The fixed message.
     * @param array<string, mixed> $details  The details.
     * @param Throwable|null       $previous The cause.
     *
     * @return MeprApiException
     */
    private static function error(string $type, string $message, array $details, ?Throwable $previous): MeprApiException
    {
        return new MeprApiException($type, $message, $details, $previous);
    }
}
