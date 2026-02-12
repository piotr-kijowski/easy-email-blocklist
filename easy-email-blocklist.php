<?php
/**
 * Plugin Name: Easy WC + WP Email Blocklist (with Settings & TLD Support)
 * Description: Blocks specific email addresses, domains, and bare TLDs from registering via WordPress & WooCommerce forms. Configure in Settings → Email Blocklist.
 * Version:     1.2.0
 * Author:      Piotr Kijowski [piotr.kijowski@gmail.com]
 * Author URI:  https://github.com/piotr-kijowski
 * License:     GPL-3.0+
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'WC_ERB_OPT_EMAILS',  'wc_erb_blocked_emails_text' );
define( 'WC_ERB_OPT_DOMAINS', 'wc_erb_blocked_domains_text' );

/** =========================
 * Helpers
 * ========================= */

/**
 * Normalize input:
 * - lowercase
 * - trim spaces
 * - strip a leading dot so ".ru" and "ru" behave the same
 */
function wc_erb_norm( $v ) {
	$v = strtolower( trim( (string) $v ) );
	return ltrim( $v, '.' );
}

/**
 * Parse newline-separated entries and validate by mode.
 * - email: must be a valid email
 * - domain: accepts full domains (sub.example.co.uk) OR bare TLDs (ru, xyz, tk, xn--p1ai)
 */
function wc_erb_parse_lines( $text, $mode = 'generic' ) {
	$lines = preg_split( '/\R+/', (string) $text );
	$out   = [];

	foreach ( $lines as $line ) {
		$line = wc_erb_norm( $line );
		if ( $line === '' ) continue;

		if ( 'email' === $mode ) {
			if ( filter_var( $line, FILTER_VALIDATE_EMAIL ) ) {
				$out[] = $line;
			}
		} elseif ( 'domain' === $mode ) {
			// Full domain: labels + TLD (2–63 chars); Bare TLD: 2–63 chars (punycode allowed)
			if (
				preg_match( '/^(?:[a-z0-9-]+\.)+[a-z0-9-]{2,63}$/', $line ) // full domain
				|| preg_match( '/^[a-z0-9-]{2,63}$/', $line )              // bare TLD
			) {
				$out[] = $line;
			}
		} else {
			$out[] = $line;
		}
	}

	return array_values( array_unique( $out ) );
}

/**
 * Get lists from options (already sanitized) and expose filters for programmatic extension.
 */
function wc_erb_get_blocklists() {
	$emails_text  = get_option( WC_ERB_OPT_EMAILS,  "" );
	$domains_text = get_option( WC_ERB_OPT_DOMAINS, "" );

	$blocked_emails  = wc_erb_parse_lines( $emails_text,  'email' );
	$blocked_domains = wc_erb_parse_lines( $domains_text, 'domain' );

	$blocked_emails  = apply_filters( 'wc_erb_blocked_emails',  $blocked_emails );
	$blocked_domains = apply_filters( 'wc_erb_blocked_domains', $blocked_domains );

	return [ $blocked_emails, $blocked_domains ];
}

/**
 * Core check: returns WP_Error on block, true otherwise.
 * - Exact email match
 * - Domain block (exact or any subdomain)
 * - Bare TLD block (e.g., "ru", "xyz")
 */
function wc_erb_check_email( $email ) {
	list( $blocked_emails, $blocked_domains ) = wc_erb_get_blocklists();
	$email = wc_erb_norm( $email );

	if ( empty( $email ) || strpos( $email, '@' ) === false ) {
		return true; // let other validators handle invalid emails
	}

	// Exact email match
	if ( in_array( $email, $blocked_emails, true ) ) {
		return new WP_Error( 'wc_erb_blocked_email', __( 'Registration using this email address is not allowed.', 'wc-erb' ) );
	}

	// Domain or TLD match
	$domain = substr( strrchr( $email, '@' ), 1 );
	if ( $domain ) {
		foreach ( $blocked_domains as $bad ) {
			$is_tld = ( strpos( $bad, '.' ) === false ); // e.g., "ru", "xyz", "tk"

			if ( $is_tld ) {
				// Block any domain that ends in ".{tld}" or equals the TLD (defensive)
				if ( $domain === $bad || substr( $domain, - ( strlen( $bad ) + 1 ) ) === '.' . $bad ) {
					return new WP_Error( 'wc_erb_blocked_tld', __( 'Registration using this email TLD is not allowed.', 'wc-erb' ) );
				}
			} else {
				// Exact domain OR any subdomain of the blocked domain
				if (
					$domain === $bad ||
					( strlen( $domain ) > strlen( $bad )
					  && substr( $domain, -strlen( $bad ) ) === $bad
					  && substr( $domain, -strlen( $bad ) - 1, 1 ) === '.' )
				) {
					return new WP_Error( 'wc_erb_blocked_domain', __( 'Registration using email addresses from this domain is not allowed.', 'wc-erb' ) );
				}
			}
		}
	}

	return true;
}

/** =========================
 * Hooks: WordPress & WooCommerce
 * ========================= */

