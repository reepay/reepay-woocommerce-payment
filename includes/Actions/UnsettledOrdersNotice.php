<?php
/**
 * Dismissible admin notice for completed-but-unsettled orders.
 *
 * @package Reepay\Checkout\Actions
 */

namespace Reepay\Checkout\Actions;

use Reepay\Checkout\Admin\UnsettledOrdersReport;
use Reepay\Checkout\OrderFlow\UnsettledOrdersMonitor;

defined( 'ABSPATH' ) || exit();

/**
 * Class UnsettledOrdersNotice
 *
 * @package Reepay\Checkout\Actions
 */
class UnsettledOrdersNotice {
	/**
	 * User meta key storing the UnsettledOrdersMonitor::GENERATION_OPTION value that was current
	 * the last time this admin dismissed the notice.
	 *
	 * @var string
	 */
	public const DISMISSED_META = 'reepay_unsettled_orders_dismissed';

	/**
	 * Notice constructor.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_reepay_dismiss_unsettled_orders_notice', array( $this, 'dismiss' ) );
	}

	/**
	 * Render the dismissible notice on all wp-admin pages. Shows a short message and the
	 * affected-order count only (BWPM-320) — the full per-order list now lives on the
	 * UnsettledOrdersReport page this notice links to, rather than being inlined here.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$result = UnsettledOrdersMonitor::get_last_result();

		if ( empty( $result['order_ids'] ) ) {
			return;
		}

		if ( $this->is_dismissed() ) {
			return;
		}

		printf(
			'<div class="notice notice-error is-dismissible" id="reepay-unsettled-orders-notice" data-nonce="%1$s"><p>%2$s</p></div>',
			esc_attr( wp_create_nonce( 'reepay_dismiss_unsettled_orders_notice' ) ),
			wp_kses_post( $this->get_message( $result ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped via wp_kses_post() in get_message(), which only allows the <a> link it builds itself via esc_url()/esc_html().
		);
	}

	/**
	 * Build the notice's message: the ticket's exact copy with the order count and a link to
	 * the report page, plus a note when the underlying result was capped at
	 * UnsettledOrdersFinder::MAX_RESULTS (500).
	 *
	 * @param array{order_ids: int[], capped: bool} $result detection result.
	 *
	 * @return string HTML - safe to output through wp_kses_post().
	 */
	private function get_message( array $result ): string {
		$count = count( $result['order_ids'] );

		$message = sprintf(
			/* translators: 1: number of unsettled orders, 2: opening link tag to the report page, 3: closing link tag. */
			_n(
				"The following orders for payment via the Frisbii gateway have a status of 'Completed' but no payment registered. There is %1\$d such order. %2\$sClick here to view details.%3\$s",
				"The following orders for payment via the Frisbii gateway have a status of 'Completed' but no payment registered. There are %1\$d such orders. %2\$sClick here to view details.%3\$s",
				$count,
				'reepay-checkout-gateway'
			),
			$count,
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . UnsettledOrdersReport::PAGE_SLUG ) ) . '">',
			'</a>'
		);

		if ( $result['capped'] ) {
			$message .= ' ' . esc_html__( 'This list is capped at 500 orders; the actual number of unsettled orders may be higher.', 'reepay-checkout-gateway' );
		}

		return $message;
	}

	/**
	 * Whether the current user already dismissed the notice as of the current generation (i.e.
	 * no genuinely new order has appeared since they last dismissed it).
	 *
	 * @return bool
	 */
	private function is_dismissed(): bool {
		$dismissed_generation = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );

		// Reject anything that isn't a plain non-negative integer string — this covers both a
		// user who never dismissed (empty string) and, importantly, any site that already had a
		// leftover value from the old hash-based dismissal design (a hex string, e.g.
		// "5d41402abc4b...").
		if ( ! ctype_digit( (string) $dismissed_generation ) ) {
			return false;
		}

		return (int) get_option( UnsettledOrdersMonitor::GENERATION_OPTION, 0 ) === (int) $dismissed_generation;
	}

	/**
	 * Enqueue the inline dismiss-click handler.
	 */
	public function enqueue_assets() {
		wp_enqueue_script( 'jquery' );

		$script = <<<'JS'
			jQuery( function ( $ ) {
				$( document ).on( 'click', '#reepay-unsettled-orders-notice .notice-dismiss', function () {
					var $notice = $( '#reepay-unsettled-orders-notice' );
					$.post( ajaxurl, {
						action: 'reepay_dismiss_unsettled_orders_notice',
						nonce: $notice.data( 'nonce' )
					} );
				} );
			} );
JS;

		wp_add_inline_script( 'jquery', $script );
	}

	/**
	 * AJAX handler: persist dismissal of the current generation for the current admin.
	 */
	public function dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}

		check_ajax_referer( 'reepay_dismiss_unsettled_orders_notice', 'nonce' );

		update_user_meta( get_current_user_id(), self::DISMISSED_META, (int) get_option( UnsettledOrdersMonitor::GENERATION_OPTION, 0 ) );

		wp_send_json_success();
	}
}
