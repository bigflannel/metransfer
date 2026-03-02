/**
 * MeTransfer block – editor component.
 * Uses InnerBlocks: outer Group (stack) with heading, two Columns rows (drop zone + file list; transfer details + recipient + send).
 *
 * @package WPTransfer
 */

import { useBlockProps, InspectorControls, InnerBlocks } from '@wordpress/block-editor';
import { PanelBody, TextareaControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const stackLayout = { type: 'flex', flexWrap: 'nowrap', orientation: 'vertical' };

const dropZoneGroup = [
	'core/group',
	{
		className: 'metransfer-dropzone',
		style: {
			spacing: {
				padding: {
					top: '24px',
					right: '24px',
					bottom: '24px',
					left: '24px',
				},
			},
			border: {
				width: '2px',
				style: 'dashed',
				color: '#cccccc',
			},
			dimensions: {
				minHeight: '140px',
			},
		},
		layout: { type: 'constrained' },
	},
	[
		[
			'core/paragraph',
			{
				content: __( 'Drop files here or click to choose.', 'metransfer' ),
				className: 'metransfer-dropzone-label',
			},
		],
	],
];

const fileListContainer = [
	'core/group',
	{
		className: 'metransfer-file-list-container',
		layout: stackLayout,
	},
	[
		[
			'core/paragraph',
			{
				content: __( 'Files to Upload', 'metransfer' ),
				className: 'metransfer-file-list-placeholder',
			},
		],
	],
];

const fieldGroup = ( fieldClass, labelContent, placeholderContent ) => [
	'core/group',
	{
		className: 'metransfer-field ' + fieldClass,
		layout: stackLayout,
	},
	[
		[ 'core/paragraph', { content: labelContent, className: 'metransfer-label' } ],
		[ 'core/paragraph', { content: placeholderContent, className: 'metransfer-placeholder' } ],
	],
];

const recipientFieldGroup = [
	'core/group',
	{
		className: 'metransfer-field metransfer-field-recipient',
		layout: stackLayout,
	},
	[
		[ 'core/paragraph', { content: __( 'Recipient Email', 'metransfer' ), className: 'metransfer-label' } ],
		[ 'core/paragraph', { content: 'email@example.com', className: 'metransfer-placeholder' } ],
	],
];

/* Gate block: no inline style here so front end has no box; editor gets grey box from editor.css */
const gateBlock = [
	'core/group',
	{
		className: 'metransfer-gate-block',
		layout: stackLayout,
	},
	[
		[
			'metransfer/static-note',
			{
				text: __( 'This email verification gate is only displayed to non-logged in users.', 'metransfer' ),
				noteClass: 'metransfer-gate-editor-note',
				lock: { move: true, remove: true },
			},
		],
		[
			'core/paragraph',
			{
				content: __( 'To send files to the site owner, enter your email below. We’ll send you a verification code to enter here.', 'metransfer' ),
			},
		],
		fieldGroup( 'metransfer-field-gate-email', __( 'Your email address', 'metransfer' ), 'email@example.com' ),
		[
			'core/buttons',
			{ className: 'metransfer-gate-send-code' },
			[
				[
					'core/button',
					{
						text: __( 'Send me a code', 'metransfer' ),
						url: '',
						lock: { move: true, remove: true },
					},
				],
			],
		],
		[
			'core/group',
			{
				className: 'metransfer-gate-code-step',
				layout: stackLayout,
			},
			[
				fieldGroup( 'metransfer-field-gate-code', __( 'Verification code', 'metransfer' ), '000000' ),
				[
					'core/buttons',
					{ className: 'metransfer-gate-verify' },
					[
						[
							'core/button',
							{
								text: __( 'Verify', 'metransfer' ),
								url: '',
								lock: { move: true, remove: true },
							},
						],
					],
				],
			],
		],
	],
];

/* On-page notification (editor-only): same box style as gate/recipient; static note + editable heading placeholder. */
const notificationEditorBlock = [
	'core/group',
	{
		className: 'metransfer-notification-editor',
		layout: stackLayout,
	},
	[
		[
			'metransfer/static-note',
			{
				text: __( 'On-page notification is displayed after a submission.', 'metransfer' ),
				noteClass: 'metransfer-notification-editor-note',
				lock: { move: true, remove: true },
			},
		],
		[
			'core/heading',
			{
				level: 2,
				content: __( 'Amend notification text in block settings', 'metransfer' ),
				className: 'metransfer-notification-placeholder',
			},
		],
	],
];

const TEMPLATE = [
	[
		'core/group',
		{
			className: 'metransfer-layout',
			layout: { type: 'default' },
		},
		[
			[
				'core/heading',
				{
					level: 2,
					content: __( 'Transfer files', 'metransfer' ),
					className: 'metransfer-title',
				},
			],
			gateBlock,
			[
				'core/columns',
				{},
				[
					[
						'core/column',
						{ width: '50%' },
						[
							[
								'core/group',
								{ layout: { type: 'constrained' } },
								[ dropZoneGroup ],
							],
						],
					],
					[
						'core/column',
						{ width: '50%' },
						[ fileListContainer ],
					],
				],
			],
			[
				'core/columns',
				{},
				[
					[
						'core/column',
						{ width: '50%' },
						[
							[
								'core/group',
								{ layout: stackLayout },
								[
									fieldGroup( 'metransfer-field-sender-name', __( 'Your Name', 'metransfer' ), __( 'Your name', 'metransfer' ) ),
									fieldGroup( 'metransfer-field-transfer-title', __( 'Email Title', 'metransfer' ), __( 'Title', 'metransfer' ) ),
									fieldGroup( 'metransfer-field-description', __( 'Note To Recipient', 'metransfer' ), __( 'Note', 'metransfer' ) ),
								],
							],
						],
					],
					[
						'core/column',
						{ width: '50%' },
						[
					[
						'core/group',
						{
							className: 'metransfer-recipient-column',
							layout: stackLayout,
						},
						[
									[
										'core/group',
										{
											className: 'metransfer-recipient-annotated',
											layout: stackLayout,
										},
										[
											[
												'metransfer/static-note',
												{
													text: __( 'Recipient email is only shown to logged-in users. The Send button is visible to everyone.', 'metransfer' ),
													noteClass: 'metransfer-recipient-note',
													lock: { move: true, remove: true },
												},
											],
											recipientFieldGroup,
										],
									],
									[
										'core/buttons',
										{ className: 'metransfer-submit-buttons' },
										[
											[
												'core/button',
												{
													text: __( 'Send', 'metransfer' ),
													className: 'metransfer-submit-button',
													url: '',
													lock: { move: true, remove: true },
												},
											],
										],
									],
								],
							],
						],
					],
				],
			],
			notificationEditorBlock,
		],
	],
];

export default function Edit( { attributes, setAttributes } ) {
	const {
		notificationEmails = '',
		messageSuccessSent = '',
		messageSuccessReceived = '',
		messageErrorNoFiles = '',
		messageErrorNoEmail = '',
		messageErrorGeneric = '',
	} = attributes;
	const blockProps = useBlockProps( {
		className: 'wp-block-metransfer-transfer-editor',
	} );

	return (
		<>
			<InspectorControls>
				{ typeof window.metransferUploadLimit !== 'undefined' && (
					<PanelBody title={ __( 'Transfer Limit', 'metransfer' ) } initialOpen={ true }>
						<p style={ { margin: 0, fontSize: '12px', color: '#757575' } }>
							{ __( 'Maximum upload size for this site:', 'metransfer' ) } { window.metransferUploadLimit }
						</p>
					</PanelBody>
				) }
				<PanelBody title={ __( 'Notification Emails', 'metransfer' ) } initialOpen={ true }>
					<TextareaControl
						label={ __( 'Notification email(s)', 'metransfer' ) }
						help={ __( 'When a visitor sends files, notify these addresses (one per line or comma-separated). Leave empty to use the site admin email.', 'metransfer' ) }
						value={ notificationEmails }
						onChange={ ( value ) => setAttributes( { notificationEmails: value || '' } ) }
						rows={ 3 }
						placeholder={ __( 'admin@example.com', 'metransfer' ) }
					/>
				</PanelBody>
				<PanelBody title={ __( 'On-Page Notifications', 'metransfer' ) } initialOpen={ false }>
					<p style={ { marginBottom: '12px', fontSize: '12px', color: '#757575' } }>
						{ __( 'Override the messages shown after submission or when an error occurs. Leave empty to use the default text.', 'metransfer' ) }
					</p>
					<TextareaControl
						label={ __( 'Success (files sent to recipient)', 'metransfer' ) }
						value={ messageSuccessSent }
						onChange={ ( value ) => setAttributes( { messageSuccessSent: value || '' } ) }
						rows={ 2 }
						placeholder={ __( 'Files sent! The recipient will receive an email with a download link.', 'metransfer' ) }
					/>
					<TextareaControl
						label={ __( 'Success (visitor sent to site)', 'metransfer' ) }
						value={ messageSuccessReceived }
						onChange={ ( value ) => setAttributes( { messageSuccessReceived: value || '' } ) }
						rows={ 2 }
						placeholder={ __( 'Files received! The site owner has been notified.', 'metransfer' ) }
					/>
					<TextControl
						label={ __( 'Error: No files', 'metransfer' ) }
						value={ messageErrorNoFiles }
						onChange={ ( value ) => setAttributes( { messageErrorNoFiles: value || '' } ) }
						placeholder={ __( 'Please add at least one file.', 'metransfer' ) }
					/>
					<TextControl
						label={ __( 'Error: No email', 'metransfer' ) }
						value={ messageErrorNoEmail }
						onChange={ ( value ) => setAttributes( { messageErrorNoEmail: value || '' } ) }
						placeholder={ __( 'Please enter your email address.', 'metransfer' ) }
					/>
					<TextControl
						label={ __( 'Error: Generic', 'metransfer' ) }
						value={ messageErrorGeneric }
						onChange={ ( value ) => setAttributes( { messageErrorGeneric: value || '' } ) }
						placeholder={ __( 'Something went wrong. Please try again.', 'metransfer' ) }
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<p style={ { marginBottom: '8px', color: '#757575', fontSize: '13px' } }>
					{ __( 'Edit the heading, verification gate (for visitors), drop zone, file list, transfer details, and Send button below. Use each group’s block settings for layout and styling.', 'metransfer' ) }
				</p>
				<InnerBlocks
					template={ TEMPLATE }
					templateLock="all"
					allowedBlocks={ [ 'core/heading', 'core/group', 'core/columns', 'core/column', 'core/paragraph', 'core/buttons', 'core/button', 'metransfer/static-note' ] }
				/>
			</div>
		</>
	);
}
