/**
 * WordPress components that create the necessary UI elements for the block
 *
 * @see https://developer.wordpress.org/block-editor/packages/packages-components/
 */
import { InspectorControls } from "@wordpress/block-editor";
import {
  PanelBody, ToggleControl, ColorPicker, SelectControl
} from "@wordpress/components";
import { __experimentalText as Text, Disabled, Flex } from '@wordpress/components';

/**
 * React hook that is used to mark the block wrapper element.
 * It provides all the necessary props like the class name.
 *
 * @see https://developer.wordpress.org/block-editor/packages/packages-block-editor/#useBlockProps
 */
import { useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';
import { useSelect } from '@wordpress/data';

const ALLOWED_MEDIA_TYPES = ['image'];

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @see https://developer.wordpress.org/block-editor/developers/block-api/block-edit-save/#edit
 *
 * @param {Object}   props               Properties passed to the function.
 * @param {Object}   props.attributes    Available block attributes.
 * @param {Function} props.setAttributes Function that updates individual attributes.
 *
 * @return {WPElement} Element to render.
 */
export default function Edit({ attributes, setAttributes }) {
  const blockProps = useBlockProps({
    className: 'wp-block',
  });

  const { membership_id, show_title, button_highlight_color } = attributes;

  const { options, isFseContext } = useSelect((select) => {
    let memberships = window.memberpressBlocks.memberships;
    let defaultOption = [{label: __("Select Product", "memberpress"), value: ''}];
    // In the Site Editor (FSE), the block edits a template, not a single page.
    // At render time render_checkout_block() resolves the membership from the
    // queried product page, so the selection here only drives the editor preview.
    const postType = select('core/editor')?.getCurrentPostType?.();
    return {
      options: defaultOption.concat(memberships),
      isFseContext: postType === 'wp_template' || postType === 'wp_template_part',
    };
  });

  // Two unconditional calls stop the minifier merging them into __(cond ? a : b), which make-pot can't extract.
  const previewLabel = __("Product to Preview", "memberpress");
  const productLabel = __("Product", "memberpress");

  return (
    <div {...blockProps}>

      <InspectorControls>
        <PanelBody title={__("Options", "memberpress")} initialOpen={true}>

          <SelectControl
            label={isFseContext ? previewLabel : productLabel}
            value={membership_id}
            options={options}
            onChange={(val) => {
              setAttributes({ membership_id: val })
            }}
            help={isFseContext
              ? __("Used only to preview the registration form here in the editor. On the live page the product is set automatically, so you don't need to select one.", "memberpress")
              : undefined}
            __nextHasNoMarginBottom
          />

        </PanelBody>
      </InspectorControls>

      <Disabled>
        <ServerSideRender
          block="memberpress/checkout"
          attributes={{ membership_id }}
        />
      </Disabled>

    </div>
  );
}
