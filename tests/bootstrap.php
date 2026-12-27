<?php
/**
 * Carica il plugin senza WordPress: costanti e funzioni WP minime usate a livello di file
 * e dalle funzioni testate. Per mock per-test di funzioni WP aggiungere Brain Monkey.
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'AUTH_KEY', 'test-auth-key' );

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}

function __( $text ) {
	return $text;
}

function sanitize_email( $email ) {
	return trim( $email );
}

function is_email( $email ) {
	return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
}

// Opzioni in memoria e richieste HTTP registrate (per i test dei canali Telegram/Slack).
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.AlternativeFunctions -- stub di funzioni WordPress.
$GLOBALS['pp_test_options']  = array();
$GLOBALS['pp_test_requests'] = array();
$GLOBALS['pp_test_response'] = array(
	'code' => 200,
	'body' => '{"ok":true}',
);

function get_option( $name, $default_value = false ) {
	return array_key_exists( $name, $GLOBALS['pp_test_options'] ) ? $GLOBALS['pp_test_options'][ $name ] : $default_value;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['pp_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['pp_test_options'][ $name ] );
	return true;
}

function wp_remote_post( $url, $args ) {
	$GLOBALS['pp_test_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	return array(
		'response' => array( 'code' => $GLOBALS['pp_test_response']['code'] ),
		'body'     => $GLOBALS['pp_test_response']['body'],
		'headers'  => $GLOBALS['pp_test_response']['headers'] ?? array(),
	);
}

function wp_remote_retrieve_header( $response, $name ) {
	return $response['headers'][ $name ] ?? '';
}

function remove_action( ...$args ) {}

function trailingslashit( $text ) {
	return rtrim( $text, '/' ) . '/';
}

function wp_generate_password( $length = 12, $special_chars = true ) {
	return substr( bin2hex( random_bytes( $length ) ), 0, $length );
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'];
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}

function is_wp_error( $thing ) {
	return false;
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function sanitize_text_field( $text ) {
	return trim( (string) $text );
}

function wp_strip_all_tags( $text ) {
	return strip_tags( $text );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function home_url() {
	return 'https://dashboard.example.com';
}

function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp ?? time() );
}

function human_time_diff( $from, $to ) {
	return ( $to - $from ) . ' s';
}

require_once dirname( __DIR__ ) . '/paperplane-mail-test.php';
