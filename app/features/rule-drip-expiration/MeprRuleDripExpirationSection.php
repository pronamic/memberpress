<?php

defined('ABSPATH') || exit;

/**
 * One section of the rule editor's Drip / Expiration box, drip or expiration,
 * with its field names, labels and the rule's settings.
 */
final class MeprRuleDripExpirationSection
{
    /**
     * The id of the area the Enable checkbox shows and hides.
     *
     * @var string
     */
    public string $area_id;

    /**
     * The Enable checkbox's label.
     *
     * @var string
     */
    public string $enable_label;

    /**
     * The text that leads into the settings.
     *
     * @var string
     */
    public string $lead;

    /**
     * The Enable checkbox's field name.
     *
     * @var string
     */
    public string $enabled_field;

    /**
     * Whether the section is enabled.
     *
     * @var boolean
     */
    public bool $enabled;

    /**
     * The amount field's name.
     *
     * @var string
     */
    public string $amount_field;

    /**
     * How many units to count.
     *
     * @var integer
     */
    public int $amount;

    /**
     * The unit field's name.
     *
     * @var string
     */
    public string $unit_field;

    /**
     * The unit counted in: days, weeks, months or years.
     *
     * @var string
     */
    public string $unit;

    /**
     * The name of the field for the moment counted from.
     *
     * @var string
     */
    public string $after_field;

    /**
     * The moment counted from: registers, fixed, rule-products or a membership id.
     *
     * @var string
     */
    public string $after;

    /**
     * The fixed date field's name.
     *
     * @var string
     */
    public string $fixed_field;

    /**
     * The fixed date counted from, for a fixed moment.
     *
     * @var string
     */
    public string $fixed;

    /**
     * Builds the drip section for a rule.
     *
     * @param  MeprRule $rule The rule being edited.
     * @return self
     */
    public static function drip(MeprRule $rule): self
    {
        $section                = new self();
        $section->area_id       = 'mepr-rules-drip-area';
        $section->enable_label  = __('Enable Drip', 'memberpress');
        $section->lead          = __('Drip this content', 'memberpress');
        $section->enabled_field = MeprRule::$drip_enabled_str;
        $section->enabled       = !empty($rule->drip_enabled);
        $section->amount_field  = MeprRule::$drip_amount_str;
        $section->amount        = (int) $rule->drip_amount;
        $section->unit_field    = MeprRule::$drip_unit_str;
        $section->unit          = (string) $rule->drip_unit;
        $section->after_field   = MeprRule::$drip_after_str;
        $section->after         = (string) $rule->drip_after;
        $section->fixed_field   = MeprRule::$drip_after_fixed_str;
        $section->fixed         = (string) $rule->drip_after_fixed;

        return $section;
    }

    /**
     * Builds the expiration section for a rule.
     *
     * @param  MeprRule $rule The rule being edited.
     * @return self
     */
    public static function expiration(MeprRule $rule): self
    {
        $section                = new self();
        $section->area_id       = 'mepr-rules-expires-area';
        $section->enable_label  = __('Enable Expiration', 'memberpress');
        $section->lead          = __('Expire this content', 'memberpress');
        $section->enabled_field = MeprRule::$expires_enabled_str;
        $section->enabled       = !empty($rule->expires_enabled);
        $section->amount_field  = MeprRule::$expires_amount_str;
        $section->amount        = (int) $rule->expires_amount;
        $section->unit_field    = MeprRule::$expires_unit_str;
        $section->unit          = (string) $rule->expires_unit;
        $section->after_field   = MeprRule::$expires_after_str;
        $section->after         = (string) $rule->expires_after;
        $section->fixed_field   = MeprRule::$expires_after_fixed_str;
        $section->fixed         = (string) $rule->expires_after_fixed;

        return $section;
    }

    /**
     * Sections are built from a rule.
     */
    private function __construct()
    {
    }
}
