<?php

defined('ABSPATH') || exit;

/**
 * The rule editor's Drip / Expiration box.
 *
 * @var MeprRuleDripExpirationSection[] $sections      The drip and expiration sections.
 * @var string[]                        $units         The unit labels, keyed by unit.
 * @var string[]                        $after_choices The labels of the moments to count from, keyed by setting.
 */

?>
<input type="hidden" name="mepr_present[rule_drip_expiration]" value="1" />
<?php foreach ($sections as $section) : ?>
<div>
  <input
    type="checkbox"
    name="<?php echo esc_attr($section->enabled_field); ?>"
    id="<?php echo esc_attr($section->enabled_field); ?>"
    data-area="#<?php echo esc_attr($section->area_id); ?>"
    class="mepr-rule-drip-expiration-enabled"
    <?php checked($section->enabled); ?>
  />
  <label for="<?php echo esc_attr($section->enabled_field); ?>">
    <strong><?php echo esc_html($section->enable_label); ?></strong>
  </label>
  <div id="<?php echo esc_attr($section->area_id); ?>" class="mepr-rule-drip-expiration-area">
    <label for="<?php echo esc_attr($section->amount_field); ?>"><?php echo esc_html($section->lead); ?></label>
    <input
      type="text"
      name="<?php echo esc_attr($section->amount_field); ?>"
      id="<?php echo esc_attr($section->amount_field); ?>"
      size="3"
      value="<?php echo esc_attr($section->amount); ?>"
    />
    <select
      name="<?php echo esc_attr($section->unit_field); ?>"
      aria-label="<?php esc_attr_e('Time unit', 'memberpress'); ?>"
    >
      <?php foreach ($units as $unit => $label) : ?>
        <option value="<?php echo esc_attr($unit); ?>" <?php selected($unit, $section->unit); ?>>
            <?php echo esc_html($label); ?>
        </option>
      <?php endforeach; ?>
    </select>
    <label for="<?php echo esc_attr($section->after_field); ?>" class="mepr-rule-drip-expiration-after-label">
        <?php esc_html_e('after', 'memberpress'); ?>
    </label>
    <select
      name="<?php echo esc_attr($section->after_field); ?>"
      id="<?php echo esc_attr($section->after_field); ?>"
      class="mepr-rule-drip-expiration-after"
      data-fixed-date="#<?php echo esc_attr($section->fixed_field); ?>"
    >
      <?php foreach ($after_choices as $after => $label) : ?>
        <option value="<?php echo esc_attr($after); ?>" <?php selected($after, $section->after); ?>>
            <?php echo esc_html($label); ?>
        </option>
      <?php endforeach; ?>
    </select>
    <input
      type="text"
      name="<?php echo esc_attr($section->fixed_field); ?>"
      id="<?php echo esc_attr($section->fixed_field); ?>"
      class="mepr-date-picker"
      aria-label="<?php esc_attr_e('Fixed date', 'memberpress'); ?>"
      value="<?php echo esc_attr($section->fixed); ?>"
    />
  </div>
</div>
<?php endforeach; ?>
