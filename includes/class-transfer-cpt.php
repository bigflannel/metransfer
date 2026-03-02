<?php
/**
 * Transfer custom post type: record every send/receive in wp-admin.
 * Stores token, recipient, type (send|receive), and file list with status (on_server|deleted).
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register Transfer CPT and provide create/delete/status helpers.
 */
class Transfer_CPT {

	const POST_TYPE   = 'metransfer_transfer';
	const META_TOKEN        = '_metransfer_token';
	const META_RECIPIENT    = '_metransfer_recipient';
	const META_TYPE         = '_metransfer_type';
	const META_FILES        = '_metransfer_files';
	const META_SENDER_NAME  = '_metransfer_sender_name';
	const META_SENDER_EMAIL = '_metransfer_sender_email';
	const META_TRANSFER_TITLE = '_metransfer_transfer_title';
	const META_DESCRIPTION  = '_metransfer_description';

	const TYPE_SEND    = 'send';
	const TYPE_RECEIVE = 'receive';
	const STATUS_ON_SERVER = 'on_server';
	const STATUS_DELETED   = 'deleted';

	/**
	 * Register the Transfer post type and admin UI.
	 */
	public static function register(): void {
		\add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		\add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		\add_action( 'admin_notices', array( __CLASS__, 'maybe_show_resend_notice' ) );
		\add_action( 'admin_init', array( __CLASS__, 'handle_delete_files' ) );
		\add_action( 'admin_init', array( __CLASS__, 'handle_download_file' ) );
		\add_action( 'admin_init', array( __CLASS__, 'handle_delete_file' ) );
		\add_action( 'admin_init', array( __CLASS__, 'handle_resend_notifications' ) );
		\add_action( 'before_delete_post', array( __CLASS__, 'delete_files_on_post_delete' ), 10, 2 );
	}

