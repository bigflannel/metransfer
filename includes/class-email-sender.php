<?php
/**
 * Email notifications: recipient download link and admin receive notification.
 *
 * @package MeTransfer
 */

declare( strict_types=1 );

namespace MeTransfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Send transfer emails via wp_mail.
 */
class Email_Sender {

	/**
	 * Send download link to recipient (admin send flow).
	 *
	 * @param string $token           Transfer token.
	 * @param string $recipient_email Recipient email address.
	 * @param array  $file_names      List of file names in the transfer.
	 * @param string $transfer_title Optional transfer title.
	 * @param string $description    Optional description.
	 * @param string $sender_name    Optional sender name (for intro line).
	 * @param string $sender_email   Optional sender email (for intro line).
	 * @return bool True if mail was sent.
	 */
	public static function send_to_recipient( string $token, string $recipient_email, array $file_names, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): bool {
		// When sender name is present but email is missing (e.g. REST context or old resend), use current user email so intro shows "Name [email]".
		$sender_name  = trim( $sender_name );
		$sender_email = trim( $sender_email );
		if ( $sender_name !== '' && $sender_email === '' ) {
			$current = wp_get_current_user();
			if ( $current && is_string( $current->user_email ) && $current->user_email !== '' && is_email( $current->user_email ) ) {
				$sender_email = $current->user_email;
			}
		}
		$download_url = Download_Handler::get_download_url( $token );
		$site_name    = get_bloginfo( 'name' );
		$default_subject = sprintf(
			/* translators: %s: site name */
			_x( 'Files shared with you from %s', 'email subject', 'metransfer' ),
			$site_name
		);
		$subject = trim( $transfer_title ) !== ''
			? $transfer_title
			: $default_subject;
		$subject = apply_filters( 'metransfer_recipient_email_subject', $subject, $token, $recipient_email, $transfer_title );
		$plain_body = self::recipient_message_body( $download_url, $file_names, $site_name, $transfer_title, $description, $sender_name, $sender_email );
		$plain_body = apply_filters(
			'metransfer_recipient_email_message',
			$plain_body,
			$token,
			$recipient_email,
			$file_names
		);
		$html_body_inner = self::build_recipient_html_body( $download_url, $file_names, $site_name, $transfer_title, $description, $sender_name, $sender_email );
		$default_title   = self::recipient_intro_line( $site_name, $sender_name, $sender_email );
		$title_html = esc_html( trim( $transfer_title ) !== '' ? $transfer_title : $default_title );
		$cta_text        = __( 'Download files', 'metransfer' );
		$html_full       = self::build_html_email( $title_html, $html_body_inner, $download_url, $cta_text );
		$multipart       = self::build_multipart_message( $plain_body, $html_full );
		$headers         = array( 'Content-Type: multipart/alternative; boundary="' . $multipart['boundary'] . '"' );
		$from_header     = self::build_from_header();
		if ( $from_header !== '' ) {
			$headers[] = $from_header;
		}
		$headers         = apply_filters( 'metransfer_recipient_email_headers', $headers, $token, $recipient_email );

		return (bool) wp_mail( $recipient_email, $subject, $multipart['message'], $headers );
	}

