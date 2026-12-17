<?php
/**
 * Class ReepayCheckoutTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Gateways\ReepayCheckout;
use Reepay\Checkout\Gateways\ReepayGateway;
use Reepay\Checkout\Tests\Helpers\OrderItemsGenerator;
use Reepay\Checkout\Tests\Helpers\PLUGINS_STATE;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

class ReepayGatewayTestChild extends ReepayGateway {

	/**
	 * Test-only public wrapper around the protected decision method.
	 *
	 * @param array $existing_event_types Event types currently enabled on the account.
	 *
	 * @return array{needs_update: bool, event_types: array}
	 */
	public function resolve_webhook_event_types_public( array $existing_event_types ): array {
		return $this->resolve_webhook_event_types( $existing_event_types );
	}

	/**
	 * Test-only public wrapper around the protected click_to_pay decision method.
	 *
	 * @param array $payment_methods Configured payment methods before the click_to_pay check.
	 *
	 * @return array
	 */
	public function maybe_add_click_to_pay_public( array $payment_methods ): array {
		return $this->maybe_add_click_to_pay( $payment_methods );
	}
}

/**
 * ReepayGatewayTest.
 */
class ReepayGatewayTest extends Reepay_UnitTestCase {

	public static ReepayGatewayTestChild $gateway;

	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$gateway = new ReepayGatewayTestChild();
	}

	public static function tear_down_after_class() {
		parent::tear_down_after_class();

		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
	}

	/**
	 * @param string $gateway gateway id.
	 *
	 * @testWith
	 * ["anyday"]
	 * ["applepay"]
	 * ["googlepay"]
	 * ["klarna_pay_later"]
	 * ["klarna_pay_now"]
	 * ["klarna_slice_it"]
	 * ["mobilepay"]
	 * ["mobilepay_subscriptions"]
	 * ["paypal"]
	 * ["checkout"]
	 * ["swish"]
	 * ["viabill"]
	 * ["vipps"]
	 *
	 */
	public function test_check_is_active( string $gateway ) {
		self::$gateway->id = 'reepay_' . $gateway;

		$this->api_mock->method( 'request' )->willReturn(
			array(
				array(
					'type' => $gateway,
				),
			)
		);

		$this->assertTrue( self::$gateway->check_is_active() );
	}

	/**
	 * @param string $gateway gateway id.
	 *
	 * @testWith
	 * ["anyday"]
	 * ["applepay"]
	 * ["googlepay"]
	 * ["klarna_pay_later"]
	 * ["klarna_pay_now"]
	 * ["klarna_slice_it"]
	 * ["mobilepay"]
	 * ["mobilepay_subscriptions"]
	 * ["paypal"]
	 * ["checkout"]
	 * ["swish"]
	 * ["viabill"]
	 * ["vipps"]
	 */
	public function test_is_gateway_settings_page( string $gateway ) {
		$_GET['tab']       = 'checkout';
		$_GET['section']   = $gateway;
		self::$gateway->id = $gateway;

		$this->assertTrue( self::$gateway->is_gateway_settings_page() );
	}

	/**
	 * @param bool $is_test use test or live reepay api keys.
	 *
	 * @testWith
	 * [true]
	 * [false]
	 */
	public function test_get_account_info_not_on_settings_page( bool $is_test ) {
		$this->assertFalse( self::$gateway->is_gateway_settings_page() );
		$this->assertEmpty( self::$gateway->get_account_info( $is_test ) );
	}

	/**
	 * @param bool $is_test use test or live reepay api keys.
	 *
	 * @testWith
	 * [true]
	 * [false]
	 */
	public function test_get_account_info( bool $is_test ) {
		$_GET['tab']       = 'checkout';
		$_GET['section']   = 'checkout';
		self::$gateway->id = 'checkout';

		$result = array(
			'handle' => 'test_1234',
		);

		$this->api_mock->method( 'request' )->willReturn( $result );
		$this->assertSame(
			$result,
			self::$gateway->get_account_info( $is_test )
		);

		$this->api_mock->method( 'request' )->willReturn( 'unused' );
		$this->assertSame(
			$result,
			self::$gateway->get_account_info( $is_test ),
			'transient cache error'
		);
	}

	/**
	 * @testWith
	 * [true]
	 * [false]
	 */
	public function test_can_capture( bool $result ) {
		$this->api_mock->method( 'can_capture' )->willReturn( $result );

		$this->assertSame(
			$result,
			self::$gateway->can_capture( $this->order_generator->order() )
		);
	}

	/**
	 * @testWith
	 * [true]
	 * [false]
	 */
	public function test_can_cancel( bool $result ) {
		$this->api_mock->method( 'can_cancel' )->willReturn( $result );

		$this->assertSame(
			$result,
			self::$gateway->can_cancel( $this->order_generator->order() )
		);
	}

	public function test_capture_payment_with_cancelled_order() {
		$this->order_generator->set_meta( '_reepay_order_cancelled', '1' );

		$this->expectException(Exception::class);

		self::$gateway->capture_payment( $this->order_generator->order() );
	}

	public function test_capture_payment_with_api_error() {
		$this->api_mock->method( 'capture_payment' )->willReturn( new WP_Error() );

		$this->expectException(Exception::class);

		self::$gateway->capture_payment( $this->order_generator->order() );
	}

	public function test_cancel_payment_with_cancelled_order() {
		$this->order_generator->set_meta( '_reepay_order_cancelled', '1' );

		$this->expectException(Exception::class);

		self::$gateway->cancel_payment( $this->order_generator->order() );
	}

	public function test_cancel_payment_with_api_error() {
		$this->api_mock->method( 'cancel_payment' )->willReturn( new WP_Error() );

		$this->expectException(Exception::class);

		self::$gateway->cancel_payment( $this->order_generator->order() );
	}

	public function test_refund_payment_with_cancelled_order() {
		$this->order_generator->set_meta( '_reepay_order_cancelled', '1' );

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Order is already canceled');

		self::$gateway->refund_payment( $this->order_generator->order() );
	}

	public function test_refund_payment_with_impossible_to_cancel_order() {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage(esc_html('Payment can\'t be refunded.'));

		self::$gateway->refund_payment( $this->order_generator->order() );
	}

	/**
	 * @param $amount
	 *
	 * @testWith
	 * [ -100.1, true ]
	 * [ -100.0, true ]
	 * [ -100, true ]
	 * [ -0, true ]
	 * [ 0, true ]
	 * [ 100, false ]
	 * [ 100.0, false ]
	 * [ 100.1, false ]
	 * [ null, false ]
	 */
	public function test_refund_payment_with_different_amounts( $amount, bool $expect_error ) {
		$this->api_mock->method( 'can_refund' )->willReturn( true );

		if ( $expect_error ) {
			$this->expectException(Exception::class);
			$this->expectExceptionMessage('Refund amount must be greater than 0.');
		} else {
			$this->expectNotToPerformAssertions();
		}

		self::$gateway->refund_payment( $this->order_generator->order(), $amount );
	}

	public function test_refund_payment_with_api_error() {
		$error_message = 'refund api error';

		$this->api_mock->method( 'can_refund' )->willReturn( true );
		$this->api_mock->method( 'refund' )->willReturn( new WP_Error( 10, $error_message ) );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( $error_message );

		self::$gateway->refund_payment( $this->order_generator->order() );
	}

	/**
	 * @testWith
	 * [true]
	 * [false]
	 */
	public function test_can_refund( bool $result ) {
		$this->api_mock->method( 'can_refund' )->willReturn( $result );

		$this->assertSame(
			$result,
			self::$gateway->can_refund( $this->order_generator->order() )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_line_items_simple( bool $include_tax, bool $only_not_settled ) {
		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_line_item();
		$order_items_generator->generate_line_item( array(
			'order_item_meta' => array(
				'settled' => true
			)
		) );

		$this->assertSame(
			$order_items_generator->get_order_items(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_line_items_reepay_subscription( bool $include_tax, bool $only_not_settled ) {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_line_item(array(
			'type' => 'rp_sub'
		));
		$order_items_generator->generate_line_item( array(
			'type' => 'rp_sub',
			'order_item_meta' => array(
				'settled' => true
			)
		) );
		$order_items_generator->generate_line_item(array(
			'type' => 'rp_sub',
			'product_meta' => array(
				'_reepay_subscription_fee' => array(
					'enabled' => 'yes',
					'text' => 'test'
				),
				'_line_discount' => 10
			)
		));
		$order_items_generator->generate_line_item( array(
			'type' => 'rp_sub',
			'product_meta' => array(
				'name' => 'Product #-1',
				'_reepay_subscription_fee' => array(
					'enabled' => 'yes',
					'text' => 'test'
				),
				'_line_discount' => 10
			),
			'order_item_meta' => array(
				'settled' => true
			)
		) );
		$order_items_generator->generate_fee_item(array(
			'name' => 'Product #-1 - test'
		));

		$this->assertSame(
			array(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_shipping_items( bool $include_tax, bool $only_not_settled ) {
		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_line_item([
			'price' => 200,
			'quantity' => 3,
			'tax' => 5
		]);

		$order_items_generator->generate_shipping_item([
			'price' => 300
		]);

		$order_items_generator->generate_shipping_item( array(
			'price' => 300,
			'meta' => array(
				'settled' => true
			)
		) );

		$this->assertSame(
			$order_items_generator->get_order_items(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_fee_items( bool $include_tax, bool $only_not_settled ) {
		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_fee_item();
		$order_items_generator->generate_fee_item( array(
			'meta' => array(
				'settled' => true
			)
		) );

		$this->assertSame(
			$order_items_generator->get_order_items(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_reepay_subscription_with_fee( bool $include_tax, bool $only_not_settled ) {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_line_item(array(
			'type' => 'rp_sub'
		));
		$order_items_generator->generate_fee_item();
		$order_items_generator->generate_fee_item( array(
			'meta' => array(
				'settled' => true
			)
		) );

		$this->assertSame(
			$order_items_generator->get_order_items(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_total_discount( bool $include_tax, bool $only_not_settled ) {
		$order_items_generator = new OrderItemsGenerator(
			$this->order_generator,
			array(
				'include_tax' => $include_tax,
				'only_not_settled' => $only_not_settled,
			)
		);

		$order_items_generator->generate_line_item(array(
			'price' => 99
		));

		$order_items_generator->add_total_discount( array(
			'amount' => 15,
			'tax' => 7
		) );

		$this->assertSame(
			$order_items_generator->get_order_items(),
			self::$gateway->get_order_items( $this->order_generator->order(), $only_not_settled )
		);
	}

	/**
	 * Regression test for BWSM-114: reproduces the exact real-world staging
	 * figures that caused renewal orders to get stuck 1 øre short.
	 *
	 * Store is "prices excl. tax" (like Bookinabox), a 229.00 kr product at a
	 * real 25% VAT rate, 23.20 kr shipping also at 25% VAT, and a 10% discount
	 * that lands exactly on the half-öre rounding boundary (22.90 * 0.25 =
	 * 5.725 kr, which WooCommerce's own storage rounds to 5.73).
	 *
	 * Before the fix this produced a Discount line of -2863 (28.63 kr) sent
	 * incl. tax=false, which Frisbii/Reepay then grossed up by its own 25% VAT
	 * calculation - landing 1 øre short of the order's real 286.63 kr total.
	 * After the fix the Discount line must be exactly -2862 incl. tax=true, so
	 * the itemized lines sum to precisely 286.63 kr (28663 minor units).
	 */
	public function test_get_order_items_bwsm_114_half_minor_unit_discount_boundary() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 229.00 ),
			array(
				'quantity' => 1,
				'taxes'    => array(
					'total'    => array( 57.25 ),
					'subtotal' => array( 57.25 ),
				),
			)
		);

		$this->order_generator->add_shipping(
			array(
				'method_title' => 'Test shipping',
				'total'        => 23.20,
			),
			array(
				'taxes' => array(
					'total' => array( 5.80 ),
				),
			)
		);

		// Attached directly (not via add_tax(), which calls calculate_taxes() and
		// would recompute/strip tax based on the line items above rather than
		// leaving our manually-set 57.25 / 5.80 tax amounts alone).
		$this->order_generator->add_tax_rate_only( 25 );

		$order = $this->order_generator->order();
		$order->set_discount_total( 22.90 );
		// WC's own already-rounded storage of the ambiguous 5.725 kr tax.
		$order->set_discount_tax( 5.73 );
		$order->set_total( 286.63 );
		$order->save();

		$items = self::$gateway->get_order_items( $order );

		$discount_line = end( $items );

		$this->assertSame( 'Discount', $discount_line['ordertext'] );
		// ReepayGateway::get_order_items() wraps the reconciled int in round(..., 2),
		// which always returns float in PHP - -2862.0, not -2862.
		$this->assertSame( -2862.0, $discount_line['amount'], 'Discount amount must reconcile to -2862, not the directly-calculated -2863' );
		$this->assertSame( 0.25, $discount_line['vat'], 'Discount VAT must use the order\'s real 25% rate' );
		$this->assertTrue( $discount_line['amount_incl_vat'], 'Discount must be sent incl. tax even on an excl.-tax store, since a real tax rate applies' );

		$sum_incl_vat = 0;
		foreach ( $items as $item ) {
			$line_amount = $item['amount'] * $item['quantity'];
			if ( ! empty( $item['vat'] ) && empty( $item['amount_incl_vat'] ) ) {
				$line_amount *= ( 1 + $item['vat'] );
			}
			$sum_incl_vat += round( $line_amount );
		}

		// round() always returns float in PHP, hence 28663.0 not 28663.
		$this->assertSame( 28663.0, $sum_incl_vat, 'Itemized lines must sum to the order\'s real 286.63 kr total' );
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_pw_gift_card( bool $include_tax, bool $only_not_settled ) {
		$this->markTestIncomplete();
	}

	/**
	 * @param bool $include_tax
	 * @param bool $only_not_settled
	 *
	 * @testWith
	 * [false, false]
	 * [false, true]
	 * [true, false]
	 * [true, true]
	 */
	public function test_get_order_items_giftup( bool $include_tax, bool $only_not_settled ) {
		$this->markTestIncomplete();
	}

	/**
	 * @param $card_type
	 * @param $result
	 *
	 * @testWith
	 * ["visa", "visa"]
	 * ["mc", "mastercard"]
	 * ["dankort", "dankort"]
	 * ["visa_dk", "dankort"]
	 * ["ffk", "forbrugsforeningen"]
	 * ["visa_elec", "visa-electron"]
	 * ["maestro", "maestro"]
	 * ["amex", "american-express"]
	 * ["diners", "diners"]
	 * ["discover", "discover"]
	 * ["jcb", "jcb"]
	 * ["mobilepay", "mobilepay"]
	 * ["ms_subscripiton", "mobilepay"]
	 * ["viabill", "viabill"]
	 * ["klarna", "klarna"]
	 * ["klarna_pay_later", "klarna"]
	 * ["klarna_pay_now", "klarna"]
	 * ["china_union_pay", "cup"]
	 * ["paypal", "paypal"]
	 * ["applepay", "applepay"]
	 * ["googlepay", "googlepay"]
	 * ["vipps", "vipps"]
	 */
	public function test_logo( $card_type, $result ) {
        $logo_svg_path = reepay()->get_setting( 'images_path' ) . 'svg/' . $result . '.logo.svg';
		$this->assertSame(
            file_exists($logo_svg_path) ?
                reepay()->get_setting( 'images_url' ) . 'svg/' . $result . '.logo.svg' :
                reepay()->get_setting( 'images_url' ) . $result . '.png',
			self::$gateway->get_logo( $card_type )
		);
	}

	public function test_logo_default() {
		$card_type = 'custom';

		$this->assertSame(
			reepay()->get_setting( 'images_url' ) . 'svg/card.logo.svg',
			self::$gateway->get_logo( $card_type )
		);
	}

	// -----------------------------------------------------------------------
	// is_webhook_configured()
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::is_webhook_configured returns false when API returns WP_Error.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_api_error_returns_false() {
		$this->api_mock->method( 'request' )->willReturn(
			new WP_Error( '401', 'Unauthorized' )
		);

		$this->assertFalse( self::$gateway->is_webhook_configured() );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured returns true when webhook URL is
	 * already registered and no waste URLs exist.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_already_registered_returns_true() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$this->api_mock->method( 'request' )->willReturn(
			array(
				'urls'         => array( $webhook_url ),
				'alert_emails' => array(),
				'disabled'     => false,
				'secret'       => 'secret_key',
			)
		);

		$this->assertTrue( self::$gateway->is_webhook_configured() );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured registers and returns true when URL is missing.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_registers_missing_url() {
		$webhook_url = ReepayGateway::get_webhook_url();

		// First call: GET — URL not yet present.
		// Second call: PUT — successful registration.
		$this->api_mock->method( 'request' )->willReturnOnConsecutiveCalls(
			array(
				'urls'         => array(),
				'alert_emails' => array(),
				'disabled'     => false,
				'secret'       => 'secret_key',
			),
			array(
				'urls'         => array( $webhook_url ),
				'alert_emails' => array(),
				'disabled'     => false,
			)
		);

		$this->assertTrue( self::$gateway->is_webhook_configured() );
	}

	/**
	 * RWP-01: with Debug off, the success log after the PUT must not contain the
	 * webhook secret or the webhook basic auth username/password, but keeps the
	 * allow-listed fields.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_success_log_has_no_credentials() {
		self::$options->set_option( 'debug', 'no' );
		$webhook_url = ReepayGateway::get_webhook_url();

		$this->api_mock->method( 'request' )->willReturnOnConsecutiveCalls(
			array(
				'urls'         => array(),
				'alert_emails' => array(),
				'disabled'     => false,
				'secret'       => 'whsec_rwp01_get',
			),
			array(
				'urls'         => array( $webhook_url ),
				'alert_emails' => array( 'alerts@example.test' ),
				'disabled'     => false,
				'event_types'  => array( 'invoice_settled' ),
				'secret'       => 'whsec_rwp01_put',
				'username'     => 'rwp01_basic_user',
				'password'     => 'rwp01_basic_pass',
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

		try {
			$this->assertTrue( self::$gateway->is_webhook_configured() );
		} finally {
			remove_all_filters( 'woocommerce_logger_log_message' );
		}

		$all = implode( "\n", $logged );
		$this->assertStringContainsString( 'WebHook has been successfully created/updated', $all );
		$this->assertStringContainsString( 'alert_emails', $all );
		$this->assertStringNotContainsString( 'alerts@example.test', $all, 'E-mail addresses are masked in the log (RWP-04)' );
		$this->assertStringContainsString( 'invoice_settled', $all );
		$this->assertStringNotContainsString( 'whsec_rwp01_get', $all );
		$this->assertStringNotContainsString( 'whsec_rwp01_put', $all );
		$this->assertStringNotContainsString( 'rwp01_basic_user', $all );
		$this->assertStringNotContainsString( 'rwp01_basic_pass', $all );
	}

	/**
	 * Test @see ReepayGateway::get_webhook_url always resolves to the canonical
	 * WordPress "home" option host, ignoring a filtered/aliased home_url() such
	 * as would be produced by a site reachable via multiple domain aliases.
	 *
	 * @group gateways_gateway
	 */
	public function test_get_webhook_url_ignores_aliased_home_url_filter() {
		$canonical_url   = ReepayGateway::get_webhook_url();
		$canonical_host  = wp_parse_url( $canonical_url, PHP_URL_HOST );
		$canonical_path  = wp_parse_url( $canonical_url, PHP_URL_PATH );
		$canonical_query = wp_parse_url( $canonical_url, PHP_URL_QUERY );

		$filter = function () {
			return 'https://matterscph.dk';
		};

		add_filter( 'home_url', $filter );

		try {
			$aliased_url = ReepayGateway::get_webhook_url();
		} finally {
			remove_filter( 'home_url', $filter );
		}

		$this->assertSame(
			$canonical_host,
			wp_parse_url( $aliased_url, PHP_URL_HOST ),
			'Webhook URL host must remain the canonical site URL host, ignoring an aliased home_url() filter.'
		);
		$this->assertNotSame(
			'matterscph.dk',
			wp_parse_url( $aliased_url, PHP_URL_HOST ),
			'Webhook URL host must not leak the aliased domain.'
		);
		$this->assertSame(
			$canonical_path,
			wp_parse_url( $aliased_url, PHP_URL_PATH ),
			'Webhook URL path must be unchanged when only the host alias differs.'
		);
		$this->assertSame(
			$canonical_query,
			wp_parse_url( $aliased_url, PHP_URL_QUERY ),
			'Webhook URL query must be unchanged when only the host alias differs.'
		);
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured never removes another
	 * registered URL that shares the canonical webhook's path but has a
	 * different host. Such a URL could be a stale alias of this same server,
	 * but it could equally be a different live environment (e.g. staging)
	 * intentionally sharing this Frisbii account — removing it automatically
	 * risks silently deleting a different server's working webhook, so it
	 * must always be left registered rather than replaced.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_never_removes_same_path_different_host_url() {
		$webhook_url = ReepayGateway::get_webhook_url();
		$parts       = wp_parse_url( $webhook_url );

		$other_host_url = 'https://matterscph.dk'
			. ( $parts['path'] ?? '' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

		$captured_put_data = null;

		// A single callback-based matcher is used (rather than stacking two
		// expects()->method('request')->with(...) matchers) because PHPUnit
		// dispatches to the first registered matcher for a given method name
		// regardless of a later matcher being the better argument-based fit —
		// stacking would make the GET matcher intercept the PUT call too.
		$this->api_mock->expects( $this->exactly( 2 ) )
			->method( 'request' )
			->willReturnCallback(
				function ( $method, $url, $data = array() ) use ( &$captured_put_data, $other_host_url ) {
					if ( 'GET' === $method ) {
						return array(
							'urls'         => array( $other_host_url ),
							'alert_emails' => array(),
							'disabled'     => false,
							'secret'       => 'secret_key',
						);
					}

					$captured_put_data = $data;

					return array(
						'urls'         => $data['urls'],
						'alert_emails' => array(),
						'disabled'     => false,
					);
				}
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );

		$this->assertNotNull( $captured_put_data, 'PUT request must have been issued to register the missing canonical URL.' );
		$this->assertContains( $webhook_url, $captured_put_data['urls'], 'Canonical webhook URL must be registered.' );
		$this->assertContains( $other_host_url, $captured_put_data['urls'], 'Same-path different-host URL must be preserved, never auto-removed — it may belong to a different live environment (e.g. staging) sharing this account.' );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured still returns true without
	 * issuing a PUT when already correctly registered under the canonical host
	 * — guards against the alias-dedup logic causing a spurious PUT.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_already_correct_host_returns_true_without_put() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$this->api_mock->expects( $this->once() )
			->method( 'request' )
			->with(
				$this->equalTo( 'GET' ),
				$this->stringContains( 'webhook_settings' )
			)
			->willReturn(
				array(
					'urls'         => array( $webhook_url ),
					'alert_emails' => array(),
					'disabled'     => false,
					'secret'       => 'secret_key',
					'event_types'  => array( 'invoice_authorized' ),
				)
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured never removes unrelated,
	 * third-party-registered webhook URLs (e.g. a different integration's
	 * webhook) when reconciling this plugin's own webhook URL.
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_preserves_unrelated_third_party_urls() {
		$webhook_url = ReepayGateway::get_webhook_url();
		$flatpay_url = 'https://data-api.flatpay.dk/publish/queue/tx/reepay?identifier=144185';

		$this->api_mock->expects( $this->once() )
			->method( 'request' )
			->with(
				$this->equalTo( 'GET' ),
				$this->stringContains( 'webhook_settings' )
			)
			->willReturn(
				array(
					'urls'         => array( $webhook_url, $flatpay_url ),
					'alert_emails' => array(),
					'disabled'     => false,
					'secret'       => 'secret_key',
					'event_types'  => array( 'invoice_authorized' ),
				)
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );
	}

	// -----------------------------------------------------------------------
	// resolve_webhook_event_types()
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::resolve_webhook_event_types activates all implemented
	 * event types when none of them are currently active on the account.
	 *
	 * @group gateways_gateway
	 */
	public function test_resolve_webhook_event_types_activates_all_when_none_active() {
		$result = self::$gateway->resolve_webhook_event_types_public( array() );

		$this->assertTrue( $result['needs_update'] );
		$this->assertEqualsCanonicalizing(
			ReepayGateway::IMPLEMENTED_WEBHOOK_EVENT_TYPES,
			$result['event_types']
		);
	}

	/**
	 * Test @see ReepayGateway::resolve_webhook_event_types preserves a pre-existing,
	 * unrelated (e.g. third-party) event type while still activating all 7 implemented
	 * ones, when none of the implemented ones are active yet.
	 *
	 * @group gateways_gateway
	 */
	public function test_resolve_webhook_event_types_preserves_third_party_when_none_of_ours_active() {
		$result = self::$gateway->resolve_webhook_event_types_public( array( 'some_third_party_event' ) );

		$this->assertTrue( $result['needs_update'] );
		$this->assertContains( 'some_third_party_event', $result['event_types'] );

		foreach ( ReepayGateway::IMPLEMENTED_WEBHOOK_EVENT_TYPES as $event_type ) {
			$this->assertContains( $event_type, $result['event_types'] );
		}
	}

	/**
	 * Test @see ReepayGateway::resolve_webhook_event_types leaves event_types
	 * completely unchanged when at least one implemented event type is already
	 * active — the admin's configuration is assumed deliberate, missing ones from
	 * the 7 must NOT be filled in individually.
	 *
	 * @group gateways_gateway
	 */
	public function test_resolve_webhook_event_types_leaves_unchanged_when_one_already_active() {
		$existing = array( 'invoice_authorized', 'some_third_party_event' );

		$result = self::$gateway->resolve_webhook_event_types_public( $existing );

		$this->assertFalse( $result['needs_update'] );
		$this->assertEqualsCanonicalizing( $existing, $result['event_types'] );
	}

	/**
	 * Test @see ReepayGateway::resolve_webhook_event_types never produces duplicates
	 * or flip-flops when fed its own previous output (simulates two consecutive
	 * settings saves with no external change in between).
	 *
	 * @group gateways_gateway
	 */
	public function test_resolve_webhook_event_types_idempotent_across_consecutive_calls() {
		$first  = self::$gateway->resolve_webhook_event_types_public( array() );
		$second = self::$gateway->resolve_webhook_event_types_public( $first['event_types'] );

		$this->assertFalse( $second['needs_update'], 'Second call must see at least one implemented event already active.' );
		$this->assertEqualsCanonicalizing( $first['event_types'], $second['event_types'] );
		$this->assertCount( count( array_unique( $second['event_types'] ) ), $second['event_types'], 'No duplicate entries.' );
	}

	// -----------------------------------------------------------------------
	// is_webhook_configured() — event_types integration
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::is_webhook_configured activates all implemented
	 * webhook event types when none are active yet, even though the webhook URL
	 * and alert email are already correctly configured — the early-return path
	 * must not skip the event_types check (AC6).
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_activates_events_even_when_url_already_correct() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$captured_put_data = null;

		$this->api_mock->expects( $this->exactly( 2 ) )
			->method( 'request' )
			->willReturnCallback(
				function ( $method, $url, $data = array() ) use ( &$captured_put_data, $webhook_url ) {
					if ( 'GET' === $method ) {
						return array(
							'urls'         => array( $webhook_url ),
							'alert_emails' => array(),
							'disabled'     => false,
							'secret'       => 'secret_key',
							'event_types'  => array( 'some_third_party_event' ),
						);
					}

					$captured_put_data = $data;

					return array(
						'urls'         => $data['urls'],
						'alert_emails' => array(),
						'disabled'     => false,
					);
				}
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );

		$this->assertNotNull( $captured_put_data, 'A PUT must be issued purely to activate the missing implemented event types.' );
		$this->assertContains( 'some_third_party_event', $captured_put_data['event_types'], 'Pre-existing third-party event types must be preserved.' );

		foreach ( ReepayGateway::IMPLEMENTED_WEBHOOK_EVENT_TYPES as $event_type ) {
			$this->assertContains( $event_type, $captured_put_data['event_types'] );
		}
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured issues NO PUT at all when the
	 * URL/email are already correct AND at least one implemented event type is
	 * already active — the admin's configuration must be assumed deliberate (AC2).
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_no_put_when_already_configured_and_one_event_active() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$this->api_mock->expects( $this->once() )
			->method( 'request' )
			->with(
				$this->equalTo( 'GET' ),
				$this->stringContains( 'webhook_settings' )
			)
			->willReturn(
				array(
					'urls'         => array( $webhook_url ),
					'alert_emails' => array(),
					'disabled'     => false,
					'secret'       => 'secret_key',
					'event_types'  => array( 'invoice_settled' ),
				)
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured treats a missing event_types
	 * key in the GET response (e.g. brand new account) the same as an empty list —
	 * activates all 7 implemented events (AC1).
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_missing_event_types_key_treated_as_none_active() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$captured_put_data = null;

		$this->api_mock->expects( $this->exactly( 2 ) )
			->method( 'request' )
			->willReturnCallback(
				function ( $method, $url, $data = array() ) use ( &$captured_put_data, $webhook_url ) {
					if ( 'GET' === $method ) {
						return array(
							'urls'         => array( $webhook_url ),
							'alert_emails' => array(),
							'disabled'     => false,
							'secret'       => 'secret_key',
							// Deliberately no 'event_types' key.
						);
					}

					$captured_put_data = $data;

					return array(
						'urls'         => $data['urls'],
						'alert_emails' => array(),
						'disabled'     => false,
					);
				}
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );

		$this->assertNotNull( $captured_put_data );
		$this->assertEqualsCanonicalizing( ReepayGateway::IMPLEMENTED_WEBHOOK_EVENT_TYPES, $captured_put_data['event_types'] );
	}

	/**
	 * Test @see ReepayGateway::is_webhook_configured always explicitly includes
	 * event_types in the PUT payload even when the PUT is triggered purely by a
	 * URL registration unrelated to event_types, and leaves it unchanged in that
	 * case — guards against ever silently omitting (and risking the clearing of)
	 * the key just because the URL needed fixing (AC3, AC4).
	 *
	 * @group gateways_gateway
	 */
	public function test_is_webhook_configured_put_always_includes_unchanged_event_types_on_url_only_change() {
		$webhook_url = ReepayGateway::get_webhook_url();

		$captured_put_data = null;

		// GET returns no registered URL (forces a PUT) but one implemented event
		// type already active (so event_types itself needs no change).
		$this->api_mock->expects( $this->exactly( 2 ) )
			->method( 'request' )
			->willReturnCallback(
				function ( $method, $url, $data = array() ) use ( &$captured_put_data ) {
					if ( 'GET' === $method ) {
						return array(
							'urls'         => array(),
							'alert_emails' => array(),
							'disabled'     => false,
							'secret'       => 'secret_key',
							'event_types'  => array( 'invoice_authorized' ),
						);
					}

					$captured_put_data = $data;

					return array(
						'urls'         => $data['urls'],
						'alert_emails' => array(),
						'disabled'     => false,
					);
				}
			);

		$this->assertTrue( self::$gateway->is_webhook_configured() );

		$this->assertArrayHasKey( 'event_types', $captured_put_data, 'event_types must always be sent explicitly on any PUT, never omitted.' );
		$this->assertEqualsCanonicalizing(
			array( 'invoice_authorized' ),
			$captured_put_data['event_types'],
			'event_types must be left unchanged — only the URL needed fixing, one implemented event was already active.'
		);
		$this->assertContains( $webhook_url, $captured_put_data['urls'] );
	}

	// -----------------------------------------------------------------------
	// exclude_payment_gateway_based_on_currency()
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::exclude_payment_gateway_based_on_currency
	 * keeps supported gateways.
	 *
	 * @group gateways_gateway
	 */
	public function test_exclude_payment_gateway_based_on_currency_keeps_all_when_no_restriction() {
		$gateways = array(
			'reepay_checkout' => self::$gateway,
		);

		$filtered = self::$gateway->exclude_payment_gateway_based_on_currency( $gateways );

		$this->assertArrayHasKey( 'reepay_checkout', $filtered );
	}

	// -----------------------------------------------------------------------
	// get_skip_order_lines_amount()
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::get_skip_order_lines_amount returns rp_prepare_amount result.
	 *
	 * @group gateways_gateway
	 */
	public function test_get_skip_order_lines_amount_returns_prepared_amount() {
		$price = 25.00;
		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => $price )
		);
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$amount = self::$gateway->get_skip_order_lines_amount( $this->order_generator->order() );

		$this->assertIsNumeric( $amount );
		$this->assertGreaterThan( 0, $amount );
	}

	/**
	 * Test @see ReepayGateway::get_skip_order_lines_amount with skip_fn_rp_amount=true
	 * returns raw float.
	 *
	 * @group gateways_gateway
	 */
	public function test_get_skip_order_lines_amount_without_rp_prepare() {
		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 50.00 )
		);
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$amount_with    = self::$gateway->get_skip_order_lines_amount( $this->order_generator->order(), false );
		$amount_without = self::$gateway->get_skip_order_lines_amount( $this->order_generator->order(), true );

		// With rp_prepare_amount the value is multiplied by 100 for non-ISK currencies;
		// the raw amount equals the WC order total.
		$this->assertIsNumeric( $amount_with );
		$this->assertIsNumeric( $amount_without );
	}

	// -----------------------------------------------------------------------
	// process_payment() — basic guards via gateway
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::process_payment returns false for a non-existent order.
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_returns_false_for_missing_order() {
		$result = self::$gateway->process_payment( 999888777 );

		$this->assertFalse( $result );
	}

	/**
	 * Test @see ReepayGateway::process_payment uses session charge and returns success
	 * array when API succeeds.
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_session_charge_returns_success() {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id = 'reepay_checkout';
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		// Explicit price ensures order total > 0 so the subscription-only path is skipped.
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		// Mock both the session_charge (request) and the subscription recurring path.
		$this->api_mock->method( 'request' )->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Run process_payment() for a guest order and return the customer requests sent to Frisbii.
	 *
	 * @param string $stored_handle customer handle already on the order from an earlier attempt, or ''.
	 * @param string $vat_number    VAT number on the order, or ''.
	 *
	 * @return array[] list of [ method, url ] for every /v1/customer/ request.
	 */
	private function rwp_06_guest_customer_requests( string $stored_handle, string $vat_number = '' ): array {
		self::$gateway->id = 'reepay_checkout';

		$this->order_generator->generate(
			array(
				'customer_id' => 0,
				'status'      => 'pending',
			)
		);
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->set_prop( 'billing_email', 'guest@example.com' );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		if ( '' !== $stored_handle ) {
			$this->order_generator->set_meta( '_reepay_customer', $stored_handle );
		}
		if ( '' !== $vat_number ) {
			$this->order_generator->set_meta( '_billing_vat_number', $vat_number );
		}
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$customer_requests = array();
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( '' !== $stored_handle ? $stored_handle : 'cust-new-guest' );
		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url ) use ( &$customer_requests ) {
				if ( false !== strpos( $url, '/v1/customer/' ) ) {
					$customer_requests[] = array( $method, $url );
				}

				return array(
					'id'  => 'session_xyz',
					'url' => 'https://checkout.reepay.com/pay/session_xyz',
				);
			}
		);

		self::$gateway->process_payment( $this->order_generator->order()->get_id() );

		return $customer_requests;
	}

	/**
	 * A guest whose customer handle was just created is not PUT to Frisbii: the payment session
	 * creates the customer with the billing data. A PUT would replace another customer's record if the
	 * handle were ever shared (RWP-06).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_does_not_put_customer_for_new_guest_handle() {
		$this->assertSame( array(), $this->rwp_06_guest_customer_requests( '' ) );
	}

	/**
	 * A guest with a VAT number and a just created handle is not PUT either; the VAT number is in
	 * the session customer data (RWP-06).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_does_not_put_customer_for_new_guest_handle_with_vat() {
		$this->assertSame( array(), $this->rwp_06_guest_customer_requests( '', 'DK12345678' ) );
	}

	/**
	 * A guest who pays the same order again still has the billing data of the existing customer
	 * updated (RWP-06).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_puts_customer_for_guest_retrying_same_order() {
		$requests = $this->rwp_06_guest_customer_requests( 'cust-earlier-attempt' );

		$this->assertCount( 1, $requests );
		$this->assertSame( 'PUT', $requests[0][0] );
		$this->assertStringEndsWith( '/v1/customer/cust-earlier-attempt', $requests[0][1] );
	}

	/**
	 * Test @see ReepayGateway::process_payment places a Bank Transfer order on-hold
	 * immediately after a successful session charge, instead of waiting for the
	 * invoice_authorized webhook (which won't arrive quickly for a real bank transfer).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_bank_transfer_sets_on_hold() {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id = 'reepay_offline_bank_transfer';
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$this->api_mock->method( 'request' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'state'             => 'created',
			)
		);

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		$order = wc_get_order( $order_id );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( '1', $order->get_meta( '_reepay_state_authorized' ) );

		wp_set_current_user( 0 );
	}

	/**
	 * Regression guard: process_payment() must NOT force other gateways on-hold.
	 * Only reepay_offline_bank_transfer gets the early on-hold transition.
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_non_bank_transfer_does_not_force_on_hold() {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id = 'reepay_checkout';
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$this->api_mock->method( 'request' )->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertSame( 'success', $result['result'] );

		$order = wc_get_order( $order_id );
		$this->assertNotSame( 'on-hold', $order->get_status() );
		$this->assertEmpty( $order->get_meta( '_reepay_state_authorized' ) );

		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// process_payment() — "configuration" param (BWPM-279)
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::process_payment includes the "configuration" param
	 * in the session/charge payload when a payment window configuration is set.
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_session_charge_includes_configuration_param() {
		self::$options->set_option( 'payment_window_configuration', 'boyd-test' );

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id = 'reepay_checkout';
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/charge' ),
				$this->callback(
					function ( $params ) {
						return ( $params['configuration'] ?? null ) === 'boyd-test';
					}
				)
			)
			->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		self::$options->set_option( 'payment_window_configuration', '' );
		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayGateway::process_payment falls back to the "default"
	 * configuration handle when no payment window configuration is set, so
	 * Reepay does not pick whichever checkout handle was created last.
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_session_charge_defaults_configuration_when_not_set() {
		self::$options->set_option( 'payment_window_configuration', '' );

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id = 'reepay_checkout';
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/charge' ),
				$this->callback(
					function ( $params ) {
						return ( $params['configuration'] ?? null ) === 'default';
					}
				)
			)
			->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// wcs_change_payment_method() — "configuration" param (BWPM-279)
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method includes the "configuration"
	 * param in the session/recurring payload when adding a new card (no token id).
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_includes_configuration_param() {
		self::$options->set_option( 'payment_window_configuration', 'boyd-test' );

		self::$gateway->id = 'reepay_checkout';

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/recurring' ),
				$this->callback(
					function ( $params ) {
						return ( $params['configuration'] ?? null ) === 'boyd-test';
					}
				)
			)
			->willReturn(
				array(
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				)
			);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		self::$options->set_option( 'payment_window_configuration', '' );
	}

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method falls back to the
	 * "default" configuration handle when no payment window configuration is set.
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_defaults_configuration_when_not_set() {
		self::$options->set_option( 'payment_window_configuration', '' );

		self::$gateway->id = 'reepay_checkout';

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/recurring' ),
				$this->callback(
					function ( $params ) {
						return ( $params['configuration'] ?? null ) === 'default';
					}
				)
			)
			->willReturn(
				array(
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				)
			);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );
	}

	// -----------------------------------------------------------------------
	// wcs_change_payment_method() — VAT number
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method includes the customer's
	 * VAT number from order meta in the create_customer payload when adding a
	 * new card (no token id).
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_includes_vat_number() {
		self::$gateway->id = 'reepay_checkout';

		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );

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
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				);
			}
		);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		$recurring_call = null;
		foreach ( $captured_calls as $call ) {
			if ( str_contains( $call['url'], 'session/recurring' ) ) {
				$recurring_call = $call;
			}
		}

		$this->assertNotNull( $recurring_call, 'Expected a session/recurring request' );
		$this->assertSame( 'POST', $recurring_call['method'] );
		$this->assertSame( 'DK32097901', $recurring_call['params']['create_customer']['vat'] ?? null );
	}

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method sends an empty VAT
	 * value when the order has no VAT meta set.
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_sends_empty_vat_when_no_vat_meta() {
		self::$gateway->id = 'reepay_checkout';

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/recurring' ),
				$this->callback(
					function ( $params ) {
						return ( $params['create_customer']['vat'] ?? null ) === '';
					}
				)
			)
			->willReturn(
				array(
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				)
			);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );
	}

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method fires a PUT
	 * /v1/customer/{handle} request to sync the VAT number onto the persisted
	 * Frisbii customer record.
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_syncs_vat_to_existing_customer() {
		self::$gateway->id = 'reepay_checkout';

		$this->order_generator->set_meta( '_billing_eu_vat_number', 'DK32097901' );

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
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				);
			}
		);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		$vat_sync_call = null;
		foreach ( $captured_calls as $call ) {
			if ( 'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ) ) {
				$vat_sync_call = $call;
			}
		}

		$this->assertNotNull( $vat_sync_call, 'Expected a PUT request to sync the VAT number to the existing Frisbii customer' );
		$this->assertSame( 'DK32097901', $vat_sync_call['params']['vat'] ?? null );
	}

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method does not fire a
	 * customer-sync PUT request when the order has no VAT number — a
	 * previously-set VAT number on the customer must NOT be cleared just
	 * because one order omitted it, since Frisbii's customer record is shared
	 * across all of that customer's invoices.
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_does_not_sync_vat_when_none_present() {
		self::$gateway->id = 'reepay_checkout';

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
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				);
			}
		);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		foreach ( $captured_calls as $call ) {
			$this->assertFalse(
				'PUT' === $call['method'] && str_contains( $call['url'], 'customer/customer-1' ),
				'Did not expect a customer-sync PUT request when there is no VAT number'
			);
		}
	}

	// -----------------------------------------------------------------------
	// maybe_add_click_to_pay() (BWPM-291)
	// -----------------------------------------------------------------------

	/**
	 * @testWith
	 * ["card"]
	 * ["mc"]
	 * ["visa"]
	 *
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_appends_for_each_trigger_method( string $trigger ) {
		$result = self::$gateway->maybe_add_click_to_pay_public( array( $trigger ) );

		$this->assertContains( 'click_to_pay', $result );
		$this->assertContains( $trigger, $result );
	}

	/**
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_appends_only_once_for_multiple_triggers() {
		$result = self::$gateway->maybe_add_click_to_pay_public( array( 'card', 'visa', 'mc' ) );

		$this->assertSame( 1, count( array_keys( $result, 'click_to_pay', true ) ) );
	}

	/**
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_does_not_duplicate_when_already_present() {
		$result = self::$gateway->maybe_add_click_to_pay_public( array( 'card', 'click_to_pay' ) );

		$this->assertSame( 1, count( array_keys( $result, 'click_to_pay', true ) ) );
	}

	/**
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_unchanged_for_non_trigger_methods() {
		$methods = array( 'klarna', 'vipps' );

		$result = self::$gateway->maybe_add_click_to_pay_public( $methods );

		$this->assertSame( $methods, $result );
		$this->assertNotContains( 'click_to_pay', $result );
	}

	/**
	 * Sub-brand options are deliberately NOT triggers on their own — only exact
	 * "card", "visa", "mc" strings count, per the literal Frisbii API docs.
	 *
	 * @testWith
	 * ["visa_dk"]
	 * ["visa_elec"]
	 * ["maestro"]
	 *
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_unchanged_for_card_subbrands_alone( string $sub_brand ) {
		$result = self::$gateway->maybe_add_click_to_pay_public( array( $sub_brand ) );

		$this->assertNotContains( 'click_to_pay', $result );
	}

	/**
	 * @group gateways_gateway
	 */
	public function test_maybe_add_click_to_pay_unchanged_for_empty_array() {
		$this->assertSame( array(), self::$gateway->maybe_add_click_to_pay_public( array() ) );
	}

	// -----------------------------------------------------------------------
	// process_payment() — click_to_pay (BWPM-291)
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::process_payment includes "click_to_pay" in the
	 * session/charge payload for a plain, non-subscription order when a supported
	 * card method is configured (AC1/AC2/AC3).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_session_charge_includes_click_to_pay_for_plain_order() {
		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id              = 'reepay_checkout';
		self::$gateway->payment_methods = array( 'card', 'visa', 'mc' );
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/charge' ),
				$this->callback(
					function ( $params ) {
						return in_array( 'click_to_pay', $params['payment_methods'] ?? array(), true );
					}
				)
			)
			->willReturn( $session_response );
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertSame( 'success', $result['result'] );

		self::$gateway->payment_methods = array();
		wp_set_current_user( 0 );
	}

	/**
	 * Test @see ReepayGateway::process_payment never includes "click_to_pay" when
	 * the order contains a subscription product, even though a supported card
	 * method is configured — Click to Pay does not work for recurring payments
	 * (AC4).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_session_charge_excludes_click_to_pay_for_subscription_order() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id              = 'reepay_checkout';
		self::$gateway->payment_methods = array( 'card', 'visa', 'mc' );
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		// Non-zero price so the order falls through to process_session_charge()
		// instead of the zero-amount subscription-only early-return branch.
		$this->order_generator->add_product( 'woo_sub', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$session_response = array(
			'id'  => 'session_xyz',
			'url' => 'https://checkout.reepay.com/pay/session_xyz',
		);

		$captured_params = null;

		$this->api_mock->method( 'request' )->willReturnCallback(
			function ( $method, $url, $params = array() ) use ( &$captured_params, $session_response ) {
				if ( str_contains( $url, 'session/charge' ) ) {
					$captured_params = $params;
				}

				return $session_response;
			}
		);
		$this->api_mock->method( 'recurring' )->willReturn( $session_response );
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		$result = self::$gateway->process_payment( $order_id );

		$this->assertSame( 'success', $result['result'] );
		$this->assertNotNull( $captured_params, 'Expected a session/charge request to have been made.' );
		$this->assertNotContains( 'click_to_pay', $captured_params['payment_methods'] ?? array() );
		$this->assertContains( 'card', $captured_params['payment_methods'] ?? array(), 'Sanity check: configured methods are still sent.' );

		self::$gateway->payment_methods = array();
		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------------
	// wcs_change_payment_method() — click_to_pay (BWPM-291)
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::wcs_change_payment_method includes "click_to_pay"
	 * in the session/recurring payload when adding a new card (no token id) and a
	 * supported card method is configured. This branch only tokenizes a card —
	 * it does not execute a recurring charge — so it is treated like the Add Card
	 * flow, not a subscription charge.
	 *
	 * @group gateways_gateway
	 */
	public function test_wcs_change_payment_method_includes_click_to_pay_when_configured() {
		self::$gateway->id              = 'reepay_checkout';
		self::$gateway->payment_methods = array( 'card', 'visa', 'mc' );

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->expects( $this->atLeastOnce() )
			->method( 'request' )
			->with(
				$this->equalTo( 'POST' ),
				$this->stringContains( 'session/recurring' ),
				$this->callback(
					function ( $params ) {
						return in_array( 'click_to_pay', $params['payment_methods'] ?? array(), true );
					}
				)
			)
			->willReturn(
				array(
					'id'  => 'session_1',
					'url' => 'https://checkout.reepay.com/pay/session_1',
				)
			);

		$result = self::$gateway->wcs_change_payment_method( $this->order_generator->order() );

		$this->assertIsArray( $result );
		$this->assertSame( 'success', $result['result'] );

		self::$gateway->payment_methods = array();
	}

	// -----------------------------------------------------------------------
	// Subscription-charge paths never receive click_to_pay (BWPM-291 safety net)
	// -----------------------------------------------------------------------

	/**
	 * Test @see ReepayGateway::process_payment's zero-amount/all-subscription-items
	 * branch (which calls Api::recurring()) never receives "click_to_pay", even
	 * when a supported card method is configured — this path is exclusively a
	 * subscription setup flow, and Click to Pay does not work for recurring
	 * payments (AC4).
	 *
	 * @group gateways_gateway
	 */
	public function test_process_payment_subscription_recurring_setup_never_includes_click_to_pay() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		self::$gateway->id              = 'reepay_checkout';
		self::$gateway->payment_methods = array( 'card', 'visa', 'mc' );
		$this->order_generator->set_prop( 'payment_method', self::$gateway->id );
		// process_payment()'s subscription-branch check ($have_sub) looks at the
		// active WC cart (wcs_cart_have_subscription()), not the order's own items
		// — mirror that by also populating the cart, matching how a real checkout
		// still has the cart populated while payment is being processed.
		$this->cart_generator->new_cart( 'woo_sub' );
		// Zero-amount subscription-only order triggers the Api::recurring() branch
		// instead of process_session_charge().
		$this->order_generator->add_product( 'woo_sub', array( 'regular_price' => '0.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order_id = $this->order_generator->order()->get_id();

		$captured_payment_methods = null;

		$this->api_mock->method( 'recurring' )->willReturnCallback(
			function ( $payment_methods ) use ( &$captured_payment_methods ) {
				$captured_payment_methods = $payment_methods;

				return array(
					'id'  => 'session_xyz',
					'url' => 'https://checkout.reepay.com/pay/session_xyz',
				);
			}
		);
		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-' . $user_id );

		self::$gateway->process_payment( $order_id );

		$this->assertNotNull( $captured_payment_methods, 'Expected Api::recurring() to have been called.' );
		$this->assertNotContains( 'click_to_pay', $captured_payment_methods );

		self::$gateway->payment_methods = array();
		wp_set_current_user( 0 );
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
	 * BWPM-343: without a coupon the order lines must still add up to the order total.
	 *
	 * @param int[] $quantities quantity of each order line.
	 *
	 * @testWith
	 * [[2]]
	 * [[1, 1]]
	 */
	public function test_get_order_items_adds_rounding_line( array $quantities ) {
		$items = self::$gateway->get_order_items( $this->bwpm_343_order( $quantities, 489.93 ) );
		$sum   = 0;

		foreach ( $items as $item ) {
			$sum += $item['amount'] * $item['quantity'];
		}

		$this->assertSame( 48993, (int) $sum );

		$line = end( $items );
		$this->assertSame( -1, $line['amount'] );
		$this->assertSame( 0, $line['vat'] );
		$this->assertTrue( $line['amount_incl_vat'] );
	}

	/**
	 * BWPM-343: no rounding line when the lines already add up to the order total.
	 */
	public function test_get_order_items_without_rounding_difference() {
		$this->assertCount( 1, self::$gateway->get_order_items( $this->bwpm_343_order( array( 2 ), 489.94 ) ) );
	}

	/**
	 * BWPM-343: a difference that rounding cannot explain is not hidden by a rounding line.
	 */
	public function test_get_order_items_keeps_large_difference() {
		$this->assertCount( 1, self::$gateway->get_order_items( $this->bwpm_343_order( array( 2 ), 450.00 ) ) );
	}

	/**
	 * BWPM-343 AC10: in a cart with a Frisbii subscription the lines of the normal products add up to their part of
	 * the order total.
	 *
	 * @param float $sub_total subscription line total incl. VAT.
	 * @param float $discount  subscription discount incl. VAT.
	 * @param float $fee       subscription setup fee incl. VAT.
	 *
	 * @testWith
	 * [100.0, 0.0, 0.0]
	 * [90.0, 10.0, 0.0]
	 * [100.0, 0.0, 50.0]
	 */
	public function test_get_order_items_adds_rounding_line_in_mixed_cart( float $sub_total, float $discount, float $fee ) {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$this->add_subscription_to_order( $sub_total, $discount, $fee );
		$order = $this->bwpm_343_order( array( 2 ), 489.93 + $sub_total + $fee );

		if ( $discount > 0 ) {
			$order->set_discount_total( $discount / 1.25 );
			$order->set_discount_tax( $discount - $discount / 1.25 );
			$order->save();
		}

		$items = self::$gateway->get_order_items( $order );
		$sum   = 0;

		foreach ( $items as $item ) {
			$sum += $item['amount'] * $item['quantity'];
		}

		$this->assertCount( 2, $items );
		$this->assertSame( 48993, (int) $sum );
	}

	/**
	 * BWPM-343 AC10: no rounding line when a mixed cart has no rounding difference, and a large difference stays visible.
	 *
	 * @param float $total order total.
	 *
	 * @testWith
	 * [589.94]
	 * [550.00]
	 */
	public function test_get_order_items_without_rounding_line_in_mixed_cart( float $total ) {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$this->add_subscription_to_order( 100.0, 0.0, 0.0 );

		$this->assertCount( 1, self::$gateway->get_order_items( $this->bwpm_343_order( array( 2 ), $total ) ) );
	}

	/**
	 * BWPM-343 AC10: a cart with only a Frisbii subscription sends no order lines.
	 */
	public function test_get_order_items_subscription_only_has_no_rounding_line() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$this->add_subscription_to_order( 99.995, 0.0, 0.0 );

		$this->assertSame( array(), self::$gateway->get_order_items( $this->bwpm_343_order( array(), 100.00 ) ) );
	}

	/**
	 * Add a Frisbii subscription with 25% VAT to the order.
	 *
	 * @param float $total    line total incl. VAT.
	 * @param float $discount line discount incl. VAT.
	 * @param float $fee      setup fee incl. VAT.
	 */
	private function add_subscription_to_order( float $total, float $discount, float $fee ) {
		$subtotal = $total + $discount;
		$product  = array( 'name' => 'Sub' );

		if ( $fee > 0 ) {
			$product['_reepay_subscription_fee'] = array(
				'enabled' => 'yes',
				'text'    => 'setup',
			);

			$this->order_generator->add_fee(
				array(
					'name'  => 'Sub - setup',
					'total' => $fee / 1.25,
					'taxes' => array( 'total' => array( 1 => $fee - $fee / 1.25 ) ),
				)
			);
		}

		$this->order_generator->add_product(
			'rp_sub',
			$product,
			array(
				'quantity'       => 1,
				'subtotal'       => $subtotal / 1.25,
				'total'          => $total / 1.25,
				'_line_discount' => $discount,
				'taxes'          => array(
					'total'    => array( 1 => $total - $total / 1.25 ),
					'subtotal' => array( 1 => $subtotal - $subtotal / 1.25 ),
				),
			)
		);
	}

	// -----------------------------------------------------------------------
	// add_payment_method() / wcs_change_payment_method() — no personal data,
	// order key or nonce in the log (RWP-04)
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
	 * Run a callback and return everything it wrote to the WooCommerce log.
	 *
	 * @param callable $callback Code to run.
	 *
	 * @return string
	 */
	private function capture_gateway_log( callable $callback ): string {
		$logs    = array();
		$capture = function ( $message ) use ( &$logs ) {
			$logs[] = (string) $message;

			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture );

		try {
			$callback();
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $capture );
		}

		return implode( "\n", $logs );
	}

	/**
	 * A logged-in customer adds a card in My account: the log must not contain the customer's
	 * e-mail, name or the add-card nonce, whatever the Debug setting.
	 *
	 * @dataProvider debug_setting_provider
	 * @group gateways_gateway
	 *
	 * @param string $debug Debug setting.
	 */
	public function test_add_payment_method_logs_no_personal_data_or_nonce( string $debug ) {
		self::$options->set_option( 'debug', $debug );
		self::$gateway->id = 'reepay_checkout';

		$user_id = $this->factory()->user->create(
			array(
				'user_email' => 'karen.hansen@example.com',
				'first_name' => 'Karen',
				'last_name'  => 'Hansen',
			)
		);
		wp_set_current_user( $user_id );
		$nonce = wp_create_nonce( 'reepay_add_card' );

		// The first session call fails with "Customer not found", so the plugin sends
		// create_customer with the customer's e-mail and name.
		$this->api_mock->method( 'request' )->willReturnOnConsecutiveCalls(
			new WP_Error( \Reepay\Checkout\Api::ERROR_CODES['Customer not found'], 'Customer not found' ),
			array(
				'id'  => 'cs_add_card',
				'url' => 'https://checkout.reepay.com/#/cs_add_card',
			)
		);

		// add_payment_method() redirects and exits; stop it at the redirect, which runs after the log entry.
		$stop_redirect = function () {
			throw new Exception( 'redirect' );
		};
		add_filter( 'wp_redirect', $stop_redirect );

		try {
			$text = $this->capture_gateway_log(
				function () {
					try {
						self::$gateway->add_payment_method();
					} catch ( Exception $e ) {
						$this->assertSame( 'redirect', $e->getMessage() );
					}
				}
			);
		} finally {
			remove_filter( 'wp_redirect', $stop_redirect );
			wp_set_current_user( 0 );
		}

		if ( 'yes' === $debug ) {
			$this->assertStringContainsString( 'add_payment_method_session_recurring_request', $text, 'With Debug on the entry is written' );
		} else {
			$this->assertStringNotContainsString( 'add_payment_method_session_recurring_request', $text, 'With Debug off the entry is not written' );
		}

		$secrets = array(
			'e-mail'     => 'karen.hansen@example.com',
			'first name' => 'Karen',
			'last name'  => 'Hansen',
			'nonce'      => $nonce,
		);
		foreach ( $secrets as $name => $value ) {
			$this->assertStringNotContainsString( $value, $text, "The $name must not be logged (Debug $debug)" );
		}
	}

	/**
	 * A customer changes the payment method of a subscription to a new card: the log must not
	 * contain the billing data, the order key or the reepay_finalize nonce, whatever the Debug setting.
	 *
	 * @dataProvider debug_setting_provider
	 * @group gateways_gateway
	 *
	 * @param string $debug Debug setting.
	 */
	public function test_wcs_change_payment_method_logs_no_personal_data_order_key_or_nonce( string $debug ) {
		self::$options->set_option( 'debug', $debug );
		self::$gateway->id = 'reepay_checkout';

		$billing = array(
			'first_name' => 'Mikkel',
			'last_name'  => 'Sørensen',
			'company'    => 'Sørensen Byg ApS',
			'email'      => 'mikkel.sorensen@example.com',
			'phone'      => '+4520304050',
			'address_1'  => 'Vesterbrogade 112',
			'city'       => 'Odense',
			'postcode'   => '5000',
			'country'    => 'DK',
		);

		$order = $this->order_generator->order();
		$order->set_address( $billing, 'billing' );
		$order->save();
		$nonce = wp_create_nonce( 'reepay_finalize' );

		$this->api_mock->method( 'get_customer_handle_by_order' )->willReturn( 'customer-1' );
		$this->api_mock->method( 'request' )->willReturn(
			array(
				'id'  => 'cs_change_card',
				'url' => 'https://checkout.reepay.com/#/cs_change_card',
			)
		);

		$result = null;
		$text   = $this->capture_gateway_log(
			function () use ( $order, &$result ) {
				$result = self::$gateway->wcs_change_payment_method( $order );
			}
		);

		$this->assertSame( 'success', $result['result'] ?? null );

		if ( 'yes' === $debug ) {
			$this->assertStringContainsString( 'session_recurring_request', $text, 'With Debug on the entry is written' );
		} else {
			$this->assertStringNotContainsString( 'session_recurring_request', $text, 'With Debug off the entry is not written' );
		}

		$secrets = array(
			'e-mail'    => $billing['email'],
			'phone'     => $billing['phone'],
			'street'    => $billing['address_1'],
			'last name' => $billing['last_name'],
			'company'   => $billing['company'],
			'order key' => $order->get_order_key(),
			'nonce'     => $nonce,
		);
		foreach ( $secrets as $name => $value ) {
			$this->assertStringNotContainsString( $value, $text, "The $name must not be logged (Debug $debug)" );
		}
	}

	/**
	 * RWP-05: the amount sent to Frisbii for an order with a WooCommerce subscription and other products is the
	 * order total, with order lines and with "Skip order lines". invoice_matches_order() compares the invoice with
	 * the order total, so a normal payment must not be refused.
	 *
	 * @group gateways_gateway
	 */
	public function test_session_amount_equals_order_total_for_woo_subscription_order() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );

		$this->order_generator->add_product( 'woo_sub', array( 'regular_price' => '49.95' ) );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '30.00' ), array( 'quantity' => 2 ) );
		$order = $this->order_generator->order();
		$order->calculate_totals();
		$order->save();

		$this->assertTrue( order_contains_subscription( $order ) );
		$expected = (int) rp_prepare_amount( (float) $order->get_total(), $order->get_currency() );

		$lines_total = 0;
		foreach ( self::$gateway->get_order_items( $order ) as $line ) {
			$lines_total += $line['amount'] * $line['quantity'];
		}
		$this->assertSame( $expected, (int) round( $lines_total ), 'Order lines must add up to the order total' );

		// "Skip order lines" sums the lines itself when the cart holds a WooCommerce subscription.
		$this->cart_generator->new_cart( 'woo_sub' );
		$this->assertTrue( wcs_cart_have_subscription() );
		$this->assertSame( $expected, (int) round( self::$gateway->get_skip_order_lines_amount( $order ) ), 'Skip order lines amount must be the order total' );
	}

	/**
	 * BWPM-357: in a shop with 0 price decimals WooCommerce rounds the tax and the total to whole kroner
	 * (29.20 incl. 25% VAT is saved as 23.36 + 6 = 29), while the line is 29.36. With "Skip order lines" and a
	 * WooCommerce subscription in the cart the amount is the sum of the lines, so it must be rounded to the
	 * order total like the order lines, or invoice_matches_order() refuses the payment.
	 *
	 * @group gateways_gateway
	 */
	public function test_skip_order_lines_amount_is_order_total_with_0_decimals_for_woo_subscription_order() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );

		try {
			$order = $this->woo_subscription_order_with_0_decimals( 29 );

			$this->assertSame( 2900, (int) round( self::$gateway->get_skip_order_lines_amount( $order ) ) );
		} finally {
			$this->reset_price_decimals();
		}
	}

	/**
	 * A Frisbii subscription and its setup fee are not part of the "Skip order lines" amount, so the amount is
	 * rounded to the order total without them, as the order lines are. A cheap subscription is within the rounding
	 * limit of a shop with 0 price decimals, and must not be added to the amount.
	 *
	 * @param float $sub_total Frisbii subscription line total incl. VAT.
	 * @param float $fee       setup fee incl. VAT.
	 *
	 * @testWith
	 * [1.0, 0.0]
	 * [0.5, 0.5]
	 *
	 * @group gateways_gateway
	 */
	public function test_skip_order_lines_amount_leaves_out_frisbii_subscription_with_0_decimals( float $sub_total, float $fee ) {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		try {
			$this->add_subscription_to_order( $sub_total, 0.0, $fee );
			$order = $this->woo_subscription_order_with_0_decimals( 29 + $sub_total + $fee );

			$this->assertSame( 2900, (int) round( self::$gateway->get_skip_order_lines_amount( $order ) ) );
		} finally {
			$this->reset_price_decimals();
		}
	}

	/**
	 * Order with a WooCommerce subscription of 29.20 incl. 25% VAT in a DKK shop with 0 price decimals, so
	 * WooCommerce saved the tax as 6 and the line is 29.36. The cart holds a WooCommerce subscription.
	 *
	 * @param float $total order total.
	 *
	 * @return WC_Order
	 */
	private function woo_subscription_order_with_0_decimals( float $total ): WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_price_num_decimals', 0 );

		$rate_item = $this->order_generator->add_tax_rate_only( 25, 'VAT 25' );
		$rate      = $this->order_generator->order()->get_item( $rate_item, false )->get_rate_id();
		$this->order_generator->add_product(
			'woo_sub',
			array( 'regular_price' => 29.20 ),
			array(
				'subtotal' => 23.36,
				'total'    => 23.36,
				'taxes'    => array(
					'subtotal' => array( $rate => 6.00 ),
					'total'    => array( $rate => 6.00 ),
				),
			)
		);
		$order = $this->order_generator->order();
		$order->set_currency( 'DKK' );
		$order->set_total( $total );
		$order->save();

		$this->cart_generator->new_cart( 'woo_sub' );
		$this->assertTrue( wcs_cart_have_subscription() );

		return $order;
	}

	/**
	 * Set the price decimals and tax options back to the test defaults.
	 */
	private function reset_price_decimals() {
		update_option( 'woocommerce_price_num_decimals', 2 );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'no' );
	}
}
