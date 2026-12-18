<?php

defined('ABSPATH') || exit;

/**
 * A payment service's answer to whether an active license would lower the
 * fee a site will be charged on each transaction.
 *
 * An answer is one of three things: no fee to mention, a fee, or unknown.
 * No fee covers every case where the warning has nothing true to say about
 * the fee: none is charged, an active license would not lower it, or the
 * service will not describe it. A fee means an active license would lower
 * it, and carries the percent charged on each transaction without one.
 * Unknown is a failed lookup or an answer the contract does not define, and
 * says nothing.
 *
 * A site whose license has lapsed cannot update the plugin, so the build it
 * lapsed with keeps reading these answers for good. Only an answer the
 * contract defines speaks; anything else is unknown.
 */
final class MeprLicenseFee
{
    /**
     * The state of an answer with no fee to mention.
     *
     * @var string
     */
    private const NONE = 'none';

    /**
     * The state of an answer with a fee an active license would lower.
     *
     * @var string
     */
    private const FEE = 'fee';

    /**
     * The state of a failed lookup or an undefined answer.
     *
     * @var string
     */
    private const UNKNOWN = 'unknown';

    /**
     * The answer's state.
     *
     * @var string
     */
    private string $state;

    /**
     * The fee's percent, rounded to two places, for an answer that is a fee.
     *
     * @var float|null
     */
    private ?float $percent;

    /**
     * Creates an answer.
     *
     * @param string     $state   The answer's state.
     * @param float|null $percent The fee's percent, for an answer that is a fee.
     */
    private function __construct(string $state, ?float $percent = null)
    {
        $this->state   = $state;
        $this->percent = $percent;
    }

    /**
     * An answer with no fee to mention.
     *
     * @return self
     */
    public static function none(): self
    {
        return new self(self::NONE);
    }

    /**
     * An answer that is not known.
     *
     * @return self
     */
    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }

    /**
     * Reads an answer from the service's decoded response body.
     *
     * The body must carry a `license_fee` key. A null `license_fee` is no fee.
     * Otherwise, it must be an object whose `percent` is a number above 0 and
     * at most 100: a fee with that percent rounded to two places, unless it
     * rounds to 0. Anything else is unknown, including a null percent, a
     * numeric string and an empty object, which PHP cannot tell from an empty
     * list. Keys the contract does not name are ignored.
     *
     * @param mixed $body The response body, decoded to arrays.
     *
     * @return self
     */
    public static function from_response($body): self
    {
        if (!is_array($body) || !array_key_exists('license_fee', $body)) {
            return self::unknown();
        }

        $license_fee = $body['license_fee'];

        if ($license_fee === null) {
            return self::none();
        }

        if (!is_array($license_fee)) {
            return self::unknown();
        }

        return self::fee($license_fee['percent'] ?? null) ?? self::unknown();
    }

    /**
     * Reads an answer back from its cached form.
     *
     * @param mixed $value The cached value, as to_cache() stores it.
     *
     * @return self|null The answer, or null when the value is not a cached answer.
     */
    public static function from_cache($value): ?self
    {
        if (!is_array($value) || !is_string($value['state'] ?? null)) {
            return null;
        }

        if ($value['state'] === self::NONE) {
            return self::none();
        }

        if ($value['state'] === self::UNKNOWN) {
            return self::unknown();
        }

        if ($value['state'] !== self::FEE) {
            return null;
        }

        return self::fee($value['percent'] ?? null);
    }

    /**
     * Combines the answers of every gateway that may charge a fee into the
     * one the warnings speak from.
     *
     * Any unknown answer makes the whole unknown, so the result never depends
     * on the order the gateways were asked. Otherwise, answers without a fee
     * are ignored: none left is no fee, and fees give the highest percent.
     *
     * @param self ...$fees The gateways' answers.
     *
     * @return self
     */
    public static function combine(self ...$fees): self
    {
        $percents = [];

        foreach ($fees as $fee) {
            if ($fee->is_unknown()) {
                return self::unknown();
            }

            if ($fee->is_fee()) {
                $percents[] = $fee->percent();
            }
        }

        if ($percents === []) {
            return self::none();
        }

        return new self(self::FEE, max($percents));
    }

    /**
     * The answer's cached form, which records a failure apart from an answer
     * with no fee.
     *
     * @return array{state: string, percent: float|null}
     */
    public function to_cache(): array
    {
        return [
            'state'   => $this->state,
            'percent' => $this->percent,
        ];
    }

    /**
     * Whether the answer is a fee an active license would lower.
     *
     * @return boolean
     */
    public function is_fee(): bool
    {
        return $this->state === self::FEE;
    }

    /**
     * Whether the answer is not known.
     *
     * @return boolean
     */
    public function is_unknown(): bool
    {
        return $this->state === self::UNKNOWN;
    }

    /**
     * The fee's percent per transaction without an active license.
     *
     * @return float|null The percent, rounded to two places, or null when the answer is not a fee.
     */
    public function percent(): ?float
    {
        return $this->percent;
    }

    /**
     * Builds a fee from its percent.
     *
     * A number above 0 and at most 100 is a fee with that percent rounded to
     * two places, unless it rounds to 0. A numeric string is not a number.
     *
     * @param mixed $percent The fee's percent.
     *
     * @return self|null The fee, or null when the percent is not such a number.
     */
    private static function fee($percent): ?self
    {
        if ((!is_int($percent) && !is_float($percent)) || $percent <= 0 || $percent > 100) {
            return null;
        }

        $percent = round((float) $percent, 2);

        return $percent > 0.0 ? new self(self::FEE, $percent) : null;
    }
}