	/**
	 * Register post type.
	 */
	public static function register_post_type(): void {
		\register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => array(
					'name'               => \__( 'Transfers', 'metransfer' ),
					'singular_name'      => \__( 'Transfer', 'metransfer' ),
					'menu_name'          => \__( 'Transfers', 'metransfer' ),
					'add_new'            => \__( 'Add New', 'metransfer' ),
					'add_new_item'       => \__( 'Add New Transfer', 'metransfer' ),
					'edit_item'          => \__( 'View Transfer', 'metransfer' ),
					'view_item'          => \__( 'View Transfer', 'metransfer' ),
					'all_items'          => \__( 'All Transfers', 'metransfer' ),
					'search_items'       => \__( 'Search Transfers', 'metransfer' ),
					'not_found'          => \__( 'No transfers found.', 'metransfer' ),
					'not_found_in_trash' => \__( 'No transfers found in Trash.', 'metransfer' ),
				),
				'public'             => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'menu_icon'          => 'dashicons-upload',
				'menu_position'      => 26,
				'capability_type'    => 'post',
				'capabilities'       => array(
					'create_posts' => 'do_not_allow',
				),
				'map_meta_cap'       => true,
				'supports'           => array( 'title' ),
				'has_archive'        => false,
				'rewrite'            => false,
			)
		);
	}

	/**
	 * Create a Transfer post for a completed upload.
	 *
	 * @param string   $token          Transfer token from Transfer_Store.
	 * @param array    $files          Array of { path, name } from upload handler.
	 * @param string|null $recipient   Recipient email (send) or null (receive).
	 * @param string   $type           self::TYPE_SEND or self::TYPE_RECEIVE.
	 * @param string   $sender_name    Optional sender/uploader name.
	 * @param string   $transfer_title Optional title for the transfer.
	 * @param string   $description    Optional description.
	 * @param string   $sender_email   Optional sender/uploader email (receive flow).
	 * @return int|null Post ID or null on failure.
	 */
	public static function create_post( string $token, array $files, ?string $recipient, string $type, string $sender_name = '', string $transfer_title = '', string $description = '', string $sender_email = '' ): ?int {
		$title_part = trim( $transfer_title );
		if ( $title_part === '' ) {
			$title_part = \wp_date( 'Y-m-d' );
		}

		if ( $type === self::TYPE_SEND ) {
			$person = ( $recipient !== null && $recipient !== '' ) ? $recipient : '—';
			$title = $title_part . ' - ' . $person . ' - ' . \__( 'sent', 'metransfer' );
		} else {
			$person = trim( $sender_name ) !== ''
				? trim( $sender_name )
				: ( trim( $sender_email ) !== '' ? trim( $sender_email ) : '—' );
			$title = $title_part . ' - ' . $person . ' - ' . \__( 'received', 'metransfer' );
		}

		$files_with_status = array();
		foreach ( $files as $f ) {
			$files_with_status[] = array(
				'path'          => $f['path'] ?? '',
				'name'          => $f['name'] ?? '',
				'original_name' => $f['original_name'] ?? '',
				'status'        => self::STATUS_ON_SERVER,
			);
		}

		$post_id = \wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_title'  => $title,
				'post_status' => 'publish',
				'post_author' => 0,
			),
			true
		);

		if ( \is_wp_error( $post_id ) || ! $post_id ) {
			return null;
		}

		\update_post_meta( $post_id, self::META_TOKEN, $token );
		\update_post_meta( $post_id, self::META_RECIPIENT, $recipient ?? '' );
		\update_post_meta( $post_id, self::META_TYPE, $type );
		\update_post_meta( $post_id, self::META_FILES, $files_with_status );
		\update_post_meta( $post_id, self::META_SENDER_NAME, trim( $sender_name ) );
		\update_post_meta( $post_id, self::META_SENDER_EMAIL, trim( $sender_email ) );
		\update_post_meta( $post_id, self::META_TRANSFER_TITLE, trim( $transfer_title ) );
		\update_post_meta( $post_id, self::META_DESCRIPTION, trim( $description ) );

		return (int) $post_id;
	}

	/**
	 * Get files for a Transfer post with current on-disk status.
	 * Status in meta may say on_server but file might have been deleted externally; we reflect actual file existence.
	 *
	 * @param int $post_id Transfer post ID.
	 * @return array<int, array{name: string, original_name: string, path: string, status: string}>
	 */
	public static function get_files_with_status( int $post_id ): array {
		$files = \get_post_meta( $post_id, self::META_FILES, true );
		if ( ! is_array( $files ) ) {
			return array();
		}
		$out = array();
		foreach ( $files as $f ) {
			$path         = $f['path'] ?? '';
			$name         = $f['name'] ?? '';
			$original_name = $f['original_name'] ?? '';
			$meta_status  = $f['status'] ?? self::STATUS_ON_SERVER;
			$on_disk      = $path !== '' && \is_file( $path ) && \is_readable( $path );
			$status       = ( $meta_status === self::STATUS_DELETED || ! $on_disk )
				? self::STATUS_DELETED
				: self::STATUS_ON_SERVER;
			$out[] = array( 'name' => $name, 'original_name' => $original_name, 'path' => $path, 'status' => $status );
		}
		return $out;
	}

	/**
	 * Delete files from server for this transfer and update post meta to deleted.
	 *
	 * @param int $post_id Transfer post ID.
	 * @return bool True if delete was performed (or already deleted).
	 */
	public static function delete_files( int $post_id ): bool {
		$token = \get_post_meta( $post_id, self::META_TOKEN, true );
		if ( ! is_string( $token ) || $token === '' ) {
			return false;
		}
		Transfer_Store::delete( $token, true );

		$files = \get_post_meta( $post_id, self::META_FILES, true );
		if ( ! is_array( $files ) ) {
			return true;
		}
		foreach ( $files as $i => $f ) {
			$files[ $i ]['status'] = self::STATUS_DELETED;
		}
		\update_post_meta( $post_id, self::META_FILES, $files );
		return true;
	}

	/**
	 * When a Transfer post is permanently deleted, delete its files from the uploads folder and the stored transfer record.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function delete_files_on_post_delete( int $post_id, \WP_Post $post ): void {
		if ( $post->post_type !== self::POST_TYPE ) {
			return;
		}
		$token = \get_post_meta( $post_id, self::META_TOKEN, true );
		if ( is_string( $token ) && $token !== '' ) {
			Transfer_Store::delete( $token, true );
		}
	}

	/**
	 * Add meta box to Transfer edit screen.
	 */
	public static function add_meta_boxes(): void {
		\add_meta_box(
			'metransfer_files',
			\__( 'Transfer files', 'metransfer' ),
			array( __CLASS__, 'render_files_meta_box' ),
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Output file list with status and Delete button.
	 *
	 * @param \WP_Post $post Post object.
	 */
	public static function render_files_meta_box( \WP_Post $post ): void {
		$files = self::get_files_with_status( $post->ID );
		$token           = \get_post_meta( $post->ID, self::META_TOKEN, true );
		$type            = \get_post_meta( $post->ID, self::META_TYPE, true );
		$recipient       = \get_post_meta( $post->ID, self::META_RECIPIENT, true );
		$sender_name     = \get_post_meta( $post->ID, self::META_SENDER_NAME, true );
		$sender_email    = \get_post_meta( $post->ID, self::META_SENDER_EMAIL, true );
		$transfer_title  = \get_post_meta( $post->ID, self::META_TRANSFER_TITLE, true );
		$description     = \get_post_meta( $post->ID, self::META_DESCRIPTION, true );

		$has_any_on_server = false;
		foreach ( $files as $f ) {
			if ( $f['status'] === self::STATUS_ON_SERVER ) {
				$has_any_on_server = true;
				break;
			}
		}

		echo '<p><strong>' . esc_html( $type === self::TYPE_SEND ? \__( 'Type:', 'metransfer' ) . ' ' . \__( 'Send', 'metransfer' ) : \__( 'Type:', 'metransfer' ) . ' ' . \__( 'Receive', 'metransfer' ) ) . '</strong></p>';
		if ( $recipient !== '' ) {
			echo '<p><strong>' . esc_html( \__( 'Recipient:', 'metransfer' ) ) . '</strong> ' . esc_html( $recipient ) . '</p>';
		}
		if ( is_string( $sender_name ) && $sender_name !== '' ) {
			echo '<p><strong>' . esc_html( \__( 'Sender name:', 'metransfer' ) ) . '</strong> ' . esc_html( $sender_name ) . '</p>';
		}
		if ( is_string( $sender_email ) && $sender_email !== '' ) {
			echo '<p><strong>' . esc_html( \__( 'Sender email:', 'metransfer' ) ) . '</strong> ' . esc_html( $sender_email ) . '</p>';
		}
		if ( is_string( $transfer_title ) && $transfer_title !== '' ) {
			echo '<p><strong>' . esc_html( \__( 'Transfer title:', 'metransfer' ) ) . '</strong> ' . esc_html( $transfer_title ) . '</p>';
		}
		if ( is_string( $description ) && $description !== '' ) {
			echo '<p><strong>' . esc_html( \__( 'Description:', 'metransfer' ) ) . '</strong></p><p>' . esc_html( $description ) . '</p>';
		}
		echo '<p><strong>' . esc_html( \__( 'Token (for download link):', 'metransfer' ) ) . '</strong> <code>' . esc_html( $token ) . '</code></p>';

		if ( $has_any_on_server ) {
			$download_all_url = \home_url( '/metransfer-download/' . $token . '/' );
			echo '<p style="margin-bottom:8px"><a href="' . esc_url( $download_all_url ) . '" class="button button-primary" target="_blank" rel="noopener">' . esc_html( \__( 'Download all (ZIP)', 'metransfer' ) ) . '</a>';
			$resend_url = \add_query_arg(
				array(
					'action'   => 'metransfer_resend_notifications',
					'post_id'  => $post->ID,
					'_wpnonce' => \wp_create_nonce( 'metransfer_resend_notifications_' . $post->ID ),
				),
				\admin_url( 'admin.php' )
			);
			echo ' <a href="' . esc_url( $resend_url ) . '" class="button">' . esc_html( \__( 'Resend notifications', 'metransfer' ) ) . '</a></p>';
		}

		echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html( \__( 'File', 'metransfer' ) ) . '</th><th>' . esc_html( \__( 'Status', 'metransfer' ) ) . '</th><th>' . esc_html( \__( 'Actions', 'metransfer' ) ) . '</th></tr></thead><tbody>';
		foreach ( $files as $i => $f ) {
			$status_label = $f['status'] === self::STATUS_ON_SERVER
				? \__( 'On server', 'metransfer' )
				: \__( 'Deleted', 'metransfer' );
			$actions = '';
			if ( $f['status'] === self::STATUS_ON_SERVER ) {
				$download_url = \add_query_arg(
					array(
						'action'   => 'metransfer_download_file',
						'post_id'  => $post->ID,
						'file'     => $i,
						'_wpnonce' => \wp_create_nonce( 'metransfer_download_file_' . $post->ID . '_' . $i ),
					),
					\admin_url( 'admin.php' )
				);
				$delete_one_url = \add_query_arg(
					array(
						'action'   => 'metransfer_delete_file',
						'post_id'  => $post->ID,
						'file'     => $i,
						'_wpnonce' => \wp_create_nonce( 'metransfer_delete_file_' . $post->ID . '_' . $i ),
					),
					\admin_url( 'admin.php' )
				);
				$actions = '<a href="' . esc_url( $download_url ) . '">' . esc_html( \__( 'Download', 'metransfer' ) ) . '</a> | <a href="' . esc_url( $delete_one_url ) . '" onclick="return confirm(\'' . esc_attr( \__( 'Permanently delete this file from the server?', 'metransfer' ) ) . '\');">' . esc_html( \__( 'Delete', 'metransfer' ) ) . '</a>';
			} else {
				$actions = '—';
			}
			$display_name = isset( $f['original_name'] ) && $f['original_name'] !== '' ? $f['original_name'] : ( $f['name'] ?? '' );
			echo '<tr><td>' . esc_html( $display_name ) . '</td><td>' . esc_html( $status_label ) . '</td><td>' . $actions . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $has_any_on_server ) {
			$delete_url = \add_query_arg(
				array(
					'action'   => 'metransfer_delete_files',
					'post_id'  => $post->ID,
					'_wpnonce' => \wp_create_nonce( 'metransfer_delete_files_' . $post->ID ),
				),
				\admin_url( 'admin.php' )
			);
			echo '<p style="margin-top:12px"><a href="' . esc_url( $delete_url ) . '" class="button" onclick="return confirm(\'' . esc_attr( \__( 'Permanently delete these files from the server?', 'metransfer' ) ) . '\');">' . esc_html( \__( 'Delete all files from server', 'metransfer' ) ) . '</a></p>';
		}
	}

	/**
	 * Show admin notice after resend notifications action.
	 */
	public static function maybe_show_resend_notice(): void {
		$screen = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || $screen->id !== self::POST_TYPE || $screen->base !== 'post' ) {
			return;
		}
		$status = isset( $_GET['metransfer_resend'] ) ? \sanitize_text_field( \wp_unslash( $_GET['metransfer_resend'] ) ) : '';
		if ( $status === '' ) {
			return;
		}
		if ( $status === 'success' ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( \__( 'Notifications sent. The previous download link no longer works; the new link (with a new 7-day expiry) was sent.', 'metransfer' ) ) . '</p></div>';
		} elseif ( $status === 'no_files' ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( \__( 'Resend skipped: no files remain on the server for this transfer.', 'metransfer' ) ) . '</p></div>';
		} else {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( \__( 'Could not resend notifications. The transfer may be invalid.', 'metransfer' ) ) . '</p></div>';
		}
	}

	/**
	 * Handle delete-files action from meta box link.
	 */
	public static function handle_delete_files(): void {
		$action = isset( $_GET['action'] ) ? \sanitize_text_field( \wp_unslash( $_GET['action'] ) ) : '';
		if ( $action !== 'metransfer_delete_files' ) {
			return;
		}
		$post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
		if ( ! $post_id ) {
			return;
		}
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			\wp_die( \__( 'You do not have permission to do this.', 'metransfer' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'metransfer_delete_files_' . $post_id ) ) {
			\wp_die( \__( 'Security check failed.', 'metransfer' ) );
		}
		self::delete_files( $post_id );
		\wp_safe_redirect( \get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Handle per-file download: serve single file (admin only).
	 */
	public static function handle_download_file(): void {
		$action = isset( $_GET['action'] ) ? \sanitize_text_field( \wp_unslash( $_GET['action'] ) ) : '';
		if ( $action !== 'metransfer_download_file' ) {
			return;
		}
		$post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
		$file_i  = isset( $_GET['file'] ) ? (int) $_GET['file'] : -1;
		if ( ! $post_id || $file_i < 0 ) {
			return;
		}
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			\wp_die( \__( 'You do not have permission to do this.', 'metransfer' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'metransfer_download_file_' . $post_id . '_' . $file_i ) ) {
			\wp_die( \__( 'Security check failed.', 'metransfer' ) );
		}
		$files = self::get_files_with_status( $post_id );
		if ( ! isset( $files[ $file_i ] ) || $files[ $file_i ]['status'] !== self::STATUS_ON_SERVER ) {
			\wp_die( \__( 'File not found.', 'metransfer' ), \__( 'Download error', 'metransfer' ), array( 'response' => 404 ) );
		}
		$path        = $files[ $file_i ]['path'];
		$stored_name = $files[ $file_i ]['name'];
		$display_name = isset( $files[ $file_i ]['original_name'] ) && $files[ $file_i ]['original_name'] !== '' ? $files[ $file_i ]['original_name'] : $stored_name;
		if ( $path === '' || ! \is_file( $path ) || ! \is_readable( $path ) ) {
			\wp_die( \__( 'File not found.', 'metransfer' ), \__( 'Download error', 'metransfer' ), array( 'response' => 404 ) );
		}
		$upload_dir = \wp_upload_dir();
		$base       = \realpath( $upload_dir['basedir'] );
		$real_path  = \realpath( $path );
		if ( $base === false || $real_path === false || \strpos( $real_path, $base ) !== 0 ) {
			\wp_die( \__( 'Invalid file path.', 'metransfer' ), \__( 'Download error', 'metransfer' ), array( 'response' => 403 ) );
		}
		$disallowed = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'bat', 'sh' );
		$ext        = \strtolower( \pathinfo( $stored_name, PATHINFO_EXTENSION ) );
		if ( \in_array( $ext, $disallowed, true ) ) {
			\wp_die( \__( 'This file type cannot be downloaded.', 'metransfer' ), \__( 'Download error', 'metransfer' ), array( 'response' => 403 ) );
		}
		$mime      = \wp_check_filetype( $stored_name, null )['type'] ?? 'application/octet-stream';
		$safe_name = \sanitize_file_name( $display_name );
		\header( 'Content-Type: ' . $mime );
		\header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
		\header( 'Content-Length: ' . (string) \filesize( $path ) );
		\header( 'X-Content-Type-Options: nosniff' );
		\header( 'Cache-Control: private, no-cache' );
		readfile( $path );
		exit;
	}

	/**
	 * Handle per-file delete: delete one file from server and update meta.
	 */
	public static function handle_delete_file(): void {
		$action = isset( $_GET['action'] ) ? \sanitize_text_field( \wp_unslash( $_GET['action'] ) ) : '';
		if ( $action !== 'metransfer_delete_file' ) {
			return;
		}
		$post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
		$file_i  = isset( $_GET['file'] ) ? (int) $_GET['file'] : -1;
		if ( ! $post_id || $file_i < 0 ) {
			return;
		}
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			\wp_die( \__( 'You do not have permission to do this.', 'metransfer' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'metransfer_delete_file_' . $post_id . '_' . $file_i ) ) {
			\wp_die( \__( 'Security check failed.', 'metransfer' ) );
		}
		$files = \get_post_meta( $post_id, self::META_FILES, true );
		if ( ! \is_array( $files ) || ! isset( $files[ $file_i ] ) ) {
			\wp_safe_redirect( \get_edit_post_link( $post_id, 'raw' ) );
			exit;
		}
		$path = $files[ $file_i ]['path'] ?? '';
		if ( $path !== '' && \is_file( $path ) ) {
			\wp_delete_file( $path );
		}
		$files[ $file_i ]['status'] = self::STATUS_DELETED;
		\update_post_meta( $post_id, self::META_FILES, $files );

		$token = \get_post_meta( $post_id, self::META_TOKEN, true );
		if ( \is_string( $token ) && $token !== '' ) {
			$option_key = 'metransfer_transfer_' . $token;
			$data       = \get_option( $option_key, null );
			if ( \is_array( $data ) && isset( $data['files'][ $file_i ] ) ) {
				unset( $data['files'][ $file_i ] );
				$data['files'] = array_values( $data['files'] );
				if ( empty( $data['files'] ) ) {
					\delete_option( $option_key );
				} else {
					\update_option( $option_key, $data, false );
				}
			}
		}

		\wp_safe_redirect( \get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Handle resend notifications: rotate token (new link, new expiry, old link invalidated), then resend email(s).
	 */
	public static function handle_resend_notifications(): void {
		$action = isset( $_GET['action'] ) ? \sanitize_text_field( \wp_unslash( $_GET['action'] ) ) : '';
		if ( $action !== 'metransfer_resend_notifications' ) {
			return;
		}
		$post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
		if ( ! $post_id ) {
			return;
		}
		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			\wp_die( \__( 'You do not have permission to do this.', 'metransfer' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['_wpnonce'] ) ), 'metransfer_resend_notifications_' . $post_id ) ) {
			\wp_die( \__( 'Security check failed.', 'metransfer' ) );
		}
		$post = \get_post( $post_id );
		if ( ! $post || $post->post_type !== self::POST_TYPE ) {
			\wp_safe_redirect( \get_edit_post_link( $post_id, 'raw' ) );
			exit;
		}
		$old_token = \get_post_meta( $post_id, self::META_TOKEN, true );
		if ( ! is_string( $old_token ) || $old_token === '' ) {
			\wp_safe_redirect( \add_query_arg( 'metransfer_resend', 'error', \get_edit_post_link( $post_id, 'raw' ) ) );
			exit;
		}
		$files = self::get_files_with_status( $post_id );
		$file_names = array();
		$has_any_on_server = false;
		foreach ( $files as $f ) {
			$file_names[] = isset( $f['original_name'] ) && $f['original_name'] !== '' ? $f['original_name'] : ( $f['name'] ?? '' );
			if ( $f['status'] === self::STATUS_ON_SERVER ) {
				$has_any_on_server = true;
			}
		}
		if ( ! $has_any_on_server || empty( $file_names ) ) {
			\wp_safe_redirect( \add_query_arg( 'metransfer_resend', 'no_files', \get_edit_post_link( $post_id, 'raw' ) ) );
			exit;
		}
		$new_token = Transfer_Store::rotate_token( $old_token );
		if ( $new_token === null ) {
			\wp_safe_redirect( \add_query_arg( 'metransfer_resend', 'error', \get_edit_post_link( $post_id, 'raw' ) ) );
			exit;
		}
		\update_post_meta( $post_id, self::META_TOKEN, $new_token );
		$type            = \get_post_meta( $post_id, self::META_TYPE, true );
		$recipient       = \get_post_meta( $post_id, self::META_RECIPIENT, true );
		$transfer_title  = \get_post_meta( $post_id, self::META_TRANSFER_TITLE, true );
		$description     = \get_post_meta( $post_id, self::META_DESCRIPTION, true );
		$sender_name     = \get_post_meta( $post_id, self::META_SENDER_NAME, true );
		$sender_email    = \get_post_meta( $post_id, self::META_SENDER_EMAIL, true );
		$transfer_title  = is_string( $transfer_title ) ? $transfer_title : '';
		$description     = is_string( $description ) ? $description : '';
		$sender_name     = is_string( $sender_name ) ? $sender_name : '';
		$sender_email    = is_string( $sender_email ) ? $sender_email : '';
		if ( $type === self::TYPE_SEND && is_string( $recipient ) && $recipient !== '' && \is_email( $recipient ) ) {
			Email_Sender::send_to_recipient( $new_token, $recipient, $file_names, $transfer_title, $description, $sender_name, $sender_email );
		} else {
			Email_Sender::notify_admin( $new_token, $file_names, null, $transfer_title, $description, $sender_name, $sender_email );
		}
		\wp_safe_redirect( \add_query_arg( 'metransfer_resend', 'success', \get_edit_post_link( $post_id, 'raw' ) ) );
		exit;
	}
}

Transfer_CPT::register();