// WP core registration (wp-login.php?action=register)
add_filter( 'registration_errors', function( $errors, $sanitized_user_login, $user_email ) {
	$check = wc_erb_check_email( $user_email );
	if ( is_wp_error( $check ) ) $errors->add( $check->get_error_code(), $check->get_error_message() );
	return $errors;
}, 10, 3 );

// WooCommerce "My Account" registration
add_filter( 'woocommerce_registration_errors', function( $errors, $username, $email ) {
	$check = wc_erb_check_email( $email );
	if ( is_wp_error( $check ) ) $errors->add( $check->get_error_code(), $check->get_error_message() );
	return $errors;
}, 10, 3 );

// WooCommerce checkout "Create an account"
add_action( 'woocommerce_checkout_process', function() {
	if ( ! isset( $_POST['createaccount'] ) ) return;
	$email = isset( $_POST['billing_email'] ) ? sanitize_email( wp_unslash( $_POST['billing_email'] ) ) : '';
	$check = wc_erb_check_email( $email );
	if ( is_wp_error( $check ) && function_exists( 'wc_add_notice' ) ) {
		wc_add_notice( $check->get_error_message(), 'error' );
	}
});

/** =========================
 * Admin Settings Page
 * ========================= */

add_action( 'admin_menu', function() {
	add_options_page(
		__( 'Email Blocklist', 'wc-erb' ),
		__( 'Email Blocklist', 'wc-erb' ),
		'manage_options',
		'wc-erb-settings',
		'wc_erb_render_settings_page'
	);
});

add_action( 'admin_init', function() {
	// Register settings with sanitizers that preserve TLDs and valid domains/emails.
	register_setting( 'wc_erb_group', WC_ERB_OPT_EMAILS, [
		'type'              => 'string',
		'sanitize_callback' => function( $val ) {
			$items = wc_erb_parse_lines( $val, 'email' );
			return implode( "\n", $items );
		},
		'default'           => "",
	] );

	register_setting( 'wc_erb_group', WC_ERB_OPT_DOMAINS, [
		'type'              => 'string',
		'sanitize_callback' => function( $val ) {
			$items = wc_erb_parse_lines( $val, 'domain' );
			return implode( "\n", $items );
		},
		'default'           => "",
	] );

	add_settings_section(
		'wc_erb_section',
		__( 'Blocked Addresses & Domains', 'wc-erb' ),
		function() {
			echo '<p style="max-width:760px;">' .
				esc_html__( 'Enter one item per line. Emails must be exact (e.g. jane@spam.com). Domains block the domain and all subdomains (e.g. blocking spam.com also blocks mail.spam.com). Bare TLDs (e.g. ru, xyz) block all addresses ending in that TLD.', 'wc-erb' ) .
			'</p>';
		},
		'wc_erb_group'
	);

	add_settings_field(
		WC_ERB_OPT_EMAILS,
		__( 'Blocked Emails', 'wc-erb' ),
		function() {
			$val = (string) get_option( WC_ERB_OPT_EMAILS, "" );
			echo '<textarea name="' . esc_attr( WC_ERB_OPT_EMAILS ) . '" rows="8" cols="60" class="large-text code" spellcheck="false">'
				. esc_textarea( $val ) . '</textarea>';
			echo '<p class="description">' . esc_html__( 'Exact email addresses (one per line).', 'wc-erb' ) . '</p>';
		},
		'wc_erb_group',
		'wc_erb_section'
	);

	add_settings_field(
		WC_ERB_OPT_DOMAINS,
		__( 'Blocked Domains / TLDs', 'wc-erb' ),
		function() {
			$val = (string) get_option( WC_ERB_OPT_DOMAINS, "" );
			echo '<textarea name="' . esc_attr( WC_ERB_OPT_DOMAINS ) . '" rows="8" cols="60" class="large-text code" spellcheck="false">'
				. esc_textarea( $val ) . '</textarea>';
			echo '<p class="description">'
			   . esc_html__( 'Examples: spam.com, throwaway.io, example.co.uk (one per line) or bare TLDs like ru, xyz, tk.', 'wc-erb' )
			   . '</p>';
		},
		'wc_erb_group',
		'wc_erb_section'
	);
});

function wc_erb_render_settings_page() { ?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Email Blocklist', 'wc-erb' ); ?></h1>
		<form method="post" action="options.php">
			<?php
				settings_fields( 'wc_erb_group' );
				do_settings_sections( 'wc_erb_group' );
				submit_button();
			?>
		</form>
		<hr/>
		<p><em><?php esc_html_e( 'Tip: You can also extend the lists in code via the wc_erb_blocked_emails and wc_erb_blocked_domains filters.', 'wc-erb' ); ?></em></p>
	</div>
<?php }

/** Optional: success notice only on the settings page after save */
add_action( 'admin_notices', function() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'wc-erb-settings' ) return;
	if ( isset( $_GET['settings-updated'] ) && $_GET['settings-updated'] ) {
		echo '<div class="notice notice-success is-dismissible"><p>'
		   . esc_html__( 'Email Blocklist updated.', 'wc-erb' )
		   . '</p></div>';
	}
});
