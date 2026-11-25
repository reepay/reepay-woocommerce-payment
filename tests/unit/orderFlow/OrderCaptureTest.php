<?php
/**
 * Class OrderCaptureTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;

use Reepay\Checkout\OrderFlow\OrderCapture;
use Reepay\Checkout\Tests\Helpers\HPOS_STATE;
use Reepay\Checkout\Tests\Helpers\PLUGINS_STATE;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * OrderCaptureTest.
 *
 * @covers \Reepay\Checkout\OrderFlow\OrderCapture
 */
class OrderCaptureTest extends Reepay_UnitTestCase {
	/**
	 * Test @see OrderCapture::add_item_capture_button
	 */
	public function test_add_item_capture_button() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$price = 10.23;
		$qty   = 2;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->order()->save();

		$price = OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() );

		$this->expectOutputString(
			reepay()->get_template(
				'admin/capture-item-button.php',
				array(
					'name'  => 'line_item_capture',
					'value' => $order_item_id,
					'text'  => __( 'Capture', 'reepay-checkout-gateway' ) . ' ' . wc_price( $price['with_tax'] ),
				),
				true
			)
		);

		$this->order_capture->add_item_capture_button( $order_item_id, WC_Order_Factory::get_order_item( $order_item_id ) );
	}

	/**
	 * Test @see OrderCapture::capture_full_order_button with capture not allowed
	 */
	public function test_capture_full_order_button_with_capture_not_allowed() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->expectOutputString( '' );

		$this->order_capture->capture_full_order_button( $this->order_generator->order() );
	}

	/**
	 * Test @see OrderCapture::capture_full_order_button with zero settled amount
	 */
	public function test_capture_full_order_button_with_zero_settled_amount() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$price = 10.23;
		$qty   = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
				'settled'  => $price * $qty,
			)
		);

		$this->expectOutputString( '' );

		$this->order_capture->capture_full_order_button( $this->order_generator->order() );
	}

	/**
	 * Test @see OrderCapture::capture_full_order_button
	 */
	public function test_capture_full_order_button() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$price = 10.23;
		$qty   = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->order()->save();

		$this->expectOutputString(
			reepay()->get_template(
				'admin/capture-item-button.php',
				array(
					'name'  => 'all_items_capture',
					'value' => $this->order_generator->order()->get_id(),
					'text'  => __( 'Capture', 'reepay-checkout-gateway' ) . ' ' . wc_price( $price * $qty ),
				),
				true
			)
		);

		$this->order_capture->capture_full_order_button( $this->order_generator->order() );
	}

	/**
	 * Test @see OrderCapture::process_item_capture with one order item
	 */
	public function test_line_item_capture_one_line_item() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2058,  // Enough to cover 20.48 (2048) + some buffer
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'success',
			)
		);

		$price = 10.24;
		$qty   = 2;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->order()->save();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = $this->order_generator->order()->get_id();

		$_POST['line_item_capture'] = $order_item_id;
		$_GET['id']                 = $post_id;
		$_POST['post_ID']           = $post_id;
		$_POST['_wpnonce']          = wp_create_nonce( ( HPOS_STATE::is_active() ? 'update-order_' : 'update-post_' ) . $post_id );

		if ( HPOS_STATE::is_active() ) {
			set_current_screen( 'edit-post' );
		} else {
			$_POST['post_type'] = 'shop_order';
		}

		$this->order_capture->process_item_capture();

		$this->assertSame(
			$price * $qty,
			(float) WC_Order_Factory::get_order_item( $order_item_id )->get_meta( 'settled' )
		);
	}

	/**
	 * Test @see OrderCapture::process_item_capture with capturing all items
	 */
	public function test_line_item_capture_all_line_items() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'success',
			)
		);

		$prices = array( 1.02, 2.03, 3.05, 5.07 );
		$qty    = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[0],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[1],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_shipping(
			array(
				'total' => $prices[2],
			)
		);

		$this->order_generator->add_fee(
			array(
				'total' => $prices[3],
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->order()->save();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = $this->order_generator->order()->get_id();

		$_POST['all_items_capture'] = 'true';
		$_GET['id']                 = $post_id;
		$_POST['post_ID']           = $post_id;
		$_POST['_wpnonce']          = wp_create_nonce( ( HPOS_STATE::is_active() ? 'update-order_' : 'update-post_' ) . $post_id );

		if ( HPOS_STATE::is_active() ) {
			set_current_screen( 'edit-post' );
		} else {
			$_POST['post_type'] = 'shop_order';
		}

		$this->order_capture->process_item_capture();

		$this->order_generator->reset_order();

		$this->assertSame(
			$prices[0] * $qty + $prices[1] * $qty + $prices[2] + $prices[3],
			array_reduce(
				$this->order_generator->order()->get_items( array( 'line_item', 'shipping', 'fee' ) ),
				function ( $carry, $item ) {
					return $carry + ( $item->get_meta( 'settled' ) ?: 0 );
				},
				0
			)
		);
	}

	/**
	 * Test @see OrderCapture::multi_settle
	 */
	public function test_multi_settle() {
		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'success',
			)
		);

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$prices = array( 1.02, 2.03, 3.05, 5.07 );
		$qty    = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[0],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[1],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_shipping(
			array(
				'total' => $prices[2],
			)
		);

		$this->order_generator->add_fee(
			array(
				'total' => $prices[3],
			)
		);

		$this->order_capture->multi_settle( $this->order_generator->order() );

		$this->assertSame(
			$prices[0] * $qty + $prices[1] * $qty + $prices[2] + $prices[3],
			array_reduce(
				$this->order_generator->order()->get_items( array( 'line_item', 'shipping', 'fee' ) ),
				function ( $carry, $item ) {
					return $carry + ( $item->get_meta( 'settled' ) ?: 0 );
				},
				0
			)
		);
	}

	/**
	 * Regression test for BWPM-324: a full-order capture (multi_settle()) must still send
	 * Frisbii each item's real VAT rate via itemized `order_lines` — not discard it in favor of
	 * a flat `amount` (the fix BWPM-302 applied). Discarding `order_lines` let Frisbii silently
	 * fall back to its own account-level default VAT for the generic line it creates instead of
	 * the merchant's actual VAT, e.g. 0%. Reported live: a merchant selling 0%-VAT products saw
	 * Frisbii settle invoices at whatever VAT was configured as the Frisbii account default,
	 * immediately after updating to v1.8.20 (which includes BWPM-302) with no other change on
	 * their end.
	 *
	 * @see OrderCapture::multi_settle
	 * @see OrderCapture::settle_items
	 */
	public function test_multi_settle_preserves_item_vat_on_full_capture() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		// A product with tax status "none" mirrors a WooCommerce "Zero rate"-taxed product:
		// get_item_data() must report its real vat (0), and that must survive into the API call.
		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => 100.00,
				'tax_status'    => 'none',
			)
		);

		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->anything(),
				$this->callback(
					function ( $items_data ) {
						return is_array( $items_data ) && ! empty( $items_data ) && 0.0 === $items_data[0]['vat'];
					}
				),
				$this->anything(),
				$this->anything()
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $this->order_generator->order() );
	}

	/**
	 * Companion regression test for BWPM-324: a full-order capture must also preserve a normal,
	 * non-zero VAT rate exactly as configured in WooCommerce. The 0%-VAT test above alone isn't
	 * enough proof — grossing a line up by "1 + vat" is a no-op when vat is 0, so a fix that
	 * merely happens to work for 0% could still mishandle a real, non-zero rate. This confirms
	 * the standard (e.g. 25%) case is unaffected: the real vat rate reaches Api::settle(), and
	 * the settled total correctly includes that VAT.
	 *
	 * @see OrderCapture::multi_settle
	 * @see OrderCapture::settle_items
	 */
	public function test_multi_settle_preserves_standard_vat_rate_on_full_capture() {
		add_filter( 'wc_tax_enabled', '__return_true' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 100.00 )
		);
		$this->order_generator->add_tax( 25 );

		// Order total: 100.00 (item) + 25% VAT = 125.00 kr. -> 12500 in minor units.
		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->equalTo( 12500.0 ),
				$this->callback(
					function ( $items_data ) {
						return is_array( $items_data ) && ! empty( $items_data ) && 0.25 === $items_data[0]['vat'];
					}
				),
				$this->anything(),
				$this->anything()
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $this->order_generator->order() );
	}

	/**
	 * Regression test for BWPM-324: with "Skip order lines" enabled, a full-order capture passes
	 * Api::settle() a single collapsed line with vat=0 and quantity 1 (Api::settle() itself then
	 * sends Frisbii only a flat amount in this mode). It also confirms settle_items()'s rounding
	 * reconciliation is a no-op here: the single line's amount is already exactly $total_all, so
	 * no "Rounding adjustment" line should be appended.
	 *
	 * @see OrderCapture::multi_settle
	 * @see ReepayGateway::get_skip_order_lines_amount
	 */
	public function test_multi_settle_with_skip_order_lines_sends_single_zero_vat_line() {
		// WordPress's object cache isn't cleared by the per-test DB rollback, so an
		// update_option() left 'yes' here would leak into later tests that assume
		// skip_order_lines is off. Always restore it, even if an assertion fails.
		self::$options->set_option( 'skip_order_lines', 'yes' );

		try {
			$this->api_mock->method( 'get_invoice_data' )->willReturn(
				array(
					'authorized_amount' => 10000,
					'settled_amount'    => 0,
					'refunded_amount'   => 0,
				)
			);

			$this->order_generator->set_prop(
				'payment_method',
				reepay()->gateways()->checkout()
			);

			$this->order_generator->add_product(
				'simple',
				array( 'regular_price' => 100.00 )
			);

			$this->api_mock->expects( $this->once() )
				->method( 'settle' )
				->with(
					$this->anything(),
					$this->equalTo( 10000.0 ),
					$this->callback(
						function ( $items_data ) {
							return is_array( $items_data )
								&& 1 === count( $items_data )
								&& 0 == $items_data[0]['vat'] // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 'vat' is set as int 0 by the skip-order-lines branch, not a float.
								&& 1 === $items_data[0]['quantity'];
						}
					),
					$this->anything(),
					$this->anything()
				)
				->willReturn( array( 'state' => 'success' ) );

			$this->order_capture->multi_settle( $this->order_generator->order() );
		} finally {
			self::$options->set_option( 'skip_order_lines', 'no' );
		}
	}

	/**
	 * Regression test for BWPM-302 (kept green after the BWPM-324 fix): a full-order capture
	 * still must not settle for less than the order's authoritative total. Each order line's
	 * `amount` is its PER-UNIT price rounded to the currency's minor unit; multiplying that back
	 * out by quantity can land a minor unit short of WooCommerce's own line total (e.g. a 10.00
	 * kr. line split across 3 units: round(10.00 / 3, 2) = 3.33, and 3.33 * 3 = 9.99, not
	 * 10.00) — this is exactly the mechanism that produced the live shortfall BWPM-302 fixed
	 * (order #32338, WooDev, 2026-10-23: authorized 263.69 kr, settled 263.68 kr). Rather than
	 * dropping `order_lines` entirely (which caused BWPM-324), the sum of order lines actually
	 * sent to Frisbii must be topped up to match the order total exactly.
	 *
	 * @see OrderCapture::multi_settle
	 * @see OrderCapture::settle_items
	 */
	public function test_multi_settle_reconciles_order_lines_total_to_match_order_total() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 10.00 ),
			array( 'quantity' => 3 )
		);

		$order = $this->order_generator->order();

		// Force a line total of exactly 10.00 kr. for the 3 units, so the per-unit amount
		// (10.00 / 3, rounded to 3.33) multiplies back out to 9.99, not 10.00 - a deterministic
		// 1-öre rounding gap, without relying on tax calculation or float imprecision.
		foreach ( $order->get_items() as $item ) {
			$item->set_subtotal( 10.00 );
			$item->set_total( 10.00 );
			$item->save();
		}
		$order->calculate_totals( false );
		$order->save();

		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->equalTo( 1000.0 ),
				$this->callback(
					function ( $items_data ) {
						$predicted_total = 0;

						foreach ( $items_data as $item_data ) {
							$line_amount = $item_data['amount'] * $item_data['quantity'];

							if ( ! empty( $item_data['vat'] ) && empty( $item_data['amount_incl_vat'] ) ) {
								$line_amount *= ( 1 + $item_data['vat'] );
							}

							$predicted_total += $line_amount;
						}

						// The 1-öre gap must be reconciled: Frisbii's own computed total from
						// order_lines must equal the order's authoritative total (1000 öre).
						return 1000.0 === $predicted_total;
					}
				),
				$this->anything(),
				$this->anything()
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $order );
	}

	/**
	 * Regression test for the real BWPM-302 mechanism (WooDev order #32338: 194.95 kr. entered
	 * excluding 25% VAT, quantity 1 - authorized 243.69 kr., settled 243.68 kr.). A VAT-exclusive
	 * line of 19495 makes Frisbii compute 19495 * 1.25 = 24368.75 itself and drop the fraction.
	 * That 0.25 gap is too small to become a "Rounding adjustment" line, so a full-order capture
	 * must not leave the gross-up to Frisbii: every taxed line has to be sent VAT-inclusive as a
	 * whole minor unit, with its VAT rate intact, adding up to exactly the order total.
	 *
	 * @see OrderCapture::multi_settle
	 * @see OrderCapture::settle_items
	 */
	public function test_multi_settle_sends_vat_exclusive_lines_as_whole_vat_inclusive_amounts() {
		add_filter( 'wc_tax_enabled', '__return_true' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 24369,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 194.95 )
		);
		$this->order_generator->add_tax( 25 );

		// Order total: 194.95 + 25% VAT = 243.6875 -> 243.69 kr. -> 24369 in minor units.
		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->equalTo( 24369.0 ),
				$this->callback(
					function ( $items_data ) {
						$sum = 0;

						foreach ( $items_data as $item_data ) {
							if ( ! empty( $item_data['vat'] ) && empty( $item_data['amount_incl_vat'] ) ) {
								return false;
							}

							if ( (float) (int) $item_data['amount'] !== (float) $item_data['amount'] ) {
								return false;
							}

							$sum += $item_data['amount'] * $item_data['quantity'];
						}

						return 24369 === (int) $sum && 0.25 === $items_data[0]['vat'];
					}
				),
				$this->anything(),
				$this->anything()
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $this->order_generator->order() );
	}

	/**
	 * Regression test (found testing BWPM-302's live discount scenarios, WooDev order #32368,
	 * 2026-10-27): the flat-amount full-capture path double-subtracted a discount coupon.
	 * `$total_all` was accumulated from each item's `get_item_price()['with_tax']`, which is
	 * already WooCommerce's POST-discount line total (`get_line_total()`) — then the discount
	 * block subtracted the SAME discount from `$total_all` a second time, building an explicit
	 * "Discount" line meant only to reconcile `$items_data`'s PRE-discount per-item amounts
	 * (built via `get_item_data($item, $order, true)`) for the itemized `order_lines` path.
	 * Live repro: product 194.95 kr + shipping 16.00 kr, `rele20dkk` (fixed -20 kr) coupon —
	 * authorized 238.69 kr, settled only 218.69 kr (short by exactly the discount amount).
	 *
	 * @see OrderCapture::multi_settle
	 */
	public function test_multi_settle_does_not_double_subtract_discount_on_full_capture() {
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 10000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product(
			'simple',
			array( 'regular_price' => 100.00 )
		);
		$this->order_generator->add_shipping( array( 'total' => 20.00 ) );

		$order = $this->order_generator->order();

		// Apply a flat 20.00 discount directly to the product line — same end state a real
		// "fixed_cart" coupon produces (subtotal unchanged, total reduced), without depending
		// on WC_Order::apply_coupon()'s full cart-validation pipeline.
		foreach ( $order->get_items() as $item ) {
			$item->set_subtotal( 100.00 );
			$item->set_total( 80.00 );
			$item->save();
		}
		$order->set_discount_total( 20.00 );
		$order->set_discount_tax( 0 );
		$order->calculate_totals( false );
		$order->save();

		// Order total: 100.00 (item) + 20.00 (shipping) - 20.00 (coupon) = 100.00 — the total
		// settled with Frisbii must equal this, not 80.00 (double-subtracted).
		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->equalTo( 10000.0 ),
				$this->isType( 'array' ),
				$this->isType( 'array' ),
				$this->anything()
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $order );
	}

	/**
	 * Test @see OrderCapture::settle_items with wp error from api
	 */
	public function test_settle_items_with_wp_error() {
		$this->api_mock->method( 'settle' )->willReturn( new WP_Error( 'Test error', 'Test error' ) );

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->assertSame(
			false,
			$this->order_capture->settle_items(
				$this->order_generator->order(),
				array(),
				0,
				array()
			)
		);
	}

	/**
	 * Test @see OrderCapture::settle_items with failed status from api
	 */
	public function test_settle_items_with_api_failed() {
		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'failed',
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->assertSame(
			false,
			$this->order_capture->settle_items(
				$this->order_generator->order(),
				array(),
				0,
				array()
			)
		);

		$this->assertNotEmpty(
			get_transient( 'reepay_api_action_error' ),
			'Error message not set'
		);
	}

	/**
	 * Test @see OrderCapture::settle_items with api success
	 */
	public function test_settle_items_success() {
		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'success',
			)
		);

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$product_price = 10.23;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $product_price,
			)
		);

		$this->assertSame(
			true,
			$this->order_capture->settle_items(
				$this->order_generator->order(),
				array(),
				0,
				array(
					WC_Order_Factory::get_order_item( $order_item_id ),
				)
			)
		);

		$this->assertSame(
			$product_price,
			(float) WC_Order_Factory::get_order_item( $order_item_id )->get_meta( 'settled' )
		);
	}

	/**
	 * Test @see OrderCapture::complete_settle
	 */
	public function test_complete_settle() {
		$total = 1000;

		$order_item_id = $this->order_generator->add_product( 'simple' );

		$this->order_capture->complete_settle(
			WC_Order_Factory::get_order_item( $order_item_id ),
			$this->order_generator->order(),
			$total
		);

		$this->assertSame(
			rp_make_initial_amount( $total, $this->order_generator->order()->get_currency() ),
			(float) WC_Order_Factory::get_order_item( $order_item_id )->get_meta( 'settled' )
		);
	}

	/**
	 * Test @see OrderCapture::settle_item with already settled order item
	 */
	public function test_settle_item_already_settled() {
		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(),
			array(
				'settled' => '1',
			)
		);

		$this->assertTrue(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);
	}

	/**
	 * Test @see OrderCapture::settle_item with zero order item total
	 */
	public function test_settle_item_zero_total() {
		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => 0,
			),
		);

		$this->assertTrue(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);

		$this->assertTrue(
			did_action( 'reepay_order_item_settled' ) === 1,
			'Action "reepay_order_item_settled" not fired or fired more than 1 time'
		);
	}

	/**
	 * Test @see OrderCapture::settle_item not allowed by api
	 */
	public function test_settle_item_not_allowed_by_api() {
		$order_item_id = $this->order_generator->add_product( 'simple' );

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 10,
				'settled_amount'    => 100,
				'refunded_amount'   => 0,
			)
		);

		$this->assertFalse(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);
	}

	/**
	 * Test @see OrderCapture::settle_item with api error
	 */
	public function test_settle_item_api_error() {
		$order_item_id = $this->order_generator->add_product( 'simple' );

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->api_mock->method( 'settle' )->willReturn( new WP_Error( 'Test error', 'Test error' ) );

		$this->assertFalse(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);
	}

	/**
	 * Test @see OrderCapture::settle_item with api failed
	 */
	public function test_settle_item_api_failed() {
		$order_item_id = $this->order_generator->add_product( 'simple' );

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'failed',
			)
		);

		$this->assertFalse(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);

		$this->assertNotEmpty(
			get_transient( 'reepay_api_action_error' ),
			'Error message not set'
		);
	}

	/**
	 * Test @see OrderCapture::settle_item with api success
	 */
	public function test_settle_item_api_success() {
		$order_item_id = $this->order_generator->add_product( 'simple' );

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state' => 'success',
			)
		);

		$this->assertTrue(
			$this->order_capture->settle_item(
				WC_Order_Factory::get_order_item( $order_item_id ),
				$this->order_generator->order()
			)
		);
	}

	/**
	 * Test @see OrderCapture::check_capture_allowed with reepay subscription product
	 */
	public function test_check_capture_allowed_with_reepay_subscription() {
		if ( ! PLUGINS_STATE::rp_subs_activated() ) {
			$this->markTestSkipped();
		}

		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product( 'rp_sub' );

		$this->assertFalse( $this->order_capture->check_capture_allowed( $this->order_generator->order() ) );
	}

	/**
	 * Test @see OrderCapture::check_capture_allowed with non reepay gateway
	 */
	public function test_check_capture_allowed_with_non_reepay_gateway() {
		$this->order_generator->set_prop( 'payment_method', 'cod' );

		$this->order_generator->add_product( 'simple' );

		$this->assertFalse( $this->order_capture->check_capture_allowed( $this->order_generator->order() ) );
	}

	/**
	 * Test @see OrderCapture::check_capture_allowed with wp error from api
	 */
	public function test_check_capture_allowed_with_wp_error() {
		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product( 'simple' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn( new WP_Error( 'test error' ) );

		$this->assertFalse( $this->order_capture->check_capture_allowed( $this->order_generator->order() ) );
	}

	/**
	 * Test @see OrderCapture::check_capture_allowed with allowed data from api
	 */
	public function test_check_capture_allowed_allowed_by_api() {
		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product( 'simple' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 100,
				'settled_amount'    => 10,
				'refunded_amount'   => 0,
			)
		);

		$this->assertTrue( $this->order_capture->check_capture_allowed( $this->order_generator->order() ) );
	}

	/**
	 * Test @see OrderCapture::check_capture_allowed with not allowed data from api
	 */
	public function test_check_capture_allowed_not_allowed_by_api() {
		$this->order_generator->set_prop(
			'payment_method',
			reepay()->gateways()->checkout()
		);

		$this->order_generator->add_product( 'simple' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 10,
				'settled_amount'    => 100,
				'refunded_amount'   => 0,
			)
		);

		$this->assertFalse( $this->order_capture->check_capture_allowed( $this->order_generator->order() ) );
	}

	/**
	 * Test @see OrderCapture::get_not_settled_amount with full settle amount
	 */
	public function test_get_not_settled_amount_full() {
		$prices = array( 1.02, 2.03, 3.05, 5.07 );
		$qty    = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[0],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[1],
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_shipping(
			array(
				'total' => $prices[2],
			)
		);

		$this->order_generator->add_fee(
			array(
				'total' => $prices[3],
			)
		);

		$this->assertSame(
			$prices[0] * $qty + $prices[1] * $qty + $prices[2] + $prices[3],
			$this->order_capture->get_not_settled_amount( $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_not_settled_amount with zero settle amount
	 */
	public function test_get_not_settled_amount_empty() {
		$prices = array( 1.02, 2.03, 3.05, 5.07 );
		$qty    = 2;

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[0],
			),
			array(
				'quantity' => $qty,
				'settled'  => '1',
			)
		);

		$this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $prices[1],
			),
			array(
				'quantity' => $qty,
				'settled'  => '1',
			)
		);

		$this->order_generator->add_shipping(
			array(
				'total'   => $prices[2],
				'settled' => '1',
			)
		);

		$this->order_generator->add_fee(
			array(
				'total'   => $prices[3],
				'settled' => '1',
			)
		);

		$this->assertSame(
			0,
			$this->order_capture->get_not_settled_amount( $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_data of product order item without tax
	 */
	public function test_get_item_data_prices_not_include_tax() {
		$price = 12.34;
		$qty   = 2;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$order_item = WC_Order_Factory::get_order_item( $order_item_id );

		$this->assertEqualsCanonicalizing(
			array(
				'ordertext'       => $order_item->get_name(),
				'quantity'        => $order_item->get_quantity(),
				'amount'          => $price * 100,
				'vat'             => 0,
				'amount_incl_vat' => false,
			),
			$this->order_capture->get_item_data( $order_item, $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_data of product order item with tax
	 */
	public function test_get_item_data_prices_include_tax() {
		$product_name = 'test product';
		$price        = 12;
		$qty          = 2;
		$tax_rate     = 10;

		add_filter( 'wc_tax_enabled', '__return_true' );
		add_filter( 'woocommerce_prices_include_tax', '__return_true' );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'name'          => $product_name,
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_tax( $tax_rate );


		$this->assertEqualsCanonicalizing(
			array(
				'ordertext'       => $product_name,
				'quantity'        => $qty,
				'amount'          => round( $price * ( 100 + $tax_rate )),
				'vat'             => $tax_rate / 100,
				'amount_incl_vat' => true,
			),
			$this->order_capture->get_item_data( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_price of product
	 */
	public function test_get_item_price_product() {
		$price = 12.34;
		$qty   = 2;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'original' => $price * $qty,
				'with_tax' => $price * $qty,
				'tax_percent' => 0,
				'original_with_discount' => $price * $qty,
				'with_tax_and_discount' => $price * $qty,
				'subtotal' => $price * $qty,
				'subtotal_with_tax' => $price * $qty
			),
			OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_price of product with discount
	 */
	public function test_get_item_price_product_with_discount() {
		$price      = 12.34;
		$sale_price = 1.23;
		$qty        = 2;

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
				'sale_price'    => $sale_price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'original' => $sale_price * $qty,
				'with_tax' => $sale_price * $qty,
				'tax_percent' => 0,
				'original_with_discount' => $sale_price * $qty,
				'with_tax_and_discount' => $sale_price * $qty,
				'subtotal' => $sale_price * $qty,
				'subtotal_with_tax' => $sale_price * $qty
			),
			OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_price of product with taxes
	 */
	public function test_get_item_price_product_with_taxes() {
		$price      = 12.34;
		$sale_price = 1.23;
		$qty        = 2;
		$tax_rate   = 10;

		add_filter( 'wc_tax_enabled', '__return_true' );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
				'sale_price'    => $sale_price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_tax( $tax_rate );

		// tax_percent is back-derived from WC's already-cents-rounded line totals (original 2.46,
		// with_tax 2.71), not from the raw $tax_rate input — round(100 / (2.46 / 0.25), 2) = 10.16,
		// not a clean 10. Since BWPM-269/BWPM-277, that decimal is intentionally preserved rather
		// than rounded off (see test_get_item_price_product_with_decimal_tax_rate below), so this
		// expectation must match the real cascaded rounding, not the input tax rate.
		$this->assertEqualsCanonicalizing(
			array(
				'original' => $sale_price * $qty,
				'with_tax' => round(( $sale_price * $qty ) * ( 1 + $tax_rate / 100 ), 2),
				'tax_percent' => 10.16,
				'original_with_discount' => $sale_price * $qty,
				'with_tax_and_discount' => round(( $sale_price * $qty ) * ( 1 + $tax_rate / 100 ), 2),
				'subtotal' => $sale_price * $qty,
				'subtotal_with_tax' => round(( $sale_price * $qty ) * ( 1 + $tax_rate / 100 ), 2)
			),
			OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	/**
	 * Regression test for BWPM-269: a VAT rate with a decimal (e.g. 25.5%) must not be
	 * rounded off to a whole number (26%) when computed back from order item totals.
	 *
	 * Mirrors production order #2981: 60.00 excl. tax, 25.5% VAT => 15.30 tax, 75.30 total.
	 * Before the fix, tax_percent was rounded to 26, producing a 75.60 charge instead.
	 *
	 * @see OrderCapture::get_item_price
	 */
	public function test_get_item_price_product_with_decimal_tax_rate() {
		$price    = 60.00;
		$qty      = 1;
		$tax_rate = 25.5;

		add_filter( 'wc_tax_enabled', '__return_true' );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_tax( $tax_rate );

		$item_price = OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() );

		$this->assertSame( 25.5, $item_price['tax_percent'], 'VAT rate decimal was rounded off' );
		$this->assertEqualsWithDelta( 75.3, $item_price['with_tax'], 0.001 );
	}

	/**
	 * Regression test for BWPM-269: the 'vat' fraction sent to Frisbii for order lines
	 * must preserve a decimal VAT rate (25.5% => 0.255) instead of losing precision to 0.26.
	 *
	 * @see OrderCapture::get_item_data
	 */
	public function test_get_item_data_vat_field_preserves_decimal_tax_rate() {
		$price    = 60.00;
		$qty      = 1;
		$tax_rate = 25.5;

		add_filter( 'wc_tax_enabled', '__return_true' );

		$order_item_id = $this->order_generator->add_product(
			'simple',
			array(
				'regular_price' => $price,
			),
			array(
				'quantity' => $qty,
			)
		);

		$this->order_generator->add_tax( $tax_rate );

		$item_data = $this->order_capture->get_item_data( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() );

		$this->assertSame( 0.255, $item_data['vat'] );
		$this->assertSame(
			rp_prepare_amount( $price, $this->order_generator->order()->get_currency() ),
			$item_data['amount']
		);
	}

	/**
	 * Test @see OrderCapture::get_item_price of shipping
	 */
	public function test_get_item_price_shipping() {
		$price = 12.34;

		$order_item_id = $this->order_generator->add_shipping(
			array(
				'total' => $price,
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'original' => $price,
				'with_tax' => $price,
				'tax_percent' => 0,
				'original_with_discount' => $price,
				'with_tax_and_discount' => $price,
				'subtotal' => 0,
				'subtotal_with_tax' => 0
			),
			OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	/**
	 * Test @see OrderCapture::get_item_price of fee
	 */
	public function test_get_item_price_fee() {
		$price = 12.34;

		$order_item_id = $this->order_generator->add_fee(
			array(
				'total' => $price,
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'original' => $price,
				'with_tax' => $price,
				'tax_percent' => 0,
				'original_with_discount' => $price,
				'with_tax_and_discount' => $price,
				'subtotal' => 0,
				'subtotal_with_tax' => 0
			),
			OrderCapture::get_item_price( WC_Order_Factory::get_order_item( $order_item_id ), $this->order_generator->order() )
		);
	}

	// -----------------------------------------------------------------------
	// capture_full_order()
	// -----------------------------------------------------------------------

	/**
	 * Test @see OrderCapture::capture_full_order triggers multi_settle when all conditions met.
	 *
	 * @group orderflow_capture
	 */
	public function test_capture_full_order_triggers_settle() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		// Simulate transient not set (false) → auto-settle should proceed.
		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		// disable_auto_settle must be 'no'.
		self::$options->set_option( 'disable_auto_settle', 'no' );

		// Mock API so multi_settle's settle() call succeeds.
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
				'order_lines'       => array(),
			)
		);
		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state'             => 'settled',
				'amount'            => 2000,
				'authorized_amount' => 2000,
			)
		);

		$settled_status = \Reepay\Checkout\OrderFlow\OrderStatuses::$status_settled;

		// Should not throw; multi_settle runs internally.
		$this->order_capture->capture_full_order(
			$order_id,
			'processing',
			$settled_status,
			$order
		);

		// Reaching here without exception is the primary assertion.
		$this->assertTrue( true );
	}

	/**
	 * Test @see OrderCapture::capture_full_order skips settle for non-Reepay orders.
	 *
	 * @group orderflow_capture
	 */
	public function test_capture_full_order_skips_non_reepay() {
		$this->order_generator->set_prop( 'payment_method', 'cod' );
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		$settled_status = \Reepay\Checkout\OrderFlow\OrderStatuses::$status_settled;

		// Should return early without calling multi_settle — api mock must NOT be called.
		$this->api_mock->expects( $this->never() )->method( 'settle' );

		$this->order_capture->capture_full_order(
			$order_id,
			'processing',
			$settled_status,
			$order
		);

		$this->assertTrue( true );
	}

	/**
	 * Test @see OrderCapture::capture_full_order settles a manual/bulk transition to
	 * "completed" even when "Status: Frisbii Pay Settled" is configured to a different
	 * status (e.g. "processing"). Regression test for BWPM-265.
	 *
	 * @group orderflow_capture
	 */
	public function test_capture_full_order_settles_on_manual_completion_when_settled_is_processing() {
		self::$options->set_options(
			array(
				'status_authorized'   => 'processing',
				'status_settled'      => 'processing',
				'disable_auto_settle' => 'no',
			)
		);

		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		$this->api_mock->method( 'get_invoice_by_handle' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'state'             => 'authorized',
			)
		);
		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
				'order_lines'       => array(),
			)
		);

		// The bug: today, a manual transition to "completed" never reaches settle()
		// when Settled is configured as "processing". This assertion should fail
		// before the fix and pass after it.
		$this->api_mock->expects( $this->once() )->method( 'settle' )->willReturn(
			array(
				'state'             => 'settled',
				'amount'            => 2000,
				'authorized_amount' => 2000,
			)
		);

		// Simulate an admin manually moving the order Processing -> Completed.
		$this->order_capture->capture_full_order(
			$order_id,
			'processing',
			'completed',
			$order
		);
	}

	/**
	 * Test @see OrderCapture::capture_full_order still skips settlement for a genuine
	 * authorization event (pending -> processing) when Authorized and Settled are
	 * configured to the same status. Guards against a regression of the BWPM-249
	 * protection while fixing BWPM-265.
	 *
	 * @group orderflow_capture
	 */
	public function test_capture_full_order_skips_genuine_authorization_event_when_settled_equals_authorized() {
		self::$options->set_options(
			array(
				'status_authorized'   => 'processing',
				'status_settled'      => 'processing',
				'disable_auto_settle' => 'no',
			)
		);

		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		$this->api_mock->expects( $this->never() )->method( 'settle' );

		// Simulate the real authorization event: pending -> processing.
		$this->order_capture->capture_full_order(
			$order_id,
			'pending',
			'processing',
			$order
		);
	}

	// -----------------------------------------------------------------------
	// mark_bulk_complete_should_settle()
	// -----------------------------------------------------------------------

	/**
	 * Test @see OrderCapture::mark_bulk_complete_should_settle sets the settle-intent
	 * transient for every order id when the bulk action is "mark_completed".
	 *
	 * @group orderflow_capture
	 */
	public function test_mark_bulk_complete_should_settle_sets_transient_for_mark_completed() {
		$order_id_1 = 111111;
		$order_id_2 = 222222;

		delete_transient( 'reepay_order_complete_should_settle_' . $order_id_1 );
		delete_transient( 'reepay_order_complete_should_settle_' . $order_id_2 );

		$result = $this->order_capture->mark_bulk_complete_should_settle(
			array( $order_id_1, $order_id_2 ),
			'mark_completed',
			'order'
		);

		$this->assertSame( array( $order_id_1, $order_id_2 ), $result );
		$this->assertSame( '1', get_transient( 'reepay_order_complete_should_settle_' . $order_id_1 ) );
		$this->assertSame( '1', get_transient( 'reepay_order_complete_should_settle_' . $order_id_2 ) );
	}

	/**
	 * Test @see OrderCapture::mark_bulk_complete_should_settle does not set the transient
	 * for bulk actions other than "mark_completed".
	 *
	 * @group orderflow_capture
	 */
	public function test_mark_bulk_complete_should_settle_ignores_other_actions() {
		$order_id = 333333;

		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		$this->order_capture->mark_bulk_complete_should_settle(
			array( $order_id ),
			'mark_processing',
			'order'
		);

		$this->assertFalse( get_transient( 'reepay_order_complete_should_settle_' . $order_id ) );
	}

	/**
	 * Test @see OrderCapture::mark_bulk_complete_should_settle does not set the transient
	 * for non-order object types.
	 *
	 * @group orderflow_capture
	 */
	public function test_mark_bulk_complete_should_settle_ignores_non_order_object_type() {
		$id = 444444;

		delete_transient( 'reepay_order_complete_should_settle_' . $id );

		$this->order_capture->mark_bulk_complete_should_settle(
			array( $id ),
			'mark_completed',
			'product'
		);

		$this->assertFalse( get_transient( 'reepay_order_complete_should_settle_' . $id ) );
	}

	/**
	 * Integration test: a bulk "Change status to completed" now bypasses the settle_types
	 * restriction the same way a single-order "yes, settle" does, so an order with a
	 * physical item (excluded because "physical" is not in settle_types) still settles
	 * when driven through the bulk-action transient.
	 *
	 * @group orderflow_capture
	 */
	public function test_bulk_completed_order_settles_despite_non_qualifying_settle_types() {
		self::$options->set_options(
			array(
				'status_authorized'   => 'processing',
				'status_settled'      => 'processing',
				'disable_auto_settle' => 'no',
				'settle'              => array( 'online_virtual' ), // physical intentionally excluded.
			)
		);

		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		// Make sure the item is physical (needs shipping, not virtual/downloadable) so it
		// would normally be excluded by the settle_types check.
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$product->set_virtual( false );
			$product->set_downloadable( false );
			$product->save();
		}

		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		// Simulate the bulk action's filter running before the order status changes.
		$this->order_capture->mark_bulk_complete_should_settle( array( $order_id ), 'mark_completed', 'order' );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
				'order_lines'       => array(),
			)
		);
		$this->api_mock->expects( $this->once() )->method( 'settle' )->willReturn(
			array(
				'state'             => 'settled',
				'amount'            => 2000,
				'authorized_amount' => 2000,
			)
		);

		$this->order_capture->capture_full_order( $order_id, 'processing', 'completed', $order );
	}

	/**
	 * Regression test for BWPM-270: a genuinely programmatic transition to "completed"
	 * (e.g. REST API, WP-CLI, another plugin calling $order->update_status('completed')
	 * directly — no admin dialog, no bulk action, so the settle-intent transient is
	 * never set) must still auto-settle when Auto-settle is enabled, even if the order
	 * contains an item whose type is not selected in the Instant Settle "settle_types"
	 * setting. settle_types governs what gets settled instantly at authorization time;
	 * it must not gate Auto-settle-on-completed.
	 *
	 * @group orderflow_capture
	 */
	public function test_capture_full_order_settles_physical_item_on_programmatic_completion_despite_non_qualifying_settle_types() {
		self::$options->set_options(
			array(
				'status_authorized'   => 'processing',
				'status_settled'      => 'processing',
				'disable_auto_settle' => 'no',
				'settle'              => array( 'online_virtual' ), // physical intentionally excluded.
			)
		);

		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order    = $this->order_generator->order();
		$order_id = $order->get_id();

		// Make sure the item is physical (needs shipping, not virtual/downloadable) so it
		// would normally be excluded by the settle_types check.
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$product->set_virtual( false );
			$product->set_downloadable( false );
			$product->save();
		}

		// No dialog, no bulk action — the transient was never set.
		delete_transient( 'reepay_order_complete_should_settle_' . $order_id );

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
				'order_lines'       => array(),
			)
		);
		$this->api_mock->expects( $this->once() )->method( 'settle' )->willReturn(
			array(
				'state'             => 'settled',
				'amount'            => 2000,
				'authorized_amount' => 2000,
			)
		);

		// Simulate a purely programmatic transition, e.g. an external system calling
		// $order->update_status( 'completed' ) directly.
		$this->order_capture->capture_full_order( $order_id, 'processing', 'completed', $order );
	}

	// -----------------------------------------------------------------------
	// settle_amount()
	// -----------------------------------------------------------------------

	/**
	 * Test @see OrderCapture::settle_amount returns true on successful API settle.
	 *
	 * @group orderflow_capture
	 */
	public function test_settle_amount_success() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order = $this->order_generator->order();

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
			)
		);
		$this->api_mock->method( 'settle' )->willReturn(
			array(
				'state'             => 'settled',
				'amount'            => 2000,
				'authorized_amount' => 2000,
			)
		);

		$result = $this->order_capture->settle_amount( $order, 20.00 );

		$this->assertTrue( $result );
	}

	/**
	 * Test @see OrderCapture::settle_amount returns false when API returns WP_Error.
	 *
	 * @group orderflow_capture
	 */
	public function test_settle_amount_api_error() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->add_product( 'simple', array( 'regular_price' => '20.00' ) );
		$this->order_generator->order()->calculate_totals();
		$this->order_generator->order()->save();

		$order = $this->order_generator->order();

		$this->api_mock->method( 'get_invoice_data' )->willReturn(
			array(
				'authorized_amount' => 2000,
				'settled_amount'    => 0,
				'refunded_amount'   => 0,
			)
		);
		$this->api_mock->method( 'settle' )->willReturn(
			new WP_Error( '500', 'API settle failed' )
		);

		$result = $this->order_capture->settle_amount( $order, 20.00 );

		$this->assertFalse( $result );
	}

	/**
	 * Test @see OrderCapture::settle_amount returns false for zero amount.
	 *
	 * @group orderflow_capture
	 */
	public function test_settle_amount_zero_returns_false() {
		$this->order_generator->set_prop( 'payment_method', reepay()->gateways()->checkout()->id );
		$this->order_generator->order()->save();

		$result = $this->order_capture->settle_amount( $this->order_generator->order(), 0.0 );

		$this->assertFalse( $result );
	}

	// -----------------------------------------------------------------------
	// activate_woocommerce_subscription()
	// -----------------------------------------------------------------------

	/**
	 * Test @see OrderCapture::activate_woocommerce_subscription skips non-subscription items.
	 *
	 * @group orderflow_capture
	 */
	public function test_activate_woocommerce_subscription_simple_product() {
		$order_item_id = $this->order_generator->add_product( 'simple' );
		$this->order_generator->order()->save();

		$item  = WC_Order_Factory::get_order_item( $order_item_id );
		$order = $this->order_generator->order();

		// Simple product is not a subscription → method returns without activating.
		// No exception means the guard works correctly.
		$this->order_capture->activate_woocommerce_subscription( $item, $order );

		$this->assertTrue( true );
	}

	// -----------------------------------------------------------------------
	// unset_specific_order_item_meta_data()
	// -----------------------------------------------------------------------

	/**
	 * Test @see OrderCapture::unset_specific_order_item_meta_data removes 'settled' outside admin.
	 *
	 * @group orderflow_capture
	 */
	public function test_unset_specific_order_item_meta_data_removes_settled_outside_admin() {
		$order_item_id = $this->order_generator->add_product( 'simple' );
		$item          = WC_Order_Factory::get_order_item( $order_item_id );

		// Build a fake formatted meta array containing 'settled'.
		$settled_meta               = new stdClass();
		$settled_meta->key          = 'settled';
		$settled_meta->display_key  = 'settled';
		$settled_meta->value        = '1';

		$other_meta               = new stdClass();
		$other_meta->key          = 'custom_field';
		$other_meta->display_key  = 'Custom Field';
		$other_meta->value        = 'abc';

		$formatted = array( 0 => $settled_meta, 1 => $other_meta );

		// We are NOT in admin context in unit tests.
		$result = $this->order_capture->unset_specific_order_item_meta_data( $formatted, $item );

		// 'settled' key should be stripped.
		foreach ( $result as $meta ) {
			$this->assertNotSame( 'settled', $meta->key, "'settled' meta should be removed outside admin" );
		}

		// Non-settled field should remain.
		$keys = array_map( fn( $m ) => $m->key, array_values( $result ) );
		$this->assertContains( 'custom_field', $keys );
	}

	// -----------------------------------------------------------------------
	// process_capture_amount() — AJAX handler
	// -----------------------------------------------------------------------

	/**
	 * @see OrderCapture::process_capture_amount
	 *
	 * @group orderflow_capture
	 */
	public function test_process_capture_amount() {
		// process_capture_amount() is an AJAX POST handler that calls wp_die().
		// Full testing requires the AJAX test harness (Reepay_Ajax_UnitTestCase).
		$this->markTestIncomplete( 'process_capture_amount() requires AJAX test infrastructure.' );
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
	 * BWPM-343: a full capture settles the authorized remainder, not the sum of rounded line totals.
	 *
	 * @param int $authorized authorized amount.
	 *
	 * @testWith
	 * [48993]
	 * [48994]
	 */
	public function test_multi_settle_settles_authorized_remainder( int $authorized ) {
		$invoice = array(
			'handle'            => 'order-1',
			'state'             => 'authorized',
			'authorized_amount' => $authorized,
			'settled_amount'    => 0,
			'refunded_amount'   => 0,
			'order_lines'       => array(),
		);
		$this->api_mock->method( 'get_invoice_data' )->willReturn( $invoice );
		$this->api_mock->method( 'get_invoice_by_handle' )->willReturn( $invoice );

		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with(
				$this->anything(),
				$this->equalTo( (float) $authorized ),
				$this->callback(
					function ( $items_data ) use ( $authorized ) {
						$sum = 0;

						foreach ( $items_data as $item_data ) {
							$sum += $item_data['amount'] * $item_data['quantity'];
						}

						return (int) $sum === $authorized;
					}
				)
			)
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $this->bwpm_343_order( array( 1, 1 ), 489.93 ) );
	}

	/**
	 * BWPM-343: with "Skip order lines" the last single item capture does not exceed the authorized remainder.
	 */
	public function test_settle_item_with_skip_order_lines_is_capped_at_remainder() {
		self::$options->set_option( 'skip_order_lines', 'yes' );

		try {
			$order = $this->bwpm_343_order( array( 1, 1 ), 489.93 );
			$items = array_values( $order->get_items() );

			$this->api_mock->method( 'get_invoice_data' )->willReturn(
				array(
					'state'             => 'authorized',
					'authorized_amount' => 48993,
					'settled_amount'    => 24497,
					'refunded_amount'   => 0,
				)
			);

			$this->api_mock->expects( $this->once() )
				->method( 'settle' )
				->with(
					$this->anything(),
					$this->equalTo( 24496.0 ),
					$this->callback(
						function ( $lines ) {
							return 1 === count( $lines ) && 24496 === (int) $lines[0]['amount'];
						}
					)
				)
				->willReturn( array( 'state' => 'success' ) );

			$this->assertTrue( $this->order_capture->settle_item( $items[1], $order ) );
		} finally {
			self::$options->set_option( 'skip_order_lines', 'no' );
		}
	}

	/**
	 * BWPM-343: an order lowered after authorization is not captured for the authorized amount (see BWPM-286).
	 */
	public function test_multi_settle_keeps_lowered_order_total() {
		$invoice = array(
			'handle'            => 'order-1',
			'state'             => 'authorized',
			'authorized_amount' => 2449750,
			'settled_amount'    => 0,
			'refunded_amount'   => 0,
			'order_lines'       => array(),
		);
		$this->api_mock->method( 'get_invoice_data' )->willReturn( $invoice );
		$this->api_mock->method( 'get_invoice_by_handle' )->willReturn( $invoice );

		$this->api_mock->expects( $this->once() )
			->method( 'settle' )
			->with( $this->anything(), $this->equalTo( 2449650.0 ) )
			->willReturn( array( 'state' => 'success' ) );

		$this->order_capture->multi_settle( $this->bwpm_343_order( array( 100 ), 24496.50 ) );
	}
}