	/**
	 * Notify admin that a file was received (visitor receive flow).
	 *
	 * @param string       $token          Transfer token.
	 * @param array        $file_names     List of file names received.
	 * @param array|null   $recipients     Optional list of email addresses. If null or empty, uses site admin email.
	 * @param string       $transfer_title Optional transfer title.
	 * @param string       $description    Optional description.
	 * @param string       $sender_name    Optional sender name (receive flow).
	 * @param string       $sender_email   Optional sender email (receive flow).
	 * @return bool True if at least one mail was sent.
	 */
	public static function notify_admin( string $token, array $file_names, ?array $recipients = null, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): bool {
		if ( $recipients === null || $recipients === array() ) {
			$admin_email = get_option( 'admin_email' );
			$admin_email = apply_filters( 'metransfer_admin_notification_email', $admin_email );
			$recipients  = is_email( $admin_email ) ? array( $admin_email ) : array();
		}
		if ( $recipients === array() ) {
			return false;
		}

		$download_url = Download_Handler::get_download_url( $token );
		$site_name    = get_bloginfo( 'name' );
		$plain_body   = self::admin_message_body( $download_url, $file_names, $site_name, $transfer_title, $description, $sender_name, $sender_email );
		$plain_body   = apply_filters(
			'metransfer_admin_email_message',
			$plain_body,
			$token,
			$file_names
		);
		$html_body_inner = self::build_admin_html_body( $download_url, $file_names, $site_name, $transfer_title, $description, $sender_name, $sender_email );
		$default_subject = _x( 'Someone sent you files via MeTransfer', 'email subject', 'metransfer' );
		$subject         = trim( $transfer_title ) !== '' ? $transfer_title : $default_subject;
		$subject         = apply_filters( 'metransfer_admin_email_subject', $subject, $token, $transfer_title );
		$default_header  = self::admin_email_header_text( $site_name, $sender_name, $sender_email );
		$title_html      = trim( $transfer_title ) !== '' ? esc_html( $transfer_title ) : $default_header;
		$cta_text        = __( 'Download files', 'metransfer' );
		$html_full       = self::build_html_email( $title_html, $html_body_inner, $download_url, $cta_text );
		$multipart       = self::build_multipart_message( $plain_body, $html_full );
		$headers         = array( 'Content-Type: multipart/alternative; boundary="' . $multipart['boundary'] . '"' );
		$from_header     = self::build_from_header();
		if ( $from_header !== '' ) {
			$headers[] = $from_header;
		}
		$headers         = apply_filters( 'metransfer_admin_email_headers', $headers, $token );

		$sent = false;
		foreach ( $recipients as $to ) {
			if ( is_email( $to ) && wp_mail( $to, $subject, $multipart['message'], $headers ) ) {
				$sent = true;
			}
		}
		return $sent;
	}

	/**
	 * Send verification code to anonymous user (for receive flow).
	 *
	 * @param string $email Recipient email.
	 * @param string $code  6-digit code.
	 * @return bool True if mail was sent.
	 */
	public static function send_verification_code( string $email, string $code ): bool {
		// Allow devs to bypass sending (e.g. log code: error_log( "MeTransfer code for $email: $code" ); return true; ).
		if ( apply_filters( 'metransfer_before_send_verification_code', false, $email, $code ) ) {
			return true;
		}
		$site_name = get_bloginfo( 'name' );
		$subject   = apply_filters(
			'metransfer_verification_email_subject',
			sprintf(
				/* translators: %s: site name */
				_x( 'Your verification code for %s', 'email subject', 'metransfer' ),
				$site_name
			)
		);
		$plain_body = sprintf(
			/* translators: %1$s site name, %2$s 6-digit code */
			__(
				"You requested to send files via %1\$s.\n\nYour verification code is: %2\$s\n\nThis code is valid for 15 minutes.\n",
				'metransfer'
			),
			$site_name,
			$code
		);
		$plain_body = apply_filters( 'metransfer_verification_email_message', $plain_body, $email, $code );
		$html_body_inner = self::build_verification_html_body( $site_name, $code );
		$title_html      = esc_html( __( 'Your verification code', 'metransfer' ) );
		$html_full       = self::build_html_email( $title_html, $html_body_inner, '', '' );
		$multipart       = self::build_multipart_message( $plain_body, $html_full );
		$headers         = array( 'Content-Type: multipart/alternative; boundary="' . $multipart['boundary'] . '"' );
		$from_header     = self::build_from_header();
		if ( $from_header !== '' ) {
			$headers[] = $from_header;
		}
		$headers         = apply_filters( 'metransfer_verification_email_headers', $headers );
		return (bool) wp_mail( $email, $subject, $multipart['message'], $headers );
	}

