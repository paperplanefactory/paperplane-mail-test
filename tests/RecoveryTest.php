<?php

use PHPUnit\Framework\TestCase;

class RecoveryTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pp_test_options']  = array();
		$GLOBALS['pp_test_requests'] = array();
		$GLOBALS['pp_test_response'] = array(
			'code' => 200,
			'body' => 'ok',
		);
		update_option( PP_MM_OPTION_SLACK_WEBHOOK, pp_mm_encrypt( 'https://hooks.slack.com/services/T/B/X' ) );
	}

	public function test_any_successful_mail_ends_the_episode(): void {
		update_option( PP_MM_OPTION_OWN_MAIL_KO, array( 'since' => time() - 120 ) );

		pp_mm_on_mail_succeeded();
		$this->assertCount( 1, $GLOBALS['pp_test_requests'] );
		$this->assertStringContainsString( 'sends emails again', $GLOBALS['pp_test_requests'][0]['args']['body'] );
		$this->assertFalse( get_option( PP_MM_OPTION_OWN_MAIL_KO, false ) );

		pp_mm_on_mail_succeeded();
		$this->assertCount( 1, $GLOBALS['pp_test_requests'], 'nessun messaggio se non c\'era un problema aperto' );
	}
}
