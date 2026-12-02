<?php

use PHPUnit\Framework\TestCase;

class ChannelsTest extends TestCase {

	/**
	 * Token finto, composto a runtime: nel codice non c'è una stringa che somigli a un token vero
	 * (la secret scanning di GitHub la segnalerebbe).
	 */
	private static function token(): string {
		return '123456789:' . str_repeat( 'A', 35 );
	}

	protected function setUp(): void {
		$GLOBALS['pp_test_options']  = array();
		$GLOBALS['pp_test_requests'] = array();
		$GLOBALS['pp_test_response'] = array(
			'code' => 200,
			'body' => '{"ok":true}',
		);
		pp_mm_last_mail_error( '' );
	}

	private function configure_telegram(): void {
		update_option( PP_MM_OPTION_TELEGRAM_TOKEN, pp_mm_encrypt( self::token() ) );
		update_option( PP_MM_OPTION_TELEGRAM_CHAT, '-1001234567890' );
	}

	public function test_validators(): void {
		$this->assertTrue( pp_mm_is_valid_telegram_token( self::token() ) );
		$this->assertFalse( pp_mm_is_valid_telegram_token( 'abc:def' ) );
		$this->assertSame( '-1001234567890', pp_mm_sanitize_telegram_chat( ' -1001234567890 ' ) );
		$this->assertSame( '@avvisi_pp', pp_mm_sanitize_telegram_chat( '@avvisi_pp' ) );
		$this->assertSame( '', pp_mm_sanitize_telegram_chat( 'chat; drop' ) );
		$this->assertTrue( pp_mm_is_valid_slack_webhook( 'https://hooks.slack.com/services/T000/B000/XXXX' ) );
		$this->assertFalse( pp_mm_is_valid_slack_webhook( 'http://hooks.slack.com/services/T000/B000/XXXX' ) );
		$this->assertFalse( pp_mm_is_valid_slack_webhook( 'https://evil.example.com/services/x' ) );
	}

	public function test_parts_to_text(): void {
		$text = pp_mm_parts_to_text(
			'Mail KO: Cliente',
			array(
				'intro'  => '<p>The test on <strong>Cliente</strong> failed.</p>',
				'rows'   => array(
					'URL'   => 'https://cliente.it',
					'Error' => 'wp_mail() &quot;failed&quot;',
				),
				'footer' => '<a href="https://dash.example.com/h?site=3">Open the history</a>',
			)
		);
		$this->assertSame( "Mail KO: Cliente\n\nThe test on Cliente failed.\nURL: https://cliente.it\nError: wp_mail() \"failed\"\n\nOpen the history: https://dash.example.com/h?site=3", $text );
	}

	public function test_channels_need_full_configuration(): void {
		$this->assertSame( array(), pp_mm_configured_channels() );
		update_option( PP_MM_OPTION_TELEGRAM_TOKEN, pp_mm_encrypt( self::token() ) );
		$this->assertSame( array(), pp_mm_configured_channels(), 'senza chat ID' );
		update_option( PP_MM_OPTION_TELEGRAM_CHAT, '42' );
		update_option( PP_MM_OPTION_SLACK_WEBHOOK, pp_mm_encrypt( 'https://hooks.slack.com/services/T/B/X' ) );
		$this->assertSame( array( 'telegram', 'slack' ), array_keys( pp_mm_configured_channels() ) );
	}

	public function test_telegram_error_never_contains_token(): void {
		$this->configure_telegram();
		$GLOBALS['pp_test_response'] = array(
			'code' => 401,
			'body' => '{"ok":false,"description":"Unauthorized for bot' . self::token() . '"}',
		);
		$error                       = pp_mm_channel_send( 'telegram', 'ciao' );
		$this->assertStringStartsWith( 'HTTP 401', $error );
		$this->assertStringNotContainsString( self::token(), $error );
		$this->assertSame( $error, get_option( PP_MM_OPTION_CHANNEL_STATUS )['telegram']['error'] );
		$this->assertSame( 0, $GLOBALS['pp_test_requests'][0]['args']['redirection'] );
	}

	public function test_slack_escapes_markup(): void {
		update_option( PP_MM_OPTION_SLACK_WEBHOOK, pp_mm_encrypt( 'https://hooks.slack.com/services/T/B/X' ) );
		$GLOBALS['pp_test_response'] = array(
			'code' => 200,
			'body' => 'ok',
		);
		$this->assertSame( '', pp_mm_channel_send( 'slack', 'a < b & c' ) );
		$this->assertSame( '{"text":"a &lt; b &amp; c"}', $GLOBALS['pp_test_requests'][0]['args']['body'] );
	}

	public function test_own_mail_ko_is_notified_once_per_episode_and_recovery(): void {
		$this->configure_telegram();
		pp_mm_last_mail_error( 'SMTP connect() failed.' );

		pp_mm_track_own_mail( false );
		pp_mm_track_own_mail( false );
		$this->assertCount( 1, $GLOBALS['pp_test_requests'], 'un solo avviso per episodio' );
		$this->assertStringContainsString( 'cannot send emails', $GLOBALS['pp_test_requests'][0]['args']['body']['text'] );
		$this->assertStringContainsString( 'SMTP connect() failed.', $GLOBALS['pp_test_requests'][0]['args']['body']['text'] );

		pp_mm_track_own_mail( true );
		$this->assertCount( 2, $GLOBALS['pp_test_requests'] );
		$this->assertStringContainsString( 'sends emails again', $GLOBALS['pp_test_requests'][1]['args']['body']['text'] );
		$this->assertFalse( get_option( PP_MM_OPTION_OWN_MAIL_KO, false ) );

		pp_mm_track_own_mail( true );
		$this->assertCount( 2, $GLOBALS['pp_test_requests'], 'nessun messaggio se le mail funzionano' );
	}
}
