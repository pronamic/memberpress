<?php
/**
 * View admin/options/rewrite-rules: the Rewrite Rules section of the General
 * settings tab.
 *
 * @var MeprOptions $mepr_options The plugin's options.
 */

defined('ABSPATH') || exit;

$field = $mepr_options->disable_mod_rewrite_str;
?>
<section id="mepr-section-rewrite-rules">
  <input type="hidden" name="mepr_present[custom_uri]" value="1" />
  <h3><?php esc_html_e('Rewrite Rules', 'memberpress'); ?></h3>
  <table class="form-table">
    <tbody>
      <tr valign="top">
        <th scope="row">
          <label for="<?php echo esc_attr($field); ?>">
            <?php esc_html_e('Disable Rewrite Rules', 'memberpress'); ?>
          </label>
          <?php MeprAppHelper::info_tooltip(
              'mepr-disable-mod-rewrite',
              __('Disable mod_rewrite (.htaccess) Rules', 'memberpress'),
              // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable string.
              __('If you are having problems getting other 3rd party applications such as phpBB or phpList to work along side MemberPress, you may need to check this option. Disabling mod_rewrite will mean that individual files cannot be protected with the Custom URI Rules.', 'memberpress')
          ); ?>
        </th>
        <td>
          <input type="checkbox"
            name="<?php echo esc_attr($field); ?>"
            id="<?php echo esc_attr($field); ?>"
            <?php checked($mepr_options->disable_mod_rewrite); ?> />
        </td>
      </tr>
    </tbody>
  </table>
  <br/>
</section>
