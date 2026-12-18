<?php

defined('ABSPATH') || exit;

/**
 * The single service every surface uses for gateway writes.
 *
 * Cancel, suspend, resume and refund share one flow: load the record, check
 * the gateway capability, take the lock of the record, read the idempotency
 * marker, check the lifecycle preconditions, store a marker, call the
 * gateway with a request that holds only what the service intends, then
 * decide the outcome from the reloaded record. A failure that cannot rule
 * out that the gateway applied the write is `outcome_unknown` and keeps the
 * marker, so a retry reconciles instead of writing blindly.
 *
 * Mapped gateway failures use MeprApiException with fixed messages. Unexpected
 * throwables propagate to the runner. Gateway text and marker values never
 * appear in a result or a mapped error.
 *
 * Gateways read the key in flight and the stored request arguments through
 * idempotency_key() and stored_args(), and recognise the service as the caller
 * through is_active().
 */
class MeprGatewayActionService
{
    public const REFUND_LOCK_TTL       = 60;
    public const SUBSCRIPTION_LOCK_TTL = 300;
    public const WEBHOOK_LOCK_WAIT     = 10;

    private const TIME_LIMIT = 300;

    private const CAPABILITIES = [
        'cancel'  => 'cancel-subscriptions',
        'suspend' => 'suspend-subscriptions',
        'resume'  => 'resume-subscriptions',
        'refund'  => 'process-refunds',
    ];

    /*
     * The status a subscription has once the action succeeded.
     */
    private const TARGET_STATUS = [
        'cancel'  => 'cancelled',
        'suspend' => 'suspended',
        'resume'  => 'active',
    ];

    /*
     * The trial fields a resume may change on the model.
     */
    private const TRIAL_FIELDS = [
        'trial',
        'trial_days',
        'trial_amount',
        'trial_tax_amount',
        'trial_total',
        'trial_tax_reversal_amount',
    ];

    /*
     * The trial fields the gateway does not put back after its own resume request.
     */
    private const TRIAL_FIELDS_NOT_RESTORED = ['trial_tax_amount', 'trial_total', 'trial_tax_reversal_amount'];

    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    private const MARKER_NOT_SAVED = 'The action could not be recorded, so it was not sent.';

    private const CLEAR_MARKER_REFUSED = 'This gateway replays a stored key, so the marker can be cleared only after '
        . 'the refund is recorded.';

    /**
     * The action in progress, or null when the service is not the caller.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $context = null;

    /**
     * Whether the service is calling a gateway right now.
     *
     * @return boolean
     */
    public static function is_active(): bool
    {
        return null !== self::$context;
    }

    /**
     * Records that a gateway write request was sent and answered successfully.
     *
     * Any failure after this point is reported as an unknown outcome. Does nothing when the
     * service is not the caller.
     *
     * @return void
     */
    public static function note_write_sent(): void
    {
        if (null !== self::$context) {
            self::$context['write_sent'] = true;
        }
    }

    /**
     * Records a failed read before the gateway's primary write.
     *
     * A replay must retain its earlier unresolved attempt when this read fails.
     * Does nothing when the service is not the caller.
     *
     * @return void
     */
    public static function note_read_failure(): void
    {
        if (null !== self::$context) {
            self::$context['read_failed'] = true;
        }
    }

    /**
     * The idempotency key in flight, for a gateway that sends one.
     *
     * @return string|null
     */
    public static function idempotency_key(): ?string
    {
        return self::$context['marker']['key'] ?? null;
    }

    /**
     * The arguments stored in the marker: the trial snapshot of a resume, and the `request` a gateway
     * stored for a resume once it was built.
     *
     * @return array<string, mixed>
     */
    public static function stored_args(): array
    {
        return self::$context['marker']['args'] ?? [];
    }

