/**
 * MeTransfer static note – non-editable text for editor-only notes (gate note, recipient note).
 * Renders as a div, not a core/paragraph; locked in template so it can't be moved or removed.
 *
 * @package MeTransfer
 */

import { useBlockProps } from '@wordpress/block-editor';

function StaticNoteEdit( { attributes } ) {
	const { text = '', noteClass = '' } = attributes;
	const blockProps = useBlockProps( {
		className: noteClass || undefined,
		'data-metransfer-static-note': '1',
	} );
	return <div { ...blockProps }>{ text }</div>;
}

function StaticNoteSave( { attributes } ) {
	const { text = '', noteClass = '' } = attributes;
	return (
		<div className={ noteClass || undefined } data-metransfer-static-note="1">
			{ text }
		</div>
	);
}

export { StaticNoteEdit, StaticNoteSave };
