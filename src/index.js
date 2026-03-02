/**
 * MeTransfer block – editor entry.
 *
 * @package MeTransfer
 */

import { registerBlockType } from '@wordpress/blocks';
import Edit from './edit';
import Save from './save';
import { StaticNoteEdit, StaticNoteSave } from './static-note';
import './editor.css';

// Deprecation: blocks saved with no inner content (old dynamic save) or old attributes.
const deprecated = [
	{
		attributes: {
			notificationEmails: { type: 'string', default: '' },
			title: { type: 'string', default: '' },
			dropzoneLabel: { type: 'string', default: '' },
			buttonLabel: { type: 'string', default: '' },
		},
		save: () => null,
		migrate( attributes, innerBlocks ) {
			// Keep notificationEmails; drop title/dropzoneLabel/buttonLabel (now in inner blocks).
			return {
				notificationEmails: attributes.notificationEmails || '',
			};
		},
	},
];

registerBlockType( 'metransfer/transfer', {
	edit: Edit,
	save: Save,
	deprecated,
} );

registerBlockType( 'metransfer/static-note', {
	title: 'MeTransfer note',
	description: 'Static editor-only note (not editable).',
	category: 'widgets',
	parent: [ 'metransfer/transfer' ],
	attributes: {
		text: { type: 'string', default: '' },
		noteClass: { type: 'string', default: '' },
	},
	edit: StaticNoteEdit,
	save: StaticNoteSave,
	supports: {
		inserter: false,
		reusable: false,
	},
} );