	/**
	 * Build full HTML email document (reference layout: grey outer, white card, header, title, content, optional CTA, footer).
	 *
	 * @param string $title     Email title (e.g. "Files shared with you from {site}").
	 * @param string $body_html Inner content HTML (already escaped).
	 * @param string $cta_url   Optional CTA button URL.
	 * @param string $cta_text  Optional CTA button text.
	 * @return string Full HTML document.
	 */
	private static function build_html_email( string $title, string $body_html, string $cta_url = '', string $cta_text = '' ): string {
		$site_name   = get_bloginfo( 'name' );
		$site_name_e = esc_html( $site_name );
		$home_url    = esc_attr( home_url( '/' ) );
		$year        = (string) wp_date( 'Y' );
		$logo_url    = get_site_icon_url( 80 );
		$font_stack  = '-apple-system,system-ui,blinkmacsystemfont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif';

		/* Font sizes reduced by 25% from original for all HTML emails. */
		$content_font_size = '24px';
		$body_base_font_size = '23px';
		$cta_font_size = '12px';
		$title_font_size = '42px';
		$body_font_size = '15px';
		$footer_font_size = '9px';
		$panel_padding = '24px';

		$header = '';
		if ( $logo_url ) {
			$header .= '<td style="font-family:' . $font_stack . ';font-size:' . $content_font_size . ';vertical-align:middle;min-width:max-content;width:40px;padding-right:16px;">';
			$header .= '<img src="' . esc_url( $logo_url ) . '" alt="" width="40" height="40" style="border:none;max-width:100%;display:block;border-radius:4px;max-height:40px;">';
			$header .= '</td>';
		}
		if ( ! $logo_url ) {
			$header .= '<td style="font-family:' . $font_stack . ';font-size:' . $content_font_size . ';vertical-align:middle;text-align:left;">';
			$header .= '<a href="' . $home_url . '" style="text-decoration:none;color:#101517;font-weight:700;">' . $site_name_e . '</a>';
			$header .= '</td>';
		}

		$cta_block = '';
		if ( $cta_url !== '' && $cta_text !== '' ) {
			$cta_url_e = esc_url( $cta_url );
			$cta_block = '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:24px 0 0;">';
			$cta_block .= '<tr><td style="font-family:' . $font_stack . ';">';
			$cta_block .= '<a href="' . $cta_url_e . '" target="_blank" style="display:inline-block;padding:12px 24px;background:#3858e9;color:#fff !important;text-decoration:none;font-weight:600;border-radius:4px;font-size:' . $cta_font_size . ';">' . esc_html( $cta_text ) . '</a>';
			$cta_block .= '</td></tr></table>';
		}

		$footer_sent = \__( 'Sent via MeTransfer', 'metransfer' );
		$footer_text = $site_name_e . ' &copy; ' . $year . '. ' . esc_html( $footer_sent ) . '.';

		$html = '<!DOCTYPE html><html style="background-color:#f6f7f7;"><head>';
		$html .= '<meta name="viewport" content="width=device-width">';
		$html .= '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">';
		$html .= '<style type="text/css">.apple-mail a{color:inherit !important;text-decoration:none !important;}';
		$html .= 'td.wrapper{padding:' . $panel_padding . ' !important;}';
		$html .= '@media only screen and (max-width:620px){table.body .container{width:100% !important;}table.body .wrapper{padding:' . $panel_padding . ' !important;}}</style>';
		$html .= '</head><body style="direction:ltr;font-family:' . $font_stack . ';font-size:' . $body_base_font_size . ';color:#101517;line-height:1.7;background-color:#f6f7f7;margin:0;">';
		$html .= '<table role="presentation" border="0" cellpadding="0" cellspacing="0" class="body" style="border-collapse:collapse;background-color:#f6f7f7;width:100%;">';
		$html .= '<tr><td class="container" style="font-family:' . $font_stack . ';font-size:' . $content_font_size . ';display:block;max-width:832px;width:100%;padding:24px 16px;margin:0 auto;box-sizing:border-box;">';
		$html .= '<table role="presentation" border="0" cellpadding="0" cellspacing="0" class="main" style="border-collapse:collapse;background:#fff;width:100%;border-radius:2px;">';
		$html .= '<tr><td class="wrapper" style="font-family:' . $font_stack . ';font-size:' . $content_font_size . ';box-sizing:border-box;padding:' . $panel_padding . ';">';

		$html .= '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;margin-bottom:24px;"><tr>' . $header . '</tr></table>';
		$html .= '<h1 style="color:#2d3338;font-size:' . $title_font_size . ';font-weight:900;letter-spacing:-.01em;line-height:1;margin:0 0 16px;">' . $title . '</h1>';
		$html .= '<div style="margin-bottom:16px;font-size:' . $body_font_size . ';line-height:1.5;">' . $body_html . '</div>';
		$html .= $cta_block;

		$html .= '</td></tr></table>';
		$html .= '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;margin-top:24px;">';
		$html .= '<tr><td style="font-family:' . $font_stack . ';font-size:' . $footer_font_size . ';text-align:center;color:#646970;padding:16px;background:#f4f5f5;border-radius:2px;">' . $footer_text . '</td></tr>';
		$html .= '</table></td></tr></table></body></html>';

		return $html;
	}

