import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import Edit from './edit';

/**
 * MemberPress Currency Switcher block.
 *
 * Server-side rendered via MeprBlocksCtrl::render_currency_switcher_block().
 * The editor shows a live preview via ServerSideRender (see ./edit.js), matching
 * the ReadyLaunch profile-menu block.
 */
registerBlockType('memberpress/currency-switcher', {
  title: __('Currency Switcher', 'memberpress'),
  icon: 'money-alt',
  category: 'memberpress',
  description: __('Displays the MemberPress currency switcher (shown when more than one currency is enabled).', 'memberpress'),
  keywords: [__('currency', 'memberpress'), __('switcher', 'memberpress'), __('money', 'memberpress')],
  supports: {
    customClassName: false,
    html: false,
  },
  attributes: {},
  edit: Edit,
  save: function () {
    return null; // Server-side rendered.
  },
});
