<?php
/**
 * File upload handling: validate and store in wp-content/uploads/metransfer.
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle uploads with WordPress APIs and store under uploads/metransfer.
 *
 * Security: Upload acceptance is governed by WordPress's allowed MIME types
 * (get_allowed_mime_types(), filterable via upload_mimes). We do not allowlist
 * or blocklist extensions here; wp_handle_upload() rejects disallowed types.
 * Stored files are never served by direct URL—only via Download_Handler with
 * token validation; download layer additionally blocks executable extensions.
 */
class Upload_Handler {

	private const UPLOAD_SUBDIR = 'metransfer';

	/**
	 * Handle uploaded files and return file info for Transfer_Store.
	 * Uses is_uploaded_file() to ensure only real uploads are processed; paths are not trusted.
	 *
	 * @param array<string, mixed> $files From $_FILES (e.g. 'file' or 'files').
	 * @return array<int, array{path: string, name: string, original_name?: string}>|WP_Error Array of { path, name (stored), original_name } or WP_Error on failure.
	 */
	public static function handle( array $files ) {
		// wp_handle_upload() lives in wp-admin/includes/file.php, which is not loaded during REST requests.
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$upload_overrides = array(
			'test_form'                => false,
			'unique_filename_callback' => array( __CLASS__, 'unique_filename' ),
		);

		\add_filter( 'upload_dir', array( __CLASS__, 'upload_dir' ) );

		$result_files = array();

		// Support single file or multiple (files[name][], files[type][], etc.).
		$to_process = self::normalize_files_array( $files );
		foreach ( $to_process as $file ) {
			// Only accept actual HTTP uploads; prevents path injection / local file inclusion.
			if ( empty( $file['tmp_name'] ) || ! \is_uploaded_file( $file['tmp_name'] ) ) {
				continue;
			}
			$original_name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
			$upload = \wp_handle_upload( $file, $upload_overrides );
			if ( isset( $upload['error'] ) ) {
				\remove_filter( 'upload_dir', array( __CLASS__, 'upload_dir' ) );
				return new \WP_Error( 'upload_error', $upload['error'] );
			}
			$stored_basename = \wp_basename( $upload['file'] );
			$result_files[] = array(
				'path'          => $upload['file'],
				'name'          => $stored_basename,
				'original_name' => $original_name !== '' ? $original_name : $stored_basename,
			);
		}

		\remove_filter( 'upload_dir', array( __CLASS__, 'upload_dir' ) );

		if ( empty( $result_files ) ) {
			return new \WP_Error( 'no_files', \__( 'No valid files to upload.', 'metransfer' ) );
		}

		return $result_files;
	}

	/**
	 * Custom upload dir: wp-content/uploads/metransfer/YYYY/MM.
	 *
	 * @param array<string, string> $uploads Default upload dir args.
	 * @return array<string, string>
	 */
	public static function upload_dir( array $uploads ): array {
		$subdir = '/' . self::UPLOAD_SUBDIR . '/' . gmdate( 'Y/m' );
		$uploads['subdir'] = $subdir;
		$uploads['path']   = $uploads['basedir'] . $subdir;
		$uploads['url']    = $uploads['baseurl'] . $subdir;
		return $uploads;
	}

	/**
	 * Unique filename to avoid collisions.
	 *
	 * @param string $dir  Directory path.
	 * @param string $name Original filename.
	 * @param string $ext  Extension.
	 * @return string
	 */
	public static function unique_filename( string $dir, string $name, string $ext ): string {
		return \sanitize_file_name( $name ) . '-' . \wp_generate_password( 6, false ) . $ext;
	}

	/**
	 * Normalize $_FILES into a list of file entries.
	 *
	 * @param array<string, mixed> $files Raw $_FILES.
	 * @return array<int, array{name: string, type: string, tmp_name: string, error: int, size: int}>
	 */
	private static function normalize_files_array( array $files ): array {
		$out = array();
		if ( isset( $files['name'] ) && is_string( $files['name'] ) ) {
			$out[] = array(
				'name'     => $files['name'],
				'type'     => $files['type'] ?? '',
				'tmp_name' => $files['tmp_name'] ?? '',
				'error'    => (int) ( $files['error'] ?? 0 ),
				'size'     => (int) ( $files['size'] ?? 0 ),
			);
			return $out;
		}
		if ( isset( $files['name'] ) && is_array( $files['name'] ) ) {
			foreach ( array_keys( $files['name'] ) as $i ) {
				$out[] = array(
					'name'     => $files['name'][ $i ] ?? '',
					'type'     => $files['type'][ $i ] ?? '',
					'tmp_name' => $files['tmp_name'][ $i ] ?? '',
					'error'    => (int) ( $files['error'][ $i ] ?? 0 ),
					'size'     => (int) ( $files['size'][ $i ] ?? 0 ),
				);
			}
		}
		return $out;
	}
}
