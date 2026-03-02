<?php
/**
 * REST API routes for upload and transfer creation.
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', __NAMESPACE__ . '\\register_rest_routes' );

/**
 * Permission callback: require a valid wp_rest nonce so form data is never processed without a nonce.
 * Frontend sends X-WP-Nonce (from wp_create_nonce( 'wp_rest' )) in the request header.
 *
 * @param \WP_REST_Request $request Request.
 * @return bool True if nonce present and valid.
 */
function rest_permission_require_nonce( \WP_REST_Request $request ): bool {
	$nonce = $request->get_header( 'X-WP-Nonce' );
	return $nonce !== null && $nonce !== '' && \wp_verify_nonce( $nonce, 'wp_rest' ) !== false;
}

/**
 * Register REST routes for MeTransfer.
 */
function register_rest_routes(): void {
	register_rest_route( 'metransfer/v1', '/request-code', array(
		'methods'             => 'POST',
		'permission_callback' => __NAMESPACE__ . '\\rest_permission_require_nonce',
		'callback'            => __NAMESPACE__ . '\\rest_request_code',
		'args'                => array(
			'email' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_email',
			),
		),
	) );

	register_rest_route( 'metransfer/v1', '/verify-code', array(
		'methods'             => 'POST',
		'permission_callback' => __NAMESPACE__ . '\\rest_permission_require_nonce',
		'callback'            => __NAMESPACE__ . '\\rest_verify_code',
		'args'                => array(
			'email' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_email',
			),
			'code'  => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		),
	) );

	register_rest_route( 'metransfer/v1', '/upload', array(
		'methods'             => 'POST',
		'permission_callback' => __NAMESPACE__ . '\\rest_permission_require_nonce',
		'callback'            => __NAMESPACE__ . '\\rest_upload',
		'args'                => array(
			'recipient_email'     => array(
				'type'              => 'string',
				'format'            => 'email',
				'required'          => false,
				'sanitize_callback' => 'sanitize_email',
			),
			'upload_token'        => array(
				'type'     => 'string',
				'required' => false,
			),
			'notification_emails'  => array(
				'type'     => 'string',
				'required' => false,
			),
			'sender_name'         => array(
				'type'     => 'string',
				'required' => false,
			),
			'transfer_title'      => array(
				'type'     => 'string',
				'required' => false,
			),
			'description'        => array(
				'type'     => 'string',
				'required' => false,
			),
		),
	) );
}

/**
 * Parse notification_emails string (comma or newline separated) into array of valid emails.
 * Returns null if empty so caller can use site default.
 *
 * @param string $raw Raw string from block attribute.
 * @return array<string>|null List of valid email addresses, or null if none.
 */
function parse_notification_emails( string $raw ): ?array {
	$raw = trim( $raw );
	if ( $raw === '' ) {
		return null;
	}
	$parts = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
	$emails = array();
	foreach ( $parts as $part ) {
		$email = sanitize_email( trim( $part ) );
		if ( $email !== '' && is_email( $email ) ) {
			$emails[] = $email;
		}
	}
	return $emails ? $emails : null;
}

