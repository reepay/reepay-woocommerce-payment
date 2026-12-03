<?php
/**
 * Class AmountInvariantTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;
use Reepay\Checkout\OrderFlow\OrderCapture;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * BWPM-343: WooCommerce total = order lines sent = amount settled, for every tax setting and capture path.
 *
 * How Frisbii rounds VAT-exclusive lines is not known for all cases, so the total has to be the same
 * whether fractions are rounded or dropped, per line or on the sum.
 *
 * @group orderflow_amount_invariant
 */
class AmountInvariantTest extends Reepay_UnitTestCase {
	/**
	 * Real Api instance.
	 *
	 * @var Api
	 */
	private Api $api;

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

		$this->api = new Api();
		$this->api->set_logging_source( 'reepay_checkout' );
		reepay()->di()->set( Api::class, $this->api );

		self::$options->set_options(
			array(
				'test_mode'        => 'no',
				'debug'            => 'no',
				'private_key'      => 'priv_test_key_for_unit_tests',
				'skip_order_lines' => 'no',
			)
		);
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		self::$options->set_option( 'skip_order_lines', 'no' );
		delete_option( 'woocommerce_tax_round_at_subtotal' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'no' );

		parent::tear_down();
	}

	/**
	 * All combinations.
	 *
	 * @return array
	 */
	public function data_orders(): array {
		$baskets = array(
			'244.965 x2'        => array( array( 244.965, 2 ) ),
			'244.965 x1 twice'  => array( array( 244.965, 1 ), array( 244.965, 1 ) ),
			'194.95 x1 3 lines' => array( array( 194.95, 1 ), array( 194.95, 1 ), array( 194.95, 1 ) ),
			'33.3333 x3 mixed'  => array( array( 33.3333, 3 ), array( 194.95, 1 ) ),
			'10.0149 x100'      => array( array( 10.0149, 100 ) ),
			'10.0151 x99'       => array( array( 10.0151, 99 ) ),
		);
		$data    = array();

		foreach ( $baskets as $name => $basket ) {
			foreach ( array( 'yes', 'no' ) as $incl ) {
				foreach ( array( 'yes', 'no' ) as $subtotal ) {
					foreach ( array( false, true ) as $discount ) {
						foreach ( array( false, true ) as $extras ) {
							$key = sprintf( '%s, incl. %s, round at subtotal %s, %s, %s', $name, $incl, $subtotal, $discount ? 'coupon' : 'no coupon', $extras ? 'shipping and fee' : 'items only' );

							$data[ $key ] = array( $basket, $incl, $subtotal, $discount, $extras );
						}
					}
				}
			}
		}

		return $data;
	}

	/**
	 * The order lines sent at checkout add up to the order total.
	 *
	 * @param array  $basket   price and quantity of each line.
	 * @param string $incl     prices include tax.
	 * @param string $subtotal round tax at subtotal.
	 * @param bool   $discount 10% discount as a coupon applies it.
	 * @param bool   $extras   add shipping and a fee.
	 *
	 * @dataProvider data_orders
	 */
	public function test_checkout_lines_equal_order_total( array $basket, string $incl, string $subtotal, bool $discount, bool $extras ) {
		$order = $this->order( $basket, $incl, $subtotal, $discount, $extras );

		$this->assert_total( $this->total( $order ), reepay()->gateways()->checkout()->get_order_items( $order ) );
	}

	/**
	 * Each full capture path makes one settle request for exactly the authorized amount.
	 *
	 * @param array  $basket   price and quantity of each line.
	 * @param string $incl     prices include tax.
	 * @param string $subtotal round tax at subtotal.
	 * @param bool   $discount 10% discount as a coupon applies it.
	 * @param bool   $extras   add shipping and a fee.
	 *
	 * @dataProvider data_orders
	 */
	public function test_full_capture_settles_authorized_amount( array $basket, string $incl, string $subtotal, bool $discount, bool $extras ) {
		$order = $this->order( $basket, $incl, $subtotal, $discount, $extras );
		$total = $this->total( $order );
		$this->mock_frisbii( $total );

		foreach ( array( 'yes', 'no' ) as $skip ) {
			self::$options->set_option( 'skip_order_lines', $skip );

			foreach ( array( 'capture_payment', 'multi_settle' ) as $path ) {
				$this->settle_requests = array();

				if ( 'capture_payment' === $path ) {
					$this->api->capture_payment( $order, $total );
				} else {
					$capture = ( new ReflectionClass( OrderCapture::class ) )->newInstanceWithoutConstructor();
					$capture->multi_settle( $order );
				}

				$message = "$path, skip order lines $skip";
				$this->assertCount( 1, $this->settle_requests, $message );

				$request = $this->settle_requests[0];

				if ( isset( $request['amount'] ) ) {
					$this->assertEquals( $total, $request['amount'], $message );
				} else {
					$this->assert_total( $total, $request['order_lines'], $message );
				}

				foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
					$item->delete_meta_data( 'settled' );
					$item->save();
				}
			}
		}
	}

	/**
	 * Create an order with totals calculated by WooCommerce.
	 *
	 * @param array  $basket   price and quantity of each line.
	 * @param string $incl     prices include tax.
	 * @param string $subtotal round tax at subtotal.
	 * @param bool   $discount 10% discount as a coupon applies it.
	 * @param bool   $extras   add shipping and a fee.
	 *
	 * @return WC_Order
	 */
	private function order( array $basket, string $incl, string $subtotal, bool $discount, bool $extras ): WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $incl );
		update_option( 'woocommerce_tax_round_at_subtotal', $subtotal );

		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'          => 25,
				'tax_rate_name'     => 'VAT',
				'tax_rate_shipping' => 1,
			)
		);

		$this->order_generator->set_props(
			array(
				'status'         => 'pending',
				'currency'       => 'DKK',
				'payment_method' => reepay()->gateways()->checkout()->id,
			)
		);

		foreach ( $basket as list( $price, $quantity ) ) {
			$net = ( 'yes' === $incl ? $price / 1.25 : $price ) * $quantity;

			$this->order_generator->add_product(
				'simple',
				array( 'regular_price' => $price ),
				array(
					'quantity' => $quantity,
					'subtotal' => $net,
					'total'    => $discount ? $net * 0.9 : $net,
				)
			);
		}

		$order = $this->order_generator->order();

		if ( $extras ) {
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_title( 'Shipping' );
			$shipping->set_total( 'yes' === $incl ? 48.75 / 1.25 : 48.77 );
			$order->add_item( $shipping );

			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Fee' );
			$fee->set_tax_status( 'taxable' );
			$fee->set_total( 'yes' === $incl ? 9.99 / 1.25 : 9.99 );
			$order->add_item( $fee );
		}

		$order->calculate_totals( true );
		$order->save();

		$this->assertGreaterThan( 0, (float) $order->get_total_tax(), 'VAT must be part of the test order.' );
		$this->assertNotEmpty( $rate_id );

		return $order;
	}

	/**
	 * Order total in minor units.
	 *
	 * @param WC_Order $order order.
	 *
	 * @return int
	 */
	private function total( WC_Order $order ): int {
		return (int) round( (float) $order->get_total() * 100 );
	}

	/**
	 * Check the total of the lines, however fractions are rounded.
	 *
	 * @param int    $expected expected total in minor units.
	 * @param array  $lines    order lines.
	 * @param string $message  message.
	 */
	private function assert_total( int $expected, array $lines, string $message = '' ) {
		$sum     = 0;
		$rounded = 0;
		$floored = 0;

		foreach ( $lines as $line ) {
			$amount = $line['amount'] * $line['quantity'];

			if ( empty( $line['amount_incl_vat'] ) ) {
				$amount *= 1 + $line['vat'];
			}

			$amount   = round( $amount, 6 );
			$sum     += $amount;
			$rounded += round( $amount );
			$floored += floor( $amount );
		}

		$this->assertEquals( $expected, $rounded, $message . ' (rounded per line)' );
		$this->assertEquals( $expected, $floored, $message . ' (dropped per line)' );
		$this->assertEquals( $expected, round( $sum ), $message . ' (rounded sum)' );
		$this->assertEquals( $expected, floor( round( $sum, 6 ) ), $message . ' (dropped on sum)' );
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
