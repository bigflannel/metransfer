<?php
/**
 * Secure download by token: validate token and serve file(s).
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generate download URL and serve file when requested.
 */
class Download_Handler {

	private const QUERY_VAR = 'metransfer_download';

	/**
	 * Register rewrite rule and query var for download links.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_download' ), 1 );
	}

	/**
 * Add rewrite rule: /metransfer-download/<token> or ?metransfer_download=<token>.
 */
	public static function add_rewrite_rule(): void {
		add_rewrite_rule(
			'metransfer-download/([a-f0-9]+)/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	/**
	 * Register query var.
	 *
	 * @param array<string> $vars Query vars.
	 * @return array<string>
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Output download URL for a token.
	 *
	 * @param string $token Transfer token.
	 * @return string URL to download (no login required).
	 */
	public static function get_download_url( string $token ): string {
		return home_url( '/metransfer-download/' . $token . '/' );
	}

	/**
	 * Handle request: if our query var is set, validate token and serve file.
	 */
	public static function handle_download(): void {
		$token = get_query_var( self::QUERY_VAR );
		if ( empty( $token ) ) {
			return;
		}

		$data = Transfer_Store::get( $token );
		if ( $data === null ) {
			wp_die(
				esc_html__( 'This download link is invalid or has expired.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 404 )
			);
		}

		$files = $data['files'];
		if ( count( $files ) === 1 ) {
			$display_name = isset( $files[0]['original_name'] ) && $files[0]['original_name'] !== '' ? $files[0]['original_name'] : $files[0]['name'];
			self::serve_file( $files[0]['path'], $display_name );
			exit;
		}

		self::serve_files_as_zip( $files );
		exit;
	}

	/**
	 * Disallowed file extensions for download (executable / script types).
	 * Applied regardless of what was allowed at upload; defense-in-depth so
	 * we never serve these even if stored (e.g. via another plugin's upload_mimes).
	 *
	 * @return array<string>
	 */
	private static function get_disallowed_extensions(): array {
		return array( 'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'bat', 'sh' );
	}

	/**
	 * Whether a filename is allowed for download (not executable type).
	 *
	 * @param string $filename Original filename.
	 * @return bool
	 */
	private static function is_allowed_filename( string $filename ): bool {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		return ! in_array( $ext, self::get_disallowed_extensions(), true );
	}

	/**
	 * Serve multiple files as a single ZIP download.
	 *
	 * @param array<int, array{path: string, name: string, original_name?: string}> $files File list from Transfer_Store.
	 */
	private static function serve_files_as_zip( array $files ): void {
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die(
				esc_html__( 'ZIP download is not available on this server.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 503 )
			);
		}

		$temp_dir = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$temp_dir = rtrim( $temp_dir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$zip_path = $temp_dir . 'metransfer-' . wp_rand() . '-' . time() . '.zip';

		$zip = new \ZipArchive();
		if ( $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) !== true ) {
			wp_die(
				esc_html__( 'Could not create download archive.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 500 )
			);
		}

		$added = 0;
		foreach ( $files as $file ) {
			$path         = $file['path'] ?? '';
			$stored_name  = $file['name'] ?? '';
			$display_name = isset( $file['original_name'] ) && $file['original_name'] !== '' ? $file['original_name'] : $stored_name;
			if ( $path === '' || $stored_name === '' ) {
				continue;
			}
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			if ( ! self::is_allowed_filename( $stored_name ) ) {
				continue;
			}
			$zip_name = \sanitize_file_name( $display_name );
			if ( $zip_name === '' ) {
				$zip_name = 'file-' . ( $added + 1 );
			}
			if ( $zip->locateName( $zip_name ) !== false ) {
				$zip_name = pathinfo( $zip_name, PATHINFO_FILENAME ) . '-' . ( $added + 1 ) . ( pathinfo( $zip_name, PATHINFO_EXTENSION ) ? '.' . pathinfo( $zip_name, PATHINFO_EXTENSION ) : '' );
			}
			$zip->addFile( $path, $zip_name );
			$added++;
		}
		$zip->close();

		if ( $added === 0 ) {
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			wp_die(
				esc_html__( 'No files available to download.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 404 )
			);
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="transfer-files.zip"' );
		header( 'Content-Length: ' . (string) filesize( $zip_path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-cache' );
		readfile( $zip_path );
		unlink( $zip_path );
		exit;
	}

	/**
	 * Serve a single file with safe headers (no execution).
	 *
	 * @param string $file_path Absolute path to file.
	 * @param string $filename  Original filename for Content-Disposition.
	 */
	private static function serve_file( string $file_path, string $filename ): void {
		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			wp_die(
				esc_html__( 'File not found.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 404 )
			);
		}

		if ( ! self::is_allowed_filename( $filename ) ) {
			wp_die(
				esc_html__( 'This file type cannot be downloaded.', 'metransfer' ),
				esc_html__( 'Download error', 'metransfer' ),
				array( 'response' => 403 )
			);
		}

		$mime = wp_check_filetype( $filename, null )['type'] ?? 'application/octet-stream';
		$safe_name = sanitize_file_name( $filename );

		// Force download (attachment) and nosniff to reduce execution/display risks.
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
		header( 'Content-Length: ' . (string) filesize( $file_path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-cache' );
		readfile( $file_path );
		exit;
	}
}

Download_Handler::init();
