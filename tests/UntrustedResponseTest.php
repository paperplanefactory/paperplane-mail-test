<?php

use PHPUnit\Framework\TestCase;

/** Le risposte dei siti controllati non sono attendibili: un sito compromesso non deve poter fermare gli altri. */
class UntrustedResponseTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pp_test_options']  = array();
		$GLOBALS['pp_test_requests'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	private function check( int $code, string $body, array $headers = array(), string $url = 'https://8.8.8.8' ): array {
		$GLOBALS['pp_test_response'] = compact( 'code', 'body', 'headers' );
		return pp_mm_check_site(
			array(
				'url'    => $url,
				'secret' => pp_mm_encrypt( 'test-key' ),
			)
		);
	}

	public function test_response_size_is_limited(): void {
		$result = $this->check( 200, '{"success":true,"message":"Mail sent successfully."}' );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'Mail sent successfully.', $result['message'] );
		$this->assertSame( PP_MM_MAX_RESPONSE_BYTES, $GLOBALS['pp_test_requests'][0]['args']['limit_response_size'] );
	}

	public function test_long_texts_are_shortened(): void {
		$long = str_repeat( 'A', 70000 );

		$result = $this->check(
			200,
			wp_json_encode(
				array(
					'success' => true,
					'message' => $long,
				)
			)
		);
		$this->assertTrue( $result['success'] );
		$this->assertLessThanOrEqual( PP_MM_MAX_MESSAGE_LEN, mb_strlen( $result['message'] ) );

		$result = $this->check(
			302,
			$long,
			array(
				'location' => $long,
				'server'   => array( $long, 'x' ),
			)
		);
		$this->assertFalse( $result['success'] );
		$this->assertLessThanOrEqual( PP_MM_MAX_MESSAGE_LEN, mb_strlen( $result['message'] ) );
		$this->assertLessThanOrEqual( PP_MM_MAX_DETAIL_LEN, mb_strlen( $result['detail'] ) );
		$this->assertStringContainsString( 'update the site URL', $result['message'], 'il consiglio resta leggibile' );
	}

	public function test_invalid_characters_are_removed(): void {
		$text = pp_mm_clean_remote_text( "Errore \xE8\x00\n\tgrave", 100 );
		$this->assertTrue( mb_check_encoding( $text, 'UTF-8' ) );
		$this->assertDoesNotMatchRegularExpression( '/[\x00-\x1F]/', $text );
		$this->assertStringEndsWith( 'grave', $text );
	}

	/** @dataProvider hosts */
	public function test_host_is_normalized( string $host, string $expected ): void {
		$this->assertSame( $expected, pp_mm_ascii_host( $host ) );
	}

	public function hosts(): array {
		return array(
			array( 'WWW.Example.COM', 'www.example.com' ),
			array( '8.8.8.8', '8.8.8.8' ),
			array( '%31%32%37.0.0.1', '' ),
			array( "example.com\n", '' ),
			array( '[::1]', '' ),
			array( '', '' ),
		);
	}

	public function test_accented_domain_uses_the_same_host_everywhere(): void {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			$this->assertSame( '', pp_mm_ascii_host( 'perché.example' ) );
			return;
		}
		pp_mm_remote_post_pinned( 'https://perché.example:8443/wp-json/x', array(), '8.8.8.8' );
		$this->assertSame( 'https://xn--perch-fsa.example:8443/wp-json/x', $GLOBALS['pp_test_requests'][0]['url'] );
	}

	public function test_private_addresses_are_refused(): void {
		foreach ( array( '10.0.0.5', '127.0.0.1', '100.64.0.1' ) as $ip ) {
			$this->assertSame( 'private', pp_mm_check_url( "https://$ip" )['code'] );
		}
	}

	/** @dataProvider client_details */
	public function test_client_mail_detail_has_no_links( string $detail, string $forbidden ): void {
		$clean = pp_mm_client_mail_detail( $detail );
		$this->assertStringNotContainsStringIgnoringCase( $forbidden, $clean );
		$this->assertStringContainsString( '[…]', $clean );
	}

	public function client_details(): array {
		return array(
			array( 'Confirm at https://login.example.net/a?b=1 now', 'login' ),
			array( 'Confirm at HTTPS://LOGIN.EXAMPLE.NET', 'login' ),
			array( 'Go to www.example.net/a', 'example' ),
			array( 'Go to example.net/account', 'account' ),
			array( 'Go to perché.example/account', 'account' ),
			array( 'Go to http://93.184.216.34/x', '93.184' ),
			array( 'Go to 93.184.216.34/x', '93.184' ),
			array( 'Write to help@example.net', 'example' ),
		);
	}

	public function test_client_mail_detail_keeps_useful_errors(): void {
		foreach ( array( 'SMTP Error: Could not authenticate.', 'HTTP 503 · Server: nginx/1.25.3' ) as $detail ) {
			$this->assertSame( $detail, pp_mm_client_mail_detail( $detail ) );
		}
	}

	public function test_result_is_saved_even_if_the_database_refuses_the_text(): void {
		$db              = new class() {
			public $prefix  = 'wp_';
			public $updates = array();
			public $inserts = array();
			public function update( $table, $fields ) {
				$this->updates[] = $fields;
				return count( $this->updates ) === 1 ? false : 1;
			}
			public function insert( $table, $row ) {
				$this->inserts[] = $row;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $db;

		$site = pp_mm_apply_result(
			array(
				'id'          => 1,
				'url'         => 'https://example.com',
				'secret'      => 'x',
				'last_status' => 'error',
				'error_since' => 100,
			),
			array(
				'success' => false,
				'message' => 'refused',
				'detail'  => 'refused',
			)
		);
		$this->assertIsArray( $site );
		$this->assertCount( 2, $db->updates );
		$this->assertSame( 'error', $db->updates[1]['last_status'] );
		$this->assertGreaterThan( 100, $db->updates[1]['last_check'] );
		$this->assertStringNotContainsString( 'refused', $db->updates[1]['last_message'] . $db->updates[1]['last_detail'] . $db->inserts[0]['message'] );
	}
}
