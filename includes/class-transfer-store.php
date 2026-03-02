<?php
/**
 * Transfer storage: token-based transfer records.
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Store and retrieve transfer records by token.
 * Stored in options; each token maps to file paths and metadata.
 */
class Transfer_Store {

	private const OPTION_PREFIX = 'metransfer_transfer_';
	private const TOKEN_LENGTH  = 32;
	private const EXPIRE_DAYS   = 7;

	/**
	 * Create a new transfer and return its token.
	 *
	 * @param array<int, array{path: string, name: string}> $files    Array of file info (path, name).
	 * @param string|null                                   $recipient Recipient email (send flow) or null (receive flow).
	 * @return string Token for the transfer.
	 */
	public static function create( array $files, ?string $recipient = null ): string {
		$token = self::generate_token();
		$data  = array(
			'files'     => $files,
			'recipient' => $recipient,
			'created'   => time(),
			'expires'   => time() + ( self::EXPIRE_DAYS * DAY_IN_SECONDS ),
		);
		update_option( self::OPTION_PREFIX . $token, $data, false );
		return $token;
	}

	/**
	 * Get transfer data by token.
	 *
	 * @param string $token Transfer token.
	 * @return array{files: array, recipient: string|null, created: int, expires: int}|null Transfer data or null if invalid/expired.
	 */
	public static function get( string $token ): ?array {
		if ( ! self::is_valid_token( $token ) ) {
			return null;
		}
		$data = get_option( self::OPTION_PREFIX . $token, null );
		if ( ! is_array( $data ) || empty( $data['files'] ) ) {
			return null;
		}
		if ( ! empty( $data['expires'] ) && time() > (int) $data['expires'] ) {
			return null;
		}
		return $data;
	}

	/**
	 * Rotate token: create a new token with the same files/recipient and a fresh expiry, then remove the old record.
	 * Use when resending notifications so the old link is invalid and the new link has a new time limit.
	 *
	 * @param string $old_token Existing transfer token (may be expired).
	 * @return string|null New token, or null if old token invalid or missing.
	 */
	public static function rotate_token( string $old_token ): ?string {
		if ( ! self::is_valid_token( $old_token ) ) {
			return null;
		}
		$data = get_option( self::OPTION_PREFIX . $old_token, null );
		if ( ! is_array( $data ) || empty( $data['files'] ) ) {
			return null;
		}
		$new_token = self::generate_token();
		$new_data  = array(
			'files'     => $data['files'],
			'recipient' => $data['recipient'] ?? null,
			'created'   => time(),
			'expires'   => time() + ( self::EXPIRE_DAYS * DAY_IN_SECONDS ),
		);
		update_option( self::OPTION_PREFIX . $new_token, $new_data, false );
		delete_option( self::OPTION_PREFIX . $old_token );
		return $new_token;
	}

	/**
	 * Delete transfer and optionally delete files from disk.
	 *
	 * @param string $token     Transfer token.
	 * @param bool   $delete_files Whether to delete stored files.
	 * @return bool Success.
	 */
	public static function delete( string $token, bool $delete_files = true ): bool {
		$data = self::get( $token );
		if ( $data === null ) {
			return false;
		}
		if ( $delete_files && ! empty( $data['files'] ) ) {
			foreach ( $data['files'] as $file ) {
				if ( ! empty( $file['path'] ) && is_file( $file['path'] ) ) {
					wp_delete_file( $file['path'] );
				}
			}
		}
		return delete_option( self::OPTION_PREFIX . $token );
	}

	/**
	 * Generate a secure random token.
	 *
	 * @return string
	 */
	private static function generate_token(): string {
		return bin2hex( random_bytes( self::TOKEN_LENGTH / 2 ) );
	}

	/**
	 * Validate token format.
	 *
	 * @param string $token Token string.
	 * @return bool
	 */
	private static function is_valid_token( string $token ): bool {
		return preg_match( '/^[a-f0-9]{' . self::TOKEN_LENGTH . '}$/', $token ) === 1;
	}
}
