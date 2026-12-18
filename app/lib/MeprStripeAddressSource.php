<?php

defined('ABSPATH') || exit;

/**
 * Where a Stripe payment form gets the member's address from.
 *
 * Stripe's SEPA Direct Debit form asks for an address of its own. When the
 * MemberPress form already holds the member's address, Stripe's address fields
 * are hidden and MemberPress's address is sent when the payment is confirmed.
 *
 * - A required source is an address the form is sure to hold when the member
 *   pays: visible address fields that are all required (the server rejects the
 *   form otherwise), or a complete saved address carried in hidden inputs.
 * - An optional source is visible address fields the member may leave blank,
 *   so Stripe's address fields are hidden only once the address is complete.
 * - No source means the form holds no usable address, so Stripe's address
 *   fields stay.
 *
 * The payment form scripts also check that the inputs are on the page, since a
 * theme can override the checkout templates.
 */
final class MeprStripeAddressSource
{
    /**
     * The form is sure to hold a complete address.
     *
     * @var string
     */
    public const REQUIRED = 'required';

    /**
     * The form shows address fields the member may leave blank.
     *
     * @var string
     */
    public const OPTIONAL = 'optional';

    /**
     * The form holds no usable address.
     *
     * @var string
     */
    public const NONE = 'none';

    /**
     * The address lines a complete address has: what Stripe needs for an IBAN
     * from outside the European Economic Area.
     *
     * @var string[]
     */
    private const MAIN_LINES = [
        'mepr-address-one',
        'mepr-address-city',
        'mepr-address-country',
        'mepr-address-zip',
    ];

    /**
     * One of the REQUIRED, OPTIONAL or NONE constants.
     *
     * @var string
     */
    private string $address;

    /**
     * Creates the source.
     *
     * @param string $address One of the REQUIRED, OPTIONAL or NONE constants.
     */
    private function __construct(string $address)
    {
        $this->address = $address;
    }

    /**
     * The address source: one of the REQUIRED, OPTIONAL or NONE constants.
     *
     * @return string
     */
    public function address(): string
    {
        return $this->address;
    }

    /**
     * The source for a signup form with the payment form on it: single page
     * checkout and the ReadyLaunch checkout template.
     *
     * The visible address fields are used when they render. Otherwise, a
     * logged-in member's saved address travels in hidden inputs.
     *
     * @param MeprProduct   $product The product being bought.
     * @param MeprUser|null $user    The logged-in member, or null for a guest.
     *
     * @return self
     */
    public static function for_signup(MeprProduct $product, ?MeprUser $user): self
    {
        $mepr_options = MeprOptions::fetch();

        if (
            (!$user instanceof MeprUser || $mepr_options->show_fields_logged_in_purchases)
            && $mepr_options->show_address_fields
            && !$product->disable_address_fields
        ) {
            return new self(self::visible_fields_source(function ($line) use ($product): bool {
                return MeprUsersHelper::is_signup_custom_field_visible($line, $product);
            }));
        }

        if ($user instanceof MeprUser) {
            return new self(self::saved_address_source($user));
        }

        return new self(self::NONE);
    }

    /**
     * The source for the two-page checkout's payment page, which carries the
     * member's saved address in hidden inputs.
     *
     * @param MeprUser $user The member paying.
     *
     * @return self
     */
    public static function for_payment_page(MeprUser $user): self
    {
        return new self(self::saved_address_source($user));
    }

    /**
     * The source for the subscription Update form, which shows the account
     * page's address fields, or else carries the saved address in hidden inputs.
     *
     * @param MeprUser $user The member updating their payment method.
     *
     * @return self
     */
    public static function for_update_form(MeprUser $user): self
    {
        if (self::update_form_shows_address_fields($user)) {
            return new self(self::visible_fields_source(function (): bool {
                return true;
            }));
        }

        return new self(self::saved_address_source($user));
    }

    /**
     * Whether the subscription Update form shows the address fields, which is
     * when the classic account page does: address fields are on for the account
     * page, and one of the member's active memberships uses them or they have none.
     *
     * @param MeprUser $user The member updating their payment method.
     *
     * @return boolean
     */
    public static function update_form_shows_address_fields(MeprUser $user): bool
    {
        return MeprOptions::fetch()->show_address_on_account && $user->show_address_fields();
    }

    /**
     * The source for the cart checkout, whose billing step, when it renders for
     * the buyer and the cart's items, shows the full address.
     *
     * @param array $cart_items The cart's items, keyed by product ID.
     *
     * @return self
     */
    public static function for_cart(array $cart_items): self
    {
        // A billing step shows the full address; without one the cart asks for no address.
        if (!MeprCheckoutStepsHelper::needs_billing_step($cart_items)) {
            return new self(self::NONE);
        }

        // A required street implies a full address, where the country, city and postal code are required too.
        return new self(MeprOptions::fetch()->require_address_fields ? self::REQUIRED : self::OPTIONAL);
    }

    /**
     * The source for a form that collects no address but can send the member's
     * saved one, as the cart does for a logged-in buyer without a billing step.
     *
     * @param MeprUser $user The member.
     *
     * @return self
     */
    public static function for_saved_address(MeprUser $user): self
    {
        return new self(self::saved_address_source($user));
    }

    /**
     * The source given by visible address fields: required when every main
     * line shows and is required, optional when every main line shows, and
     * none when a main line does not show.
     *
     * @param callable $visible Says whether an address line shows on the form.
     *
     * @return string
     */
    private static function visible_fields_source(callable $visible): string
    {
        $lines = [];

        foreach (MeprOptions::fetch()->address_fields as $line) {
            if (in_array($line->field_key, self::MAIN_LINES, true) && $visible($line)) {
                $lines[$line->field_key] = $line;
            }
        }

        if (count($lines) !== count(self::MAIN_LINES)) {
            return self::NONE;
        }

        foreach ($lines as $line) {
            if (empty($line->required)) {
                return self::OPTIONAL;
            }
        }

        return self::REQUIRED;
    }

    /**
     * The source given by the member's saved address, which reaches the form in
     * hidden inputs or, in the cart, in the mount config: required when address
     * fields are on, the populate filter allows it and the saved address is complete.
     *
     * @param MeprUser $user The member.
     *
     * @return string
     */
    private static function saved_address_source(MeprUser $user): string
    {
        $populated = MeprHooks::apply_filters('mepr_stripe_populate_address_fields', true);

        if (!MeprOptions::fetch()->show_address_fields || !$populated) {
            return self::NONE;
        }

        foreach (self::MAIN_LINES as $key) {
            if (trim((string) get_user_meta($user->ID, $key, true)) === '') {
                return self::NONE;
            }
        }

        return self::REQUIRED;
    }
}
