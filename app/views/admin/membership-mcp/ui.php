<?php
/**
 * View admin/membership-mcp/ui.
 *
 * @var string  $main_file
 * @var string  $plugin
 * @var string  $name
 * @var boolean $is_installed
 * @var string  $redirect_url
 * @var boolean $auto           Whether the page starts the install on its own.
 * @var boolean $unavailable    Whether Mothership cannot serve the plugin here.
 */

defined('ABSPATH') || exit;

$button_action = $is_installed ? 'activate' : 'install';
$button_label  = $is_installed
    ? __('Activate Membership MCP', 'memberpress')
    : __('Install Membership MCP', 'memberpress');
// Only someone who may install (or activate) plugins gets the button, and for them the page starts it on its own.
$can_act      = current_user_can($is_installed ? 'activate_plugins' : 'install_plugins');
$supports_php = MeprMembershipMcpCtrl::supports_php(PHP_VERSION);

// One <picture>: the webp at 1x and 2x, the png as the fallback.
$picture = static function (string $name, int $width, int $height, string $alt): void {
    $url = MEPR_IMAGES_URL . '/membership-mcp/' . $name;
    ?>
    <picture>
        <source type="image/webp"
            srcset="<?php echo esc_url($url . '-1x.webp'); ?> 1x, <?php echo esc_url($url . '-2x.webp'); ?> 2x">
        <img src="<?php echo esc_url($url . '-1x.png'); ?>"
            srcset="<?php echo esc_url($url . '-2x.png'); ?> 2x"
            width="<?php echo (int) $width; ?>" height="<?php echo (int) $height; ?>" alt="<?php echo esc_attr($alt); ?>">
    </picture>
    <?php
};
?>

<div class="wrap">

    <div class="mepr-sister-plugin mepr-sister-plugin-membership-mcp">

        <div class="mepr-sister-plugin-image mepr-mcp-logos">
            <?php $picture('toprow', 373, 28, __('MemberPress and Membership MCP', 'memberpress')); ?>
        </div>

        <div class="mepr-sister-plugin-title">
            <?php esc_html_e('Ask your AI. Your site answers.', 'memberpress'); ?>
        </div>

        <div class="mepr-sister-plugin-description">
            <?php
            esc_html_e(
                'Connect MemberPress to the Claude, ChatGPT or Cursor you already use, and ask about members, renewals, failed payments and coupons in plain English.', // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string.
                'memberpress'
            );
            ?>
        </div>

        <div class="mepr-sister-plugin-info mepr-clearfix">
            <div class="mepr-sister-plugin-info-image">
                <div class="mepr-mcp-hero">
                    <?php $picture('hero', 340, 108, ''); ?>
                </div>
                <div class="mepr-sister-plugin-step mepr-sister-plugin-step-current mepr-clearfix"
                    <?php if ($supports_php && $can_act) : // Only the card with a button moves on to Connect. ?>
                    data-connect-title="<?php esc_attr_e('Connect your site', 'memberpress'); ?>"
                    data-connect-label="<?php esc_attr_e('Connect', 'memberpress'); ?>"
                    <?php endif; ?>
                >
                    <div class="mepr-sister-plugin-step-left">
                        <div class="mepr-sister-plugin-step-number">1</div>
                    </div>
                    <div class="mepr-sister-plugin-step-detail">
                        <div class="mepr-sister-plugin-step-title">
                            <?php if ($is_installed) : // Installed but not active. ?>
                                <?php esc_html_e('Activate Membership MCP, then connect your site', 'memberpress'); ?>
                            <?php else : // Not installed. ?>
                                <?php esc_html_e('Install Membership MCP, then connect your site', 'memberpress'); ?>
                            <?php endif; ?>
                        </div>
                        <?php if (!$supports_php) : ?>
                            <div class="notice notice-warning inline">
                                <p>
                                    <?php
                                    printf(
                                        // Translators: %1$s: the PHP version the plugin needs, %2$s: the site's PHP version.
                                        esc_html__('Membership MCP needs PHP %1$s or newer. This site runs PHP %2$s. Ask your host to update PHP, then come back to install it.', 'memberpress'), // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string.
                                        esc_html(MeprMembershipMcpCtrl::MIN_PHP),
                                        esc_html(PHP_VERSION)
                                    );
                                    ?>
                                </p>
                            </div>
                        <?php elseif (!$can_act) : ?>
                            <div class="notice notice-info inline">
                                <p>
                                    <?php if ($is_installed) : ?>
                                        <?php esc_html_e('Ask a site administrator who can activate plugins to activate Membership MCP.', 'memberpress'); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string. ?>
                                    <?php else : ?>
                                        <?php esc_html_e('Ask a site administrator who can install plugins to install Membership MCP.', 'memberpress'); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string. ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                        <?php else : ?>
                        <div class="mepr-sister-plugin-step-button">
                          <button
                            type="button"
                            class="mepr-feature-plugin button button-primary button-hero"
                            data-action="<?php echo esc_attr($button_action); ?>"
                            data-slug="<?php echo esc_attr($plugin); ?>"
                            data-plugin="<?php echo esc_attr($main_file); ?>"
                            data-name="<?php echo esc_attr($name); ?>"
                            data-redirect="<?php echo esc_url($redirect_url); ?>"
                            <?php if ($auto) : ?>
                            data-auto="1"
                            <?php endif; ?>
                          >
                            <?php echo esc_html($button_label); ?>
                          </button>
                            <?php if ($auto) : ?>
                          <button
                            type="button"
                            class="mepr-feature-plugin-dismiss button-link"
                            data-nonce="<?php echo esc_attr(wp_create_nonce(MeprMembershipMcpCtrl::DISMISS_ACTION)); ?>"
                          >
                                <?php esc_html_e('No thanks', 'memberpress'); ?>
                          </button>
                            <?php endif; ?>
                        </div>
                            <?php if ($unavailable) : ?>
                        <div class="mepr-feature-plugin-notice notice inline notice-error">
                            <p>
                                <?php esc_html_e('Membership MCP can\'t be downloaded on this site right now, so it won\'t install on its own. Check that your MemberPress license is active, or wait a few minutes, then try the button.', 'memberpress'); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable string. ?>
                            </p>
                        </div>
                            <?php else : ?>
                        <div class="mepr-feature-plugin-notice notice inline" style="display:none;"><p></p></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="mepr-sister-plugin-info-features">
                <?php
                $features = [
                    __('Who canceled this month, and on which plan?', 'memberpress'),
                    __('Who had a failed payment this week? Draft them a note to update their card.', 'memberpress'),
                    __('Make a LAUNCH20 code: 20% off Monthly and Annual, ending Nov 30.', 'memberpress'),
                    __('How did September compare with August?', 'memberpress'),
                    __('Free to start, no card needed', 'memberpress'),
                    __('Free with MemberPress: 50 actions a day', 'memberpress'),
                ];
                ?>
                <ul>
                    <?php foreach ($features as $feature) : ?>
                        <li><img src="<?php echo esc_url(MEPR_IMAGES_URL . '/Check_Mark_Green.svg'); ?>" alt=""><?php echo esc_html($feature); ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="mepr-mcp-note">
                    <a href="https://membershipmcp.ai/what-you-can-do/"
                        target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('See what you can ask', 'memberpress'); ?>
                    </a>
                </p>
            </div>
        </div>

    </div>
</div>