    /**
     * Stores the request a gateway is about to send in the marker, so a retry sends the same one.
     *
     * Does nothing when the service is not the caller.
     *
     * @param array<string, mixed> $request The request arguments.
     *
     * @return void
     *
     * @throws MeprApiException When the marker could not be stored, so the request is not sent.
     */
    public static function store_request(array $request): void
    {
        if (null === self::$context) {
            return;
        }

        self::$context['marker']['args']['request'] = $request;

        $saved = MeprGatewayActionMarker::save(
            self::$context['action'],
            self::$context['subject'],
            self::$context['marker']
        );

        if (!$saved) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message from a typed error.
            throw new MeprApiException(MeprApiException::INTERNAL_ERROR, self::MARKER_NOT_SAVED);
        }
    }

    /**
     * Cancels a subscription at its gateway.
     *
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $args            The `notify` flag (default true).
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws MeprApiException With a typed error.
     */
    public static function cancel_subscription(int $subscription_id, array $args = []): array
    {
        return self::subscription_action('cancel', $subscription_id, $args);
    }

    /**
     * Suspends a subscription at its gateway.
     *
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $args            The `notify` flag, which only a cancel accepts as false.
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws MeprApiException With a typed error.
     */
    public static function suspend_subscription(int $subscription_id, array $args = []): array
    {
        return self::subscription_action('suspend', $subscription_id, $args);
    }

    /**
     * Resumes a subscription at its gateway.
     *
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $args            The `notify` flag, which only a cancel accepts as false.
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws MeprApiException With a typed error.
     */
    public static function resume_subscription(int $subscription_id, array $args = []): array
    {
        return self::subscription_action('resume', $subscription_id, $args);
    }

    /**
     * Refunds a transaction at its gateway.
     *
     * The arguments are `amount` (a string, omitted for the full amount), `reason`,
     * `notify` (only true is accepted), `cancel_subscription` (full refunds only),
     * `idempotency_key` and `clear_marker` (it needs a `reason`, and a gateway that
     * replays a stored key accepts it only once the refund is recorded).
     *
     * @param integer              $transaction_id The transaction id.
     * @param array<string, mixed> $args           The refund arguments.
     *
     * @return array<string, mixed> The transaction id, status, refunded amount and refund type, plus `order_status` for a cart order.
     *
     * @throws MeprApiException With a typed error. A failed cancel after the refund carries `refund_done` and `committed`.
     */
    public static function refund_transaction(int $transaction_id, array $args = []): array
    {
        $txn = self::load_transaction($transaction_id);
        $pm  = self::refund_gateway($txn);
        $in  = self::refund_input($args, $pm, $txn);

        $cancel_sub = self::cancel_target($txn, $in);
        $linked     = self::cancel_link($txn, $txn->subscription());

        $result = self::with_locks(self::refund_locks($txn), fn() => self::refund_locked($transaction_id, $in));

        $replayed  = !empty($result['replayed']);
        $follow_up = !empty($result['follow_up_failed']);

        unset($result['replayed'], $result['follow_up_failed']);

        if ($in['cancel_subscription']) {
            $follow_up = self::cancel_after_refund($transaction_id, $linked, $result, $replayed) || $follow_up;
        }

        if ($follow_up) {
            self::fail(
                MeprApiException::INTERNAL_ERROR,
                $cancel_sub
                    ? 'The refund completed and the cancellation ran, but a follow-up step failed.'
                    : 'The refund completed, but a follow-up step failed.',
                [
                    'refund_done'     => true,
                    'committed'       => true,
                    'amount_refunded' => $result['amount_refunded'],
                    'subject'         => $transaction_id,
                ]
            );
        }

        return $result;
    }

    /**
     * Previews a refund without writing, firing events or calling the gateway.
     *
     * The capability, argument and balance rules are the ones a new refund meets. Stored results are not read,
     * so a retry of an earlier key is previewed as a new refund. A live refund marker is read without deleting it
     * and blocks the preview the way it blocks the refund; a stale marker counts as absent, and so does any marker
     * when `clear_marker` is set. No lock is taken.
     *
     * @param integer              $transaction_id The transaction id.
     * @param array<string, mixed> $args           The refund arguments, as for refund_transaction().
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With the typed error the refund would answer.
     */
    public static function preview_refund(int $transaction_id, array $args = []): array
    {
        $txn    = self::load_transaction($transaction_id);
        $pm     = self::refund_gateway($txn);
        $in     = self::refund_input($args, $pm, $txn);
        $plan   = self::refund_plan($txn, $in['amount']);
        $cart   = $plan['cart'];
        $amount = $plan['amount'];
        $marker = MeprGatewayActionMarker::get('refund', $transaction_id, false);

        if ($in['clear_marker']) {
            self::check_landed_key($txn, $cart, $in, $marker);

            $marker = null;
        }

        // A marker that blocks the write even when stale is checked by the preview too.
        $replay = null !== $marker
            && MeprGatewayActionMarker::is_unresolved($marker)
            && (!$marker['stale'] || self::refund_marker_blocks($marker, $txn))
            && self::refund_marker_decision(
                $marker,
                $txn,
                $pm,
                $amount,
                $cart,
                $plan['reconcile'],
                $in['caller_key_hash']
            );

        /*
         * A retry that resumes its marker skips the state and balance checks, as the refund does.
         */
        if ($replay) {
            self::check_cancel_needs_full_refund((float) $amount < (float) $plan['refundable'], $in);
        } else {
            self::check_refund_state($txn, $pm, $cart, $in, $amount);
        }

        // The cancel that follows the refund needs its own gateway capability.
        $sub    = self::cancel_target($txn, $in);
        $cancel = $sub && !self::is_cancelled($sub);

        $partial  = (float) $amount < (float) $plan['refundable'];
        $calls    = !$cart || MeprCartPaymentService::refund_calls_gateway(new MeprOrder($txn->order_id), $txn);
        $refunded = $cart ? $txn->get_amount_refunded() + (float) $amount : $txn->total;
        $result   = [
            'transaction_id'  => (int) $txn->id,
            'status'          => $partial ? (string) $txn->status : MeprTransaction::$refunded_str,
            'amount_refunded' => self::money((string) $refunded, $txn),
            'refund_type'     => $partial ? 'partial' : 'full',
        ];
        $changes  = [];

        if ($result['status'] !== (string) $txn->status) {
            $changes[] = [
                'field' => 'status',
                'old'   => (string) $txn->status,
                'new'   => $result['status'],
            ];
        }

        if ($cart) {
            $changes[] = [
                'field' => 'amount_refunded',
                'old'   => self::money((string) $txn->get_amount_refunded(), $txn),
                'new'   => $result['amount_refunded'],
            ];
        }

        $changes = array_merge(
            $changes,
            MeprTransactionsService::confirmation_expiry_changes((int) $txn->subscription_id, $result['status'])
        );

        if ($cancel) {
            $changes[] = [
                'field' => 'subscriptions.' . (int) $sub->id . '.status',
                'old'   => (string) $sub->status,
                'new'   => self::TARGET_STATUS['cancel'],
            ];
        }

        return $result + [
            'dry_run'            => true,
            'would_change'       => $changes,
            'checks'             => [
                [
                    'name'   => 'gateway_can_refund',
                    'passed' => true,
                ],
                [
                    'name'   => 'amount_within_balance',
                    'passed' => true,
                ],
            ],
            'would_call_gateway' => $calls || $cancel,
            'gateway'            => MeprTransactionsService::gateway_label($txn),
            'checks_not_run'     => ['gateway_side_refund_state', 'stored_result_replay'],
        ];
    }

    /**
     * Previews a subscription action without writing, firing events or calling the gateway.
     *
     * The capability, argument and lifecycle rules are the ones the action applies. A live marker is read
     * without deleting it: a resume that would replay it skips the lifecycle check, as the resume does. A stale
     * marker counts as absent. No lock is taken.
     *
     * @param string               $action          The action: cancel, suspend or resume.
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $args            The arguments, as for the action.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With the typed error the action would answer.
     */
    public static function preview_subscription_action(string $action, int $subscription_id, array $args = []): array
    {
        $sub = self::load_subscription($subscription_id);
        $pm  = self::gateway($sub->payment_method(), $action);

        self::check_notify($action, $args);

        $marker = MeprGatewayActionMarker::get($action, $subscription_id, false);
        $live   = null !== $marker && MeprGatewayActionMarker::is_unresolved($marker) && !$marker['stale'];

        if ($live && 'resume' === $action) {
            self::check_resume_baseline($sub, $marker);
        } else {
            self::check_subscription_state($action, $sub);
        }

        $target = self::TARGET_STATUS[$action];

        return [
            'subscription_id'    => (int) $sub->id,
            'status'             => $target,
            'dry_run'            => true,
            'would_change'       => [
                [
                    'field' => 'status',
                    'old'   => (string) $sub->status,
                    'new'   => $target,
                ],
            ],
            'checks'             => [
                [
                    'name'   => 'gateway_can_' . $action,
                    'passed' => true,
                ],
                [
                    'name'   => 'valid_lifecycle_state',
                    'passed' => true,
                ],
            ],
            'would_call_gateway' => true,
            'gateway'            => !empty($pm->name) ? (string) $pm->name : __('Unknown', 'memberpress'),
            'checks_not_run'     => ['gateway_side_subscription_state'],
        ];
    }

    /**
     * Loads a subscription.
     *
     * @param integer $subscription_id The subscription id.
     *
     * @return MeprSubscription
     *
     * @throws MeprApiException With `not_found` when there is no such subscription.
     */
    private static function load_subscription(int $subscription_id): MeprSubscription
    {
        $sub = new MeprSubscription($subscription_id);

        if (empty($sub->id)) {
            self::fail(MeprApiException::NOT_FOUND, 'Subscription not found.', [
                'resource' => 'subscription',
                'id'       => $subscription_id,
            ]);
        }

        return $sub;
    }

    /**
     * Checks the `notify` argument of a subscription action.
     *
     * @param string               $action The action.
     * @param array<string, mixed> $args   The arguments.
     *
     * @return boolean Whether the gateway may send notices.
     *
     * @throws MeprApiException With `invalid_input` when notices are suppressed for an action that sends them.
     */
    private static function check_notify(string $action, array $args): bool
    {
        $notify = !array_key_exists('notify', $args) || (bool) $args['notify'];

        if (!$notify && 'cancel' !== $action) {
            self::fail(
                MeprApiException::INVALID_INPUT,
                'Invalid input.',
                ['fields' => ['/notify' => 'Notices cannot be suppressed for this action.']]
            );
        }

        return $notify;
    }

    /**
     * Runs a subscription action.
     *
     * @param string               $action          The action: cancel, suspend or resume.
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $args            The arguments.
     * @param callable|null        $check           A check run once the subscription lock is held.
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws MeprApiException With a typed error.
     */
    private static function subscription_action(
        string $action,
        int $subscription_id,
        array $args,
        ?callable $check = null
    ): array {
        $sub = self::load_subscription($subscription_id);

        self::gateway($sub->payment_method(), $action);

        $notify = self::check_notify($action, $args);

        return self::with_locks(
            self::subscription_locks($subscription_id),
            function () use ($action, $subscription_id, $notify, $check): array {
                if (null !== $check) {
                    $check();
                }

                return self::subscription_locked($action, $subscription_id, $notify);
            }
        );
    }

    /**
     * Runs a subscription action while the subscription lock is held.
     *
     * @param string  $action          The action.
     * @param integer $subscription_id The subscription id.
     * @param boolean $notify          Whether the gateway may send notices.
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws Throwable The typed error, or a failure that is not a gateway failure when the change was not recorded.
     */
    private static function subscription_locked(string $action, int $subscription_id, bool $notify): array
    {
        $sub       = new MeprSubscription($subscription_id);
        $pm        = $sub->payment_method();
        $target    = self::TARGET_STATUS[$action];
        $reconcile = self::reconcile('memberpress/subscriptions-get', $subscription_id, 'status');
        $marker    = MeprGatewayActionMarker::get($action, $subscription_id);
        $replay    = false;

        if (null !== $marker && MeprGatewayActionMarker::is_unresolved($marker)) {
            if ($sub->status === $target) {
                MeprGatewayActionMarker::clear($action, $subscription_id);

                return self::subscription_result($sub);
            }

            // A retry must not read or change a remote subscription other than the one the attempt was sent to.
            if (($marker['reference'] ?? '') !== self::subscription_reference($sub)) {
                self::fail(MeprApiException::CONFLICT, 'Read the subscription before retrying.', [
                    'reason'    => 'reconcile_required',
                    'reconcile' => $reconcile,
                ]);
            }

            if ('resume' === $action && !$marker['stale']) {
                self::check_resume_baseline($sub, $marker);
                $replay = true;
            } else {
                $remote = self::remote_state($action, $sub, $pm, $marker);

                // A stale resume is only retried when the gateway read rules out the earlier attempt.
                if ('resume' === $action && null === $remote) {
                    $remote = false;
                }

                if (false === $remote) {
                    self::fail(MeprApiException::CONFLICT, 'Read the subscription before retrying.', [
                        'reason'    => 'reconcile_required',
                        'reconcile' => $reconcile,
                    ]);
                }

                $sub = new MeprSubscription($subscription_id);

                if ($sub->status === $target) {
                    MeprGatewayActionMarker::clear($action, $subscription_id);

                    return self::subscription_result($sub);
                }

                /*
                 * A subscription cancelled while the suspend was unresolved can never become
                 * suspended, so the retry ends here instead of failing the state check.
                 */
                if ('suspend' === $action && $sub->status === MeprSubscription::$cancelled_str) {
                    MeprGatewayActionMarker::clear($action, $subscription_id);

                    self::fail(
                        MeprApiException::CONFLICT,
                        'The subscription is already cancelled.',
                        ['reason' => 'already_in_state']
                    );
                }

                self::check_subscription_state($action, $sub);

                if ($remote === $target) {
                    try {
                        self::record_subscription_state($action, $sub, $notify);
                    } finally {
                        $sub = new MeprSubscription($subscription_id);

                        if ($sub->status === $target) {
                            MeprGatewayActionMarker::clear($action, $subscription_id);
                        }
                    }

                    if ($sub->status !== $target) {
                        self::fail_unknown($pm, $action, $reconcile);
                    }

                    return self::subscription_result($sub);
                }

                MeprGatewayActionMarker::clear($action, $subscription_id);

                $marker = null;
            }
        }

        if (!$replay) {
            self::check_subscription_state($action, $sub);

            /*
             * A success clears the marker, so the attempt number starts over for
             * the next action. The random part keeps that action from reusing
             * the key of an earlier one, and a replay resends the stored key.
             */
            $attempt = (int) ($marker['attempt'] ?? 1);
            $marker  = MeprGatewayActionMarker::create(
                $attempt,
                MeprGatewayActionMarker::key([$action, $subscription_id, $attempt, wp_generate_uuid4()]),
                '',
                (string) $sub->status,
                'resume' === $action ? self::trial_snapshot($sub) : []
            );

            $marker['reference'] = self::subscription_reference($sub);
        }

        if (!MeprGatewayActionMarker::save($action, $subscription_id, $marker)) {
            self::fail(MeprApiException::INTERNAL_ERROR, self::MARKER_NOT_SAVED);
        }

        /*
         * A replay restores the trial fields stored before the first send, since
         * the current ones may hold what an interrupted gateway call wrote.
         */
        $trial   = $replay && !empty($marker['args']) ? (array) $marker['args'] : self::trial_snapshot($sub);
        $request = ['sub_id' => $subscription_id] + ($notify ? [] : ['silent' => true]);

        $unknown = null;

        try {
            self::send(
                $pm,
                $action,
                $subscription_id,
                $marker,
                $request,
                $reconcile,
                fn() => self::call_subscription($pm, $action, $subscription_id),
                fn(Throwable $e) => self::roll_back_resume($action, $subscription_id, $trial, $e),
                $replay
            );
        } catch (Throwable $e) {
            if ($e instanceof MeprApiException && MeprApiException::OUTCOME_UNKNOWN !== $e->get_type()) {
                throw $e;
            }

            $unknown = $e;
        }

        $sub = new MeprSubscription($subscription_id);

        /*
         * An action that was not recorded stays unknown and keeps its marker. One that was recorded
         * before a later step failed is done, so the marker cannot resend its key once the status moves on.
         */
        if ($sub->status !== $target) {
            if (null !== $unknown) {
                throw $unknown;
            }

            self::fail_unknown($pm, $action, $reconcile);
        }

        if (null !== $unknown) {
            MeprGatewayActionMarker::clear($action, $subscription_id);

            self::fail_follow_up($subscription_id);
        }

        MeprGatewayActionMarker::clear($action, $subscription_id);

        if ('resume' === $action) {
            self::after_gateway_write($subscription_id, function () use ($subscription_id, $trial) {
                if (!self::restore_trial($subscription_id, $trial, self::TRIAL_FIELDS_NOT_RESTORED)) {
                    self::fail_follow_up($subscription_id);
                }
            });

            $sub = new MeprSubscription($subscription_id);
        }

        return self::subscription_result($sub);
    }

    /**
     * Records a confirmed remote cancel or suspension without another gateway write.
     *
     * @param string           $action The reconciled action.
     * @param MeprSubscription $sub    The subscription.
     * @param boolean          $notify Whether cancellation notices are enabled.
     *
     * @return void
     */
    private static function record_subscription_state(string $action, MeprSubscription $sub, bool $notify): void
    {
        self::after_gateway_write((int) $sub->id, static function () use ($action, $sub, $notify): void {
            $sub->status = self::TARGET_STATUS[$action];
            $sub->store();

            if ('suspend' === $action) {
                MeprUtils::send_suspended_sub_notices($sub);
            } elseif ($notify) {
                MeprUtils::send_cancelled_sub_notices($sub);
            }
        });
    }

    /**
     * Runs a local step that follows a successful gateway write and reports a throw as a committed failure.
     *
     * @param integer  $subscription_id The subscription id.
     * @param callable $step            The step to run.
     *
     * @return void
     *
     * @throws MeprApiException With `internal_error` and `committed` when the step throws.
     */
    private static function after_gateway_write(int $subscription_id, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            self::fail_follow_up($subscription_id);
        }
    }

    /**
     * Throws the committed failure of a local step that followed a successful gateway write.
     *
     * @param integer $subscription_id The subscription id.
     *
     * @return void
     *
     * @throws MeprApiException Always, with `internal_error` and `committed`.
     */
    private static function fail_follow_up(int $subscription_id): void
    {
        self::fail(MeprApiException::INTERNAL_ERROR, 'The gateway change was made, but a follow-up step failed.', [
            'committed' => true,
            'subject'   => $subscription_id,
        ]);
    }

    /**
     * Refuses a fresh resume replay after its local status baseline changed, unless already active.
     *
     * @param MeprSubscription     $sub    The subscription.
     * @param array<string, mixed> $marker The unresolved resume marker.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when the changed status requires reconciliation.
     */
    private static function check_resume_baseline(MeprSubscription $sub, array $marker): void
    {
        if ($sub->status !== self::TARGET_STATUS['resume'] && $sub->status !== $marker['baseline']) {
            self::fail(MeprApiException::CONFLICT, 'Read the subscription before retrying.', [
                'reason'    => 'reconcile_required',
                'reconcile' => self::reconcile('memberpress/subscriptions-get', (int) $sub->id, 'status'),
            ]);
        }
    }

    /**
     * Tells whether a cancel has nothing left to do.
     *
     * Stripe and Square treat a suspended subscription as already cancelled.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return boolean
     */
    private static function is_cancelled(MeprSubscription $sub): bool
    {
        $pm = $sub->payment_method();

        return $sub->status === MeprSubscription::$cancelled_str
            || (
                ($pm instanceof MeprStripeGateway || $pm instanceof MeprSquarePaymentsGateway)
                && $sub->status === MeprSubscription::$suspended_str
            );
    }

    /**
     * Refuses a cancel of a suspended subscription whose gateway requires a resume first.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` and `invalid_state` for a suspended PayPal Vaulting subscription.
     */
    private static function check_cancel_applies(MeprSubscription $sub): void
    {
        if (
            $sub->payment_method() instanceof MeprPayPalVaultingGateway
            && $sub->status === MeprSubscription::$suspended_str
        ) {
            self::fail(
                MeprApiException::CONFLICT,
                'The subscription is not in a state this action applies to.',
                ['reason' => 'invalid_state']
            );
        }
    }

    /**
     * Returns the subscription a refund with `cancel_subscription` cancels, after checking its gateway can cancel.
     *
     * The check runs before the refund so that a cancel the gateway cannot do never follows a refund.
     *
     * @param MeprTransaction      $txn The transaction.
     * @param array<string, mixed> $in  The refund input.
     *
     * @return MeprSubscription|null The subscription, or null when no cancel was asked for or there is none.
     *
     * @throws MeprApiException With `unsupported` when the gateway lacks the cancel capability, or `conflict`
     *                          when the subscription is in a state the gateway cannot cancel.
     */
    private static function cancel_target(MeprTransaction $txn, array $in): ?MeprSubscription
    {
        $sub = $in['cancel_subscription'] ? $txn->subscription() : null;

        if ($sub) {
            self::gateway($sub->payment_method(), 'cancel');
            self::check_cancel_applies($sub);
        }

        return $sub ?: null;
    }

    /**
     * Checks the lifecycle precondition of a subscription action.
     *
     * The check mirrors the gateways' own refusals: Stripe and Square treat a suspended subscription as already
     * cancelled, PayPal Vaulting wants a resume before a cancel, and a suspension during a free trial is
     * refused by every PayPal gateway and, unless the user is an admin, by Stripe, Square and PayPal Vaulting.
     *
     * @param string           $action The action.
     * @param MeprSubscription $sub    The subscription.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when the subscription is not in a state the action applies to.
     */
    private static function check_subscription_state(string $action, MeprSubscription $sub): void
    {
        if ('cancel' === $action) {
            if (self::is_cancelled($sub)) {
                self::fail(
                    MeprApiException::CONFLICT,
                    'The subscription is already cancelled.',
                    ['reason' => 'already_in_state']
                );
            }

            self::check_cancel_applies($sub);

            return;
        }

        $target   = self::TARGET_STATUS[$action];
        $required = 'suspend' === $action ? MeprSubscription::$active_str : MeprSubscription::$suspended_str;

        if ($sub->status === $target) {
            self::fail(
                MeprApiException::CONFLICT,
                'The subscription is already in the requested state.',
                ['reason' => 'already_in_state']
            );
        }

        if ($sub->status !== $required) {
            self::fail(
                MeprApiException::CONFLICT,
                'The subscription is not in a state this action applies to.',
                ['reason' => 'invalid_state']
            );
        }

        if ('suspend' === $action && self::suspend_refused_in_trial($sub)) {
            self::fail(
                MeprApiException::GATEWAY_ERROR,
                'The gateway could not complete the action.',
                ['retryable' => false]
            );
        }
    }

    /**
     * Tells whether the gateway refuses to suspend a subscription that is in a free trial.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return boolean
     */
    private static function suspend_refused_in_trial(MeprSubscription $sub): bool
    {
        if (!$sub->in_free_trial()) {
            return false;
        }

        $pm = $sub->payment_method();

        if ($pm instanceof MeprBasePayPalGateway) {
            return true;
        }

        return ($pm instanceof MeprStripeGateway
                || $pm instanceof MeprSquarePaymentsGateway
                || $pm instanceof MeprPayPalVaultingGateway)
            && !MeprUtils::is_mepr_admin();
    }

    /**
     * Calls the gateway method of a subscription action.
     *
     * @param object  $pm              The gateway.
     * @param string  $action          The action.
     * @param integer $subscription_id The subscription id.
     *
     * @return void
     */
    private static function call_subscription(object $pm, string $action, int $subscription_id): void
    {
        $method = "process_{$action}_subscription";

        $pm->$method($subscription_id);
    }

    /**
     * Restores the trial fields after a resume that failed before it finished.
     *
     * A failure that happened before any mutation leaves the fields alone, and
     * a customer action keeps what the gateway stored.
     *
     * @param string    $action          The action.
     * @param integer   $subscription_id The subscription id.
     * @param array     $trial           The trial fields before the call.
     * @param Throwable $e               The failure.
     *
     * @return void
     */
    private static function roll_back_resume(string $action, int $subscription_id, array $trial, Throwable $e): void
    {
        $before_mutation = $e instanceof MeprGatewayLockedException || $e instanceof MeprGatewayStateException;

        if ('resume' !== $action || $before_mutation) {
            return;
        }

        $fields = self::TRIAL_FIELDS;

        if ($e instanceof MeprGatewayRequiresActionException) {
            $fields = self::TRIAL_FIELDS_NOT_RESTORED;
        }

        self::restore_trial($subscription_id, $trial, $fields);
    }

    /**
     * The trial fields of a subscription.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return array<string, mixed>
     */
    private static function trial_snapshot(MeprSubscription $sub): array
    {
        $trial = [];

        foreach (self::TRIAL_FIELDS as $field) {
            $trial[$field] = $sub->$field;
        }

        return $trial;
    }

    /**
     * Writes trial fields back to a freshly loaded subscription, leaving every other field as stored.
     *
     * @param integer              $subscription_id The subscription id.
     * @param array<string, mixed> $trial           The values to write.
     * @param array<int, string>   $fields          The fields to restore.
     *
     * @return boolean Whether the subscription was stored.
     */
    private static function restore_trial(int $subscription_id, array $trial, array $fields): bool
    {
        $sub = new MeprSubscription($subscription_id);

        foreach ($fields as $field) {
            $sub->$field = $trial[$field];
        }

        return (bool) $sub->store();
    }

    /**
     * The result of a subscription action.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return array<string, mixed>
     */
    private static function subscription_result(MeprSubscription $sub): array
    {
        return [
            'subscription_id' => (int) $sub->id,
            'status'          => (string) $sub->status,
        ];
    }

    /**
     * Validates and normalizes the refund arguments.
     *
     * @param array<string, mixed> $args The arguments.
     * @param object               $pm   The gateway.
     * @param MeprTransaction      $txn  The transaction, for the currency precision of the amount.
     *
     * @return array<string, mixed> The arguments with their defaults.
     *
     * @throws MeprApiException With `invalid_input` when an argument is not accepted.
     */
    private static function refund_input(array $args, object $pm, MeprTransaction $txn): array
    {
        $in     = [
            'amount'              => isset($args['amount']) && '' !== $args['amount'] ? (string) $args['amount'] : null,
            'reason'              => trim((string) ($args['reason'] ?? '')),
            'cancel_subscription' => !empty($args['cancel_subscription']),
            'idempotency_key'     => isset($args['idempotency_key']) ? (string) $args['idempotency_key'] : '',
            'clear_marker'        => !empty($args['clear_marker']),
        ];
        $fields = [];

        if (array_key_exists('notify', $args) && !$args['notify']) {
            $fields['/notify'] = 'Notices cannot be suppressed for a refund.';
        }

        if (null !== $in['amount'] && !preg_match('/^\d+(?:\.\d+)?$/', $in['amount'])) {
            $fields['/amount'] = 'The amount must be a positive number.';
        } elseif (null !== $in['amount']) {
            MeprTransactionsService::money($in['amount'], '/amount', $fields, (string) $txn->currency);
        }

        if ('' !== $in['idempotency_key'] && !preg_match(self::KEY_PATTERN, $in['idempotency_key'])) {
            $fields['/idempotency_key'] = 'The key may hold letters, digits, underscores and dashes, up to 64.';
        }

        if ($in['clear_marker'] && self::replay_safe($pm) && !self::refund_marker_clearable($txn)) {
            $fields['/clear_marker'] = self::CLEAR_MARKER_REFUSED;
        }

        if ($in['clear_marker'] && '' === $in['reason']) {
            $fields['/reason'] = 'A reason is required to clear the marker.';
        }

        if ($fields) {
            self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]);
        }

        $in['caller_key_hash'] = hash('sha256', $in['idempotency_key']);

        return $in;
    }

    /**
     * Refuses to clear a marker with the caller key whose refund already landed.
     *
     * @param MeprTransaction           $txn    The transaction.
     * @param boolean                   $cart   Whether the transaction is a cart order line.
     * @param array<string, mixed>      $in     The refund arguments.
     * @param array<string, mixed>|null $marker The refund marker, if any.
     *
     * @return void
     *
     * @throws MeprApiException With `invalid_input` when a new refund reuses that key.
     */
    private static function check_landed_key(MeprTransaction $txn, bool $cart, array $in, ?array $marker): void
    {
        if (
            '' !== $in['idempotency_key']
            && ($marker['caller_key_hash'] ?? null) === $in['caller_key_hash']
            && self::refund_landed($txn, $cart, $marker)
        ) {
            self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', [
                'fields' => [
                    '/idempotency_key' => 'This key already refunded the transaction, so a new refund needs a new key.',
                ],
            ]);
        }
    }

    /**
     * Whether the refund marker of a transaction may be cleared on a gateway that replays a stored key.
     *
     * A landed refund may be cleared once a cart order total covers it. A stale, unrecorded marker on the
     * same reference may be cleared once a gateway read rules the attempt out; without a gateway, the write reads.
     *
     * @param MeprTransaction $txn The transaction.
     * @param object|null     $pm  The gateway to read, or null to skip the read.
     *
     * @return boolean
     */
    private static function refund_marker_clearable(MeprTransaction $txn, ?object $pm = null): bool
    {
        $marker = MeprGatewayActionMarker::get('refund', (int) $txn->id, false);

        if (null === $marker) {
            return true;
        }

        $cart = (bool) ($txn->order_id && $txn->is_cart_order());

        if (!self::refund_landed($txn, $cart, $marker)) {
            return $marker['stale']
                && empty($marker['recorded'])
                && ($marker['trans_num'] ?? '') === (string) $txn->trans_num
                && (null === $pm || false === self::refund_attempted($txn, $marker, $pm));
        }

        if (!$cart) {
            return true;
        }

        $order = new MeprOrder((int) $txn->order_id);
        $lines = self::lines_refunded($order);

        return null !== $lines
            && isset($marker['order_refunded'], $marker['lines_refunded'])
            && (float) $order->amount_refunded - (float) $marker['order_refunded']
                >= $lines - (float) $marker['lines_refunded'] - 0.005
            && ($txn->status === MeprTransaction::$refunded_str || !$txn->is_fully_refunded_amount());
    }

    /**
     * The sum of the refunds recorded on all the lines of an order.
     *
     * @param MeprOrder $order The order.
     *
     * @return float|null The sum, or null when the lines could not be read.
     */
    private static function lines_refunded(MeprOrder $order): ?float
    {
        global $wpdb;

        $rows = (array) $order->get_transactions();

        // A failed read must not look like an order whose lines have no refunds.
        if ([] === $rows || '' !== $wpdb->last_error) {
            return null;
        }

        $lines = 0.0;

        foreach ($rows as $row) {
            $lines += (float) (new MeprTransaction((int) $row->id))->get_amount_refunded();

            if ('' !== $wpdb->last_error) {
                return null;
            }
        }

        return $lines;
    }

    /**
     * Loads a transaction.
     *
     * @param integer $transaction_id The transaction id.
     *
     * @return MeprTransaction The transaction.
     *
     * @throws MeprApiException With `not_found` when there is no such transaction.
     */
    private static function load_transaction(int $transaction_id): MeprTransaction
    {
        $txn = new MeprTransaction($transaction_id);

        if (empty($txn->id)) {
            self::fail(MeprApiException::NOT_FOUND, 'Transaction not found.', [
                'resource' => 'transaction',
                'id'       => $transaction_id,
            ]);
        }

        return $txn;
    }

    /**
     * Works out which path a refund takes, the amount it refunds and its `reconcile` hint.
     *
     * @param MeprTransaction $txn       The transaction.
     * @param string|null     $requested The requested amount, null for everything refundable.
     *
     * @return array<string, mixed> `cart` (whether the transaction is a cart order line), `refundable` (the
     *                              balance), `amount` and `reconcile`.
     */
    private static function refund_plan(MeprTransaction $txn, ?string $requested): array
    {
        $cart   = (bool) ($txn->order_id && $txn->is_cart_order());
        $total  = self::money((string) ($cart ? $txn->get_refundable_now() : $txn->total), $txn);
        $amount = null === $requested ? $total : self::money($requested, $txn);

        return [
            'cart'       => $cart,
            'refundable' => $total,
            'amount'     => $amount,
            'reconcile'  => self::reconcile(
                'memberpress/transactions-get',
                (int) $txn->id,
                $cart ? 'amount_refunded' : 'status'
            ),
        ];
    }

    /**
     * Runs a refund while the refund locks are held.
     *
     * @param integer              $transaction_id The transaction id.
     * @param array<string, mixed> $in             The refund arguments.
     *
     * @return array<string, mixed> The refund result, with `replayed` set when a stored result was returned and `follow_up_failed` set when a step after the refund was recorded threw.
     *
     * @throws Throwable The typed error, or a failure that is not a gateway failure when the refund was not recorded.
     */
    private static function refund_locked(int $transaction_id, array $in): array
    {
        $txn       = new MeprTransaction($transaction_id);
        $pm        = $txn->payment_method();
        $plan      = self::refund_plan($txn, $in['amount']);
        $cart      = $plan['cart'];
        $amount    = $plan['amount'];
        $reconcile = $plan['reconcile'];
        $done      = null;

        if ('' !== $in['idempotency_key']) {
            $done = MeprGatewayActionMarker::get_done($transaction_id, $in['caller_key_hash']);
        }

        if (null !== $done) {
            if (null !== $in['amount'] && $done['amount'] !== $amount) {
                self::fail(
                    MeprApiException::INVALID_INPUT,
                    'Invalid input.',
                    ['fields' => ['/idempotency_key' => 'This key was used for a different amount.']]
                );
            }

            self::check_cancel_needs_full_refund('partial' === $done['result']['refund_type'], $in);

            // The replayed cancel must not reach a subscription or remote reference other than the one at the refund.
            if (
                $in['cancel_subscription']
                && (string) $done['link'] !== self::cancel_link($txn, $txn->subscription())
            ) {
                self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', [
                    'reason'    => 'reconcile_required',
                    'reconcile' => $reconcile,
                ]);
            }

            return $done['result'] + ['replayed' => true];
        }

        if ($in['clear_marker']) {
            if (self::replay_safe($pm) && !self::refund_marker_clearable($txn, $pm)) {
                self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', [
                    'fields' => ['/clear_marker' => self::CLEAR_MARKER_REFUSED],
                ]);
            }

            $current = MeprGatewayActionMarker::get('refund', $transaction_id, false);

            self::check_landed_key($txn, $cart, $in, $current);

            $landed = (string) ($current['caller_key_hash'] ?? '');

            /*
             * The cleared marker held the only trace of a key whose refund landed, so its result is stored
             * first and a later retry of that key replays it instead of refunding again.
             */
            if (
                '' !== $landed
                && hash('sha256', '') !== $landed
                && self::refund_landed($txn, $cart, $current)
                && !MeprGatewayActionMarker::save_done(
                    $transaction_id,
                    $landed,
                    (string) $current['amount'],
                    self::refund_result($txn, $cart),
                    (string) ($current['link'] ?? '')
                )
            ) {
                self::fail(MeprApiException::INTERNAL_ERROR, self::MARKER_NOT_SAVED);
            }

            MeprGatewayActionMarker::clear('refund', $transaction_id);
        }

        $marker = MeprGatewayActionMarker::get('refund', $transaction_id);
        $replay = false;

        if (null !== $marker && MeprGatewayActionMarker::is_unresolved($marker)) {
            $replay = self::refund_marker_decision(
                $marker,
                $txn,
                $pm,
                $amount,
                $cart,
                $reconcile,
                $in['caller_key_hash']
            );

            if (!$replay) {
                MeprGatewayActionMarker::clear('refund', $transaction_id);

                $marker = null;
            }
        }

        $order_before = $cart ? (float) (new MeprOrder((int) $txn->order_id))->amount_refunded : 0.0;

        if (!$replay) {
            self::check_refund_state($txn, $pm, $cart, $in, $amount);

            $attempt  = (int) ($marker['attempt'] ?? 1);
            $baseline = self::refund_baseline($txn, $cart);
            $marker   = MeprGatewayActionMarker::create(
                $attempt,
                MeprGatewayActionMarker::key([
                    $transaction_id,
                    $amount,
                    $baseline,
                    $attempt,
                    wp_generate_uuid4(),
                    '' === $in['idempotency_key'] ? '' : md5($transaction_id . ':' . $in['idempotency_key']),
                ]),
                $amount,
                $baseline
            );

            $marker['caller_key_hash'] = $in['caller_key_hash'];
            $marker['trans_num']       = (string) $txn->trans_num;
            $marker['link']            = self::cancel_link($txn, $txn->subscription());

            if ($cart) {
                $marker['order_refunded'] = $order_before;
                $marker['lines_refunded'] = self::lines_refunded(new MeprOrder((int) $txn->order_id));

                if (null === $marker['lines_refunded']) {
                    self::fail(MeprApiException::INTERNAL_ERROR, self::MARKER_NOT_SAVED);
                }
            }
        } else {
            self::check_cancel_needs_full_refund((float) $amount < (float) $plan['refundable'], $in);
        }

        if (!MeprGatewayActionMarker::save('refund', $transaction_id, $marker)) {
            self::fail(MeprApiException::INTERNAL_ERROR, self::MARKER_NOT_SAVED);
        }

        $unknown = null;

        try {
            self::send(
                $pm,
                'refund',
                $transaction_id,
                $marker,
                [],
                $reconcile,
                fn() => self::call_refund($txn, $pm, $cart, $amount, $in['reason']),
                null,
                $replay
            );
        } catch (Throwable $e) {
            if ($e instanceof MeprApiException && MeprApiException::OUTCOME_UNKNOWN !== $e->get_type()) {
                throw $e;
            }

            $unknown = $e;
        }

        $after = new MeprTransaction($transaction_id);

        /*
         * A refund that was not recorded stays unknown and keeps its marker. One that was recorded before a
         * later step failed is done, so the marker cannot be left to block every follow-up refund.
         */
        if (!self::refund_landed($after, $cart, $marker) && $after->status !== MeprTransaction::$refunded_str) {
            if (null !== $unknown) {
                throw $unknown;
            }

            self::fail_unknown($pm, 'refund', $reconcile);
        }

        $result = self::refund_result($after, $cart);

        $settled = !$cart || (
            self::refund_landed($after, true, $marker)
            && (float) (new MeprOrder((int) $after->order_id))->amount_refunded - $order_before
                >= (float) $after->get_amount_refunded() - (float) $marker['baseline'] - 0.005
            && ('full' !== $result['refund_type'] || $after->status === MeprTransaction::$refunded_str)
        );

        /*
         * An unsettled cart line keeps the marker and stores no result, so retries stay blocked until the
         * order is reconciled and the marker cleared.
         */
        $stored = !$settled
            || '' === $in['idempotency_key']
            || MeprGatewayActionMarker::save_done(
                $transaction_id,
                $in['caller_key_hash'],
                $amount,
                $result,
                (string) $marker['link']
            );

        if ($settled && $stored) {
            MeprGatewayActionMarker::clear('refund', $transaction_id);
        } else {
            $marker['recorded'] = true;

            MeprGatewayActionMarker::save('refund', $transaction_id, $marker);
        }

        if (null !== $unknown || !$settled || !$stored) {
            $result['follow_up_failed'] = true;
        }

        if ('full' === $result['refund_type'] && $after->status === MeprTransaction::$refunded_str) {
            /*
             * The refund is recorded by now, so a failing listener cannot leave the marker or the result open.
             * The failure is reported by the caller once a requested cancel has run.
             */
            try {
                MeprHooks::do_action('mepr_txn_refunded', $after);
            } catch (Throwable $e) {
                $result['follow_up_failed'] = true;
            }
        }

        return $result;
    }

    /**
     * Tells whether an unresolved refund marker blocks every retry.
     *
     * That holds once the refund was recorded, or when the transaction reference or subscription link changed
     * since the send, because a retry would then check, refund or cancel something else.
     *
     * @param array<string, mixed> $marker The unresolved marker.
     * @param MeprTransaction      $txn    The transaction.
     *
     * @return boolean
     */
    private static function refund_marker_blocks(array $marker, MeprTransaction $txn): bool
    {
        return !empty($marker['recorded'])
            || ($marker['trans_num'] ?? '') !== (string) $txn->trans_num
            || ($marker['link'] ?? '') !== self::cancel_link($txn, $txn->subscription());
    }

    /**
     * Decides what a retry does about an unresolved refund marker.
     *
     * A gateway that replays a stored key resumes with it; any other gateway blocks until the marker is
     * cleared. A recorded refund, a changed baseline, caller namespace or link always blocks, and a stale
     * marker blocks unless a gateway read rules the earlier attempt out. Without a replay safe key, a retry
     * that repeats a non-empty caller key blocks too.
     *
     * @param array<string, mixed> $marker          The marker.
     * @param MeprTransaction      $txn             The transaction.
     * @param object               $pm              The gateway.
     * @param string               $amount          The requested amount.
     * @param boolean              $cart            Whether the transaction is a cart order line.
     * @param array<string, mixed> $reconcile       The `reconcile` hint.
     * @param string               $caller_key_hash The caller namespace hash, including an omitted key.
     *
     * @return boolean True to replay the marker, false when the marker no longer applies and a fresh write may run.
     *
     * @throws MeprApiException With `conflict` and `reconcile_required` when a retry cannot go on.
     */
    private static function refund_marker_decision(
        array $marker,
        MeprTransaction $txn,
        object $pm,
        string $amount,
        bool $cart,
        array $reconcile,
        string $caller_key_hash
    ): bool {
        $blocked = [
            'reason'    => 'reconcile_required',
            'reconcile' => $reconcile,
        ];

        if (self::refund_marker_blocks($marker, $txn)) {
            self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', $blocked);
        }

        if ($marker['stale']) {
            if (false !== self::refund_attempted($txn, $marker, $pm)) {
                self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', $blocked);
            }

            return false;
        }

        if (!self::replay_safe($pm)) {
            $same_key = $caller_key_hash !== hash('sha256', '')
                && ($marker['caller_key_hash'] ?? null) === $caller_key_hash;

            if ($same_key || self::refund_baseline($txn, $cart) === $marker['baseline']) {
                self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', $blocked);
            }

            return false;
        }

        if (
            ($marker['caller_key_hash'] ?? null) !== $caller_key_hash
            || self::refund_baseline($txn, $cart) !== $marker['baseline']
            || $marker['amount'] !== $amount
        ) {
            self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', $blocked);
        }

        return true;
    }

    /**
     * Refuses a refund made outside the service while its transaction holds an unresolved marker.
     *
     * The shared admin and cart refund paths call this inside the refund locks, before any gateway request.
     * The service holds the marker of the transaction it is refunding, so that refund passes.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` and `reconcile_required` while a marker is unresolved.
     */
    public static function check_refund_marker(MeprTransaction $txn): void
    {
        if ('refund' === (self::$context['action'] ?? null) && (int) $txn->id === (int) self::$context['subject']) {
            return;
        }

        $marker = MeprGatewayActionMarker::get('refund', (int) $txn->id);

        if (null !== $marker && MeprGatewayActionMarker::is_unresolved($marker)) {
            self::fail(MeprApiException::CONFLICT, 'Read the transaction before retrying.', [
                'reason'    => 'reconcile_required',
                'reconcile' => self::refund_plan($txn, null)['reconcile'],
            ]);
        }
    }

    /**
     * Checks the refund preconditions of a transaction.
     *
     * @param MeprTransaction      $txn    The transaction.
     * @param object               $pm     The gateway.
     * @param boolean              $cart   Whether the transaction is a cart order line.
     * @param array<string, mixed> $in     The refund arguments.
     * @param string               $amount The requested amount.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict`, `unsupported` or `invalid_input`.
     */
    private static function check_refund_state(
        MeprTransaction $txn,
        object $pm,
        bool $cart,
        array $in,
        string $amount
    ): void {
        if ($cart && $txn->is_confirmation()) {
            self::fail(
                MeprApiException::CONFLICT,
                'A subscription confirmation is not a payment.',
                ['reason' => 'invalid_state']
            );
        }

        if ($txn->status === MeprTransaction::$refunded_str || ($cart && $txn->is_fully_refunded_amount())) {
            self::fail(
                MeprApiException::CONFLICT,
                'The transaction is already refunded.',
                ['reason' => 'already_in_state']
            );
        }

        if ($txn->status !== MeprTransaction::$complete_str) {
            self::fail(
                MeprApiException::CONFLICT,
                'Only a complete payment can be refunded.',
                ['reason' => 'invalid_state']
            );
        }

        $remaining = self::refund_plan($txn, $amount)['refundable'];
        $partial   = (float) $amount < (float) $remaining;

        if ((float) $amount <= 0 || (float) $amount > (float) $remaining) {
            self::fail(
                MeprApiException::INVALID_INPUT,
                'Invalid input.',
                ['fields' => ['/amount' => 'The amount must be above zero and within the refundable balance.']]
            );
        }

        if ($partial && !$cart) {
            self::fail(
                MeprApiException::UNSUPPORTED,
                'This payment can only be refunded in full.',
                ['reason' => 'partial_refund']
            );
        }

        self::check_cancel_needs_full_refund($partial, $in);
    }

    /**
     * Refuses a subscription cancel that comes with a partial refund.
     *
     * @param boolean              $partial Whether the refund leaves a balance behind.
     * @param array<string, mixed> $in      The refund input.
     *
     * @return void
     *
     * @throws MeprApiException With `invalid_input` when a partial refund asks for the cancel.
     */
    private static function check_cancel_needs_full_refund(bool $partial, array $in): void
    {
        if ($partial && $in['cancel_subscription']) {
            self::fail(
                MeprApiException::INVALID_INPUT,
                'Invalid input.',
                ['fields' => ['/cancel_subscription' => 'A subscription is cancelled only with a full refund.']]
            );
        }
    }

    /**
     * Calls the gateway to refund a transaction.
     *
     * The cart path reports a failure as a result. A failure raised by a known
     * gateway exception, transport failures included, is rethrown so it maps like
     * a direct gateway call, any other exception fails closed as an unknown
     * outcome, and a failure without an exception was refused before the gateway
     * was called.
     *
     * @param MeprTransaction $txn    The transaction.
     * @param object          $pm     The gateway.
     * @param boolean         $cart   Whether the transaction is a cart order line.
     * @param string          $amount The amount.
     * @param string          $reason The reason.
     *
     * @return void
     *
     * @throws MeprRemoteException  When the gateway answered with an error, or the cause is unknown.
     * @throws MeprGatewayException When the gateway or the cart path refused the refund.
     */
    private static function call_refund(
        MeprTransaction $txn,
        object $pm,
        bool $cart,
        string $amount,
        string $reason
    ): void {
        if (!$cart) {
            $pm->process_refund($txn);

            return;
        }

        $order  = new MeprOrder((int) $txn->order_id);
        $result = MeprCartPaymentService::process_refund($order, (int) $txn->id, (float) $amount, $reason);

        if (!empty($result['success'])) {
            return;
        }

        $e = $result['exception'] ?? null;

        if (
            $e instanceof MeprHttpException
            || $e instanceof MeprRemoteException
            || $e instanceof MeprGatewayException
        ) {
            throw $e;
        }

        if ($e instanceof Throwable) {
            throw new MeprRemoteException('The cart refund failed.');
        }

        throw new MeprGatewayException('The cart refund failed.');
    }

    /**
     * Cancels the subscription of a refunded transaction.
     *
     * The refund locks are already released. The combined event fires before the cancel
     * attempt, and not again when the refund was replayed from a stored result: the
     * replay attempts the cancel once more. A listener that throws on the combined event
     * does not skip the cancel. A subscription that is already cancelled is the wanted end state.
     * A transaction linked to another subscription since the refund started cancels nothing.
     *
     * @param integer              $transaction_id The transaction id.
     * @param string               $linked         The subscription link of the transaction before the refund.
     * @param array<string, mixed> $result         The refund result.
     * @param boolean              $replayed       Whether the refund came from a stored result.
     *
     * @return boolean True when a listener of the combined event threw.
     *
     * @throws MeprApiException The follow-on error, marked with `refund_done` and `committed`.
     */
    private static function cancel_after_refund(
        int $transaction_id,
        string $linked,
        array $result,
        bool $replayed
    ): bool {
        $details     = [
            'refund_done'     => true,
            'committed'       => true,
            'amount_refunded' => $result['amount_refunded'],
            'subject'         => $transaction_id,
        ];
        $hook_failed = false;

        try {
            $txn = new MeprTransaction($transaction_id);

            if (!$replayed) {
                try {
                    MeprHooks::do_action('mepr_txn_refunded_and_canceled', $txn);
                } catch (Throwable $e) {
                    $hook_failed = true;
                }
            }

            // A listener may have changed the link, so the transaction is read again.
            $txn = new MeprTransaction($transaction_id);
            $sub = $txn->subscription();

            self::check_cancel_link($txn, $sub, $linked);

            /*
             * The link is checked again under the refund and subscription locks, which the updates of the
             * transaction and the subscription take, so it cannot change before the cancel is sent.
             */
            if ($sub) {
                self::with_locks(self::refund_locks($txn), fn() => self::subscription_action(
                    'cancel',
                    (int) $sub->id,
                    [],
                    static function () use ($transaction_id, $linked): void {
                        $txn = new MeprTransaction($transaction_id);

                        self::check_cancel_link($txn, $txn->subscription(), $linked);
                    }
                ));
            }
        } catch (MeprApiException $e) {
            if ('already_in_state' !== ($e->get_details()['reason'] ?? '')) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages from a typed error.
                throw new MeprApiException($e->get_type(), $e->getMessage(), $details + $e->get_details(), $e);
            }
        } catch (Throwable $e) {
            throw new MeprApiException(MeprApiException::INTERNAL_ERROR, 'The refund completed, but subscription cancellation could not be completed.', $details, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,Generic.Files.LineLength.TooLong -- Fixed message and typed details.
        }

        return $hook_failed;
    }

    /**
     * Refuses the cancel after a refund when the transaction's subscription link changed since the refund started.
     *
     * @param MeprTransaction        $txn    The transaction.
     * @param MeprSubscription|false $sub    The subscription it is linked to, as loaded.
     * @param string                 $linked The link before the refund.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` and `reconcile_required` when the link changed.
     */
    private static function check_cancel_link(MeprTransaction $txn, $sub, string $linked): void
    {
        if (self::cancel_link($txn, $sub) !== $linked) {
            self::fail(MeprApiException::CONFLICT, 'The refund completed, but the transaction was linked to another subscription, so nothing was cancelled.', [ // phpcs:ignore Generic.Files.LineLength.TooLong -- One message string.
                'reason'    => 'reconcile_required',
                'reconcile' => self::refund_plan($txn, null)['reconcile'],
            ]);
        }
    }

    /**
     * The subscription a transaction is linked to, with the gateway reference a cancellation would reach.
     *
     * @param MeprTransaction        $txn The transaction.
     * @param MeprSubscription|false $sub The subscription it is linked to, as loaded.
     *
     * @return string
     */
    private static function cancel_link(MeprTransaction $txn, $sub): string
    {
        return (int) $txn->subscription_id . '|' . ($sub ? self::subscription_reference($sub) : '');
    }

    /**
     * The gateway and remote reference of a subscription, which a gateway action is sent to.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return string
     */
    private static function subscription_reference(MeprSubscription $sub): string
    {
        return (string) $sub->gateway . '|' . (string) $sub->subscr_id;
    }

    /**
     * The local value a refund changes, compared before and after the call.
     *
     * @param MeprTransaction $txn  The transaction.
     * @param boolean         $cart Whether the transaction is a cart order line.
     *
     * @return string The refunded amount of a cart line, or the status of a legacy transaction.
     */
    private static function refund_baseline(MeprTransaction $txn, bool $cart): string
    {
        return $cart ? (string) $txn->get_amount_refunded() : (string) $txn->status;
    }

    /**
     * Whether the refund of a marker was recorded: as a raised line amount of a cart line, or as the refunded
     * status of any other transaction. A failed read lowers the amount, so it never counts.
     *
     * @param MeprTransaction      $txn    The transaction.
     * @param boolean              $cart   Whether the transaction is a cart order line.
     * @param array<string, mixed> $marker The marker.
     *
     * @return boolean
     */
    private static function refund_landed(MeprTransaction $txn, bool $cart, array $marker): bool
    {
        return $cart
            ? (float) $txn->get_amount_refunded() - (float) $marker['baseline'] >= 0.005
            : $txn->status === MeprTransaction::$refunded_str;
    }

    /**
     * The result of a refund.
     *
     * @param MeprTransaction $txn  The reloaded transaction.
     * @param boolean         $cart Whether the transaction is a cart order line.
     *
     * @return array<string, mixed>
     */
    private static function refund_result(MeprTransaction $txn, bool $cart): array
    {
        $full   = $txn->status === MeprTransaction::$refunded_str || ($cart && $txn->is_fully_refunded_amount());
        $refund = $cart ? (string) $txn->get_amount_refunded() : (string) $txn->total;
        $result = [
            'transaction_id'  => (int) $txn->id,
            'status'          => (string) $txn->status,
            'amount_refunded' => self::money($refund, $txn),
            'refund_type'     => $full ? 'full' : 'partial',
        ];

        if ($cart) {
            $order                  = new MeprOrder($txn->order_id);
            $result['order_status'] = (string) $order->status;
        }

        return $result;
    }

    /**
     * Sends one gateway call with a replaced request and the marker bookkeeping.
     *
     * The request arrays hold only what the service intends and are restored
     * afterwards. A typed failure moves the marker to its next attempt unless a
     * replay never reached execution at the gateway. An unknown outcome or a
     * throwable that is not a gateway failure also keeps the marker.
     *
     * @param object               $pm         The gateway.
     * @param string               $action     The action.
     * @param integer              $subject    The record id.
     * @param array<string, mixed> $marker     The marker in flight.
     * @param array<string, mixed> $request    The request data.
     * @param array<string, mixed> $reconcile  The `reconcile` hint.
     * @param callable             $call       The gateway call.
     * @param callable|null        $on_failure Called with the failure before it is mapped.
     * @param boolean              $replay     Whether an earlier send remains unresolved.
     *
     * @return void
     *
     * @throws Throwable The mapped failure, or the failure itself when it is not a gateway failure.
     */
    private static function send(
        object $pm,
        string $action,
        int $subject,
        array $marker,
        array $request,
        array $reconcile,
        callable $call,
        ?callable $on_failure = null,
        bool $replay = false
    ): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
        $original = [$_REQUEST, $_POST, $_GET];

        $_REQUEST = $request;
        $_POST    = $request;
        $_GET     = $request;
        // phpcs:enable

        $previous = self::$context;

        self::$context = [
            'marker'  => $marker,
            'action'  => $action,
            'subject' => $subject,
        ];

        try {
            $call();
        } catch (Throwable $e) {
            if ($on_failure) {
                $on_failure($e);
            }

            $error = MeprGatewayErrorMapper::map($e, $pm->slug(), $action, $reconcile);

            /*
             * Once the write was sent, any failure but a customer action request leaves the outcome unknown.
             */
            if (
                !empty(self::$context['write_sent'])
                && (null === $error || MeprApiException::CUSTOMER_ACTION_REQUIRED !== $error->get_type())
            ) {
                $error = MeprGatewayErrorMapper::unknown($pm->slug(), $action, $reconcile, $e);
            }

            if (null === $error) {
                throw $e;
            }

            /*
             * A replay that failed before the gateway answered it, or was not executed by the gateway, cannot
             * resolve the earlier send. A definitive gateway answer to the replayed key does.
             */
            if (
                MeprApiException::OUTCOME_UNKNOWN !== $error->get_type()
                && !($replay && (
                    (empty(self::$context['write_sent']) && !($e instanceof MeprRemoteException))
                    || self::replay_not_executed($e, $error)
                ))
            ) {
                MeprGatewayActionMarker::save($action, $subject, MeprGatewayActionMarker::after_failure($marker));
            }

            throw $error;
        } finally {
            self::$context = $previous;

            // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
            list($_REQUEST, $_POST, $_GET) = $original;
            // phpcs:enable
        }
    }

    /**
     * Tells whether a failed replay never reached execution at the gateway.
     *
     * That holds for a failed pre-write read, a retryable failure (rate limit, lock, unreachable gateway),
     * and an authentication refusal.
     *
     * @param Throwable        $e     The failure.
     * @param MeprApiException $error The mapped failure.
     *
     * @return boolean
     */
    private static function replay_not_executed(Throwable $e, MeprApiException $error): bool
    {
        return !empty(self::$context['read_failed'])
            || true === ($error->get_details()['retryable'] ?? null)
            || ($e instanceof MeprRemoteException && in_array($e->get_http_status(), [401, 403], true));
    }

    /**
     * Runs a callback under the given locks, taken in order, without waiting for them.
     *
     * The client may disconnect and the gateway calls may be slow, so the action
     * ignores a user abort and raises the time limit for its length.
     *
     * @param array<int, array{0: string, 1: int}> $locks    The lock names and TTLs, outermost first.
     * @param callable                             $callback The callback.
     *
     * @return mixed The callback's return value.
     *
     * @throws MeprApiException With `conflict` and `locked` when a lock is held.
     */
    public static function with_locks(array $locks, callable $callback)
    {
        try {
            return self::synchronized($locks, $callback);
        } catch (MeprGatewayLockedException $e) {
            self::fail(MeprApiException::CONFLICT, 'Another request is changing this record.', [
                'reason'    => 'locked',
                'retryable' => true,
            ]);
        }
    }

    /**
     * Takes the locks one inside the other.
     *
     * @param array<int, array{0: string, 1: int}> $locks    The remaining locks.
     * @param callable                             $callback The callback.
     * @param integer                              $wait     The seconds to wait for each lock.
     *
     * @return mixed The callback's return value.
     *
     * @throws MeprGatewayLockedException When a lock is still held after the wait.
     */
    private static function nest(array $locks, callable $callback, int $wait = 0)
    {
        $lock = array_shift($locks);

        if (null === $lock) {
            return $callback();
        }

        return MeprLock::synchronized($lock[0], $lock[1], fn() => self::nest($locks, $callback, $wait), $wait);
    }

    /**
     * Checks that a gateway exists and can do an action.
     *
     * @param object|false $pm     The gateway.
     * @param string       $action The action.
     *
     * @return object The gateway.
     *
     * @throws MeprApiException With `unsupported` when the gateway lacks the capability.
     */
    private static function gateway($pm, string $action): object
    {
        if (!is_object($pm) || !$pm->can(self::CAPABILITIES[$action])) {
            self::fail(MeprApiException::UNSUPPORTED, 'The gateway cannot do this.', ['reason' => 'capability']);
        }

        return $pm;
    }

    /**
     * Resolves refund support without changing legacy gateway capabilities.
     *
     * @param  MeprTransaction $txn The transaction.
     * @return object
     * @throws MeprApiException When no refund path is supported.
     */
    private static function refund_gateway(MeprTransaction $txn): object
    {
        $pm = $txn->payment_method();

        if ($txn->order_id && $txn->is_cart_order() && is_object($pm)) {
            $order = new MeprOrder($txn->order_id);
            if (
                (string) $order->gateway === (string) $txn->gateway
                && MeprCartPaymentService::has_local_refund_handler((string) $order->gateway)
            ) {
                return $pm;
            }
        }

        return self::gateway($pm, 'refund');
    }

    /**
     * Whether a gateway replays the original request for a stored key.
     *
     * Stripe keeps a key for 24 hours and replays the original request. No other gateway is replay safe
     * until its retention is pinned, so the rest are false unless a filter says otherwise.
     *
     * @param object $pm The gateway.
     *
     * @return boolean
     */
    private static function replay_safe(object $pm): bool
    {
        $default = $pm instanceof MeprStripeGateway;

        return (bool) MeprHooks::apply_filters('mepr_gateway_action_replay_safe', $default, $pm);
    }

    /**
     * The locks a refund of a transaction takes, outermost first.
     *
     * A cart order line takes the order lock before its own, so a refund of the whole order and a refund of one
     * of its lines never overlap.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return array<int, array{0: string, 1: int}> The lock names and TTLs.
     */
    public static function refund_locks(MeprTransaction $txn): array
    {
        $locks = [[self::refund_lock($txn), self::REFUND_LOCK_TTL]];

        if ($txn->order_id && $txn->is_cart_order()) {
            array_unshift($locks, [self::refund_order_lock((int) $txn->order_id), self::REFUND_LOCK_TTL]);
        }

        return $locks;
    }

    /**
     * The locks a cart order refund takes, outermost first: those of the line transaction when it
     * exists, otherwise the order lock.
     *
     * @param integer      $order_id       The cart order id.
     * @param integer|null $transaction_id The line transaction id, or null for an order level refund.
     *
     * @return array<int, array{0: string, 1: int}> The lock names and TTLs.
     */
    public static function cart_refund_locks(int $order_id, ?int $transaction_id = null): array
    {
        $txn = null === $transaction_id ? null : new MeprTransaction($transaction_id);

        if ($txn instanceof MeprTransaction && !empty($txn->id)) {
            return self::refund_locks($txn);
        }

        return [[self::refund_order_lock($order_id), self::REFUND_LOCK_TTL]];
    }

    /**
     * The locks an action on a subscription takes.
     *
     * @param integer $subscription_id The subscription id.
     *
     * @return array<int, array{0: string, 1: int}> The lock names and TTLs.
     */
    public static function subscription_locks(int $subscription_id): array
    {
        return [['subscription_' . $subscription_id, self::SUBSCRIPTION_LOCK_TTL]];
    }

    /**
     * Runs a callback under the given locks, taken in order, waiting up to $wait seconds for each.
     *
     * For callers outside an action, such as a webhook or an admin request, that must not overlap one.
     * The callback keeps running after a client disconnect and runs under at least the action execution limit.
     *
     * @param array<int, array{0: string, 1: int}> $locks    The lock names and TTLs, outermost first.
     * @param callable                             $callback The callback.
     * @param integer                              $wait     The seconds to wait for each lock, 0 to fail at once.
     *
     * @return mixed The callback's return value.
     *
     * @throws MeprGatewayLockedException When a lock is still held after the wait.
     */
    public static function synchronized(array $locks, callable $callback, int $wait = 0)
    {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        $limit = (int) ini_get('max_execution_time');

        if (function_exists('set_time_limit') && 0 !== $limit && $limit < self::TIME_LIMIT) {
            set_time_limit(self::TIME_LIMIT); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        }

        return self::nest($locks, $callback, $wait);
    }

    /**
     * The lock name of a cart order refund: the order id.
     *
     * @param integer $order_id The cart order id.
     *
     * @return string
     */
    private static function refund_order_lock(int $order_id): string
    {
        return 'refund_order_' . $order_id;
    }

    /**
     * The lock name of a refund: the transaction id.
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return string
     */
    private static function refund_lock(MeprTransaction $txn): string
    {
        return 'refund_' . (int) $txn->id;
    }

    /**
     * Formats an amount with the decimals of the transaction currency.
     *
     * @param string          $amount The amount.
     * @param MeprTransaction $txn    The transaction.
     *
     * @return string
     */
    private static function money(string $amount, MeprTransaction $txn): string
    {
        return MeprApiSchema::format_money($amount, (string) $txn->currency);
    }

    /**
     * Builds the `reconcile` hint of an unknown outcome.
     *
     * @param string  $operation The read operation.
     * @param integer $id        The record id.
     * @param string  $field     The field to compare.
     *
     * @return array<string, mixed>
     */
    private static function reconcile(string $operation, int $id, string $field): array
    {
        return [
            'operation' => $operation,
            'id'        => $id,
            'field'     => $field,
        ];
    }

    /**
     * Reads the remote state of a subscription through the `mepr_gateway_action_remote_state` filter.
     *
     * Return a canonical subscription status after a successful read, false when the
     * read failed, or null when no remote reader is available. A target status
     * completes local persistence; a failed read blocks another write. For a resume,
     * a status other than the target means the read ruled out the earlier attempt.
     *
     * @param string               $action The action.
     * @param MeprSubscription     $sub    The subscription.
     * @param object               $pm     The gateway.
     * @param array<string, mixed> $marker The marker of the earlier attempt.
     *
     * @return string|false|null
     */
    private static function remote_state(string $action, MeprSubscription $sub, object $pm, array $marker)
    {
        return MeprHooks::apply_filters('mepr_gateway_action_remote_state', null, $action, $sub, $pm, $marker);
    }

    /**
     * Reads whether the gateway shows the earlier refund attempt through the `mepr_gateway_action_refund_attempted` filter.
     *
     * Return false when the read rules the attempt out, true when the gateway shows it, or null
     * when the read failed or no reader is available. Only false lets a stale marker go.
     *
     * @param MeprTransaction      $txn    The transaction.
     * @param array<string, mixed> $marker The marker of the earlier attempt.
     * @param object               $pm     The gateway.
     *
     * @return boolean|null
     */
    private static function refund_attempted(MeprTransaction $txn, array $marker, object $pm): ?bool
    {
        return MeprHooks::apply_filters('mepr_gateway_action_refund_attempted', null, $txn, $marker, $pm);
    }

    /**
     * Throws the `outcome_unknown` error.
     *
     * @param object               $pm        The gateway.
     * @param string               $action    The action.
     * @param array<string, mixed> $reconcile The `reconcile` hint.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail_unknown(object $pm, string $action, array $reconcile): void
    {
        $error = MeprGatewayErrorMapper::unknown($pm->slug(), $action, $reconcile);

        throw $error;
    }

    /**
     * Throws a typed error.
     *
     * @param string               $type    The error type.
     * @param string               $message The fixed message.
     * @param array<string, mixed> $details The details.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail(string $type, string $message, array $details = []): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages, field names and ids.
        throw new MeprApiException($type, $message, $details);
    }
}
