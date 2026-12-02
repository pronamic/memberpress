const { registerBlockType } = wp.blocks;
const { __ } = wp.i18n;

/**
 * MemberPress Shop block.
 *
 * Renders the product shop grid on the frontend.
 * Server-side rendered via MeprBlocksCtrl::render_shop_block().
 * The editor shows a simple placeholder so the block is recognisable.
 */
registerBlockType('memberpress/shop', {
  title: __('Shop', 'memberpress'),
  icon: 'store',
  category: 'memberpress',
  description: __('Displays the MemberPress product shop with filters and cart integration.', 'memberpress'),
  keywords: [__('shop', 'memberpress'), __('products', 'memberpress'), __('store', 'memberpress')],
  supports: {
    customClassName: false,
    html: false,
  },
  attributes: {},
  edit: function () {
    return wp.element.createElement(
      'div',
      { className: 'mepr-shop-block-preview', style: { display: 'flex', alignItems: 'center', gap: '8px', padding: '8px', border: '1px dashed #ccc', borderRadius: '4px' } },
      wp.element.createElement('span', { className: 'dashicons dashicons-store', style: { fontSize: '20px' } }),
      wp.element.createElement('span', null, __('Shop (renders on frontend)', 'memberpress'))
    );
  },
  save: function () {
    return null; // Server-side rendered.
  },
});
