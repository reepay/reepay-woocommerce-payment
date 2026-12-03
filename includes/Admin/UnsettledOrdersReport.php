<?php
/**
 * Report page listing completed orders with no registered Frisbii payment.
 *
 * @package Reepay\Checkout\Admin
 */

namespace Reepay\Checkout\Admin;

use Reepay\Checkout\OrderFlow\UnsettledOrdersMonitor;
use WC_Order;

defined( 'ABSPATH' ) || exit();

/**
 * Class UnsettledOrdersReport
 *
 * @package Reepay\Checkout\Admin
 */
class UnsettledOrdersReport {
	/**
	 * Menu slug the report page is registered under.
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'frisbii-unsettled-orders';

	/**
	 * Number of orders shown per page. Within the ticket's requested 20-50 range.
	 *
	 * @var int
	 */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'create_submenu' ) );
	}

	/**
	 * Register the report page as a WooCommerce submenu item.
	 */
	public function create_submenu() {
		add_submenu_page(
			'woocommerce',
			__( 'Unsettled Orders', 'reepay-checkout-gateway' ),
			__( 'Unsettled Orders', 'reepay-checkout-gateway' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Render the report page listing orders with status Completed but no registered payment.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$result      = UnsettledOrdersMonitor::get_last_result();
		$order_ids   = $result['order_ids'];
		$total       = count( $order_ids );
		$total_pages = (int) max( 1, ceil( $total / self::PER_PAGE ) );

		// Pagination only changes which page of an already-cached, read-only list is
		// displayed - it doesn't change any state, so a nonce isn't meaningful here.
		$current_page = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = min( max( 1, $current_page ), $total_pages );

		$page_ids = array_slice( $order_ids, ( $current_page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$orders   = $this->get_valid_orders( $page_ids );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Unsettled Orders', 'reepay-checkout-gateway' ); ?></h1>

			<?php if ( 0 === $total ) : ?>
				<p><?php esc_html_e( 'No unsettled orders found.', 'reepay-checkout-gateway' ); ?></p>
			<?php else : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of unsettled orders. */
							_n( '%d order found.', '%d orders found.', $total, 'reepay-checkout-gateway' ),
							$total
						)
					);

					if ( $result['capped'] ) {
						echo ' ' . esc_html__( 'This list is capped at 500 orders; the actual number of unsettled orders may be higher.', 'reepay-checkout-gateway' );
					}
					?>
				</p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Order ID', 'reepay-checkout-gateway' ); ?></th>
							<th><?php esc_html_e( 'Name', 'reepay-checkout-gateway' ); ?></th>
							<th><?php esc_html_e( 'Email', 'reepay-checkout-gateway' ); ?></th>
							<th><?php esc_html_e( 'Total', 'reepay-checkout-gateway' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $orders as $order ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">
										#<?php echo esc_html( $order->get_order_number() ); ?>
									</a>
								</td>
								<td><?php echo esc_html( $order->get_formatted_billing_full_name() ); ?></td>
								<td><?php echo esc_html( $order->get_billing_email() ); ?></td>
								<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php $this->render_pagination( $current_page, $total_pages ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render prev/next + page-number pagination links for the report table.
	 *
	 * @param int $current_page currently displayed page (1-indexed).
	 * @param int $total_pages  total number of pages available.
	 */
	private function render_pagination( int $current_page, int $total_pages ) {
		if ( $total_pages <= 1 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $current_page,
				'total'     => $total_pages,
				'prev_text' => __( '&laquo; Previous', 'reepay-checkout-gateway' ),
				'next_text' => __( 'Next &raquo;', 'reepay-checkout-gateway' ),
			)
		);

		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	/**
	 * Resolve order IDs to WC_Order objects, silently skipping any that no longer exist.
	 *
	 * @param int[] $order_ids order ids to resolve.
	 *
	 * @return WC_Order[]
	 */
	private function get_valid_orders( array $order_ids ): array {
		$orders = array();

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( $order instanceof WC_Order ) {
				$orders[] = $order;
			}
		}

		return $orders;
	}
}
