<?php
/**
 * View admin/options/seo-paywall: the SEO & PayWall section of the General settings tab.
 *
 * @var MeprOptions $mepr_options
 */

defined('ABSPATH') || exit;
?>
<section id="mepr-section-seo-paywall">
  <h3><?php esc_html_e('SEO & PayWall', 'memberpress'); ?></h3>
  <input type="hidden" name="mepr_present[seo_paywall]" value="1" />
  <table id="mepr-option-authorize-seo-views" class="form-table">
    <tbody>
      <tr>
        <th scope="row">
          <label for="<?php echo esc_attr($mepr_options->authorize_seo_views_str); ?>">
            <?php esc_html_e('Authorize Search Engines', 'memberpress'); ?>
          </label>
          <?php MeprAppHelper::info_tooltip(
              'mepr-authorize-seo-views',
              __('Treat popular search engines as authorized members?', 'memberpress'),
              __('When this option is enabled -- Google, Yahoo, Ask, and Bing/MSN are allowed to view protected content on your site as if they were authorized members. This can help search engines index your content.', 'memberpress')
              . '<br/><br/>'
              . __("Note: This does not work with caching enabled on your site. So avoid enabling this when using WP Super Cache, W3TC, WP Engine hosting, GoDaddy's Managed WordPress -- or any other plugin/webhost that caches your pages.", 'memberpress')
          ); ?>
        </th>
        <td>
          <input
            type="checkbox"
            name="<?php echo esc_attr($mepr_options->authorize_seo_views_str); ?>"
            id="<?php echo esc_attr($mepr_options->authorize_seo_views_str); ?>"
            <?php checked($mepr_options->authorize_seo_views); ?>
          />
        </td>
      </tr>
    </tbody>
  </table>

  <div id="mepr-seo-noindex-area" class="mepr-hidden">
    <table class="form-table">
      <tbody>
        <tr>
          <th scope="row">
            <label for="<?php echo esc_attr($mepr_options->seo_unauthorized_noindex_str); ?>">
              <?php esc_html_e('Block Search Engines', 'memberpress'); ?>
            </label>
            <?php MeprAppHelper::info_tooltip(
                'mepr-seo-unauthorized-noindex',
                __('Ask search engines to not index protected content?', 'memberpress'),
                __("Automatically ask search engines not to index protected content on your site. If the 'Authorize Search Engines' option is enabled, this setting has no effect.", 'memberpress')
            ); ?>
          </th>
          <td>
            <input
              type="checkbox"
              name="<?php echo esc_attr($mepr_options->seo_unauthorized_noindex_str); ?>"
              id="<?php echo esc_attr($mepr_options->seo_unauthorized_noindex_str); ?>"
              <?php checked($mepr_options->seo_unauthorized_noindex); ?>
            />
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <table id="mepr-option-paywall-enabled" class="form-table">
    <tbody>
      <tr>
        <th scope="row">
          <label for="<?php echo esc_attr($mepr_options->paywall_enabled_str); ?>">
            <?php esc_html_e('Enable PayWall', 'memberpress'); ?>
          </label>
          <?php MeprAppHelper::info_tooltip(
              'mepr-paywall-enabled',
              __('Enable PayWall', 'memberpress'),
              __('When enabled, you can specify how many free page views an unauthorized guest will have before being shown the unauthorized messages. We strongly encourage you to leave this option disabled during your initial setup and testing of MemberPress.', 'memberpress')
          ); ?>
        </th>
        <td>
          <input
            type="checkbox"
            name="<?php echo esc_attr($mepr_options->paywall_enabled_str); ?>"
            id="<?php echo esc_attr($mepr_options->paywall_enabled_str); ?>"
            <?php checked($mepr_options->paywall_enabled); ?>
          />
        </td>
      </tr>
    </tbody>
  </table>

  <div id="mepr-paywall-options-area" class="mepr-sub-box-white mepr-hidden">
    <div class="mepr-arrow mepr-white mepr-up mepr-sub-box-arrow"> </div>
    <table class="form-table">
      <tbody>
        <tr>
          <th scope="row">
            <label for="<?php echo esc_attr($mepr_options->paywall_num_free_views_str); ?>">
              <?php esc_html_e('# Free Views', 'memberpress'); ?>
            </label>
            <?php MeprAppHelper::info_tooltip(
                'mepr-num-unauthorized-views',
                __('Number of Free Views per Guest', 'memberpress'),
                __('The number of free views unauthorized users can have before the paywall kicks in to prevent access to protected content.', 'memberpress')
            ); ?>
          </th>
          <td>
            <input
              type="text"
              size="2"
              name="<?php echo esc_attr($mepr_options->paywall_num_free_views_str); ?>"
              id="<?php echo esc_attr($mepr_options->paywall_num_free_views_str); ?>"
              value="<?php echo (int) $mepr_options->paywall_num_free_views; ?>"
            />
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <br/>
</section>
