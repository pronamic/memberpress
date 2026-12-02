import { useBlockProps } from '@wordpress/block-editor';
import { Disabled } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';

/**
 * Live editor preview of the currency switcher via ServerSideRender, wrapped in Disabled
 * so it is not interactive in the editor (same approach as the profile-menu block).
 *
 * @return {WPElement} Element to render.
 */
export default function Edit() {
  const blockProps = useBlockProps();

  return (
    <div {...blockProps}>
      <Disabled>
        <ServerSideRender block="memberpress/currency-switcher" />
      </Disabled>
    </div>
  );
}
