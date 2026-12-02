/**
 * WordPress components that create the necessary UI elements for the block
 *
 * @see https://developer.wordpress.org/block-editor/packages/packages-components/
 */
import { InspectorControls, RichText, MediaUpload, MediaUploadCheck, PanelColorSettings } from "@wordpress/block-editor";
import {
  PanelBody, ToggleControl, SelectControl
} from "@wordpress/components";
import { __ } from '@wordpress/i18n';

/**
 * React hook that is used to mark the block wrapper element.
 * It provides all the necessary props like the class name.
 *
 * @see https://developer.wordpress.org/block-editor/packages/packages-block-editor/#useBlockProps
 */
import { useBlockProps } from '@wordpress/block-editor';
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
  const blockProps = useBlockProps();
  const { group_id, show_title, button_highlight_color } = attributes;

  const { options, isFseContext } = useSelect((select) => {
    let groups = window.memberpressBlocks.groups;
    let defaultOption = [{label: __("Select Group", "memberpress"), value: ''}];
    // In the Site Editor (FSE), the block edits a template, not a single group
    // page. At render time render_pro_pricing_block() resolves the group from the
    // queried group page, so the selection here only drives the editor preview.
    const postType = select('core/editor')?.getCurrentPostType?.();
    return {
      options: defaultOption.concat(groups),
      isFseContext: postType === 'wp_template' || postType === 'wp_template_part',
    };
  });

  // Two unconditional calls stop the minifier merging them into __(cond ? a : b), which make-pot can't extract.
  const previewLabel = __("Group to Preview", "memberpress");
  const groupLabel = __("Group", "memberpress");

  return (
    <div {...blockProps}>

      <InspectorControls>
        <PanelBody title={__("Options", "memberpress")} initialOpen={true}>

          <SelectControl
            label={isFseContext ? previewLabel : groupLabel}
            value={group_id}
            options={options}
            onChange={(val) => {
              setAttributes({ group_id: val })
            }}
            help={isFseContext
              ? __("Used only to preview the pricing table here in the editor. On the live page the group is set automatically, so you don't need to select one.", "memberpress")
              : undefined}
            __nextHasNoMarginBottom
          />

          <ToggleControl
            label={__("Show Global Pricing Headline", "memberpress")}
            checked={show_title}
            onChange={() => setAttributes({ show_title: !show_title })}
          />

        </PanelBody>

        <PanelColorSettings
          title={__("Button Highlight Color", "memberpress")}
          colorSettings={[
            {
              value: button_highlight_color,
              onChange: (val) => setAttributes({ button_highlight_color: val }),
              label: __("Button Highlight Color", "memberpress"),
            },
          ]}
        />
      </InspectorControls>

      <ServerSideRender
        block="memberpress/pro-pricing-table"
        attributes={{ show_title, button_highlight_color, group_id }}
      />
    </div>
  );
}
