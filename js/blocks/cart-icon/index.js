import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import Edit from './edit';

/**
 * MemberPress Cart Icon block.
 *
 * Renders the mini-cart icon with item-count badge on the frontend.
 * Server-side rendered via MeprBlocksCtrl::render_cart_icon_block().
 * The editor shows a live preview via ServerSideRender (see ./edit.js), matching
 * the ReadyLaunch profile-menu block.
 */
registerBlockType('memberpress/cart-icon', {
  title: __('Cart Icon', 'memberpress'),
  icon: 'cart',
  category: 'memberpress',
  description: __('Displays the MemberPress cart icon with item count badge.', 'memberpress'),
  keywords: [__('cart', 'memberpress'), __('mini-cart', 'memberpress'), __('shopping', 'memberpress')],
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
