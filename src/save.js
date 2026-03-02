/**
 * MeTransfer block – save: output inner blocks (Heading, Paragraph, Button).
 *
 * @package MeTransfer
 */

import { InnerBlocks } from '@wordpress/block-editor';

export default function Save() {
	return <InnerBlocks.Content />;
}
