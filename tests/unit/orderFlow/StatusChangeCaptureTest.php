<?php
/**
 * Class StatusChangeCaptureTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Api;
use Reepay\Checkout\OrderFlow\OrderStatuses;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * BWPM-357: which manual status change captures the payment. The status is changed with
 * WC_Order::update_status(), so every handler hooked to woocommerce_order_status_changed runs, as when an admin
 * saves the order. A capture is any request to the settle endpoint of Frisbii.
 *
 * Client order SG08796: Created = Pending payment, Authorized = Processing, Settled = Completed, sync on,
 * auto-settle on, no instant settle. The invoice was refused by the amount check, so the order stayed Pending.
 *
 * @group orderflow_status_change_capture
 */
class StatusChangeCaptureTest extends Reepay_UnitTestCase {
	/**
	 * Urls of the settle requests sent to Frisbii.
	 *
	 * @var string[]
	 */
	private array $settle_requests = array();

	/**
	 * The test order as loaded from the database.
	 *
	 * @var WC_Order|null
	 */
	private ?WC_Order $order = null;

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		$api = new Api();
		$api->set_logging_source( 'reepay_checkout' );
		reepay()->di()->set( Api::class, $api );

		$this->set_statuses( 'wc-processing', 'wc-completed' );

		$this->order_generator->set_props(
			array(
				'status'         => 'pending',
				'currency'       => 'DKK',
				'payment_method' => reepay()->gateways()->checkout()->id,
			)
		);
		$this->order_generator->add_product( 'simple', array( 'regular_price' => 325 ) );
		$this->order_generator->order()->set_total( 325 );
		$this->order_generator->order()->update_meta_data( '_reepay_order', 'SG08796' );
		$this->order_generator->order()->save();

		delete_transient( 'reepay_order_complete_should_settle_' . $this->order_generator->order()->get_id() );

		// The invoice of SG08796: authorized 325.20 while the order total is 325.
		$this->mock_frisbii( 32520 );
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		$this->set_statuses( 'wc-on-hold', 'wc-processing' );

		parent::tear_down();
	}

	/**
	 * What the customer reported: the refused order is changed manually from Pending payment to Processing.
	 */
	public function test_pending_to_processing_does_not_capture_a_refused_order() {
		$this->order()->update_status( 'processing' );

		$this->assertSame( array(), $this->settle_requests );
	}

	/**
	 * The same change for an order whose payment was accepted does not capture either: Processing is the
	 * Authorized status, so it only says that the payment is reserved.
	 */
	public function test_pending_to_processing_does_not_capture_an_accepted_order() {
		$this->order()->update_meta_data( '_reepay_state_authorized', 1 );
		$this->order()->save();

		$this->order()->update_status( 'processing' );

		$this->assertSame( array(), $this->settle_requests );
	}

	/**
	 * The capture of SG08796 came later, from the change to Completed, which is the Settled status.
	 */
	public function test_processing_to_completed_captures() {
		$this->order()->update_status( 'processing' );

		$this->order()->update_status( 'completed' );

		$this->assertNotEmpty( $this->settle_requests );
	}

	/**
	 * With the plugin defaults (Authorized = On hold, Settled = Processing), Processing is the Settled status, so
	 * changing to Processing does capture. This depends on the settings, not on the order.
	 */
	public function test_pending_to_processing_captures_when_processing_is_the_settled_status() {
		$this->set_statuses( 'wc-on-hold', 'wc-processing' );

		$this->order()->update_status( 'processing' );

		$this->assertNotEmpty( $this->settle_requests );
	}

	/**
	 * The test order, read again so the status change starts from what is saved.
	 *
	 * @return WC_Order
	 */
	private function order(): WC_Order {
		if ( null === $this->order ) {
			$this->order = wc_get_order( $this->order_generator->order()->get_id() );
		}

		return $this->order;
	}

	/**
	 * Set the Frisbii status settings.
	 *
	 * @param string $authorized Status: Frisbii Pay Authorized.
	 * @param string $settled    Status: Frisbii Pay Settled.
	 */
	private function set_statuses( string $authorized, string $settled ) {
		self::$options->set_options(
			array(
				'test_mode'           => 'no',
				'debug'               => 'no',
				'private_key'         => 'priv_test_key_for_unit_tests',
				'enable_sync'         => 'yes',
				'status_created'      => 'wc-pending',
				'status_authorized'   => $authorized,
				'status_settled'      => $settled,
				'disable_auto_settle' => 'no',
				'settle'              => array(),
			)
		);

		OrderStatuses::init_statuses();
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
					$this->settle_requests[] = $url;

					$body = array(
						'state'       => 'settled',
						'transaction' => 'transaction_1',
					);
				} else {
					$body = array(
						'handle'            => 'SG08796',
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
