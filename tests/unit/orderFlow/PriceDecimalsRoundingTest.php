<?php
/**
 * Class PriceDecimalsRoundingTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;
use Reepay\Checkout\OrderFlow\OrderCapture;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * BWPM-357: in a shop with fewer price decimals than the currency (e.g. DKK shown with 0 decimals), WooCommerce
 * rounds the taxes and the order total to whole kroner, while the order lines are sent with øre. The lines must
 * still add up to the order total, or the payment is refused because the invoice does not match the order.
 *
 * @group orderflow_price_decimals_rounding
 */
class PriceDecimalsRoundingTest extends Reepay_UnitTestCase {
	/**
	 * Bodies of the settle requests.
	 *
	 * @var array[]
	 */
	private array $settle_requests = array();

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		$api = new Api();
		$api->set_logging_source( 'reepay_checkout' );
		reepay()->di()->set( Api::class, $api );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_price_num_decimals', 0 );

		self::$options->set_options(
			array(
				'test_mode'        => 'no',
				'debug'            => 'no',
				'private_key'      => 'priv_test_key_for_unit_tests',
				'skip_order_lines' => 'no',
			)
		);

		$this->order_generator->set_props(
			array(
				'status'         => 'pending',
				'currency'       => 'DKK',
				'payment_method' => reepay()->gateways()->checkout()->id,
			)
		);
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		update_option( 'woocommerce_price_num_decimals', 2 );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'no' );

		parent::tear_down();
	}

	/**
	 * Test server order 34675: 29.20 incl. 25% VAT is 23.36 + 5.84. With 0 decimals WooCommerce rounds the tax to 6
	 * and the order total to 29, and the line was sent as 29.36.
	 */
	public function test_checkout_lines_add_up_to_order_total_when_tax_is_rounded_to_whole_kroner() {
		$lines = reepay()->gateways()->checkout()->get_order_items( $this->order_29_20( 6.00 ) );

		$this->assertSame( 2900, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Client order 79095 (SG08796): 148 + 148 without VAT and 23.36 + 5.84 VAT. WooCommerce shows the total 325,
	 * and the invoice was 325.20. The line tax is kept with øre, as with "Round tax at subtotal level".
	 */
	public function test_checkout_lines_add_up_to_order_total_when_only_the_total_is_rounded() {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$rate = $this->add_rate( 25 );
		$this->add_product( 148, array() );
		$this->add_product( 148, array() );
		$this->add_product( 23.36, array( $rate => 5.84 ) );

		$lines = reepay()->gateways()->checkout()->get_order_items( $this->save_order( 325 ) );

		$this->assertSame( 32500, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * The rounding line has zero VAT, so the VAT of the product line is kept as it is.
	 */
	public function test_checkout_product_line_keeps_its_vat() {
		$lines = reepay()->gateways()->checkout()->get_order_items( $this->order_29_20( 6.00 ) );

		$this->assertSame( 0.25, $lines[0]['vat'] );
		$this->assertSame( 0, end( $lines )['vat'] );
	}

	/**
	 * In a shop with 2 decimals the same 36 øre is not rounding, so it is not hidden by a rounding line (BWPM-343).
	 */
	public function test_shop_with_two_decimals_does_not_adjust_a_larger_difference() {
		update_option( 'woocommerce_price_num_decimals', 2 );

		$lines = reepay()->gateways()->checkout()->get_order_items( $this->order_29_20( 6.00 ) );

		$this->assertSame( 2936, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Each rounded line and the rounded total can each be off by half a krone.
	 */
	public function test_difference_within_half_a_krone_per_line_is_rounding_without_decimals() {
		$lines = array( $this->line( 2936 ) );

		$this->assertTrue( rp_is_rounding_difference( -36, $lines, 'DKK' ) );
	}

	/**
	 * The same difference is not rounding in a shop that shows øre.
	 */
	public function test_difference_of_36_ore_is_not_rounding_with_two_decimals() {
		update_option( 'woocommerce_price_num_decimals', 2 );

		$this->assertFalse( rp_is_rounding_difference( -36, array( $this->line( 2936 ) ), 'DKK' ) );
	}

	/**
	 * A difference that rounding to whole kroner cannot explain is still refused.
	 */
	public function test_difference_larger_than_rounding_is_not_rounding_without_decimals() {
		$this->assertFalse( rp_is_rounding_difference( -500, array( $this->line( 3400 ) ), 'DKK' ) );
	}

	/**
	 * Without a currency the limit is the one for a shop that shows all minor units, as before.
	 */
	public function test_difference_without_currency_uses_the_minor_unit_limit() {
		$this->assertFalse( rp_is_rounding_difference( -36, array( $this->line( 2936 ) ) ) );
	}

	/**
	 * ISK has no minor units, so 0 decimals is the full precision and nothing more is allowed.
	 */
	public function test_currency_without_minor_units_is_not_widened() {
		$this->assertFalse( rp_is_rounding_difference( -5, array( $this->line( 2936 ) ), 'ISK' ) );
	}

	/**
	 * Capture All settles the order total that was authorized, not the lines with øre.
	 */
	public function test_full_capture_settles_the_authorized_order_total() {
		$order = $this->order_29_20( 6.00 );
		$this->mock_frisbii( 2900 );

		$this->capture()->multi_settle( $order );

		$this->assertNotEmpty( $this->settle_requests );
		$this->assertSame( 2900, rp_get_order_lines_total( $this->settle_requests[0]['order_lines'] ) );
	}

	/**
	 * Order with one product of 29.20 incl. 25% VAT and the total rounded to whole kroner.
	 *
	 * @param float $tax tax of the line as WooCommerce stored it.
	 *
	 * @return WC_Order
	 */
	private function order_29_20( float $tax ): WC_Order {
		$rate = $this->add_rate( 25 );
		$this->add_product( 23.36, array( $rate => $tax ) );

		return $this->save_order( 29 );
	}

	/**
	 * Order line with one unit and no VAT.
	 *
	 * @param int $amount amount in minor units.
	 *
	 * @return array
	 */
	private function line( int $amount ): array {
		return array(
			'ordertext'       => 'Test',
			'quantity'        => 1,
			'amount'          => $amount,
			'vat'             => 0,
			'amount_incl_vat' => true,
		);
	}

	/**
	 * Add a tax rate to the order.
	 *
	 * @param float $percent tax rate.
	 *
	 * @return int tax rate id.
	 */
	private function add_rate( float $percent ): int {
		$id = $this->order_generator->add_tax_rate_only( $percent, 'VAT ' . $percent );

		return $this->order_generator->order()->get_item( $id, false )->get_rate_id();
	}

	/**
	 * Add a product line to the order.
	 *
	 * @param float $total total excl. tax.
	 * @param array $taxes taxes by rate id.
	 *
	 * @return WC_Order_Item_Product
	 */
	private function add_product( float $total, array $taxes ): WC_Order_Item_Product {
		$id = $this->order_generator->add_product(
			'simple',
			array( 'regular_price' => $total ),
			array(
				'subtotal' => $total,
				'total'    => $total,
				'taxes'    => array(
					'subtotal' => $taxes,
					'total'    => $taxes,
				),
			)
		);

		return $this->order_generator->order()->get_item( $id, false );
	}

	/**
	 * Save the order with a total.
	 *
	 * @param float $total order total.
	 *
	 * @return WC_Order
	 */
	private function save_order( float $total ): WC_Order {
		$order = $this->order_generator->order();
		$order->set_total( $total );
		$order->save();

		return $order;
	}

	/**
	 * Order capture without its hooks.
	 *
	 * @return OrderCapture
	 */
	private function capture(): OrderCapture {
		return ( new ReflectionClass( OrderCapture::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Answer the API with an authorized invoice and record the settle requests.
	 *
	 * @param int $authorized authorized amount in minor units.
	 */
	private function mock_frisbii( int $authorized ) {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $authorized ) {
				if ( false !== strpos( $url, '/settle' ) ) {
					$this->settle_requests[] = json_decode( $args['body'], true );

					$body = array(
						'state'       => 'settled',
						'transaction' => 'transaction_1',
					);
				} else {
					$body = array(
						'handle'            => 'order-1',
						'state'             => 'authorized',
						'currency'          => 'DKK',
						'amount'            => $authorized,
						'authorized_amount' => $authorized,
						'settled_amount'    => 0,
						'refunded_amount'   => 0,
						'order_lines'       => array(),
					);
				}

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
			},
			10,
			3
		);
	}
}
