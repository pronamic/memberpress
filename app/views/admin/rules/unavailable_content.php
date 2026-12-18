<?php
/**
 * View admin/rules/unavailable_content: the content field of a rule whose
 * type nothing offers, which posts the stored content back unchanged.
 *
 * @var string $field_name The content field's name.
 * @var string $content    The stored content.
 */

defined('ABSPATH') || exit;
?>
<span id="<?php echo esc_attr($field_name); ?>-wrap" class="mepr-rule-type-unavailable">
  <input type="hidden"
    name="<?php echo esc_attr($field_name); ?>"
    id="<?php echo esc_attr($field_name); ?>"
    value="<?php echo esc_attr($content); ?>" />
  <?php
    esc_html_e(
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable string.
        'This rule type is not available on this site, so the rule does not protect anything. Saving the rule keeps its settings as they are.',
        'memberpress'
    );
    ?>
</span>