	/**
	 * Build multipart/alternative message (plain first, HTML second).
	 *
	 * @param string $plain_body Plain-text body.
	 * @param string $html_body  HTML body.
	 * @return array{message: string, boundary: string}
	 */
	private static function build_multipart_message( string $plain_body, string $html_body ): array {
		$boundary = 'metransfer_' . wp_generate_password( 24, false );
		$message  = "--{$boundary}\r\n";
		$message .= "Content-Type: text/plain; charset=UTF-8\r\n";
		$message .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
		$message .= $plain_body . "\r\n";
		$message .= "--{$boundary}\r\n";
		$message .= "Content-Type: text/html; charset=UTF-8\r\n";
		$message .= "Content-Transfer-Encoding: base64\r\n\r\n";
		$message .= chunk_split( base64_encode( $html_body ), 76, "\r\n" );
		$message .= "--{$boundary}--";
		return array( 'message' => $message, 'boundary' => $boundary );
	}

	/**
	 * Build From header using site admin email and site title.
	 *
	 * @return string From header or empty string if no valid admin email is configured.
	 */
	private static function build_from_header(): string {
		$admin_email = get_option( 'admin_email' );
		if ( ! is_string( $admin_email ) || ! is_email( $admin_email ) ) {
			return '';
		}

		$site_name = get_bloginfo( 'name' );
		$site_name = is_string( $site_name ) && $site_name !== '' ? $site_name : $admin_email;

		// Example: "From: Site Name <admin@example.com>".
		return 'From: ' . $site_name . ' <' . $admin_email . '>';
	}

	/**
	 * Intro line for recipient email (send flow): sender name with email in brackets when present, then "has sent you files via {site} (MeTransfer)."
	 *
	 * @param string $site_name    Site name.
	 * @param string $sender_name  Sender name (optional).
	 * @param string $sender_email Sender email (optional).
	 * @return string Unescaped intro sentence.
	 */
	private static function recipient_intro_line( string $site_name, string $sender_name = '', string $sender_email = '' ): string {
		$sender_name  = trim( $sender_name );
		$sender_email = trim( $sender_email );
		if ( $sender_name !== '' && $sender_email !== '' ) {
			return sprintf(
				/* translators: 1: sender name, 2: sender email, 3: site name */
				__( '%1$s [%2$s] has sent you files via %3$s (MeTransfer).', 'metransfer' ),
				$sender_name,
				$sender_email,
				$site_name
			);
		}
		if ( $sender_name !== '' ) {
			return sprintf(
				/* translators: 1: sender name, 2: site name */
				__( '%1$s has sent you files via %2$s (MeTransfer).', 'metransfer' ),
				$sender_name,
				$site_name
			);
		}
		if ( $sender_email !== '' ) {
			return sprintf(
				/* translators: 1: sender email, 2: site name */
				__( '%1$s has sent you files via %2$s (MeTransfer).', 'metransfer' ),
				$sender_email,
				$site_name
			);
		}
		return sprintf(
			/* translators: %s: site name */
			__( 'Someone has sent you files via %s (MeTransfer).', 'metransfer' ),
			$site_name
		);
	}

