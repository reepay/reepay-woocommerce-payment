<?php
/**
 * Class RealVatRateTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;
use Reepay\Checkout\OrderFlow\OrderCapture;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * BWPM-337: order lines are sent with the VAT rate of the order, not a rate calculated back from rounded amounts.
 *
 * @group orderflow_real_vat_rate
 */
class RealVatRateTest extends Reepay_UnitTestCase {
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
		self::$options->set_option( 'skip_order_lines', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'no' );

		parent::tear_down();
	}

	/**
	 * Order 34314: 35.25 with a 3.52 discount was sent as 25.02% and 25%.
	 */
	public function test_checkout_product_and_discount_have_the_same_vat() {
		$lines = reepay()->gateways()->checkout()->get_order_items( $this->discounted_order() );

		$this->assertSame( array( 0.25, 0.25 ), array_column( $lines, 'vat' ) );
		$this->assertSame( 3173, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Capture All.
	 */
	public function test_full_capture_sends_one_vat_rate_and_the_same_total() {
		$order = $this->discounted_order();
		$this->mock_frisbii( 3173 );

		$this->capture()->multi_settle( $order );

		$lines = $this->settle_requests[0]['order_lines'];
		$this->assertSame( array( 0.25, 0.25 ), array_column( $lines, 'vat' ) );
		$this->assertSame( 3173, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Capture of a single item.
	 */
	public function test_item_capture_sends_one_vat_rate_and_the_same_total() {
		$order = $this->discounted_order();
		$this->mock_frisbii( 3173 );

		$this->capture()->settle_item( current( $order->get_items() ), $order );

		$lines = $this->settle_requests[0]['order_lines'];
		$this->assertSame( array( 0.25, 0.25 ), array_column( $lines, 'vat' ) );
		$this->assertSame( 3173, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Order 34303: a fee of 9.99 was sent as 25.03%.
	 */
	public function test_checkout_fee_has_the_real_rate() {
		$rate = $this->add_rate( 25 );
		$this->add_item( new WC_Order_Item_Fee(), 7.99, array( $rate => 2.00 ) );

		$lines = reepay()->gateways()->checkout()->get_order_items( $this->save_order( 9.99 ) );

		$this->assertSame( 0.25, $lines[0]['vat'] );
		$this->assertSame( 999, rp_get_order_lines_total( $lines ) );
	}

	/**
	 * Shipping goes through the same calculation as products.
	 */
	public function test_shipping_has_the_real_rate() {
		$rate = $this->add_rate( 25 );
		$item = $this->add_item( new WC_Order_Item_Shipping(), 7.99, array( $rate => 2.00 ) );

		$this->assertSame( 25.0, $this->percent( $item, $this->save_order( 9.99 ) ) );
	}

	/**
	 * With a 100% discount the line has no VAT, but it is sent with its price before the discount.
	 */
	public function test_fully_discounted_item_has_the_real_rate() {
		$rate = $this->add_rate( 25 );
		$item = $this->add_product( 7.99, array( $rate => 2.00 ), 0, array( $rate => 0 ) );

		$this->assertSame( 25.0, $this->percent( $item, $this->save_order( 0 ) ) );
	}

	/**
	 * A decimal rate is kept (BWPM-269).
	 */
	public function test_decimal_rate_is_kept() {
		$rate = $this->add_rate( 5.5 );
		$item = $this->add_product( 7.99, array( $rate => 0.44 ) );

		$this->assertSame( 5.5, $this->percent( $item, $this->save_order( 8.43 ) ) );
	}

	/**
	 * Each item has its own rate when the order has several.
	 */
	public function test_items_with_different_rates_have_their_own_rate() {
		$high  = $this->add_rate( 25 );
		$low   = $this->add_rate( 6 );
		$one   = $this->add_product( 25.38, array( $high => 6.35 ) );
		$two   = $this->add_product( 7.99, array( $low => 0.48 ) );
		$order = $this->save_order( 40.20 );

		$this->assertSame( 25.0, $this->percent( $one, $order ) );
		$this->assertSame( 6.0, $this->percent( $two, $order ) );
	}

	/**
	 * An item with several rates uses the previous calculation.
	 */
	public function test_item_with_several_rates_uses_the_amounts() {
		$one  = $this->add_rate( 20 );
		$two  = $this->add_rate( 5 );
		$item = $this->add_product(
			25.38,
			array(
				$one => 5.08,
				$two => 1.27,
			)
		);

		$this->assertSame( 25.02, $this->percent( $item, $this->save_order( 31.73 ) ) );
	}

	/**
	 * Without a tax line on the order the previous calculation is used.
	 */
	public function test_item_without_tax_line_uses_the_amounts() {
		$item = $this->add_product( 25.38, array( 999999 => 6.35 ) );

		$this->assertSame( 25.02, $this->percent( $item, $this->save_order( 31.73 ) ) );
	}

	/**
	 * VAT that was changed by hand does not match the rate any more, so the amounts decide.
	 */
	public function test_item_with_changed_vat_uses_the_amounts() {
		$rate = $this->add_rate( 25 );
		$item = $this->add_product( 100, array( $rate => 10 ) );

		$this->assertSame( 10.0, $this->percent( $item, $this->save_order( 110 ) ) );
	}

	/**
	 * A product that is not taxable is sent without VAT.
	 */
	public function test_product_with_tax_status_none_has_no_vat() {
		$rate = $this->add_rate( 25 );
		$item = $this->add_product( 25.38, array( $rate => 6.35 ) );
		$product = $item->get_product();
		$product->set_tax_status( 'none' );
		$product->save();

		$this->assertEquals( 0, $this->percent( $item, $this->save_order( 31.73 ) ) );
	}

	/**
	 * An item without VAT on a taxed order is sent without VAT.
	 */
	public function test_item_without_vat_has_no_vat() {
		$rate = $this->add_rate( 25 );
		$item = $this->add_product( 25.38, array( $rate => 0 ) );

		$this->assertEquals( 0, $this->percent( $item, $this->save_order( 25.38 ) ) );
	}

	/**
	 * 25.38 net and 6.34 VAT is 31.72, but 25.38 * 1.25 is 31.725: the item must not become 1 øre more expensive.
	 */
	public function test_skip_order_lines_item_capture_settles_the_price_of_the_item() {
		self::$options->set_option( 'skip_order_lines', 'yes' );

		$rate = $this->add_rate( 25 );
		$item = $this->add_product( 25.38, array( $rate => 6.34 ) );
		$this->add_product( 80, array( $rate => 20 ) );
		$order = $this->save_order( 131.72 );
		$this->mock_frisbii( 13172 );

		$this->capture()->settle_item( $item, $order );

		$this->assertEquals( 3172, $this->settle_requests[0]['amount'] );
	}

	/**
	 * Order 34325: the discount of a 25% product and of an untaxed product was sent as one 25% line,
	 * so Frisbii's VAT was 1.00 too low.
	 */
	public function test_checkout_discount_is_split_per_vat_rate() {
		$lines = reepay()->gateways()->checkout()->get_order_items( $this->mixed_vat_order() );

		$this->assertSame( array( -352, -500 ), array_map( 'intval', array_column( $this->discount_lines( $lines ), 'amount' ) ) );
		$this->assertSame( array( 0.25, 0.0 ), array_map( 'floatval', array_column( $this->discount_lines( $lines ), 'vat' ) ) );
		$this->assertSame( 7673, rp_get_order_lines_total( $lines ) );
		$this->assertEqualsWithDelta( 6.35, $this->vat( $lines ), 0.005 );
	}

	/**
	 * Capture All sends the same split.
	 */
	public function test_full_capture_discount_is_split_per_vat_rate() {
		$order = $this->mixed_vat_order();
		$this->mock_frisbii( 7673 );

		$this->capture()->multi_settle( $order );

		$lines = $this->settle_requests[0]['order_lines'];
		$this->assertSame( array( 0.25, 0.0 ), array_map( 'floatval', array_column( $this->discount_lines( $lines ), 'vat' ) ) );
		$this->assertSame( 7673, rp_get_order_lines_total( $lines ) );
		$this->assertEqualsWithDelta( 6.35, $this->vat( $lines ), 0.005 );
	}

	/**
	 * A discount on items with one rate stays one line.
	 */
	public function test_discount_with_one_rate_is_not_split() {
		$lines = reepay()->gateways()->checkout()->get_order_items( $this->discounted_order() );

		$this->assertCount( 1, $this->discount_lines( $lines ) );
		$this->assertSame( 'Discount', $this->discount_lines( $lines )[0]['ordertext'] );
	}

	/**
	 * The split keeps the amount of the line.
	 */
	public function test_split_keeps_the_discount_amount() {
		$order = $this->mixed_vat_order();
		$line  = array(
			'ordertext'       => 'Discount',
			'quantity'        => 1,
			'amount'          => -853,
			'vat'             => 0.25,
			'amount_incl_vat' => true,
		);

		$lines = rp_split_discount_line( $line, array_values( $order->get_items() ), $order );

		$this->assertSame( -853, (int) array_sum( array_column( $lines, 'amount' ) ) );
		$this->assertSame( array( 0.25, 0.0 ), array_map( 'floatval', array_column( $lines, 'vat' ) ) );
	}

	/**
	 * VAT lowered by hand without a net discount: the item has discount tax but no discount, and its rate does not
	 * match its amounts. The fallback rate must not divide by the zero discount.
	 */
	public function test_split_with_discount_tax_but_no_discount_does_not_divide_by_zero() {
		$rate  = $this->add_rate( 25 );
		$order = $this->save_order( 34.55 );
		$item  = $this->add_product( 28.20, array( $rate => 7.05 ), 28.20, array( $rate => 6.35 ) );
		$line  = array(
			'ordertext'       => 'Discount',
			'quantity'        => 1,
			'amount'          => -70,
			'vat'             => 0.25,
			'amount_incl_vat' => true,
		);

		$lines = rp_split_discount_line( $line, array( $item ), $order );

		$this->assertSame( array( $line ), $lines );
	}

	/**
	 * Order 34325: a 25% product and an untaxed product with a 10% discount.
	 *
	 * @return WC_Order
	 */
	private function mixed_vat_order(): WC_Order {
		$rate     = $this->add_rate( 25 );
		$untaxed  = $this->add_product( 50, array(), 45, array() );
		$product  = $untaxed->get_product();
		$product->set_tax_status( 'none' );
		$product->save();
		$this->add_product( 28.20, array( $rate => 7.05 ), 25.38, array( $rate => 6.35 ) );

		$this->order_generator->set_props(
			array(
				'discount_total' => 7.82,
				'discount_tax'   => 0.70,
			)
		);

		return $this->save_order( 76.73 );
	}

	/**
	 * Get the discount lines.
	 *
	 * @param array $lines order lines.
	 *
	 * @return array
	 */
	private function discount_lines( array $lines ): array {
		return array_values(
			array_filter(
				$lines,
				function ( $line ) {
					return 0 === strpos( $line['ordertext'], 'Discount' );
				}
			)
		);
	}

	/**
	 * VAT of VAT-inclusive lines, as Frisbii calculates it.
	 *
	 * @param array $lines order lines.
	 *
	 * @return float
	 */
	private function vat( array $lines ): float {
		$vat = 0;

		foreach ( $lines as $line ) {
			$gross = $line['amount'] * $line['quantity'] / 100;
			$vat  += empty( $line['amount_incl_vat'] ) ? $gross * $line['vat'] : $gross - $gross / ( 1 + $line['vat'] );
		}

		return $vat;
	}

	/**
	 * The order of BWPM-337 as WooCommerce saved it.
	 *
	 * @return WC_Order
	 */
	private function discounted_order(): WC_Order {
		$rate = $this->add_rate( 25 );
		$this->add_product( 28.20, array( $rate => 7.05 ), 25.38, array( $rate => 6.35 ) );

		$this->order_generator->set_props(
			array(
				'discount_total' => 2.82,
				'discount_tax'   => 0.70,
			)
		);

		return $this->save_order( 31.73 );
	}

	/**
	 * Add a tax line to the order.
	 *
	 * @param float $percent rate.
	 *
	 * @return int rate id.
	 */
	private function add_rate( float $percent ): int {
		$id = $this->order_generator->add_tax_rate_only( $percent, 'VAT ' . $percent );

		return $this->order_generator->order()->get_item( $id, false )->get_rate_id();
	}

	/**
	 * Add a product with saved amounts.
	 *
	 * @param float      $subtotal       net price before the discount.
	 * @param array      $subtotal_taxes VAT per rate id before the discount.
	 * @param float|null $total          net price after the discount.
	 * @param array|null $total_taxes    VAT per rate id after the discount.
	 *
	 * @return WC_Order_Item_Product
	 */
	private function add_product( float $subtotal, array $subtotal_taxes, ?float $total = null, ?array $total_taxes = null ): WC_Order_Item_Product {
		$id = $this->order_generator->add_product(
			'simple',
			array( 'regular_price' => $subtotal ),
			array(
				'subtotal' => $subtotal,
				'total'    => $total ?? $subtotal,
				'taxes'    => array(
					'subtotal' => $subtotal_taxes,
					'total'    => $total_taxes ?? $subtotal_taxes,
				),
			)
		);

		return $this->order_generator->order()->get_item( $id, false );
	}

	/**
	 * Add a fee or shipping with saved amounts.
	 *
	 * @param WC_Order_Item_Fee|WC_Order_Item_Shipping $item  item.
	 * @param float                                    $total net price.
	 * @param array                                    $taxes VAT per rate id.
	 *
	 * @return WC_Order_Item
	 */
	private function add_item( WC_Order_Item $item, float $total, array $taxes ): WC_Order_Item {
		$item->set_name( 'Test' );
		$item->set_total( $total );
		$item->set_taxes( array( 'total' => $taxes ) );
		$this->order_generator->order()->add_item( $item );

		return $item;
	}

	/**
	 * Save the order.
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
	 * Get the VAT percent of an item.
	 *
	 * @param WC_Order_Item $item  item.
	 * @param WC_Order      $order order.
	 *
	 * @return float|int
	 */
	private function percent( WC_Order_Item $item, WC_Order $order ) {
		return OrderCapture::get_item_price( $item, $order )['tax_percent'];
	}

	/**
	 * Get the capture class without its hooks.
	 *
	 * @return OrderCapture
	 */
	private function capture(): OrderCapture {
		return ( new ReflectionClass( OrderCapture::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Answer invoice and settle requests.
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
