const { registerBlockType } = wp.blocks;
const { __ } = wp.i18n;

/**
 * MemberPress Cart block.
 *
 * Renders the cart page on the frontend.
 * Server-side rendered via MeprBlocksCtrl::render_cart_block().
 * The editor shows a simple placeholder so the block is recognisable.
 */
registerBlockType('memberpress/cart', {
  title: __('Cart', 'memberpress'),
  icon: 'cart',
  category: 'memberpress',
  description: __('Displays the MemberPress shopping cart with line items, quantities, and totals.', 'memberpress'),
  keywords: [__('cart', 'memberpress'), __('shopping', 'memberpress'), __('checkout', 'memberpress')],
  supports: {
    customClassName: false,
    html: false,
  },
  attributes: {},
  edit: function () {
    return wp.element.createElement(
      'div',
      { className: 'mepr-cart-block-preview', style: { display: 'flex', alignItems: 'center', gap: '8px', padding: '8px', border: '1px dashed #ccc', borderRadius: '4px' } },
      wp.element.createElement('span', { className: 'dashicons dashicons-cart', style: { fontSize: '20px' } }),
      wp.element.createElement('span', null, __('Cart (renders on frontend)', 'memberpress'))
    );
  },
  save: function () {
    return null; // Server-side rendered.
  },
});
