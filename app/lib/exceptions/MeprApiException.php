<?php

defined('ABSPATH') || exit;

/**
 * A typed failure thrown by an API operation callback or by the runner.
 *
 * The type comes from a closed list owned by core. The runner turns the
 * exception into the `error` entry of its result and never lets it escape.
 */
class MeprApiException extends Exception
{
    public const UNKNOWN_OPERATION        = 'unknown_operation';
    public const SURFACE_NOT_ALLOWED      = 'surface_not_allowed';
    public const PERMISSION_DENIED        = 'permission_denied';
    public const INVALID_INPUT            = 'invalid_input';
    public const NOT_FOUND                = 'not_found';
    public const CONFLICT                 = 'conflict';
    public const UNSUPPORTED              = 'unsupported';
    public const CUSTOMER_ACTION_REQUIRED = 'customer_action_required';
    public const DECLINED                 = 'declined';
    public const OUTCOME_UNKNOWN          = 'outcome_unknown';
    public const GATEWAY_UNAVAILABLE      = 'gateway_unavailable';
    public const GATEWAY_ERROR            = 'gateway_error';
    public const INTERNAL_ERROR           = 'internal_error';

    /**
     * The closed list of error types.
     */
    public const TYPES = [
        self::UNKNOWN_OPERATION,
        self::SURFACE_NOT_ALLOWED,
        self::PERMISSION_DENIED,
        self::INVALID_INPUT,
        self::NOT_FOUND,
        self::CONFLICT,
        self::UNSUPPORTED,
        self::CUSTOMER_ACTION_REQUIRED,
        self::DECLINED,
        self::OUTCOME_UNKNOWN,
        self::GATEWAY_UNAVAILABLE,
        self::GATEWAY_ERROR,
        self::INTERNAL_ERROR,
    ];

    /**
     * The closed `details.reason` lists, keyed by error type.
     */
    public const REASONS = [
        self::CONFLICT          => [
            'locked',
            'already_in_state',
            'invalid_state',
            'duplicate',
            'open_subscription',
            'active_subscription',
            'gateway_managed',
            'reconcile_required',
        ],
        self::UNSUPPORTED       => ['capability', 'partial_refund'],
        self::PERMISSION_DENIED => ['no_acting_user', 'capability', 'user_source', 'target'],
    ];

    /**
     * The closed `details.next_action` list of `customer_action_required`.
     */
    public const NEXT_ACTIONS = [
        'authenticate',
        'retry_payment',
        'update_payment_method',
        'contact_customer',
    ];

    /**
     * The `details` keys each error type may carry. Any other key is dropped.
     */
    public const DETAIL_KEYS = [
        self::UNKNOWN_OPERATION        => [],
        self::SURFACE_NOT_ALLOWED      => [],
        self::PERMISSION_DENIED        => ['reason', 'committed', 'subject'],
        self::INVALID_INPUT            => ['fields', 'committed', 'subject'],
        self::NOT_FOUND                => ['resource', 'id', 'committed', 'refund_done', 'amount_refunded'],
        self::CONFLICT                 => [
            'reason',
            'retryable',
            'reconcile',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::UNSUPPORTED              => [
            'reason',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::CUSTOMER_ACTION_REQUIRED => [
            'next_action',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::DECLINED                 => [
            'gateway_code',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::OUTCOME_UNKNOWN          => [
            'gateway',
            'action',
            'reconcile',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::GATEWAY_UNAVAILABLE      => [
            'retryable',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::GATEWAY_ERROR            => [
            'retryable',
            'committed',
            'subject',
            'partial',
            'refund_done',
            'amount_refunded',
        ],
        self::INTERNAL_ERROR           => ['committed', 'subject', 'partial', 'refund_done', 'amount_refunded'],
    ];

    /**
     * The error type.
     *
     * @var string
     */
    private string $type;

    /**
     * The error details.
     *
     * @var array<string, mixed>
     */
    private array $details;

    /**
     * Constructor.
     *
     * @param string               $type     One of self::TYPES. The runner reports an unknown type as `internal_error`.
     * @param string               $message  The message returned to the caller.
     * @param array<string, mixed> $details  The details for this type.
     * @param Throwable|null       $previous The cause, if any.
     */
    public function __construct(string $type, string $message = '', array $details = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);

        $this->type    = $type;
        $this->details = $details;
    }

    /**
     * Gets the error type exactly as thrown.
     *
     * @return string
     */
    public function get_type(): string
    {
        return $this->type;
    }

    /**
     * Gets the details exactly as thrown.
     *
     * @return array<string, mixed>
     */
    public function get_details(): array
    {
        return $this->details;
    }

    /**
     * Checks whether a type belongs to the closed list.
     *
     * @param string $type The type.
     *
     * @return boolean
     */
    public static function is_valid_type(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }
}
