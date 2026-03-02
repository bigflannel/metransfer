<?php
/**
 * Plugin Name:       MeTransfer
 * Plugin URI:        https://bigflannel.com
	* Description:       A file transfer block: send files with email link (admin) or receive uploads with admin notification (visitors).
	* Version:           1.0.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Mike Hartley
 * Author URI:        https://bigflannel.com
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       metransfer
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'METRANSFER_VERSION', '1.0.4' );
define( 'METRANSFER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'METRANSFER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once METRANSFER_PLUGIN_DIR . 'includes/class-transfer-store.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/class-upload-handler.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/class-email-sender.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/class-download-handler.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/class-anonymous-verify.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/class-transfer-cpt.php';
require_once METRANSFER_PLUGIN_DIR . 'includes/rest-routes.php';

// If WP_DEBUG and METRANSFER_DEV_LOG_CODE are true, log verification code (email is still sent unless another filter returns true).
if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'METRANSFER_DEV_LOG_CODE' ) && METRANSFER_DEV_LOG_CODE ) {
	add_filter( 'metransfer_before_send_verification_code', function ( $bypass, $email, $code ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'MeTransfer verification code for %s: %s', $email, $code ) );
		return $bypass;
	}, 10, 3 );
}

/**
 * Register the block and enqueue assets.
 */
function register_block(): void {
	register_block_type(
		METRANSFER_PLUGIN_DIR . 'build',
		array(
			'render_callback' => __NAMESPACE__ . '\\render_metransfer_block',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_block' );

/**
 * Pass WordPress upload limit to block editor for display in block settings.
 */
function enqueue_block_editor_upload_limit(): void {
	$limit = wp_max_upload_size();
	$limit_formatted = size_format( $limit );
	$script = 'window.metransferUploadLimit = ' . wp_json_encode( $limit_formatted ) . ';';
	wp_add_inline_script( 'metransfer-transfer-editor-script', $script, 'before' );
}
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\enqueue_block_editor_upload_limit', 20 );

/**
 * Flush rewrite rules on plugin activation so download URL works.
 */
function activate(): void {
	Download_Handler::add_rewrite_rule();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

/**
 * Flush rewrite rules on deactivation.
 */
function deactivate(): void {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );

/**
 * Render callback for the MeTransfer block.
 * Outputs a container for the front-end script; send/receive UI is built by JS using REST data.
 *
 * @param array<string, mixed> $attributes Block attributes.
 * @param string               $content    Block content.
 * @param \WP_Block            $block      Block instance.
 * @return string HTML output.
 */
function render_metransfer_block( array $attributes, string $content, \WP_Block $block ): string {
	$can_send = current_user_can( 'manage_options' );
	$block_id = 'metransfer-' . ( $block->context['blockId'] ?? wp_unique_id( 'metransfer-' ) );
	$notification_emails = isset( $attributes['notificationEmails'] ) && is_string( $attributes['notificationEmails'] ) ? trim( $attributes['notificationEmails'] ) : '';

	$strings = array(
		'labelSend'         => __( 'Drop files here or click to choose files to send.', 'metransfer' ),
		'labelReceive'      => __( 'Drop files here or click to send files to the site owner.', 'metransfer' ),
		'recipientLabel'    => __( 'Recipient email', 'metransfer' ),
		'buttonSend'        => __( 'Send', 'metransfer' ),
		'buttonSendToSite'  => __( 'Send to site', 'metransfer' ),
		'sending'           => _x( 'Sending…', 'button state', 'metransfer' ),
		'verifying'         => _x( 'Verifying…', 'button state', 'metransfer' ),
		'errorNoFiles'      => __( 'Please add at least one file.', 'metransfer' ),
		'errorNoEmail'      => __( 'Please enter your email address.', 'metransfer' ),
		'errorNoCode'       => __( 'Please enter the code from your email.', 'metransfer' ),
		'errorInvalidResponse' => __( 'The server did not respond correctly. Please check you are logged in (for sending) or try again.', 'metransfer' ),
		'successSent'       => __( 'Files sent! The recipient will receive an email with a download link.', 'metransfer' ),
		'successReceived'   => __( 'Files received! The site owner has been notified.', 'metransfer' ),
		'errorGeneric'      => __( 'Something went wrong. Please try again.', 'metransfer' ),
		'remove'            => __( 'Remove', 'metransfer' ),
		'gateEmailLabel'    => __( 'Enter your email address to send files to the site owner.', 'metransfer' ),
		'gateSendCode'      => __( 'Send me a code', 'metransfer' ),
		'gateCodeLabel'     => __( 'We sent a code to your email. Enter it below.', 'metransfer' ),
		'gateVerify'        => __( 'Verify', 'metransfer' ),
		'senderNameLabel'   => __( 'Your name', 'metransfer' ),
		'transferTitleLabel' => __( 'Transfer title', 'metransfer' ),
		'descriptionLabel' => __( 'Description', 'metransfer' ),
	);

	// Override with block-level message settings when set.
	$message_keys = array(
		'messageSuccessSent'     => 'successSent',
		'messageSuccessReceived' => 'successReceived',
		'messageErrorNoFiles'    => 'errorNoFiles',
		'messageErrorNoEmail'    => 'errorNoEmail',
		'messageErrorGeneric'    => 'errorGeneric',
	);
	foreach ( $message_keys as $attr => $key ) {
		if ( isset( $attributes[ $attr ] ) && is_string( $attributes[ $attr ] ) ) {
			$val = trim( $attributes[ $attr ] );
			if ( $val !== '' ) {
				$strings[ $key ] = $val;
			}
		}
	}

	$rest_base = rest_url( 'metransfer/v1' );
	$rest_path = wp_parse_url( $rest_base, PHP_URL_PATH );
	$rest_path = $rest_path ? $rest_path : '/wp-json/metransfer/v1';
	ob_start();
	?>
	<div
		class="wp-block-metransfer-transfer"
		id="<?php echo esc_attr( $block_id ); ?>"
		data-can-send="<?php echo $can_send ? '1' : '0'; ?>"
		data-rest-url="<?php echo esc_url( $rest_base ); ?>"
		data-rest-path="<?php echo esc_attr( $rest_path ); ?>"
		data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
		data-strings="<?php echo esc_attr( wp_json_encode( $strings ) ); ?>"
		data-notification-emails="<?php echo esc_attr( $notification_emails ); ?>"
	>
		<?php echo wp_kses_post( $content ); ?>
	</div>
	<?php
	return ob_get_clean();
}
