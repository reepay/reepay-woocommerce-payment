<?php
/**
 * Class ReepayCheckoutTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Gateways\ReepayCheckout;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * ReepayCheckoutTest.
 *
 * @covers \Reepay\Checkout\Gateways\ReepayCheckout
 * @group gateways_checkout
 */
class ReepayCheckoutTest extends Reepay_UnitTestCase {
	/**
	 * ReepayCheckout
	 *
	 * @var ReepayCheckout
	 */
	private static ReepayCheckout $gateway;

	/**
	 * Runs the routine before setting up all tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$gateway = new ReepayCheckout();
	}

	// -----------------------------------------------------------------------
	// get_localize_script_data()
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayCheckout::get_localize_script_data returns array with required keys.
	 *
	 * @group gateways_checkout
	 */
	public function test_get_localize_script_data_has_required_keys() {
		$data = self::$gateway->get_localize_script_data();

		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'payment_type', $data );
		$this->assertArrayHasKey( 'cancel_text', $data );
		$this->assertArrayHasKey( 'error_text', $data );
		$this->assertArrayHasKey( 'guest_checkout_disabled', $data );
		$this->assertArrayHasKey( 'registration_enabled', $data );
		$this->assertArrayHasKey( 'is_user_logged_in', $data );
	}

	/**
	 * Test @see ReepayCheckout::get_localize_script_data includes the BWPM-297 fallback message.
	 *
	 * @group gateways_checkout
	 */
	public function test_get_localize_script_data_has_invalid_redirect_text() {
		$data = self::$gateway->get_localize_script_data();

		$this->assertArrayHasKey( 'invalid_redirect_text', $data );
		$this->assertNotEmpty( $data['invalid_redirect_text'] );
	}

	/**
	 * Test @see ReepayCheckout::get_localize_script_data includes ajax_url/nonce for BWPM-297 logging.
	 *
	 * @group gateways_checkout
	 */
	public function test_get_localize_script_data_has_ajax_logging_fields() {
		$data = self::$gateway->get_localize_script_data();

		$this->assertArrayHasKey( 'ajax_url', $data );
		$this->assertSame( admin_url( 'admin-ajax.php' ), $data['ajax_url'] );
		$this->assertArrayHasKey( 'nonce', $data );
		$this->assertNotEmpty( $data['nonce'] );
	}

	/**
	 * Test @see ReepayCheckout::get_localize_script_data is_user_logged_in reflects real state.
	 *
	 * @group gateways_checkout
	 */
	public function test_get_localize_script_data_not_logged_in() {
		wp_set_current_user( 0 );

		$data = self::$gateway->get_localize_script_data();

		$this->assertFalse( $data['is_user_logged_in'] );
	}

	/**
	 * Test @see ReepayCheckout::get_localize_script_data is_user_logged_in reflects real state.
	 *
	 * @group gateways_checkout
	 */
	public function test_get_localize_script_data_logged_in() {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		$data = self::$gateway->get_localize_script_data();

		$this->assertTrue( $data['is_user_logged_in'] );

		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// notice_message_* output
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayCheckout::notice_message_live_key_changed produces non-empty output.
	 *
	 * @group gateways_checkout
	 */
	public function test_notice_message_live_key_changed_produces_output() {
		ob_start();
		self::$gateway->notice_message_live_key_changed();
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
		$this->assertStringContainsString( 'notice', $output );
	}

	/**
	 * Test @see ReepayCheckout::notice_message_test_mode_enabled produces non-empty output.
	 *
	 * @group gateways_checkout
	 */
	public function test_notice_message_test_mode_enabled_produces_output() {
		ob_start();
		self::$gateway->notice_message_test_mode_enabled();
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
		$this->assertStringContainsString( 'notice', $output );
	}

	/**
	 * Test @see ReepayCheckout::notice_message_test_mode_disabled produces non-empty output.
	 *
	 * @group gateways_checkout
	 */
	public function test_notice_message_test_mode_disabled_produces_output() {
		ob_start();
		self::$gateway->notice_message_test_mode_disabled();
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
		$this->assertStringContainsString( 'notice', $output );
	}

	// -----------------------------------------------------------------------
	// process_payment() — basic guards
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayCheckout::process_payment returns false for non-existent order ID.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_returns_false_for_missing_order() {
		$result = self::$gateway->process_payment( 999999999 );

		$this->assertFalse( $result );
	}

	/**
	 * Test @see ReepayCheckout::process_payment delegates to process_session_charge
	 * and returns success array when API call succeeds.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_returns_success_array() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		// Explicit price ensures order total > 0 so the subscription-only path is skipped.
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_abc123',
			'url' => 'https://checkout.reepay.com/pay/session_abc123',
		);

		// Mock both session_charge (request) and recurring paths.
		$this->api_mock->method( 'request' )->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayCheckout::process_payment returns false when API returns WP_Error.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_returns_failure_on_api_error() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$api_error = new WP_Error( '100', 'API error' );

		// Mock both paths to return a WP_Error.
		$this->api_mock->method( 'request' )->willReturn( $api_error );
		$this->api_mock->method( 'recurring' )->willReturn( $api_error );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		$threw  = false;
		$result = null;
		try {
			$result = self::$gateway->process_payment( $order_id );
		} catch ( \Throwable $e ) {
			// process_payment may throw on API error in some paths.
			$threw = true;
		}

		// When session/recurring call fails the gateway must NOT return a success array.
		if ( ! $threw ) {
			$this->assertTrue(
				false === $result || ( is_array( $result ) && 'success' !== ( $result['result'] ?? 'success' ) ),
				'Expected non-success result or exception on API error'
			);
		}

		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayCheckout::process_payment includes the customer's VAT number
	 * from order meta in the session/charge customer payload — Frisbii models VAT
	 * on the Customer object because it identifies the customer's registered
	 * business, not a specific invoice (confirmed with the PM).
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_includes_vat_number_in_customer_payload() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		$captured_calls = array();
		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url, $params = array() ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $method,
					'url'    => $url,
					'params' => $params,
				);

				return array(
					'id'  => 'session_abc123',
					'url' => 'https://checkout.reepay.com/pay/session_abc123',
				);
			}
		);

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		$charge_call = null;
		foreach ( $captured_calls as $call ) {
			if ( str_contains( $call['url'], 'session/charge' ) ) {
				$charge_call = $call;
			}
		}

		$this->assertNotNull( $charge_call, 'Expected a session/charge request' );
		$this->assertSame( 'DK32097901', $charge_call['params']['order']['customer']['vat'] ?? null );

		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayCheckout::process_payment sends an empty VAT value when the
	 * order has no VAT meta set, and still processes the order normally (AC1.1/AC2.1).
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_sends_empty_vat_when_no_vat_meta() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->anything(),
				$this->anything(),
				$this->callback(
					function ( $params ) {
						return ( $params['order']['customer']['vat'] ?? null ) === '';
					}
				)
			)
			->willReturn(
				array(
					'id'  => 'session_abc123',
					'url' => 'https://checkout.reepay.com/pay/session_abc123',
				)
			);

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayCheckout::process_payment fires a PUT /v1/customer/{handle}
	 * request to sync the VAT number onto the persisted Frisbii customer record
	 * for a logged-in/returning customer (whose customer_id is non-zero, so the
	 * existing guest-only full-customer-sync PUT does not cover this case).
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_syncs_vat_to_existing_customer() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		$captured_calls = array();
		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url, $params = array() ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $method,
					'url'    => $url,
					'params' => $params,
				);

				if ( str_contains( $url, 'session/charge' ) ) {
					return array(
						'id'  => 'session_abc123',
						'url' => 'https://checkout.reepay.com/pay/session_abc123',
					);
				}

				return array( 'handle' => 'customer-1' );
			}
		);

		self::$gateway->process_payment( $order_id );

		$vat_sync_call = null;
		foreach ( $captured_calls as $call ) {
			if ( 'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ) ) {
				$vat_sync_call = $call;
			}
		}

		$this->assertNotNull( $vat_sync_call, 'Expected a PUT request to sync the VAT number to the existing Frisbii customer' );
		$this->assertSame( 'DK32097901', $vat_sync_call['params']['vat'] ?? null );

		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayCheckout::process_payment does not fire a customer-sync PUT
	 * request when the order has no VAT number — a previously-set VAT number on
	 * the customer must NOT be cleared just because one order omitted it. The
	 * VAT/CVR number identifies the customer's registered business; it doesn't
	 * change per order.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_does_not_sync_vat_when_none_present() {
		wp_set_current_user( $this->factory()->user->create() );

		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		$captured_calls = array();
		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url, $params = array() ) use ( &$captured_calls ) {
				$captured_calls[] = array(
					'method' => $method,
					'url'    => $url,
					'params' => $params,
				);

				if ( str_contains( $url, 'session/charge' ) ) {
					return array(
						'id'  => 'session_abc123',
						'url' => 'https://checkout.reepay.com/pay/session_abc123',
					);
				}

				return array( 'handle' => 'customer-1' );
			}
		);

		self::$gateway->process_payment( $order_id );

		foreach ( $captured_calls as $call ) {
			$this->assertFalse(
				'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ),
				'Did not expect a customer-sync PUT request when there is no VAT number'
			);
		}

		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// Gateway identity
	// -----------------------------------------------------------------------

	/**
	 * Test that gateway ID is set correctly.
	 *
	 * @group gateways_checkout
	 */
	public function test_gateway_id_is_reepay_checkout() {
		$this->assertSame( 'reepay_checkout', self::$gateway->id );
	}

	/**
	 * Test that gateway supports expected features.
	 *
	 * @group gateways_checkout
	 */
	public function test_gateway_supports_products_and_refunds() {
		$this->assertContains( 'products', self::$gateway->supports );
		$this->assertContains( 'refunds', self::$gateway->supports );
		$this->assertContains( 'tokenization', self::$gateway->supports );
	}

	// -----------------------------------------------------------------------
	// Settings ingestion — handle_failover / enable_order_autocancel
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayCheckout::__construct keeps handle_failover as the literal
	 * saved setting string, not a boolean-derived "1"/"" (BWPM-275).
	 *
	 * @group gateways_checkout
	 */
	public function test_handle_failover_reflects_saved_yes_setting() {
		update_option(
			'woocommerce_reepay_checkout_settings',
			array_merge( self::$gateway->settings, array( 'handle_failover' => 'yes' ) )
		);

		$gateway = new ReepayCheckout();

		$this->assertSame( 'yes', $gateway->handle_failover );
	}

	/**
	 * Test @see ReepayCheckout::__construct keeps handle_failover as the literal
	 * saved setting string when explicitly disabled (BWPM-275).
	 *
	 * @group gateways_checkout
	 */
	public function test_handle_failover_reflects_saved_no_setting() {
		update_option(
			'woocommerce_reepay_checkout_settings',
			array_merge( self::$gateway->settings, array( 'handle_failover' => 'no' ) )
		);

		$gateway = new ReepayCheckout();

		$this->assertSame( 'no', $gateway->handle_failover );
	}

	/**
	 * Test @see ReepayCheckout::__construct keeps enable_order_autocancel as the
	 * literal saved setting string, not a boolean-derived "1"/"" (BWPM-275).
	 *
	 * @group gateways_checkout
	 */
	public function test_enable_order_autocancel_reflects_saved_yes_setting() {
		update_option(
			'woocommerce_reepay_checkout_settings',
			array_merge( self::$gateway->settings, array( 'enable_order_autocancel' => 'yes' ) )
		);

		$gateway = new ReepayCheckout();

		$this->assertSame( 'yes', $gateway->enable_order_autocancel );
	}

	// -----------------------------------------------------------------------
	// "Payment window configuration" setting (BWPM-279)
	// -----------------------------------------------------------------------

	/**
	 * Resets $_GET after each test in this group so is_gateway_settings_page()
	 * doesn't leak into unrelated tests.
	 */
	public function tear_down() {
		unset( $_GET['tab'], $_GET['section'], $_GET['key'] );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		set_query_var( 'order-pay', '' );
		unset( $GLOBALS['wp']->query_vars['order-pay'] );

		parent::tear_down();
	}

	/**
	 * Test @see ReepayCheckout::init_form_fields registers the "payment_window_configuration"
	 * select field.
	 *
	 * @group gateways_checkout
	 */
	public function test_init_form_fields_has_payment_window_configuration_field() {
		unset( $_GET['tab'], $_GET['section'] );

		self::$gateway->init_form_fields();

		$this->assertArrayHasKey( 'payment_window_configuration', self::$gateway->form_fields );
		$this->assertSame( 'select', self::$gateway->form_fields['payment_window_configuration']['type'] );
	}

	/**
	 * Test @see ReepayCheckout::get_payment_window_configuration_options fetches
	 * the configuration list from the API when on the gateway settings page.
	 *
	 * @group gateways_checkout
	 */
	public function test_payment_window_configuration_options_fetched_on_settings_page() {
		$_GET['tab']     = 'checkout';
		$_GET['section'] = self::$gateway->id;

		$this->api_mock->method( 'get_configurations' )->willReturn(
			array(
				array(
					'name'   => 'Boyd test',
					'handle' => 'boyd-test',
				),
			)
		);

		self::$gateway->init_form_fields();

		$this->assertArrayHasKey(
			'boyd-test',
			self::$gateway->form_fields['payment_window_configuration']['options']
		);
	}

	/**
	 * Test @see ReepayCheckout::get_payment_window_configuration_options does NOT call
	 * the API outside the gateway settings page, to avoid an extra HTTP request on
	 * every checkout/cart/admin page load.
	 *
	 * @group gateways_checkout
	 */
	public function test_payment_window_configuration_not_fetched_outside_settings_page() {
		unset( $_GET['tab'], $_GET['section'] );

		$this->api_mock->expects( $this->never() )->method( 'get_configurations' );

		self::$gateway->init_form_fields();

		$this->assertArrayHasKey( 'payment_window_configuration', self::$gateway->form_fields );
	}

	/**
	 * Test @see ReepayCheckout::get_payment_window_configuration_options keeps a
	 * previously saved handle in the options list even if the API no longer returns
	 * it, so WooCommerce's validate_select_field() doesn't silently reset the setting.
	 *
	 * @group gateways_checkout
	 */
	public function test_payment_window_configuration_preserves_saved_handle_when_api_returns_empty() {
		self::$options->set_option( 'payment_window_configuration', 'legacy-handle' );
		// self::$gateway is a separate WC_Settings_API instance from the singleton
		// OptionsController writes through, so its settings cache must be refreshed.
		self::$gateway->init_settings();

		$_GET['tab']     = 'checkout';
		$_GET['section'] = self::$gateway->id;

		$this->api_mock->method( 'get_configurations' )->willReturn( array() );

		self::$gateway->init_form_fields();

		$this->assertArrayHasKey(
			'legacy-handle',
			self::$gateway->form_fields['payment_window_configuration']['options']
		);
	}

	// -----------------------------------------------------------------------
	// RSCC-013: pay_session_id
	// -----------------------------------------------------------------------

	/**
	 * Puts the request on the pay page of an order with the given key in the URL.
	 *
	 * @param int    $order_id Order id in the order-pay endpoint.
	 * @param string $key      Value of the key query parameter; empty for none.
	 */
	private function go_to_pay_page( int $order_id, string $key ) {
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		set_query_var( 'order-pay', $order_id );
		$GLOBALS['wp']->query_vars['order-pay'] = $order_id; // is_checkout_pay_page() reads the global.

		if ( '' === $key ) {
			unset( $_GET['key'] );
		} else {
			$_GET['key'] = $key;
		}
	}

	/**
	 * Creates an order with a stored session id.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_session(): WC_Order {
		$order = wc_create_order();
		$order->update_meta_data( 'reepay_session_id', 'cs_' . str_repeat( 'a', 32 ) );
		$order->save();

		return $order;
	}

	/**
	 * The order's own session id is given to the script on its pay page with the right key.
	 */
	public function test_pay_session_id_is_given_for_matching_order_key() {
		$order = $this->create_order_with_session();
		$this->go_to_pay_page( $order->get_id(), $order->get_order_key() );

		$this->assertSame( 'cs_' . str_repeat( 'a', 32 ), self::$gateway->get_localize_script_data()['pay_session_id'] );
	}

	/**
	 * A wrong, missing or array order key gives no session id.
	 */
	public function test_pay_session_id_is_empty_for_wrong_missing_or_array_key() {
		$order = $this->create_order_with_session();

		$this->go_to_pay_page( $order->get_id(), 'wc_order_wrong' );
		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );

		$this->go_to_pay_page( $order->get_id(), '' );
		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );

		$this->go_to_pay_page( $order->get_id(), 'x' );
		$_GET['key'] = array( $order->get_order_key() );
		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );
	}

	/**
	 * The key of another order does not give this order's session id, and an unknown order gives none.
	 */
	public function test_pay_session_id_is_empty_for_other_orders_key_and_unknown_order() {
		$order = $this->create_order_with_session();
		$other = $this->create_order_with_session();

		$this->go_to_pay_page( $order->get_id(), $other->get_order_key() );
		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );

		$this->go_to_pay_page( 999999, $order->get_order_key() );
		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );
	}

	/**
	 * Outside the pay page no session id is given, even with a valid key in the URL.
	 */
	public function test_pay_session_id_is_empty_outside_pay_page() {
		$order = $this->create_order_with_session();
		$this->go_to_pay_page( $order->get_id(), $order->get_order_key() );
		set_query_var( 'order-pay', '' );
		unset( $GLOBALS['wp']->query_vars['order-pay'] );

		$this->assertSame( '', self::$gateway->get_localize_script_data()['pay_session_id'] );
	}

	// -----------------------------------------------------------------------
	// process_payment() — age verification is read from the order (RWP-03)
	// -----------------------------------------------------------------------

	/**
	 * Turn the global Age Verification setting on, keeping the other gateway settings.
	 */
	private function enable_global_age_verification() {
		$settings                     = (array) get_option( 'woocommerce_reepay_checkout_settings', array() );
		$settings['age_verification'] = 'yes';
		update_option( 'woocommerce_reepay_checkout_settings', $settings );
	}

	/**
	 * Create a Frisbii Pay order for a new logged in customer.
	 *
	 * @param int|null $minimum_age Minimum age of the ordered product, or null for an unrestricted product.
	 *
	 * @return WC_Order
	 */
	private function create_age_test_order( ?int $minimum_age ): WC_Order {
		wp_set_current_user( $this->factory()->user->create() );

		$product = ( new \Reepay\Checkout\Tests\Helpers\ProductGenerator(
			'simple',
			array(
				'regular_price' => '20.00',
				'price'         => '20.00',
			)
		) )->product();
		if ( null !== $minimum_age ) {
			update_post_meta( $product->get_id(), '_reepay_enable_age_verification', 'yes' );
			update_post_meta( $product->get_id(), '_reepay_minimum_age', (string) $minimum_age );
		}

		$order = $this->order_generator->order();
		$order->set_payment_method( self::$gateway->id );
		$order->set_customer_id( get_current_user_id() );
		$order->set_status( 'pending' );
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );

		return $order;
	}

	/**
	 * Save a Frisbii card token for the current user and select it in the checkout request.
	 *
	 * @return int Token ID.
	 */
	private function select_saved_card(): int {
		$token = new \Reepay\Checkout\Tokens\TokenReepay();
		$token->set_gateway_id( self::$gateway->id );
		$token->set_token( 'ca_rwp03_test' );
		$token->set_user_id( get_current_user_id() );
		$token->set_card_type( 'visa' );
		$token->set_last4( '1111' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2099' );
		$token->set_masked_card( '411111XXXXXX1111' );
		$token->save();

		$_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] = (string) $token->get_id();

		return $token->get_id();
	}

	/**
	 * Pay for an existing order (order-pay page) with an empty cart: the charge session must
	 * still carry the order's minimum age.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_adds_minimum_age_from_order_when_cart_is_empty() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( 18 );
		$this->cart_generator->replace_global_cart();

		$session_params = null;
		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url, $params = array() ) use ( &$session_params ) {
				if ( str_contains( $url, 'session/charge' ) ) {
					$session_params = $params;
				}

				return array(
					'id'  => 'session_rwp03',
					'url' => 'https://checkout.reepay.com/pay/session_rwp03',
				);
			}
		);

		$this->assertTrue( WC()->cart->is_empty() );

		$result = self::$gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] ?? null );
		$this->assertNotNull( $session_params, 'Expected a session/charge request' );
		$this->assertSame( 18, $session_params['minimum_user_age'] ?? null );
		$this->assertSame( 18, $session_params['session_data']['mpo_minimum_user_age'] ?? null );
		$this->assertSame( 18, $session_params['session_data']['vipps_epayment_minimum_user_age'] ?? null );

		wp_set_current_user( 0 );
	}

	/**
	 * Render the payment fields with saved cards turned on.
	 *
	 * @return string
	 */
	private function render_payment_fields(): string {
		$save_cc                = self::$gateway->save_cc;
		self::$gateway->save_cc = 'yes';

		ob_start();
		self::$gateway->payment_fields();
		$html = (string) ob_get_clean();

		self::$gateway->save_cc = $save_cc;

		return $html;
	}

	/**
	 * On the pay page the cart is usually empty, so the saved cards must be hidden by the order being paid.
	 * Otherwise the form offers a saved card that process_payment() then refuses.
	 *
	 * @group gateways_checkout
	 */
	public function test_payment_fields_hide_saved_cards_on_pay_page_of_age_restricted_order() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( 18 );
		$this->select_saved_card();
		$this->cart_generator->replace_global_cart();
		$this->go_to_pay_page( $order->get_id(), $order->get_order_key() );

		$html = $this->render_payment_fields();

		$this->assertStringNotContainsString( '1111', $html );

		unset( $_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] );
		wp_set_current_user( 0 );
	}

	/**
	 * Orders without age restricted products still offer the saved cards on the pay page.
	 *
	 * @group gateways_checkout
	 */
	public function test_payment_fields_show_saved_cards_on_pay_page_of_unrestricted_order() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( null );
		$this->select_saved_card();
		$this->cart_generator->replace_global_cart();
		$this->go_to_pay_page( $order->get_id(), $order->get_order_key() );

		$html = $this->render_payment_fields();

		$this->assertStringContainsString( '1111', $html );

		unset( $_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] );
		wp_set_current_user( 0 );
	}

	/**
	 * A saved card must not be charged for an order with an age restricted product, even when
	 * the token is posted although the saved card list was hidden.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_refuses_saved_card_for_age_restricted_order() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( 18 );
		$this->assertGreaterThan( 0, (float) $order->get_total() );
		$this->select_saved_card();
		wc_clear_notices();

		$this->api_mock->expects( $this->never() )->method( 'charge' );
		$this->api_mock->method( 'request' )->willReturn( array() );

		$result = self::$gateway->process_payment( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $result );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertEmpty( $order->get_meta( '_reepay_token_id' ) );
		$this->assertSame( 1, wc_notice_count( 'error' ) );

		wc_clear_notices();
		unset( $_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] );
		wp_set_current_user( 0 );
	}

	/**
	 * A zero amount order with an age restricted product must not be completed with a saved card.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_refuses_saved_card_for_zero_amount_age_restricted_order() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( 18 );
		foreach ( $order->get_items() as $item ) {
			$item->set_subtotal( 0 );
			$item->set_total( 0 );
			$item->save();
		}
		$order->calculate_totals();
		$order->save();
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total(), 0.001 );
		// An ordinary product in the cart keeps the zero amount branch on payment_complete(),
		// not the subscription setup.
		$this->cart_generator->new_cart( 'simple' );
		$this->select_saved_card();
		wc_clear_notices();

		$this->api_mock->expects( $this->never() )->method( 'charge' );
		$this->api_mock->method( 'request' )->willReturn( array() );

		$result = self::$gateway->process_payment( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $result );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertFalse( $order->is_paid() );

		wc_clear_notices();
		unset( $_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] );
		wp_set_current_user( 0 );
	}

	/**
	 * Orders without age restricted products can still be paid with a saved card.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_charges_saved_card_for_unrestricted_order() {
		$this->enable_global_age_verification();
		$order = $this->create_age_test_order( null );
		$this->assertGreaterThan( 0, (float) $order->get_total() );
		$this->select_saved_card();
		wc_clear_notices();

		$this->api_mock->expects( $this->once() )
			->method( 'charge' )
			->willReturn(
				array(
					'handle' => 'order-' . $order->get_id(),
					'state'  => 'authorized',
				)
			);
		$this->api_mock->method( 'request' )->willReturn( array() );

		$result = self::$gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] ?? null );
		$this->assertSame( 0, wc_notice_count( 'error' ) );

		wc_clear_notices();
		unset( $_POST[ 'wc-' . self::$gateway->id . '-payment-token' ] );
		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// process_payment() — no personal data or order key in the log (RWP-04)
	// -----------------------------------------------------------------------

	/**
	 * Debug setting values.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function debug_setting_provider(): array {
		return array(
			'debug on'  => array( 'yes' ),
			'debug off' => array( 'no' ),
		);
	}

	/**
	 * A guest pays a new order: no log entry may contain the customer's personal data or the
	 * order key, whatever the Debug setting.
	 *
	 * @dataProvider debug_setting_provider
	 * @group gateways_checkout
	 *
	 * @param string $debug Debug setting.
	 */
	public function test_process_payment_logs_no_personal_data_or_order_key( string $debug ) {
		self::$options->set_option( 'debug', $debug );
		wp_set_current_user( 0 );
		$this->cart_generator->replace_global_cart();

		$billing = array(
			'first_name' => 'Rwpfirst',
			'last_name'  => 'Rwplast',
			'company'    => 'Rwp04 ApS',
			'email'      => 'rwp04-guest@example.com',
			'phone'      => '+4512398765',
			'address_1'  => 'Rwp04vej 4',
			'city'       => 'Rwpcity',
			'postcode'   => '9990',
			'country'    => 'DK',
		);

		$order = $this->order_generator->order();
		$order->set_payment_method( self::$gateway->id );
		$order->set_customer_id( 0 );
		$order->set_address( $billing, 'billing' );
		$order->set_address( $billing, 'shipping' );
		$order->set_status( 'pending' );
		$order->add_product(
			( new \Reepay\Checkout\Tests\Helpers\ProductGenerator(
				'simple',
				array(
					'regular_price' => '20.00',
					'price'         => '20.00',
				)
			) )->product(),
			1
		);
		$order->calculate_totals();
		$order->save();

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'cust-rwp04' );
		$this->api_mock->method( 'request' )->willReturn(
			array(
				'id'  => 'cs_rwp04',
				'url' => 'https://checkout.reepay.com/#/cs_rwp04',
			)
		);

		$logs    = array();
		$capture = function ( $message ) use ( &$logs ) {
			$logs[] = (string) $message;

			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture );

		$payment_type                = self::$gateway->payment_type;
		self::$gateway->payment_type = 'OVERLAY';

		try {
			$result = self::$gateway->process_payment( $order->get_id() );
		} finally {
			self::$gateway->payment_type = $payment_type;
			remove_filter( 'woocommerce_logger_log_message', $capture );
		}

		$this->assertSame( 'success', $result['result'] ?? null );

		$text = implode( "\n", $logs );
		if ( 'yes' === $debug ) {
			$this->assertStringContainsString( 'order-' . $order->get_id(), $text, 'With Debug on the order handle stays in the log for support' );
		}

		$secrets = array(
			'e-mail'    => $billing['email'],
			'phone'     => $billing['phone'],
			'street'    => $billing['address_1'],
			'last name' => $billing['last_name'],
			'company'   => $billing['company'],
			'order key' => $order->get_order_key(),
		);
		foreach ( $secrets as $name => $value ) {
			$this->assertStringNotContainsString( $value, $text, "The $name must not be logged (Debug $debug)" );
		}
	}

	/**
	 * With Debug off the step by step checkout entries are not written.
	 *
	 * @group gateways_checkout
	 */
	public function test_process_payment_skips_step_entries_when_debug_is_off() {
		self::$options->set_option( 'debug', 'no' );
		$order = $this->create_age_test_order( null );
		$this->cart_generator->replace_global_cart();
		$this->api_mock->method( 'request' )->willReturn(
			array(
				'id'  => 'cs_rwp04',
				'url' => 'https://checkout.reepay.com/#/cs_rwp04',
			)
		);

		$logs    = array();
		$capture = function ( $message ) use ( &$logs ) {
			$logs[] = (string) $message;

			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture );

		try {
			self::$gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $capture );
			wp_set_current_user( 0 );
		}

		$text = implode( "\n", $logs );
		foreach ( array( 'process_payment_order_handle', 'process_session_charge_start' ) as $source ) {
			$this->assertStringNotContainsString( $source, $text, "$source is a debug entry" );
		}
	}
}
