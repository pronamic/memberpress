<?php
/**
 * View admin/rules/content-field: a Custom URI rule's URI and regular
 * expression setting.
 *
 * @var string  $field_name   The content field's name.
 * @var string  $uri          The URI or pattern.
 * @var string  $regexp_field The regular expression setting's field name.
 * @var boolean $is_regexp    Whether the URI is a regular expression.
 */

defined('ABSPATH') || exit;
?>
<span id="<?php echo esc_attr($field_name); ?>-wrap">
  <input type="hidden" name="mepr_present[custom_uri]" value="1" />
  <input type="text"
    name="<?php echo esc_attr($field_name); ?>"
    id="<?php echo esc_attr($field_name); ?>"
    class="mepr-input"
    value="<?php echo esc_attr($uri); ?>"
    onblur="mepr_update_rule_post_title( jQuery('#_mepr_rules_type').val(), this.value )"
    data-validation="required"
    data-validation-error-msg="<?php esc_attr_e('Content cannot be blank', 'memberpress'); ?>" />
  <input type="checkbox"
    name="<?php echo esc_attr($regexp_field); ?>"
    id="<?php echo esc_attr($regexp_field); ?>"
    <?php checked($is_regexp); ?> />&nbsp;<?php esc_html_e('Regular Expression', 'memberpress'); ?>
</span>
