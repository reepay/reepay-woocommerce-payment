<?php
/**
 * Class ApiTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;
use Reepay\Checkout\Utils\TimeKeeper;

/**
 * Tests for the real Api class.
 *
 * Unlike the other gateway tests, these do NOT use $this->api_mock — that mock
 * replaces the whole Api class via DI, which would hide the logic under test here
 * (Api::get_configurations, Api::recurring). Instead, a real Api instance is used
 * and the WordPress `pre_http_request` filter intercepts the HTTP call itself.
 *
 * @covers \Reepay\Checkout\Api
 * @group api
 */
class ApiTest extends Reepay_UnitTestCase {

	/**
	 * Real (non-mocked) Api instance under test.
	 *
	 * @var Api
	 */
	private Api $api;

	/**
	 * Sets up the real Api instance and a usable API key for each test.
	 */
	public function set_up() {
		parent::set_up();

		$this->api = new Api();
		$this->api->set_logging_source( 'reepay_checkout' );

		self::$options->set_options(
			array(
				'test_mode'   => 'no',
				'debug'       => 'no',
				'private_key' => 'priv_test_key_for_unit_tests',
			)
		);
	}

	/**
	 * Removes any pre_http_request mock added by a test.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );

		parent::tear_down();
	}

	/**
	 * Intercepts wp_remote_request() and returns a canned response, capturing the
	 * request args (method, url, body) that were sent into $captured_args.
	 *
	 * @param array $captured_args  Filled by reference with the last request's args + url.
	 * @param mixed $response_body  Value to json-encode as the response body.
	 * @param int   $http_code      HTTP status code to simulate.
	 */
	private function mock_http_request( array &$captured_args, $response_body, int $http_code = 200 ) {
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( &$captured_args, $response_body, $http_code ) {
				$captured_args         = $parsed_args;
				$captured_args['url']  = $url;

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( $response_body ),
					'response' => array(
						'code'    => $http_code,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * Intercepts wp_remote_request() and returns different canned responses depending on
	 * which URL substring matches, so a single real Api instance can be driven through a
	 * multi-request flow (e.g. get_invoice_data() followed by settle()).
	 *
	 * @param array<string, mixed> $responses_by_url_substring map of URL substring => response body.
	 * @param array                $captured_args               filled by reference with the
	 *                                                           args of whichever request's URL
	 *                                                           matches $capture_url_substring
	 *                                                           - useful when a flow makes
	 *                                                           multiple requests and only one
	 *                                                           needs to be asserted on.
	 * @param string|null          $capture_url_substring        URL substring to capture args for.
	 */
	private function mock_http_request_by_url( array $responses_by_url_substring, array &$captured_args = array(), ?string $capture_url_substring = null ) {
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $responses_by_url_substring, &$captured_args, $capture_url_substring ) {
				if ( null !== $capture_url_substring && false !== strpos( $url, $capture_url_substring ) ) {
					$captured_args        = $parsed_args;
					$captured_args['url'] = $url;
				}

				foreach ( $responses_by_url_substring as $needle => $body ) {
					if ( false !== strpos( $url, $needle ) ) {
						return array(
							'headers'  => array(),
							'body'     => wp_json_encode( $body ),
							'response' => array(
								'code'    => 200,
								'message' => 'OK',
							),
							'cookies'  => array(),
							'filename' => null,
						);
					}
				}

				return $preempt;
			},
			10,
			3
		);
	}

	// -----------------------------------------------------------------------
	// request() debug logging
	// -----------------------------------------------------------------------

	/**
	 * Test @see Api::request does not write secret values from the response to the log.
	 */
	public function test_request_debug_log_redacts_secret() {
		self::$options->set_options( array( 'debug' => 'yes' ) );

		$captured = array();
		$this->mock_http_request(
			$captured,
			array(
				'urls'   => array( 'https://example.test/' ),
				'secret' => 'super_secret_value_123',
			)
		);

		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;

				return null;
			}
		);

		$result = $this->api->request( 'GET', 'https://api.reepay.com/v1/account/webhook_settings' );
		remove_all_filters( 'woocommerce_logger_log_message' );

