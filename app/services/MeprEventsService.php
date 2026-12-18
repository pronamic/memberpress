<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the read-only event operations.
 *
 * The event log is append-only, so the service only reads. The record an event points to is read through the
 * member, transaction and subscription services, so their field policy applies to it.
 */
class MeprEventsService
{
    /**
     * The columns a list can be ordered by, by input value.
     */
    public const ORDERBY = [
        'id'         => 'e.id',
        'created_at' => 'e.created_at',
    ];

    /**
     * The event id types a list can be filtered by.
     */
    public const ID_TYPES = ['users', 'transactions', 'subscriptions', 'drm'];

    /**
     * The record each event id type points to, as the output key and the service that reads it.
     */
    private const RELATED = [
        'users'         => ['member', MeprMembersService::class],
        'transactions'  => ['transaction', MeprTransactionsService::class],
        'subscriptions' => ['subscription', MeprSubscriptionsService::class],
    ];

    /**
     * Lists events.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     *
     * @throws MeprApiException With `internal_error` when the database read fails, or with the error of a failing
     *                          read of a related record.
     */
    public static function list(array $input): array
    {
        global $wpdb;

        $mepr_db  = new MeprDb();
        $page     = (int) $input['page'];
        $per_page = (int) $input['per_page'];
        $order    = self::ORDERBY[$input['orderby'] ?? 'id'] ?? 'e.id';
        $dir      = 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC';
        $clauses  = ['1=1'];

        if (isset($input['event'])) {
            $clauses[] = $wpdb->prepare('e.event = %s', (string) $input['event']);
        }

        if (isset($input['evt_id'])) {
            $clauses[] = $wpdb->prepare('e.evt_id = %d', (int) $input['evt_id']);
        }

        if (isset($input['evt_id_type'])) {
            $clauses[] = $wpdb->prepare('e.evt_id_type = %s', (string) $input['evt_id_type']);
        }

        $where = implode(' AND ', $clauses);

        /*
         * The table name, the whitelisted column and direction, and the clauses prepared above are interpolated.
         */
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $total = $wpdb->get_var("SELECT COUNT(*) FROM {$mepr_db->events} AS e WHERE {$where}");
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT e.* FROM {$mepr_db->events} AS e WHERE {$where}"
                . " ORDER BY {$order} {$dir}, e.id {$dir} LIMIT %d OFFSET %d",
                $per_page,
                ($page - 1) * $per_page
            )
        );
        // phpcs:enable

        if (null === $total || !is_array($rows) || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Events could not be read.');
        }

        return [
            'items'    => array_map([self::class, 'record'], $rows),
            'total'    => (int) $total,
            'page'     => $page,
            'per_page' => $per_page,
        ];
    }

    /**
     * Gets one event by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The event record.
     *
     * @throws MeprApiException With `internal_error` when the read fails, or `not_found` when the id is not an event.
     */
    public static function get(array $input): array
    {
        global $wpdb;

        $id  = (int) $input['id'];
        $row = MeprEvent::get_one($id);

        if (!$row && '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Events could not be read.');
        }

        if (!$row) {
            self::fail(MeprApiException::NOT_FOUND, 'Event not found.', [
                'resource' => 'event',
                'id'       => $id,
            ]);
        }

        return self::record($row);
    }

    /**
     * Builds the record of one event.
     *
     * The record the event points to is null when it no longer exists or the id type has no operation. The
     * event arguments are not returned, since they can carry payment references.
     *
     * @param object $row The event row.
     *
     * @return array<string, mixed> The record.
     *
     * @throws MeprApiException With the error of a failing read of the related record.
     */
    private static function record(object $row): array
    {
        $record = [
            'id'           => (int) $row->id,
            'event'        => (string) $row->event,
            'evt_id'       => (int) $row->evt_id,
            'evt_id_type'  => (string) $row->evt_id_type,
            'created_at'   => MeprApiSchema::format_timestamp($row->created_at),
            'member'       => null,
            'transaction'  => null,
            'subscription' => null,
        ];

        if (isset(self::RELATED[$record['evt_id_type']])) {
            [$key, $service] = self::RELATED[$record['evt_id_type']];

            try {
                $record[$key] = call_user_func([$service, 'get'], ['id' => $record['evt_id']]);
            } catch (MeprApiException $e) {
                global $wpdb;

                if (MeprApiException::NOT_FOUND !== $e->get_type()) {
                    throw $e;
                }

                /*
                 * A failed read of the related record is reported as not found, so the database error tells it
                 * apart from a record that no longer exists.
                 */
                if ('' !== $wpdb->last_error) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'Events could not be read.');
                }
            }
        }

        return $record;
    }

    /**
     * Throws a typed API exception.
     *
     * @param string               $type    The error type.
     * @param string               $message The fixed message.
     * @param array<string, mixed> $details The error details.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail(string $type, string $message, array $details = []): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages and ids.
        throw new MeprApiException($type, $message, $details);
    }
}
