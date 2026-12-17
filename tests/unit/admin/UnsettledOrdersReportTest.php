<?php
/**
 * Class UnsettledOrdersReportTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Admin\UnsettledOrdersReport;
use Reepay\Checkout\OrderFlow\UnsettledOrdersMonitor;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * UnsettledOrdersReportTest.
 *
 * @covers \Reepay\Checkout\Admin\UnsettledOrdersReport
 */
class UnsettledOrdersReportTest extends Reepay_UnitTestCase {

	/**
	 * Set up test.
	 */
	public function set_up() {
		parent::set_up();

		delete_option( UnsettledOrdersMonitor::RESULT_OPTION );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
	}

	/**
	 * Clean up any pagination query var left over from a test.
	 */
	public function tear_down() {
		unset( $_GET['paged'] );

		parent::tear_down();
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() outputs nothing for a user without the
	 * manage_woocommerce capability.
	 */
	public function test_render_page_denies_users_without_capability() {
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => array( 111 ),
				'capped'    => false,
			),
			false
		);

		$report = new UnsettledOrdersReport();

		ob_start();
		$report->render_page();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() shows the empty-state message when there
	 * are no cached unsettled orders.
	 */
	public function test_render_page_shows_empty_state_when_no_orders() {
		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => array(),
				'capped'    => false,
			),
			false
		);

		$report = new UnsettledOrdersReport();

		ob_start();
		$report->render_page();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'No unsettled orders found.', $output );
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() shows the correct Order ID (linked), Name,
	 * Email and Total for a seeded order.
	 */
	public function test_render_page_shows_correct_order_row() {
		$this->order_generator->set_props(
			array(
				'status'             => 'completed',
				'payment_method'     => reepay()->gateways()->checkout()->id,
				'billing_first_name' => 'Jane',
				'billing_last_name'  => 'Doe',
				'billing_email'      => 'jane@example.com',
			)
		);
		$order = $this->order_generator->order();

		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => array( $order->get_id() ),
				'capped'    => false,
			),
			false
		);

		$report = new UnsettledOrdersReport();

		ob_start();
		$report->render_page();
		$output = ob_get_clean();

		$this->assertStringContainsString( '1 order found.', $output );
		$this->assertStringContainsString( '<a href="' . esc_url( $order->get_edit_order_url() ) . '"', $output );
		$this->assertStringContainsString( '#' . $order->get_order_number(), $output );
		$this->assertStringContainsString( 'Jane Doe', $output );
		$this->assertStringContainsString( 'jane@example.com', $output );
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() silently skips a cached order id that no
	 * longer resolves to a real order (e.g. deleted), instead of erroring.
	 */
	public function test_render_page_skips_ids_that_no_longer_resolve() {
		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => array( 999999999 ),
				'capped'    => false,
			),
			false
		);

		$report = new UnsettledOrdersReport();

		ob_start();
		$report->render_page();
		$output = ob_get_clean();

		// The count reflects the raw cached id count (matches the notice), but no row is
		// rendered for an id that doesn't resolve to a real order.
		$this->assertStringContainsString( '1 order found.', $output );
		$this->assertStringNotContainsString( '<td>', $output );
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() shows the capped-results note, using the
	 * same wording as UnsettledOrdersNotice for consistency.
	 */
	public function test_render_page_shows_capped_note() {
		$this->order_generator->set_props(
			array(
				'status'         => 'completed',
				'payment_method' => reepay()->gateways()->checkout()->id,
			)
		);
		$order = $this->order_generator->order();

		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => array( $order->get_id() ),
				'capped'    => true,
			),
			false
		);

		$report = new UnsettledOrdersReport();

		ob_start();
		$report->render_page();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'capped at 500 orders', $output );
	}

	/**
	 * Test @see UnsettledOrdersReport::render_page() shows PER_PAGE orders on page one and the
	 * remaining overflow order on page two, without duplicating or dropping any.
	 */
	public function test_render_page_paginates_correctly() {
		$order_ids = array();

		for ( $i = 0; $i < UnsettledOrdersReport::PER_PAGE + 1; $i++ ) {
			$this->order_generator->generate( array( 'status' => 'completed' ) );
			$order_ids[] = $this->order_generator->order()->get_id();
		}

		update_option(
			UnsettledOrdersMonitor::RESULT_OPTION,
			array(
				'order_ids' => $order_ids,
				'capped'    => false,
			),
			false
		);

		$report         = new UnsettledOrdersReport();
		$first_order    = wc_get_order( $order_ids[0] );
		$overflow_order = wc_get_order( $order_ids[ UnsettledOrdersReport::PER_PAGE ] );

		ob_start();
		$report->render_page();
		$page_one_output = ob_get_clean();

		$this->assertMatchesRegularExpression( $this->order_link_pattern( $first_order ), $page_one_output );
		$this->assertDoesNotMatchRegularExpression( $this->order_link_pattern( $overflow_order ), $page_one_output );

		$_GET['paged'] = '2';

		ob_start();
		$report->render_page();
		$page_two_output = ob_get_clean();

		$this->assertMatchesRegularExpression( $this->order_link_pattern( $overflow_order ), $page_two_output );
		$this->assertDoesNotMatchRegularExpression( $this->order_link_pattern( $first_order ), $page_two_output );
	}

	/**
	 * Pattern for an order's number link in the report table.
	 *
	 * A bare "#36" would also match the "$" entity "&#36;" in the price column.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return string
	 */
	private function order_link_pattern( WC_Order $order ): string {
		return '/#' . preg_quote( (string) $order->get_order_number(), '/' ) . '\s*<\/a>/';
	}
}