/**
 * REST handler: request verification code for anonymous upload.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_request_code( \WP_REST_Request $request ) {
	$email = $request->get_param( 'email' );
	$email = is_string( $email ) ? trim( $email ) : '';
	$result = Anonymous_Verify::request_code( $email );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return new \WP_REST_Response( array( 'success' => true ), 200 );
}

/**
 * REST handler: verify code and return upload token.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_verify_code( \WP_REST_Request $request ) {
	$email = $request->get_param( 'email' );
	$code  = $request->get_param( 'code' );
	$email = is_string( $email ) ? trim( $email ) : '';
	$code  = is_string( $code ) ? trim( $code ) : '';
	$result = Anonymous_Verify::verify_code( $email, $code );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return new \WP_REST_Response( $result, 200 );
}

/**
 * REST handler: accept file upload, create transfer, send email.
 * Expects multipart/form-data with 'file' or 'files[]'.
 * If user can manage_options and recipient_email provided, send to recipient; else notify admin.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_upload( \WP_REST_Request $request ) {
	// Auth: either admin (manage_options) or anonymous with a valid upload_token from verify-code.
	$can_send       = current_user_can( 'manage_options' );
	$verified_email = null;
	$recipient      = $request->get_param( 'recipient_email' );
	$recipient      = is_string( $recipient ) ? trim( $recipient ) : '';

	// Anonymous users must provide a valid upload_token (from verify-code).
	if ( ! $can_send ) {
		$upload_token   = $request->get_param( 'upload_token' );
		$upload_token   = is_string( $upload_token ) ? trim( $upload_token ) : '';
		$verified_email = Anonymous_Verify::validate_upload_token( $upload_token );
		if ( $verified_email === null ) {
			return new \WP_Error(
				'upload_unauthorized',
				__( 'Please enter your email and verification code first to unlock the upload form.', 'metransfer' ),
				array( 'status' => 401 )
			);
		}
	}

	$files = $request->get_file_params();
	if ( empty( $files ) ) {
		return new \WP_Error( 'no_files', __( 'No files in request.', 'metransfer' ), array( 'status' => 400 ) );
	}

	// Normalize: sometimes key is 'file', sometimes 'files'.
	$file_param = isset( $files['file'] ) ? $files['file'] : ( isset( $files['files'] ) ? $files['files'] : null );
	if ( $file_param === null ) {
		return new \WP_Error( 'no_files', __( 'No file field in request.', 'metransfer' ), array( 'status' => 400 ) );
	}

	$handled = Upload_Handler::handle( $file_param );
	if ( is_wp_error( $handled ) ) {
		return new \WP_Error(
			$handled->get_error_code(),
			$handled->get_error_message(),
			array( 'status' => 400 )
		);
	}

	$file_names = array_map( function ( $f ) {
		return isset( $f['original_name'] ) && $f['original_name'] !== '' ? $f['original_name'] : ( $f['name'] ?? '' );
	}, $handled );
	$send_to_recipient = $can_send && $recipient !== '' && is_email( $recipient );

	$token = Transfer_Store::create( $handled, $send_to_recipient ? $recipient : null );

	$sender_name    = $request->get_param( 'sender_name' );
	$transfer_title = $request->get_param( 'transfer_title' );
	$description    = $request->get_param( 'description' );
	$sender_name    = is_string( $sender_name ) ? trim( $sender_name ) : '';
	$transfer_title = is_string( $transfer_title ) ? trim( $transfer_title ) : '';
	$description    = is_string( $description ) ? trim( $description ) : '';
	$sender_email   = ( is_string( $verified_email ) && $verified_email !== '' ) ? $verified_email : '';

	// For send flow, use current user as sender (name/email) for the email intro so recipient sees "Name [email]".
	if ( $send_to_recipient ) {
		$current = \wp_get_current_user();
		$user_email = ( $current && is_string( $current->user_email ) && $current->user_email !== '' && \is_email( $current->user_email ) ) ? $current->user_email : '';
		if ( $user_email !== '' ) {
			$sender_email = $user_email;
			if ( $sender_name === '' && $current && trim( (string) $current->display_name ) !== '' ) {
				$sender_name = $current->display_name;
			}
		}
	}

	Transfer_CPT::create_post(
		$token,
		$handled,
		$send_to_recipient ? $recipient : null,
		$send_to_recipient ? Transfer_CPT::TYPE_SEND : Transfer_CPT::TYPE_RECEIVE,
		$sender_name,
		$transfer_title,
		$description,
		$sender_email
	);

	if ( $send_to_recipient ) {
		Email_Sender::send_to_recipient( $token, $recipient, $file_names, $transfer_title, $description, $sender_name, $sender_email );
	} else {
		$notification_emails_raw = $request->get_param( 'notification_emails' );
		$notification_emails_raw = is_string( $notification_emails_raw ) ? trim( $notification_emails_raw ) : '';
		$recipients = parse_notification_emails( $notification_emails_raw );
		Email_Sender::notify_admin( $token, $file_names, $recipients, $transfer_title, $description, $sender_name, $sender_email );
	}

	$download_url = Download_Handler::get_download_url( $token );

	return new \WP_REST_Response( array(
		'token'        => $token,
		'download_url' => $download_url,
		'sent_to'      => $send_to_recipient ? $recipient : null,
		'files'        => $file_names,
	), 201 );
}
