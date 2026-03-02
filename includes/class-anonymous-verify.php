<?php
/**
 * Anonymous visitor verification: email code request and verify.
 * Used so anonymous users must enter email, receive a code, then can upload.
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generate, store, and verify one-time codes; issue upload tokens.
 */
class Anonymous_Verify {

	private const CODE_TRANSIENT_PREFIX = 'metransfer_code_';
	private const TOKEN_TRANSIENT_PREFIX = 'metransfer_upload_token_';
	private const CODE_EXPIRY_SECONDS   = 900;   // 15 minutes
	private const TOKEN_EXPIRY_SECONDS  = 600;   // 10 minutes
	private const CODE_LENGTH           = 6;

	/**
	 * Request a code for the given email: generate, store, send email.
	 *
	 * @param string $email Recipient email.
	 * @return true|\WP_Error True on success.
	 */
	public static function request_code( string $email ): bool|\WP_Error {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'metransfer' ), array( 'status' => 400 ) );
		}

		$code = self::generate_code();
		$key  = self::CODE_TRANSIENT_PREFIX . md5( strtolower( $email ) );
		set_transient( $key, array( 'code' => $code, 'email' => $email ), self::CODE_EXPIRY_SECONDS );

		$sent = Email_Sender::send_verification_code( $email, $code );
		if ( ! $sent ) {
			return new \WP_Error(
				'email_failed',
				__( 'We could not send the code. The server may not be configured to send email (check SMTP or use an SMTP plugin). For development you can add a filter to log the code instead.', 'metransfer' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Verify email + code and return an upload token for the session.
	 *
	 * @param string $email Email address.
	 * @param string $code  Code from email.
	 * @return array{upload_token: string}|\WP_Error Associative array with upload_token on success.
	 */
	public static function verify_code( string $email, string $code ): array|\WP_Error {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Invalid email address.', 'metransfer' ), array( 'status' => 400 ) );
		}

		$code = preg_replace( '/\s+/', '', $code );
		if ( strlen( $code ) !== self::CODE_LENGTH || ! ctype_digit( $code ) ) {
			return new \WP_Error( 'invalid_code', __( 'Please enter the 6-digit code from your email.', 'metransfer' ), array( 'status' => 400 ) );
		}

		$key  = self::CODE_TRANSIENT_PREFIX . md5( strtolower( $email ) );
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) || ( $stored['code'] ?? '' ) !== $code || ( $stored['email'] ?? '' ) !== $email ) {
			return new \WP_Error( 'invalid_code', __( 'The code is incorrect or has expired. Please request a new code.', 'metransfer' ), array( 'status' => 400 ) );
		}

		delete_transient( $key );

		$upload_token = bin2hex( random_bytes( 16 ) );
		$token_key = self::TOKEN_TRANSIENT_PREFIX . $upload_token;
		set_transient( $token_key, $email, self::TOKEN_EXPIRY_SECONDS );

		return array( 'upload_token' => $upload_token );
	}

	/**
	 * Validate upload token and return associated email (or null if invalid).
	 *
	 * @param string $upload_token Token from verify_code.
	 * @return string|null Email if valid, null otherwise.
	 */
	public static function validate_upload_token( string $upload_token ): ?string {
		if ( $upload_token === '' ) {
			return null;
		}
		$key = self::TOKEN_TRANSIENT_PREFIX . $upload_token;
		$email = get_transient( $key );
		return is_string( $email ) && is_email( $email ) ? $email : null;
	}

	/**
	 * Generate a numeric code of CODE_LENGTH digits.
	 *
	 * @return string
	 */
	private static function generate_code(): string {
		$max = (int) str_repeat( '9', self::CODE_LENGTH );
		$num = random_int( 0, $max );
		return str_pad( (string) $num, self::CODE_LENGTH, '0', STR_PAD_LEFT );
	}
}