	/**
	 * Build HTML body for recipient email (inner content only).
	 *
	 * @param string $download_url    Download URL.
	 * @param array  $file_names      File names.
	 * @param string $site_name      Site name.
	 * @param string $transfer_title Optional transfer title.
	 * @param string $description    Optional description.
	 * @param string $sender_name    Optional sender name.
	 * @param string $sender_email   Optional sender email.
	 * @return string HTML snippet (escaped).
	 */
	private static function build_recipient_html_body( string $download_url, array $file_names, string $site_name, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): string {
		$fs   = '15px'; /* body text font-size (25% smaller for HTML emails) */
		$lh   = '1.5'; /* body text line-height */
		$intro = esc_html( self::recipient_intro_line( $site_name, $sender_name, $sender_email ) );
		$out = '<p style="margin:0 0 16px;font-size:' . $fs . ';line-height:' . $lh . ';">' . $intro . '</p>';
		$description = trim( $description );
		if ( $description !== '' ) {
			$out .= '<p style="margin:0 0 16px;font-size:' . $fs . ';line-height:' . $lh . ';">' . esc_html( $description ) . '</p>';
		}
		$files_label = esc_html( __( 'Files:', 'metransfer' ) );
		$out .= '<p style="margin:0 0 4px;font-size:' . $fs . ';line-height:' . $lh . ';"><strong>' . $files_label . '</strong></p><ul style="margin:0 0 16px;padding-left:0;list-style:none;font-size:' . $fs . ';line-height:' . $lh . ';">';
		foreach ( $file_names as $name ) {
			$out .= '<li>' . esc_html( $name ) . '</li>';
		}
		$out .= '</ul>';
		$valid_label = esc_html( __( 'Download link (valid for 7 days):', 'metransfer' ) );
		$out .= '<p style="margin:0 0 4px;font-size:' . $fs . ';line-height:' . $lh . ';">' . $valid_label . '</p><p style="margin:0;font-size:' . $fs . ';line-height:' . $lh . ';"><a href="' . esc_url( $download_url ) . '" style="color:#3858e9;text-decoration:underline;">' . esc_html( $download_url ) . '</a></p>';
		return $out;
	}

	/**
	 * Intro line for admin notification: sender name with email in brackets when present, then "has sent you files via {site} (MeTransfer)."
	 *
	 * @param string $site_name    Site name.
	 * @param string $sender_name  Sender name (optional).
	 * @param string $sender_email Sender email (optional).
	 * @return string Unescaped intro sentence.
	 */
	private static function admin_intro_line( string $site_name, string $sender_name = '', string $sender_email = '' ): string {
		$sender_name  = trim( $sender_name );
		$sender_email = trim( $sender_email );
		if ( $sender_name !== '' && $sender_email !== '' ) {
			return sprintf(
				/* translators: 1: sender name, 2: sender email, 3: site name */
				__( '%1$s [%2$s] has sent you files via %3$s (MeTransfer).', 'metransfer' ),
				$sender_name,
				$sender_email,
				$site_name
			);
		}
		if ( $sender_name !== '' ) {
			return sprintf(
				/* translators: 1: sender name, 2: site name */
				__( '%1$s has sent you files via %2$s (MeTransfer).', 'metransfer' ),
				$sender_name,
				$site_name
			);
		}
		if ( $sender_email !== '' ) {
			return sprintf(
				/* translators: 1: sender email, 2: site name */
				__( '%1$s has sent you files via %2$s (MeTransfer).', 'metransfer' ),
				$sender_email,
				$site_name
			);
		}
		return sprintf(
			/* translators: %s: site name */
			__( 'A visitor has sent you files via %s (MeTransfer).', 'metransfer' ),
			$site_name
		);
	}

	/**
	 * Default admin email header (title) text when no transfer title is set.
	 *
	 * @param string $site_name    Site name.
	 * @param string $sender_name  Sender name (optional).
	 * @param string $sender_email Sender email (optional).
	 * @return string HTML-escaped header text.
	 */
	private static function admin_email_header_text( string $site_name, string $sender_name = '', string $sender_email = '' ): string {
		return esc_html( self::admin_intro_line( $site_name, $sender_name, $sender_email ) );
	}

	/**
	 * Build HTML body for admin notification (inner content only).
	 *
	 * @param string $download_url    Download URL.
	 * @param array  $file_names      File names.
	 * @param string $site_name      Site name.
	 * @param string $transfer_title Optional transfer title.
	 * @param string $description    Optional description.
	 * @param string $sender_name    Optional sender name.
	 * @param string $sender_email   Optional sender email.
	 * @return string HTML snippet (escaped).
	 */
	private static function build_admin_html_body( string $download_url, array $file_names, string $site_name, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): string {
		$fs   = '15px'; /* body text font-size (25% smaller for HTML emails) */
		$lh   = '1.5'; /* body text line-height */
		$intro = esc_html( self::admin_intro_line( $site_name, $sender_name, $sender_email ) );
		$out   = '<p style="margin:0 0 16px;font-size:' . $fs . ';line-height:' . $lh . ';">' . $intro . '</p>';
		$description = trim( $description );
		if ( $description !== '' ) {
			$out .= '<p style="margin:0 0 16px;font-size:' . $fs . ';line-height:' . $lh . ';">' . esc_html( $description ) . '</p>';
		}
		$files_label = esc_html( __( 'Files:', 'metransfer' ) );
		$out .= '<p style="margin:0 0 4px;font-size:' . $fs . ';line-height:' . $lh . ';"><strong>' . $files_label . '</strong></p><ul style="margin:0 0 16px;padding-left:0;list-style:none;font-size:' . $fs . ';line-height:' . $lh . ';">';
		foreach ( $file_names as $name ) {
			$out .= '<li>' . esc_html( $name ) . '</li>';
		}
		$out .= '</ul>';
		$dl_label = esc_html( __( 'Download link:', 'metransfer' ) );
		$out .= '<p style="margin:0 0 4px;font-size:' . $fs . ';line-height:' . $lh . ';"><strong>' . $dl_label . '</strong></p><p style="margin:0;font-size:' . $fs . ';line-height:' . $lh . ';"><a href="' . esc_url( $download_url ) . '" style="color:#3858e9;text-decoration:underline;">' . esc_html( $download_url ) . '</a></p>';
		return $out;
	}