		$this->assertSame( 'super_secret_value_123', $result['secret'], 'The caller still receives the secret' );
		$this->assertNotEmpty( $logged );
		$this->assertStringNotContainsString( 'super_secret_value_123', implode( "\n", $logged ) );
		$this->assertStringContainsString( '***REDACTED***', implode( "\n", $logged ) );
	}

	/**
	 * Collects every message written to the WooCommerce log while $callback runs.
	 *
	 * @param callable $callback code to run.
	 *
	 * @return string all log messages joined by newlines.
	 */
	private function capture_log( callable $callback ): string {
		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;

				return null;
			}
		);

		try {
			$callback();
		} finally {
			remove_all_filters( 'woocommerce_logger_log_message' );
		}

		return implode( "\n", $logged );
	}

	/**
	 * RWP-01: the debug log masks the webhook secret and the webhook basic auth
	 * username and password in the response, and the caller still gets the real values.
	 */
	public function test_request_debug_log_redacts_webhook_credentials_in_response() {
		self::$options->set_options( array( 'debug' => 'yes' ) );

		$captured = array();
		$this->mock_http_request(
			$captured,
			array(
				'urls'        => array( 'https://example.test/' ),
				'event_types' => array( 'invoice_settled' ),
				'secret'      => 'whsec_rwp01_value',
				'username'    => 'rwp01_basic_user',
				'password'    => 'rwp01_basic_pass',
			)
		);

		$result = null;
		$all    = $this->capture_log(
			function () use ( &$result ) {
				$result = $this->api->request( 'GET', 'https://api.reepay.com/v1/account/webhook_settings' );
			}
		);

		$this->assertSame( 'whsec_rwp01_value', $result['secret'], 'The caller still receives the secret' );
		$this->assertSame( 'rwp01_basic_pass', $result['password'] );
		$this->assertStringNotContainsString( 'whsec_rwp01_value', $all );
		$this->assertStringNotContainsString( 'rwp01_basic_user', $all );
		$this->assertStringNotContainsString( 'rwp01_basic_pass', $all );
		$this->assertStringContainsString( 'example.test', $all, 'Non-sensitive fields stay in the log' );
		$this->assertStringContainsString( 'invoice_settled', $all );
	}

	/**
	 * RWP-01: request params with a password or *_key field are masked in both the
	 * "Request:" line and the "request" field, and the HTTP body sent to Frisbii is unchanged.
	 */
	public function test_request_debug_log_redacts_sensitive_request_params() {
		self::$options->set_options( array( 'debug' => 'yes' ) );

		$captured = array();
		$this->mock_http_request( $captured, array( 'ok' => true ) );

		$params = array(
			'urls'     => array( 'https://example.test/' ),
			'username' => 'rwp01_param_user',
			'password' => 'rwp01_param_pass',
			'api_key'  => 'rwp01_param_key',
		);

		$all = $this->capture_log(
			function () use ( $params ) {
				$this->api->request( 'PUT', 'https://api.reepay.com/v1/account/webhook_settings', $params );
			}
		);

		$this->assertStringContainsString( 'Request: PUT', $all );
		$this->assertStringNotContainsString( 'rwp01_param_user', $all );
		$this->assertStringNotContainsString( 'rwp01_param_pass', $all );
		$this->assertStringNotContainsString( 'rwp01_param_key', $all );
		$this->assertGreaterThanOrEqual( 2, substr_count( $all, '***REDACTED***' ) );
		$this->assertStringContainsString( 'example.test', $all );

		$this->assertSame( $params, json_decode( $captured['body'], true ), 'The request sent to Frisbii is unchanged' );
	}

	/**
	 * RWP-01: a non-JSON response body that mentions a password is replaced in the debug log.
	 */
	public function test_request_debug_log_masks_non_json_body_with_credential() {
		self::$options->set_options( array( 'debug' => 'yes' ) );

		add_filter(
			'pre_http_request',
			function () {
				return array(
					'headers'  => array(),
					'body'     => 'password=rwp01_raw_pass',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);

		$all = $this->capture_log(
			function () {
				$this->api->request( 'GET', 'https://api.reepay.com/v1/account' );
			}
		);

		$this->assertStringNotContainsString( 'rwp01_raw_pass', $all );
		$this->assertStringContainsString( '***REDACTED***', $all );
	}

	/**
	 * RWP-04: with Debug on, the request and response log of a charge session holds no personal
	 * data and no order key, and the HTTP body sent to Frisbii is unchanged.
	 */
	public function test_request_debug_log_removes_personal_data_and_order_key() {
		self::$options->set_options( array( 'debug' => 'yes' ) );

		$captured = array();
		$this->mock_http_request(
			$captured,
			array(
				'id'       => 'cs_rwp04',
				'customer' => array(
					'handle' => 'cust-rwp04',
					'email'  => 'rwp04-api@example.com',
				),
			)
		);

		$params = array(
			'order'      => array(
				'handle'   => 'order-rwp04',
				'customer' => array(
					'handle'  => 'cust-rwp04',
					'email'   => 'rwp04-api@example.com',
					'phone'   => '+4512311111',
					'address' => 'Apivej 4',
				),
			),
			'accept_url' => 'https://shop.test/checkout/order-received/4/?key=wc_order_ApiKey04',
		);

		$all = $this->capture_log(
			function () use ( $params ) {
				$this->api->request( 'POST', 'https://checkout-api.reepay.com/v1/session/charge', $params );
			}
		);

		$this->assertStringContainsString( 'order-rwp04', $all );
		$this->assertStringContainsString( 'cust-rwp04', $all );
		foreach ( array( 'rwp04-api@example.com', '+4512311111', 'Apivej 4', 'ApiKey04' ) as $value ) {
			$this->assertStringNotContainsString( $value, $all );
		}

		$this->assertSame( $params, json_decode( $captured['body'], true ), 'The request sent to Frisbii is unchanged' );
	}

	/**
	 * Test @see Api::recurring does not write the customer's personal data to the log.
	 */
	public function test_recurring_log_has_no_customer_personal_data() {
		$order = $this->order_generator->order();
		$order->set_billing_email( 'pii-test@example.com' );
		$order->set_billing_phone( '+4512345678' );
		$order->set_billing_address_1( 'Secret Street 1' );
		$order->save();

		$captured = array();
		$this->mock_http_request( $captured, array( 'id' => 'session_1' ) );

		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;

				return null;
			}
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);
		remove_all_filters( 'woocommerce_logger_log_message' );

		$all = implode( "\n", $logged );
		$this->assertStringContainsString( 'session_recurring_request', $all );
		$this->assertStringContainsString( 'customer-1', $all );
		$this->assertStringNotContainsString( 'pii-test@example.com', $all );
		$this->assertStringNotContainsString( '+4512345678', $all );
		$this->assertStringNotContainsString( 'Secret Street 1', $all );

		$body = json_decode( $captured['body'], true );
		$this->assertSame( 'pii-test@example.com', $body['create_customer']['email'], 'The request to Frisbii still carries the data' );
	}

	/**
	 * Test @see Api::request keeps the live key on the retry after a rate-limit response
	 * when force_live is set while test mode is on. Takes about 10 seconds (the retry waits).
	 */
	public function test_request_retry_after_rate_limit_keeps_force_live() {
		self::$options->set_options(
			array(
				'test_mode'        => 'yes',
				'private_key_test' => 'priv_test_mode_key',
				'private_key'      => 'priv_live_mode_key',
			)
		);

		$authorizations = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args ) use ( &$authorizations ) {
				$authorizations[] = $parsed_args['headers']['Authorization'];
				$limited          = 1 === count( $authorizations );

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( $limited ? array( 'error' => 'Request rate limit exceeded' ) : array( 'ok' => true ) ),
					'response' => array(
						'code'    => $limited ? 429 : 200,
						'message' => $limited ? 'Too Many Requests' : 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			2
		);

		$result = $this->api->request( 'GET', 'https://api.reepay.com/v1/account', array(), true );

		$this->assertSame( array( 'ok' => true ), $result );
		$this->assertCount( 2, $authorizations );
		$this->assertSame( $authorizations[0], $authorizations[1], 'The retry must use the same key as the first request' );
		$this->assertSame( 'Basic ' . base64_encode( 'priv_live_mode_key:' ), $authorizations[0] );
	}

	// -----------------------------------------------------------------------
	// get_configurations()
	// -----------------------------------------------------------------------

	/**
	 * Test @see Api::get_configurations returns the parsed list from the API
	 * and calls the correct endpoint/method.
	 */
	public function test_get_configurations_returns_parsed_list() {
		$configurations = array(
			array(
				'name'   => 'Default configuration',
				'handle' => 'default',
			),
			array(
				'name'   => 'Boyd test',
				'handle' => 'boyd-test',
			),
		);

		$captured_args = array();
		$this->mock_http_request( $captured_args, $configurations );

		$result = $this->api->get_configurations();

		$this->assertSame( $configurations, $result );
		$this->assertSame( 'GET', $captured_args['method'] );
		$this->assertSame( 'https://checkout-api.reepay.com/v1/configuration', $captured_args['url'] );
	}

	/**
	 * Test @see Api::get_configurations returns a WP_Error (not a fatal error)
	 * when the API call fails.
	 */
	public function test_get_configurations_returns_wp_error_on_api_failure() {
		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'code'    => Api::ERROR_CODES['Unauthorized'],
				'error'   => 'unauthorized',
				'message' => 'Invalid credentials',
			),
			401
		);

		$result = $this->api->get_configurations();

		$this->assertWPError( $result );
	}

	// -----------------------------------------------------------------------
	// recurring() — "configuration" param injection
	// -----------------------------------------------------------------------

	/**
	 * Test @see Api::recurring includes the "configuration" param in the request
	 * body when a payment window configuration is set.
	 */
	public function test_recurring_includes_configuration_param_when_setting_present() {
		self::$options->set_option( 'payment_window_configuration', 'boyd-test' );

		$order = $this->order_generator->order();

		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'id'  => 'session_1',
				'url' => 'https://checkout.reepay.com/pay/session_1',
			)
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$body = json_decode( $captured_args['body'], true );

		$this->assertSame( 'boyd-test', $body['configuration'] ?? null );
	}

	/**
	 * RWP-03: Test @see Api::recurring reads the minimum age from the order, also when the
	 * cart is empty (paying an existing order).
	 */
	public function test_recurring_adds_minimum_age_from_order_when_cart_is_empty() {
		self::$options->set_option( 'age_verification', 'yes' );

		$product = self::$product_generator->generate( 'simple', array( 'regular_price' => '10' ) );
		update_post_meta( $product->get_id(), '_reepay_enable_age_verification', 'yes' );
		update_post_meta( $product->get_id(), '_reepay_minimum_age', '21' );

		$order = $this->order_generator->order();
		$order->add_product( $product, 1 );
		$order->save();

		$this->cart_generator->replace_global_cart();
		$this->assertTrue( WC()->cart->is_empty() );

		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'id'  => 'session_1',
				'url' => 'https://checkout.reepay.com/pay/session_1',
			)
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$body = json_decode( $captured_args['body'], true );

		$this->assertSame( 21, $body['minimum_user_age'] ?? null );
		$this->assertSame( 21, $body['session_data']['mpo_minimum_user_age'] ?? null );
	}

	/**
	 * Test @see Api::recurring falls back to the "default" configuration handle
	 * when no payment window configuration is set, so Reepay does not pick
	 * whichever checkout handle happened to be created last.
	 */
	public function test_recurring_defaults_configuration_param_when_setting_empty() {
		self::$options->set_option( 'payment_window_configuration', '' );

		$order = $this->order_generator->order();

		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'id'  => 'session_1',
				'url' => 'https://checkout.reepay.com/pay/session_1',
			)
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$body = json_decode( $captured_args['body'], true );

		$this->assertSame( 'default', $body['configuration'] ?? null );
	}

	// -----------------------------------------------------------------------
	// recurring() — VAT number
	// -----------------------------------------------------------------------

	/**
	 * Test @see Api::recurring includes the customer's VAT number from order meta
	 * in the create_customer payload.
	 */
	public function test_recurring_includes_vat_number_from_order_meta() {
		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );
		$order = $this->order_generator->order();

		$captured_calls = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $parsed_args['method'],
					'url'    => $url,
					'body'   => $parsed_args['body'] ?? null,
				);

				$response_body = str_contains( $url, 'session/recurring' )
					? array(
						'id'  => 'session_1',
						'url' => 'https://checkout.reepay.com/pay/session_1',
					)
					: array( 'handle' => 'customer-1' );

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( $response_body ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$recurring_call = null;
		foreach ( $captured_calls as $call ) {
			if ( str_contains( $call['url'], 'session/recurring' ) ) {
				$recurring_call = $call;
			}
		}

		$this->assertNotNull( $recurring_call, 'Expected a session/recurring request' );

		$body = json_decode( $recurring_call['body'], true );

		$this->assertSame( 'DK32097901', $body['create_customer']['vat'] ?? null );
	}

	/**
	 * Test @see Api::recurring sends an empty VAT value when the order has no
	 * VAT meta set.
	 */
	public function test_recurring_sends_empty_vat_when_no_vat_meta() {
		$order = $this->order_generator->order();

		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'id'  => 'session_1',
				'url' => 'https://checkout.reepay.com/pay/session_1',
			)
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$body = json_decode( $captured_args['body'], true );

		$this->assertSame( '', $body['create_customer']['vat'] ?? null );
	}

	// -----------------------------------------------------------------------
	// recurring() — VAT sync to existing customer
	// -----------------------------------------------------------------------

	/**
	 * Test @see Api::recurring fires a PUT /v1/customer/{handle} request to sync
	 * the VAT number onto the persisted Frisbii customer record.
	 */
	public function test_recurring_syncs_vat_to_existing_customer() {
		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );
		$order = $this->order_generator->order();

		$captured_calls = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $parsed_args['method'],
					'url'    => $url,
					'body'   => $parsed_args['body'] ?? null,
				);

				$response_body = str_contains( $url, 'session/recurring' )
					? array(
						'id'  => 'session_1',
						'url' => 'https://checkout.reepay.com/pay/session_1',
					)
					: array( 'handle' => 'customer-1' );

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( $response_body ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		$vat_sync_call = null;
		foreach ( $captured_calls as $call ) {
			if ( 'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ) ) {
				$vat_sync_call = $call;
			}
		}

		$this->assertNotNull( $vat_sync_call, 'Expected a PUT request to sync the VAT number to the existing Frisbii customer' );

		$body = json_decode( $vat_sync_call['body'], true );
		$this->assertSame( 'DK32097901', $body['vat'] ?? null );
	}

	/**
	 * Test @see Api::recurring does not fire a customer-sync PUT request when the
	 * order has no VAT number — a previously-set VAT number on the customer must
	 * NOT be cleared just because one order omitted it, since Frisbii's customer
	 * record is shared across all of that customer's invoices.
	 */
	public function test_recurring_does_not_sync_vat_when_none_present() {
		$order = $this->order_generator->order();

		$captured_calls = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $parsed_args['method'],
					'url'    => $url,
				);

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						array(
							'id'  => 'session_1',
							'url' => 'https://checkout.reepay.com/pay/session_1',
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$this->api->recurring(
			array(),
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		foreach ( $captured_calls as $call ) {
			$this->assertFalse(
				'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ),
				'Did not expect a customer-sync PUT request when there is no VAT number'
			);
		}
	}

	// -----------------------------------------------------------------------
	// capture_payment() — 'settled' item meta tracking (BWPM-286)
	// -----------------------------------------------------------------------

	/**
	 * Regression test for BWPM-286: modified orders got settled for their full original
	 * amount. When capture_payment() is told it captured the full remaining balance
	 * ($mark_items_settled = true), it must mark the order's not-yet-settled items as
	 * 'settled'. This is what lets a second, independent auto-settle handler
	 * (OrderCapture::multi_settle(), hooked to the same woocommerce_order_status_changed
	 * event as OrderStatuses::order_status_changed()) recognize the balance is already
	 * captured and skip it, instead of resending the same amount again - which the API
	 * rejects, triggering a fallback that silently settles whatever remains authorized
	 * and overcharges the customer.
	 *
	 * @see \Reepay\Checkout\Api::capture_payment
	 */
	public function test_capture_payment_marks_items_settled_when_requested() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 20.00 )
		);

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		$this->mock_http_request_by_url(
			array(
				'/invoice/' => array(
					'state'             => 'authorized',
					'authorized_amount' => 2000,
					'settled_amount'    => 0,
					'refunded_amount'   => 0,
				),
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
			)
		);

		$result = $this->api->capture_payment( $order, 20.00, true );

		$this->assertFalse( is_wp_error( $result ), 'capture_payment unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
		$this->assertNotEmpty( WC_Order_Factory::get_order_item( $order_item_id )->get_meta( 'settled' ) );
	}

	/**
	 * Regression test for BWPM-286: without $mark_items_settled, capture_payment() must
	 * keep its original behavior and leave order items untouched. This covers the
	 * existing Admin\Ajax call sites - in particular capture_partly(), which genuinely
	 * captures a partial amount and must not have items falsely marked as fully settled.
	 *
	 * @see \Reepay\Checkout\Api::capture_payment
	 */
	public function test_capture_payment_does_not_mark_items_settled_by_default() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 20.00 )
		);

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		$this->mock_http_request_by_url(
			array(
				'/invoice/' => array(
					'state'             => 'authorized',
					'authorized_amount' => 2000,
					'settled_amount'    => 0,
					'refunded_amount'   => 0,
				),
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
			)
		);

		$result = $this->api->capture_payment( $order, 20.00 );

		$this->assertFalse( is_wp_error( $result ), 'capture_payment unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
		$this->assertEmpty( WC_Order_Factory::get_order_item( $order_item_id )->get_meta( 'settled' ) );
	}

	// -----------------------------------------------------------------------
	// settle() - BWSM-114
	// -----------------------------------------------------------------------

	/**
	 * Regression test for BWSM-114: Api::settle() must respect an explicitly
	 * provided $amount even when $items_data is empty/false - exactly how
	 * OrderCapture::settle_amount() calls it for a manual "Capture Specified
	 * Amount". Previously, any falsy $items_data (regardless of $amount)
	 * triggered a full InstantSettle::calculate_instant_settle() recalculation
	 * that silently discarded the caller's $amount and sent a completely
	 * different value to Frisbii - e.g. attempting to capture the last 0.01 kr
	 * of a stuck order would instead resend the whole order's recalculated
	 * total, which the API correctly rejects as "Amount higher than authorized
	 * amount" - leaving merchants with no way to manually recover such orders.
	 *
	 * @see \Reepay\Checkout\Api::settle
	 */
	public function test_settle_respects_explicit_amount_when_items_data_empty() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 257.63 ) );

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		// settle() makes two calls on success: the POST to /settle itself, then a
		// GET to /invoice/{handle} afterwards to verify the transaction - capture
		// the former specifically, since both would otherwise return the same
		// canned response and the GET would overwrite the args we want to assert on.
		$captured_settle_args = array();
		$this->mock_http_request_by_url(
			array(
				'/settle'   => array(
					'state'             => 'settled',
					'transaction'       => 'transaction_1',
					'authorized_amount' => 25763,
					'amount'            => 25763,
				),
				'/invoice/' => array(
					'state'             => 'settled',
					'authorized_amount' => 25763,
					'settled_amount'    => 1,
				),
			),
			$captured_settle_args,
			'/settle'
		);

		// Mirrors OrderCapture::settle_amount()'s exact call: a flat 1-minor-unit
		// amount (0.01 kr) with no itemized order_lines.
		$result = $this->api->settle( $order, 1, false, false );

		$this->assertFalse( is_wp_error( $result ), 'settle() unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );

		$sent_body = json_decode( $captured_settle_args['body'], true );

		$this->assertSame( 'POST', $captured_settle_args['method'] ?? null );
		$this->assertSame( 'https://api.reepay.com/v1/charge/order-' . $order->get_id() . '/settle', $captured_settle_args['url'] ?? null );
		$this->assertSame( 1, $sent_body['amount'] ?? null, 'settle() must send the caller-provided amount (1), not a recalculated full-order amount' );
		$this->assertArrayNotHasKey( 'order_lines', $sent_body, 'A flat-amount settle (no items_data) must not include order_lines' );
	}

	/**
	 * BWPM-324 (Option A): with "Skip order lines" enabled, settle() sends only a flat amount,
	 * even when item data is passed, so Frisbii applies the account default VAT.
	 */
	public function test_settle_sends_flat_amount_when_skip_order_lines_enabled() {
		self::$options->set_option( 'skip_order_lines', 'yes' );

		try {
			$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
			$this->order_generator->add_product( 'simple', array( 'regular_price' => 100.00 ) );

			$order = $this->order_generator->order();
			$order->calculate_totals();
			$order->save();

			$captured_settle_args = array();
			$this->mock_http_request_by_url(
				array(
					'/settle'   => array(
						'state'       => 'settled',
						'transaction' => 'transaction_1',
					),
					'/invoice/' => array(
						'state'             => 'settled',
						'authorized_amount' => 10000,
						'settled_amount'    => 10000,
					),
				),
				$captured_settle_args,
				'/settle'
			);

			$items_data = array(
				array(
					'ordertext'       => __( 'Order Total', 'reepay-checkout-gateway' ),
					'quantity'        => 1,
					'amount'          => 10000,
					'vat'             => 0,
					'amount_incl_vat' => true,
				),
			);

			$result = $this->api->settle( $order, 10000, $items_data, $order->get_items() );

			$this->assertFalse( is_wp_error( $result ), 'settle() unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );

			$sent_body = json_decode( $captured_settle_args['body'], true );

			$this->assertSame( 10000, $sent_body['amount'] ?? null );
			$this->assertArrayNotHasKey( 'order_lines', $sent_body, 'Skip order lines must not send order_lines at settle' );
		} finally {
			self::$options->set_option( 'skip_order_lines', 'no' );
		}
	}

	/**
	 * Test @see \Reepay\Checkout\Api::settle falls back to a full
	 * InstantSettle::calculate_instant_settle() amount when the caller provides
	 * neither $amount nor $items_data - preserving the original default-settle
	 * behavior that other callers (e.g. webhook-driven settlement) rely on.
	 */
	public function test_settle_falls_back_to_instant_settle_when_both_missing() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => 20.00,
				'virtual'       => true,
			)
		);

		self::$options->set_option( 'settle', array( \Reepay\Checkout\OrderFlow\InstantSettle::SETTLE_VIRTUAL ) );

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		$captured_settle_args = array();
		$this->mock_http_request_by_url(
			array(
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
				'/invoice/' => array(
					'state'             => 'settled',
					'authorized_amount' => 2000,
					'settled_amount'    => 2000,
				),
			),
			$captured_settle_args,
			'/settle'
		);

		$result = $this->api->settle( $order );

		$this->assertFalse( is_wp_error( $result ), 'settle() unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );

		$sent_body = json_decode( $captured_settle_args['body'], true );

		$this->assertSame( 2000, $sent_body['amount'] ?? null, 'With neither $amount nor $items_data provided, settle() must derive both from InstantSettle' );
	}

	/**
	 * Regression test for RSCC-005: a failed invoice lookup must make capture_payment()
	 * return the WP_Error instead of raising "Cannot use object of type WP_Error as array".
	 *
	 * @see \Reepay\Checkout\Api::capture_payment
	 */
	public function test_capture_payment_returns_wp_error_when_invoice_lookup_fails() {
		// Default order is not paid via Reepay, so get_invoice_data() returns a WP_Error.
		$order = $this->order_generator->order();

		$result = $this->api->capture_payment( $order, 20.00 );

		$this->assertTrue( is_wp_error( $result ) );
	}

	/**
	 * Regression test for RSCC-005: when settle() is rejected with "Amount higher than
	 * authorized amount" and the follow-up invoice lookup fails, the original WP_Error
	 * must be returned instead of a fatal error.
	 *
	 * @see \Reepay\Checkout\Api::settle
	 */
	public function test_settle_returns_wp_error_when_invoice_lookup_fails_during_retry() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 20.00 ) );

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) {
				$is_settle = false !== strpos( $url, '/settle' );

				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						$is_settle ?
							array(
								'code'    => 102,
								'error'   => 'Amount higher than authorized amount',
								'message' => 'Amount higher than authorized amount',
							) :
							array(
								'code'    => 2,
								'error'   => 'Internal error',
								'message' => 'Internal error',
							)
					),
					'response' => array(
						'code'    => $is_settle ? 400 : 500,
						'message' => 'Error',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$result = $this->api->settle(
			$order,
			2000,
			array(
				array(
					'ordertext' => 'Item',
					'amount'    => 2000,
					'vat'       => 0.25,
					'quantity'  => 1,
				),
			),
			true
		);

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertStringContainsString( 'Amount higher than authorized amount', $result->get_error_message() );
	}

	/**
	 * Regression test for RSCC-006: on a transient miss get_customer_handle() used to fetch the
	 * invoice and then discard it. It must return null without calling the API.
	 *
	 * @see \Reepay\Checkout\Api::get_customer_handle
	 */
	public function test_get_customer_handle_makes_no_api_call_on_transient_miss() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );

		$order = $this->order_generator->order();
		$order->set_status( 'processing' );
		$order->save();

		$requests = 0;
		add_filter(
			'pre_http_request',
			function ( $preempt ) use ( &$requests ) {
				++$requests;

				return $preempt;
			}
		);

		$this->assertNull( $this->api->get_customer_handle( $order ) );
		$this->assertSame( 0, $requests );
	}

	/**
	 * A cached invoice with a customer is still used.
	 *
	 * @see \Reepay\Checkout\Api::get_customer_handle
	 */
	public function test_get_customer_handle_uses_cached_invoice_customer() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );

		$order = $this->order_generator->order();
		$order->set_status( 'processing' );
		$order->save();

		set_transient( 'reepay_invoice_' . rp_get_order_handle( $order ), array( 'customer' => 'customer-cached' ), 60 );

		$this->assertSame( 'customer-cached', $this->api->get_customer_handle( $order ) );
	}

	/**
	 * Values that change a URL when they are concatenated unencoded (RSCC-007).
	 *
	 * @return array<string, array{0: string, 1: string}> raw value => expected path segment.
	 */
	public function special_handle_provider(): array {
		return array(
			'slash'     => array( 'a/b', 'a%2Fb' ),
			'query'     => array( 'a?x=1', 'a%3Fx%3D1' ),
			'fragment'  => array( 'a#b', 'a%23b' ),
			'ampersand' => array( 'a&size=1', 'a%26size%3D1' ),
			'traversal' => array( '../x', '..%2Fx' ),
			'space'     => array( 'a b', 'a%20b' ),
			'non-ascii' => array( 'å-ø', '%C3%A5-%C3%B8' ),
		);
	}

	/**
	 * A handle with special characters stays one path segment.
	 *
	 * @dataProvider special_handle_provider
	 *
	 * @param string $raw      handle as received.
	 * @param string $expected expected encoded segment.
	 */
	public function test_invoice_handle_is_one_path_segment( string $raw, string $expected ) {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array( 'handle' => 'x' ) );

		$this->api->get_invoice_by_handle( $raw );

		$this->assertSame( 'https://api.reepay.com/v1/invoice/' . $expected, $captured_args['url'] ?? null );
	}

	/**
	 * A normal handle gives the same URL as before the change.
	 */
	public function test_normal_handle_url_is_unchanged() {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array( 'handle' => 'x' ) );

		$this->api->get_invoice_by_handle( 'order-123' );

		$this->assertSame( 'https://api.reepay.com/v1/invoice/order-123', $captured_args['url'] ?? null );
	}

	/**
	 * Dot segments and empty segments are refused and no request is sent.
	 *
	 * @testWith ["."]
	 *           [".."]
	 *           [""]
	 *
	 * @param string $raw handle as received.
	 */
	public function test_dot_and_empty_segments_are_not_sent( string $raw ) {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array( 'handle' => 'x' ) );

		$result = $this->api->delete_payment_method( $raw );

		$this->assertWPError( $result );
		$this->assertSame( array(), $captured_args, 'No HTTP request must be sent for an invalid path.' );
	}

	/**
	 * A URL that carries an already encoded dot segment is refused by request() itself.
	 */
	public function test_encoded_dot_segment_in_url_is_not_sent() {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array() );

		$result = $this->api->request( 'GET', 'https://api.reepay.com/v1/customer/%2e%2e/account' );

		$this->assertWPError( $result );
		$this->assertSame( array(), $captured_args );
	}

	/**
	 * A raw value that already looks encoded is encoded again, so it stays one literal segment.
	 */
	public function test_percent_sequence_in_handle_is_encoded_again() {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array() );

		$this->api->get_invoice_by_handle( '%2e%2e' );

		$this->assertSame( 'https://api.reepay.com/v1/invoice/%252e%252e', $captured_args['url'] ?? null );
	}

	/**
	 * Invoice and transaction ids from an event are encoded as separate segments.
	 */
	public function test_session_event_id_is_encoded() {
		$captured_args = array();
		$this->mock_http_request( $captured_args, array() );

		$this->api->get_session_events( 'cs_1/../../account' );

		$this->assertSame( 'https://checkout-api.reepay.com/v1/event/cs_1%2F..%2F..%2Faccount', $captured_args['url'] ?? null );
	}

	/**
	 * Regression test: Api::settle()'s flat-amount path (calculate_amount_with_vat())
	 * must round each VAT-derived line amount to a whole minor unit before summing and
	 * sending it to Frisbii. Previously, a line whose excl.-VAT amount x (1 + vat) landed
	 * on a fractional minor unit (19495 * 1.25 = 24368.75 - exactly the amount_incl_vat
	 * false shape ReepayGateway::get_order_items() sends for a store with prices entered
	 * exclusive of VAT) was sent to Frisbii unrounded. Frisbii truncates that fraction
	 * rather than rounding it, silently settling for one minor unit less than intended.
	 * Confirmed via a live reproduction against Frisbii's test environment: the actual
	 * request body was {"amount": 24368.75}, and the response settled for 24368 against
	 * an authorized_amount of 24369.
	 *
	 * @see \Reepay\Checkout\Api::settle
	 */
	public function test_settle_rounds_vat_derived_amount_to_whole_minor_unit() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 194.95 ) );

		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		$captured_settle_args = array();
		$this->mock_http_request_by_url(
			array(
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
				'/invoice/' => array(
					'state'             => 'settled',
					'authorized_amount' => 24369,
					'settled_amount'    => 24369,
				),
			),
			$captured_settle_args,
			'/settle'
		);

		// Mirrors Api::capture_payment()'s exact call shape: a tax-exclusive line
		// amount (19495 = 194.95 excl. VAT) plus a 25% vat rate, amount_incl_vat
		// false.
		$item_data = array(
			'ordertext'       => 'Bookinabox regular',
			'quantity'        => 1,
			'amount'          => 19495,
			'vat'             => 0.25,
			'amount_incl_vat' => false,
		);

		$result = $this->api->settle( $order, 24369, array( $item_data ), false );

		$this->assertFalse( is_wp_error( $result ), 'settle() unexpectedly failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );

		$sent_body = json_decode( $captured_settle_args['body'], true );

		$this->assertSame(
			24369,
			$sent_body['amount'] ?? null,
			'settle() must round the VAT-derived amount to the nearest whole minor unit (24369), not send the raw fractional value (24368.75)'
		);
	}

	/**
	 * Order of BWPM-343: a unit price of 244.965 incl. 25% VAT, without a coupon.
	 *
	 * @param int[] $quantities quantity of each order line.
	 * @param float $total      order total.
	 *
	 * @return WC_Order
	 */
	private function bwpm_343_order( array $quantities, float $total ): WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );

		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );

		foreach ( $quantities as $quantity ) {
			$this->order_generator->add_product(
				'simple',
				array( 'regular_price' => 244.965 ),
				array(
					'quantity' => $quantity,
					'subtotal' => 195.972 * $quantity,
					'total'    => 195.972 * $quantity,
					'taxes'    => array(
						'total'    => array( 1 => 48.993 * $quantity ),
						'subtotal' => array( 1 => 48.993 * $quantity ),
					),
				)
			);
		}

		$order = $this->order_generator->order();
		$order->set_total( $total );
		$order->save();

		return $order;
	}

	/**
	 * BWPM-343: completing an order settles exactly the authorized remainder.
	 *
	 * @param string $skip_order_lines skip order lines setting.
	 * @param int[]  $quantities       quantity of each order line.
	 *
	 * @testWith
	 * ["yes", [2]]
	 * ["yes", [1, 1]]
	 * ["no", [2]]
	 */
	public function test_capture_payment_settles_authorized_remainder( string $skip_order_lines, array $quantities ) {
		self::$options->set_option( 'skip_order_lines', $skip_order_lines );

		try {
			$order = $this->bwpm_343_order( $quantities, 489.93 );
			$args  = array();

			$this->mock_http_request_by_url(
				array(
					'/invoice/' => array(
						'state'             => 'authorized',
						'authorized_amount' => 48993,
						'settled_amount'    => 0,
						'refunded_amount'   => 0,
					),
					'/settle'   => array(
						'state'       => 'settled',
						'transaction' => 'transaction_1',
					),
				),
				$args,
				'/settle'
			);

			$this->assertFalse( is_wp_error( $this->api->capture_payment( $order, 48993, true ) ) );
			$this->assertSame( 48993, json_decode( $args['body'], true )['amount'] );
		} finally {
			self::$options->set_option( 'skip_order_lines', 'no' );
		}
	}

	/**
	 * BP-5822 (staging order-34344): a full capture of an order whose card surcharge is not on the order yet
	 * adds the surcharge as a fee and captures the authorized amount including it.
	 */
	public function test_capture_payment_includes_surcharge_fee() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 100.00 ) );

		$order = $this->order_generator->order();
		$order->calculate_totals( false );
		$order->save();

		$args = array();
		$this->mock_http_request_by_url(
			array(
				'/invoice/' => array(
					'handle'            => 'order-' . $order->get_id(),
					'state'             => 'authorized',
					'currency'          => 'DKK',
					'amount'            => 10102,
					'authorized_amount' => 10102,
					'settled_amount'    => 0,
					'refunded_amount'   => 0,
					'order_lines'       => array(
						array(
							'id'              => 'line-product',
							'ordertext'       => 'Standard VAT Test Product',
							'amount'          => 10000,
							'vat'             => 0,
							'quantity'        => 1,
							'origin'          => 'ondemand',
							'unit_amount'     => 10000,
							'amount_incl_vat' => true,
						),
						array(
							'id'              => 'line-surcharge',
							'ordertext'       => 'Credit card fee',
							'amount'          => 102,
							'vat'             => 0,
							'quantity'        => 1,
							'origin'          => 'surcharge_fee',
							'unit_amount'     => 102,
							'amount_incl_vat' => true,
						),
					),
				),
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
			),
			$args,
			'/settle'
		);

		$this->assertFalse( is_wp_error( $this->api->capture_payment( $order, 10102, true ) ) );
		$this->assertSame( 10102, json_decode( $args['body'], true )['amount'] );

		$order = wc_get_order( $order->get_id() );
		$fees  = array_values( $order->get_items( 'fee' ) );
		$this->assertCount( 1, $fees );
		$this->assertSame( 'Credit card fee', $fees[0]->get_name() );
		$this->assertEquals( 101.02, (float) $order->get_total() );
	}

	/**
	 * Order of 100.00 whose only line is already captured (meta "settled"), with an invoice in the given state.
	 *
	 * @param int   $authorized authorized amount in minor units.
	 * @param int   $settled    settled amount in minor units.
	 * @param array $args       filled with the settle request, if one is sent.
	 *
	 * @return WC_Order
	 */
	private function order_with_all_lines_settled( int $authorized, int $settled, array &$args ): WC_Order {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout() );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 100.00 ) );

		$order = $this->order_generator->order();
		$order->calculate_totals( false );
		foreach ( $order->get_items() as $item ) {
			$item->update_meta_data( 'settled', 100 );
			$item->save();
		}
		$order->save();

		$this->mock_http_request_by_url(
			array(
				'/invoice/' => array(
					'handle'            => 'order-' . $order->get_id(),
					'state'             => 'settled',
					'currency'          => 'DKK',
					'amount'            => $settled,
					'authorized_amount' => $authorized,
					'settled_amount'    => $settled,
					'refunded_amount'   => 0,
					'order_lines'       => array(),
				),
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
			),
			$args,
			'/settle'
		);

		return $order;
	}

	/**
	 * Staging #34344: everything on the order is captured and only a fee that is not on the order is left
	 * authorized. Completing the order again must not send a made-up amount (it sent 2, i.e. 0.02 DKK).
	 */
	public function test_capture_payment_sends_nothing_when_order_is_fully_captured() {
		$args  = array();
		$order = $this->order_with_all_lines_settled( 10102, 10000, $args );

		$this->assertFalse( $this->api->capture_payment( $order, 102, true ) );
		$this->assertSame( array(), $args, 'No settle request may be sent when the order total is already captured' );
	}

	/**
	 * When every line is marked captured but Frisbii settled less than the order total, the rest of the order
	 * total is captured in minor units, and never more than the order total (BWPM-286).
	 */
	public function test_capture_payment_without_lines_captures_rest_of_order_total() {
		$args  = array();
		$order = $this->order_with_all_lines_settled( 10102, 5000, $args );

		$this->assertFalse( is_wp_error( $this->api->capture_payment( $order, 5102, true ) ) );
		$this->assertSame( 5000, json_decode( $args['body'], true )['amount'] ?? null );
	}

	/**
	 * BWPM-343: an order lowered after authorization is not captured for the authorized amount (see BWPM-286).
	 */
	public function test_capture_payment_keeps_lowered_order_total() {
		$order = $this->bwpm_343_order( array( 100 ), 24496.50 );
		$args  = array();

		$this->mock_http_request_by_url(
			array(
				'/invoice/' => array(
					'state'             => 'authorized',
					'authorized_amount' => 2449750,
					'settled_amount'    => 0,
					'refunded_amount'   => 0,
				),
				'/settle'   => array(
					'state'       => 'settled',
					'transaction' => 'transaction_1',
				),
			),
			$args,
			'/settle'
		);

		$this->api->capture_payment( $order, 2449650, true );
		$this->assertSame( 2449700, json_decode( $args['body'], true )['amount'] );
	}

	/**
	 * Create a pending order, as at checkout before the payment.
	 *
	 * @param int $customer_id WordPress user id, 0 for a guest.
	 *
	 * @return WC_Order
	 */
	private function rwp_06_pending_order( int $customer_id ): WC_Order {
		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'customer_id' => $customer_id,
			)
		);
		$order->set_billing_email( 'guest' . wp_rand() . '@example.com' );
		$order->save();

		return $order;
	}

	/**
	 * Two guest checkouts in the same second get different customer handles, so their invoices and
	 * data are not put on one Frisbii customer (RWP-06).
	 *
	 * @see Api::get_customer_handle_by_order()
	 */
	public function test_guest_orders_in_same_second_get_different_customer_handles() {
		TimeKeeper::set( 1796312215 );

		$first  = $this->api->get_customer_handle_by_order( $this->rwp_06_pending_order( 0 ) );
		$second = $this->api->get_customer_handle_by_order( $this->rwp_06_pending_order( 0 ) );

		TimeKeeper::$current_time = null;

		$this->assertStringStartsWith( 'cust-', $first );
		$this->assertStringStartsWith( 'cust-', $second );
		$this->assertNotSame( $first, $second, 'Two guest orders in the same second got the same customer handle' );
	}

	/**
	 * A guest order keeps its customer handle, so a new payment attempt for the same order uses the
	 * same Frisbii customer (RWP-06).
	 *
	 * @see Api::get_customer_handle_by_order()
	 */
	public function test_guest_order_keeps_its_customer_handle() {
		$order = $this->rwp_06_pending_order( 0 );

		$first  = $this->api->get_customer_handle_by_order( $order );
		$second = $this->api->get_customer_handle_by_order( wc_get_order( $order->get_id() ) );

		$this->assertSame( $first, $second );
		$this->assertSame( $first, wc_get_order( $order->get_id() )->get_meta( '_reepay_customer' ) );
	}

	/**
	 * A registered user whose stored handle belongs to a Frisbii customer with another e-mail gets a
	 * new handle; two such checkouts in the same second must not get the same one (RWP-06).
	 *
	 * @see Api::get_customer_handle_by_order()
	 */
	public function test_registered_users_with_taken_handle_in_same_second_get_different_handles() {
		// ReepayCustomer::have_same_handle() asks the API through reepay()->api(), which is the mock here.
		$this->api_mock->method( 'request' )->willReturn(
			array(
				'handle' => 'customer-taken',
				'email'  => 'somebody.else@example.com',
			)
		);

		TimeKeeper::set( 1796312215 );

		$handles = array();
		foreach ( array( 1, 2 ) as $index ) {
			$user_id = self::factory()->user->create( array( 'user_email' => "rwp06-user{$index}@example.com" ) );
			update_user_meta( $user_id, 'billing_email', "rwp06-user{$index}@example.com" );

			// The new handle customer-{id} is taken at Frisbii by a customer with another e-mail.
			$handles[] = $this->api->get_customer_handle_by_order( $this->rwp_06_pending_order( $user_id ) );
			$this->assertNotSame( 'customer-' . $user_id, end( $handles ) );
		}

		TimeKeeper::$current_time = null;

		$this->assertStringStartsWith( 'cust-', $handles[0] );
		$this->assertNotSame( $handles[0], $handles[1], 'Two users in the same second got the same new customer handle' );
	}

	// -----------------------------------------------------------------------
	// recurring() — currency for SEPA (BWPM-358)
	// -----------------------------------------------------------------------

	/**
	 * Send a recurring session for an EUR order paid with the given gateway and return the request body.
	 *
	 * @param string $gateway_id      Order payment method.
	 * @param array  $payment_methods Frisbii payment methods sent in the session.
	 *
	 * @return array
	 */
	private function recurring_body_for( string $gateway_id, array $payment_methods ): array {
		$order = $this->order_generator->order();
		$order->set_currency( 'EUR' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$captured_args = array();
		$this->mock_http_request(
			$captured_args,
			array(
				'id'  => 'session_1',
				'url' => 'https://checkout.reepay.com/pay/session_1',
			)
		);

		$this->api->recurring(
			$payment_methods,
			$order,
			array(
				'language'        => 'en_US',
				'test_mode'       => 'no',
				'customer_handle' => 'customer-1',
				'return_url'      => 'https://example.com/return',
			)
		);

		return json_decode( $captured_args['body'], true );
	}

	/**
	 * BWPM-358: Frisbii only offers SEPA for EUR, so a SEPA recurring session must send the
	 * order currency; otherwise Frisbii uses the account currency and returns error 601.
	 *
	 * @param string $payment_method Frisbii SEPA payment method (PPRO or EBICS).
	 *
	 * @testWith ["pp_sepa"]
	 *           ["sepa_ebics"]
	 */
	public function test_recurring_sends_order_currency_for_sepa( string $payment_method ) {
		$body = $this->recurring_body_for( 'reepay_pp_sepa', array( $payment_method ) );

		$this->assertSame( 'EUR', $body['currency'] ?? null );
		$this->assertSame( array( $payment_method ), $body['payment_methods'] ?? null );
	}

	/**
	 * BWPM-358: other recurring gateways keep the request unchanged (no currency).
	 */
	public function test_recurring_omits_currency_for_non_sepa_gateway() {
		$body = $this->recurring_body_for( 'reepay_checkout', array( 'card' ) );

		$this->assertArrayNotHasKey( 'currency', $body );
	}
}