	/**
	 * Build HTML body for verification code email (inner content only).
	 *
	 * @param string $site_name Site name.
	 * @param string $code      6-digit code.
	 * @return string HTML snippet (escaped).
	 */
	private static function build_verification_html_body( string $site_name, string $code ): string {
		$site_name_e = esc_html( $site_name );
		$code_e      = esc_html( $code );
		$intro       = sprintf(
			/* translators: %s: site name */
			__( 'You requested to send files via %s.', 'metransfer' ),
			$site_name_e
		);
		$code_line = sprintf(
			/* translators: %s: 6-digit code */
			__( 'Your verification code is: %s', 'metransfer' ),
			'<strong>' . $code_e . '</strong>'
		);
		$valid_line = __( 'This code is valid for 15 minutes.', 'metransfer' );
		return '<p style="margin:0 0 16px;">' . $intro . '</p><p style="margin:0 0 8px;">' . $code_line . '</p><p style="margin:0;">' . esc_html( $valid_line ) . '</p>';
	}

	/**
	 * Default body for recipient email (plain text).
	 *
	 * @param string $download_url    Download URL.
	 * @param array  $file_names      File names.
	 * @param string $site_name      Site name.
	 * @param string $transfer_title Optional transfer title.
	 * @param string $description    Optional description.
	 * @param string $sender_name    Optional sender name.
	 * @param string $sender_email   Optional sender email.
	 * @return string
	 */
	private static function recipient_message_body( string $download_url, array $file_names, string $site_name, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): string {
		$parts   = array();
		$parts[] = self::recipient_intro_line( $site_name, $sender_name, $sender_email );
		$description = trim( $description );
		if ( $description !== '' ) {
			$parts[] = $description;
		}
		$list = implode( "\n", array_map( function ( $n ) {
			return '  - ' . $n;
		}, $file_names ) );
		$parts[] = __( 'Files:', 'metransfer' ) . "\n" . $list;
		$parts[] = __( 'Download link (valid for 7 days):', 'metransfer' ) . "\n" . $download_url;
		return implode( "\n\n", $parts ) . "\n";
	}

	/**
	 * Default body for admin notification (plain text).
	 *
	 * @param string $download_url    Download URL.
	 * @param array  $file_names      File names.
	 * @param string $site_name      Site name.
	 * @param string $transfer_title Optional transfer title.
	 * @param string $description    Optional description.
	 * @param string $sender_name    Optional sender name.
	 * @param string $sender_email   Optional sender email.
	 * @return string
	 */
	private static function admin_message_body( string $download_url, array $file_names, string $site_name, string $transfer_title = '', string $description = '', string $sender_name = '', string $sender_email = '' ): string {
		$parts   = array();
		$parts[] = self::admin_intro_line( $site_name, $sender_name, $sender_email );
		$description = trim( $description );
		if ( $description !== '' ) {
			$parts[] = $description;
		}
		$list = implode( "\n", array_map( function ( $n ) {
			return $n;
		}, $file_names ) );
		$parts[] = __( 'Files:', 'metransfer' ) . "\n" . $list;
		$parts[] = __( 'Download link:', 'metransfer' ) . "\n" . $download_url;
		return implode( "\n\n", $parts ) . "\n";
	}
}
