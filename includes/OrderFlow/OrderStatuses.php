<?php
/**
 * Changing order status depending on order status in reepay and gateway settings
 *
 * @package Reepay\Checkout\OrderFlow
 */

namespace Reepay\Checkout\OrderFlow;

use Exception;
use Reepay\Checkout\Gateways\ReepayCheckout;
use Reepay\Checkout\Gateways\ReepayGateway;
use Reepay\Checkout\Utils\LoggingTrait;
use WC_Admin_Meta_Boxes;
use WC_Data_Exception;
use WC_Order;

defined( 'ABSPATH' ) || exit();

/**
 * Class OrderStatuses
 *
 * @package Reepay\Checkout\OrderFlow
 */
class OrderStatuses {
	use LoggingTrait;

	/**
	 * Largest accepted difference between the invoice and the order total, in minor units (BWPM-343).
	 */
	const AMOUNT_TOLERANCE = 2;

	/**
	 * Logging source
	 *
	 * @var string
	 */
	private string $logging_source = 'reepay_order_statuses';

	/**
	 * Is sync enabled
	 *
	 * @var bool
	 */
	public static bool $status_sync_enabled;

	/**
	 * Order created status
	 *
	 * @var string
	 */
	public static string $status_created;

	/**
	 * Order authorized status
	 *
	 * @var string
	 */
	public static string $status_authorized;

	/**
	 * Order settled status
	 *
	 * @var string
	 */
	public static string $status_settled;

	/**
	 * Constructor
	 */
	public function __construct() {
		add_filter( 'reepay_checkout_form_fields', array( $this, 'form_fields' ), 10, 2 );

		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $this, 'add_valid_order_statuses_for_payment_complete' ), 10, 2 );

		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'payment_complete_order_status' ), 10, 3 );

		// Changed from 'plugins_loaded' to 'init' to ensure translations are loaded first.
		add_action( 'init', array( $this, 'plugins_loaded' ), 10 );

		add_action( 'woocommerce_payment_complete', array( $this, 'payment_complete' ), 10, 1 );

		add_filter( 'wc_order_is_editable', array( $this, 'is_editable' ), 10, 2 );

		add_filter( 'woocommerce_order_is_paid', array( $this, 'is_paid' ), 10, 2 );

		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'cancel_unpaid_order' ), 10, 2 );

		add_action( 'woocommerce_order_status_changed', array( $this, 'order_status_changed' ), 10, 4 );
	}

	/**
	 * Init status variables
	 */
	public static function init_statuses() {
		self::$status_sync_enabled = reepay()->get_setting( 'enable_sync' ) === 'yes';
		self::$status_created      = str_replace( 'wc-', '', reepay()->get_setting( 'status_created' ) ) ?: 'pending';
		self::$status_authorized   = str_replace( 'wc-', '', reepay()->get_setting( 'status_authorized' ) ) ?: 'on-hold';
		self::$status_settled      = str_replace( 'wc-', '', reepay()->get_setting( 'status_settled' ) ) ?: 'processing';
	}

	/**
	 * Add complete payment hook for all statuses
	 */
	public function plugins_loaded() {
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$status = str_replace( 'wc-', '', $status );
			add_action( 'woocommerce_payment_complete_order_status_' . $status, array( $this, 'payment_complete' ), 10, 1 );
		}
	}

	/**
	 * Add Settings
	 *
	 * @param array $form_fields default form fields.
	 *
	 * @return array
	 */
	public function form_fields( array $form_fields ): array {
		$form_fields['hr_sync'] = array(
			'type' => 'separator',
		);

		$form_fields['enable_sync'] = array(
			'title'       => __( 'Sync statuses', 'reepay-checkout-gateway' ),
			'type'        => 'checkbox',
			'label'       => __( 'Enable sync', 'reepay-checkout-gateway' ),
			'description' => __( '2-way synchronization of order statuses in Woocommerce with invoice statuses in Frisbii Pay', 'reepay-checkout-gateway' ),
			'default'     => 'yes',
		);

		$pending_statuses = wc_get_order_statuses();
		unset(
			$pending_statuses['wc-processing'],
			$pending_statuses['wc-on-hold'],
			$pending_statuses['wc-completed'],
			$pending_statuses['wc-cancelled'],
			$pending_statuses['wc-refunded'],
			$pending_statuses['wc-failed']
		);

		$form_fields['status_created'] = array(
			'title'   => __( 'Status: Frisbii Pay Created', 'reepay-checkout-gateway' ),
			'type'    => 'select',
			'options' => $pending_statuses,
			'default' => 'wc-pending',
		);

		$authorized_statuses = wc_get_order_statuses();
		unset(
			$authorized_statuses['wc-pending'],
			$authorized_statuses['wc-cancelled'],
			$authorized_statuses['wc-refunded'],
			$authorized_statuses['wc-failed']
		);

		$form_fields['status_authorized'] = array(
			'title'   => __( 'Status: Frisbii Pay Authorized', 'reepay-checkout-gateway' ),
			'type'    => 'select',
			'options' => $authorized_statuses,
			'default' => 'wc-on-hold',
		);

		$settled_statuses = wc_get_order_statuses();
		unset(
			$settled_statuses['wc-pending'],
			$settled_statuses['wc-cancelled'],
			$settled_statuses['wc-refunded'],
			$settled_statuses['wc-failed']
		);

		$form_fields['status_settled'] = array(
			'title'   => __( 'Status: Frisbii Pay Settled', 'reepay-checkout-gateway' ),
			'type'    => 'select',
			'options' => $settled_statuses,
			'default' => 'wc-processing',
		);

		return $form_fields;
	}

	/**
	 * Allow processing/completed statuses for capture
	 *
	 * @param array    $statuses default statuses.
	 * @param WC_Order $order    current order.
	 *
	 * @return array
	 */
	public function add_valid_order_statuses_for_payment_complete( array $statuses, WC_Order $order ): array {
		if ( self::$status_sync_enabled && rp_is_order_paid_via_reepay( $order ) ) {
			$statuses = array_merge( $statuses, array( self::$status_authorized, self::$status_settled ) );
		}

		return $statuses;
	}

	/**
	 * Get Status For Payment Complete.
	 *
	 * @param string   $status   current status.
	 * @param int      $order_id current order id.
	 * @param WC_Order $order    current order.
	 *
	 * @return mixed|string
	 */
	public function payment_complete_order_status( string $status, int $order_id, WC_Order $order ) {
		if ( self::$status_sync_enabled && rp_is_order_paid_via_reepay( $order ) && ! in_array( $status, array( 'completed', 'wc-completed' ), true ) ) {
			$status = apply_filters( 'reepay_settled_order_status', self::$status_settled, $order );
		}

		return $status;
	}

	/**
	 * Payment Complete.
	 *
	 * @param int $order_id order id.
	 */
	public function payment_complete( int $order_id ) {
		$caller       = 'unknown';
		$caller_class = '';

		// Only collect backtrace information when debugging is enabled.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$backtrace    = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$caller       = isset( $backtrace[1] ) ? $backtrace[1]['function'] : 'unknown';
			$caller_class = isset( $backtrace[1]['class'] ) ? $backtrace[1]['class'] . '::' : '';
		}

		$this->log( sprintf( 'payment_complete called for Order ID %d from %s%s', $order_id, $caller_class, $caller ) );

		$order = wc_get_order( $order_id );

		if ( self::$status_sync_enabled && rp_is_order_paid_via_reepay( $order ) ) {
			// Don't downgrade from "completed" - OrderCapture handles settlement for completed orders.
			if ( $order->has_status( 'completed' ) ) {
				return;
			}

			$status = apply_filters(
				'reepay_settled_order_status',
				self::$status_settled,
				$order
			);

			if ( ! $order->has_status( $status ) ) {
				$order->update_status( $status, __( 'Payment completed via Reepay.', 'reepay-checkout-gateway' ) );
			}
		}
	}

	/**
	 * Get a status for Authorized payments.
	 *
	 * @param WC_Order $order          current order.
	 * @param string   $default_status default status.
	 *
	 * @return string
	 */
	public static function get_authorized_order_status( WC_Order $order, string $default_status = 'on-hold' ): string {
		if ( self::$status_sync_enabled && rp_is_order_paid_via_reepay( $order ) && ! order_contains_subscription( $order ) ) {
			return self::$status_authorized;
		}

		return $default_status;
	}

	/**
	 * Check that the invoice from Frisbii covers the order before the order is marked authorized or paid.
	 *
	 * The currency must match and the amount must be the order total, in minor units. A card surcharge
	 * (invoice lines with origin `surcharge_fee`) is left out of the invoice, and card fees already on the
	 * order are left out of the order total, before comparing. A difference within
	 * AMOUNT_TOLERANCE comes from rounding and is accepted with a note; a larger lower or higher invoice
	 * is refused. Orders with a WooCommerce subscription are compared the same way, because their payment
	 * session holds all order lines. Two kinds of orders are checked for currency only: orders with a Frisbii
	 * subscription (`_reepay_subscription_handle`), because Frisbii Subscriptions moves the subscription items to
	 * other orders and sets their total to 0 before this check runs, and a zero-amount WooCommerce Subscriptions
	 * sign-up, where the card is only saved. On a mismatch the order status is left unchanged, a note is added
	 * and one log line is written.
	 *
	 * @param WC_Order    $order   order to check.
	 * @param array|mixed $invoice invoice data from the API (needs `amount` in minor units and `currency`).
	 * @param string      $source  where the check was called from, for the log.
	 * @param string[]    $allowed_states invoice states that are accepted; an empty array skips the state check.
	 *                                    A missing or other state is refused.
	 *
	 * @return bool True if the invoice matches the order.
	 */
	public static function invoice_matches_order( WC_Order $order, $invoice, string $source = '', array $allowed_states = array() ): bool {
		$reason = '';

		if ( ! is_array( $invoice ) || ! isset( $invoice['amount'], $invoice['currency'] ) || ! is_numeric( $invoice['amount'] ) ) {
			$reason = 'invoice amount or currency is missing';
		} elseif ( ! empty( $allowed_states ) && ! in_array( $invoice['state'] ?? null, $allowed_states, true ) ) {
			$reason = 'invoice state is not accepted';
		} elseif ( strtoupper( (string) $invoice['currency'] ) !== strtoupper( $order->get_currency() ) ) {
			$reason = 'currency differs';
		} elseif ( empty( $order->get_meta( '_reepay_state_authorized' ) ) && empty( $order->get_meta( '_reepay_subscription_handle' ) ) && ! self::is_zero_amount_subscription_signup( $order ) ) {
			// An order whose authorization was already accepted may be edited later by the shop, so only new payments are compared.
			$expected = (int) rp_prepare_amount( (float) $order->get_total(), $order->get_currency() );

			// After a partial settle Frisbii lowers `amount` to the settled sum and keeps what was authorized in `authorized_amount`.
			$paid = (int) $invoice['amount'];
			if ( isset( $invoice['authorized_amount'] ) && is_numeric( $invoice['authorized_amount'] ) ) {
				$paid = max( $paid, (int) $invoice['authorized_amount'] );
			}

			// A card surcharge is added by Frisbii at authorization and is not part of the order yet (BP-5822).
			// Compare both sides without it; a surcharge already copied into the order is left out of the order total too.
			$paid     -= rp_get_invoice_surcharge( $invoice );
			$expected -= rp_get_order_card_fees_total( $order );

			$difference       = $paid - $expected;
			$exact_match      = 0 === $difference;
			$within_tolerance = $paid > 0 && abs( $difference ) <= self::AMOUNT_TOLERANCE;

			if ( $exact_match || $within_tolerance ) {
				self::log_accepted_amount( $order, $expected, $paid, $source );
			} else {
				$reason = $paid < $expected ? 'invoice amount is lower than the order total' : 'invoice amount is higher than the order total';
			}
		}

		if ( '' === $reason ) {
			return true;
		}

		$order->add_order_note(
			sprintf(
				// translators: %s invoice handle.
				__( 'Payment was not accepted: the amount or currency of invoice %s does not match this order. Check the order and the invoice in Frisbii.', 'reepay-checkout-gateway' ),
				(string) $order->get_meta( '_reepay_order' )
			)
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf(
					'Invoice does not match Order ID %d (%s). Source: %s. Invoice: %s. Order total: %s %s. Invoice amount: %s %s (minor units).',
					$order->get_id(),
					$reason,
					$source,
					(string) $order->get_meta( '_reepay_order' ),
					$order->get_total(),
					$order->get_currency(),
					is_array( $invoice ) && isset( $invoice['amount'] ) && is_scalar( $invoice['amount'] ) ? $invoice['amount'] : 'n/a',
					is_array( $invoice ) && isset( $invoice['currency'] ) && is_scalar( $invoice['currency'] ) ? $invoice['currency'] : 'n/a'
				),
				array(
					'source'  => 'reepay_order_statuses',
					'_legacy' => true,
				)
			);
		}

		return false;
	}

	/**
	 * Log the accepted amount. A rounding difference is also noted on the order, once.
	 *
	 * @param WC_Order $order    order that was checked.
	 * @param int      $expected order total in minor units.
	 * @param int      $paid     invoice amount in minor units.
	 * @param string   $source   where the check was called from, for the log.
	 */
	private static function log_accepted_amount( WC_Order $order, int $expected, int $paid, string $source ) {
		$difference = $paid - $expected;

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug(
				sprintf(
					'Invoice accepted for Order ID %d. Source: %s. Order total: %d. Invoice amount: %d. Difference: %d, tolerance: %d (minor units).',
					$order->get_id(),
					$source,
					$expected,
					$paid,
					$difference,
					self::AMOUNT_TOLERANCE
				),
				array(
					'source'  => 'reepay_order_statuses',
					'_legacy' => true,
				)
			);
		}

		if ( 0 === $difference || (int) $order->get_meta( '_reepay_amount_difference' ) === $difference ) {
			return;
		}

		$order->update_meta_data( '_reepay_amount_difference', $difference );
		$order->save_meta_data();

		$order->add_order_note(
			sprintf(
				// translators: %1$s invoice amount, %2$s order total.
				__( 'Payment accepted with a rounding difference: invoice amount %1$s, order total %2$s.', 'reepay-checkout-gateway' ),
				wc_price( rp_make_initial_amount( $paid, $order->get_currency() ), array( 'currency' => $order->get_currency() ) ),
				wc_price( rp_make_initial_amount( $expected, $order->get_currency() ), array( 'currency' => $order->get_currency() ) )
			)
		);
	}

	/**
	 * Whether the order is a WooCommerce Subscriptions sign-up without a payment (order total below 0.01).
	 *
	 * @param WC_Order $order order to check.
	 *
	 * @return bool
	 */
	private static function is_zero_amount_subscription_signup( WC_Order $order ): bool {
		return order_contains_subscription( $order ) && abs( (float) $order->get_total() ) < 0.01;
	}

	/**
	 * Set Authorized Status.
	 *
	 * @param WC_Order $order          order to set.
	 * @param string   $note           order note.
	 * @param string   $transaction_id transaction id to set.
	 *
	 * @return bool
	 */
	public static function set_authorized_status( WC_Order $order, string $note = '', string $transaction_id = '' ): bool {
		$authorized_status = self::get_authorized_order_status( $order );

		if ( ! empty( $order->get_meta( '_reepay_state_authorized' ) ) || $order->get_status() === $authorized_status ) {
			return false;
		}

		self::update_order_status(
			$order,
			$authorized_status,
			$note,
			$transaction_id
		);

		$order->update_meta_data( '_reepay_state_authorized', 1 );
		$order->save_meta_data();

		// Trigger order save to ensure analytics are updated.
		$order = wc_get_order( $order->get_id() );
		if ( $order ) {
			// Trigger WooCommerce update hook for analytics.
			do_action( 'woocommerce_update_order', $order->get_id(), $order );
			$order->save();
		}

		return true;
	}

	/**
	 * Set Settled Status.
	 *
	 * @param WC_Order $order          order to set.
	 * @param string   $note           order note.
	 * @param string   $transaction_id transaction id to set.
	 *
	 * @return bool
	 */
	public static function set_settled_status( WC_Order $order, string $note = '', ?string $transaction_id = '' ): bool {
		// Log using WooCommerce logger directly since this is a static method.
		if ( function_exists( 'wc_get_logger' ) ) {
			$caller       = 'unknown';
			$caller_class = '';

			// Only collect backtrace information when debugging is enabled.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				$backtrace    = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
				$caller       = isset( $backtrace[1] ) ? $backtrace[1]['function'] : 'unknown';
				$caller_class = isset( $backtrace[1]['class'] ) ? $backtrace[1]['class'] . '::' : '';
			}

			wc_get_logger()->debug(
				sprintf( 'set_settled_status called for Order ID %d from %s%s', $order->get_id(), $caller_class, $caller ),
				array(
					'source'  => 'reepay_order_statuses',
					'_legacy' => true,
				)
			);
		}

		if ( ! rp_is_reepay_payment_method( $order->get_payment_method() ) || ! empty( $order->get_meta( '_reepay_state_settled' ) ) ) {
			return false;
		}

		$invoice = reepay()->api( $order )->get_invoice_data( $order );

		if ( is_wp_error( $invoice ) ) {
			return false;
		}

		if ( ! self::invoice_matches_order( $order, $invoice, 'set_settled_status' ) ) {
			return false;
		}

		if ( $invoice['settled_amount'] < $invoice['authorized_amount'] ) {
			// Use the authorized status if order has been settled partially.
			self::set_authorized_status( $order, $note, $transaction_id );
		} else {
			// BWPM-265 Capture this before payment_complete().
			$was_already_completed = $order->has_status( 'completed' );

			$order->payment_complete( $transaction_id );

			// Apply the custom settled status if sync is enabled and differs from default.
			// Don't downgrade from "completed" if it was already completed beforehand.
			if ( self::$status_sync_enabled && 'completed' !== self::$status_settled && ! $was_already_completed ) {
				$order->set_status( self::$status_settled );
				$order->save();
			}

			if ( $note ) {
				$order->add_order_note( $note, true, true );
			}

			$order->update_meta_data( '_reepay_state_settled', 1 );
			$order->save_meta_data();

			/**
			 * Fires once an order has genuinely been marked settled.
			 *
			 * @param WC_Order $order the settled order.
			 */
			do_action( 'reepay_order_settled', $order );
		}

		// Trigger order save to ensure analytics are updated.
		$order = wc_get_order( $order->get_id() );
		if ( $order ) {
			// Trigger WooCommerce update hook for analytics.
			do_action( 'woocommerce_update_order', $order->get_id(), $order );
			$order->save();
		}

		return true;
	}

	/**
	 * Update Order Status.
	 *
	 * @param WC_Order    $order          order to update.
	 * @param string      $new_status     status to set.
	 * @param string      $note           order note.
	 * @param string|null $transaction_id transaction to set.
	 * @param bool        $manual         Is this a manual order status change.
	 *
	 * @return void
	 */
	public static function update_order_status( WC_Order $order, string $new_status, $note = '', $transaction_id = null, $manual = false ) {
		if ( ! empty( $transaction_id ) ) {
			$order->set_transaction_id( $transaction_id );
			$order->save(); // Save transaction ID first.
		}

		// Use update_status instead of set_status to trigger proper hooks.
		$order->update_status( $new_status, $note, $manual );
	}

	/**
	 * Checks if an order can be edited, specifically for use on the Edit Order screen.
	 *
	 * @param bool     $is_editable default value.
	 * @param WC_Order $order       order to check.
	 *
	 * @return bool
	 */
	public function is_editable( bool $is_editable, WC_Order $order ): bool {
		if ( ! $is_editable &&
			self::$status_sync_enabled &&
			rp_is_order_paid_via_reepay( $order ) &&
			in_array( $order->get_status(), array( self::$status_created, self::$status_authorized ), true ) ) {
			$is_editable = true;
		}

		return $is_editable;
	}

	/**
	 * Returns if an order has been paid for based on the order status.
	 *
	 * @param bool     $is_paid default value.
	 * @param WC_Order $order   order to check.
	 *
	 * @return bool
	 */
	public function is_paid( bool $is_paid, WC_Order $order ): bool {
		if ( ! $is_paid &&
			self::$status_sync_enabled &&
			rp_is_order_paid_via_reepay( $order ) &&
			$order->get_status() === self::$status_settled
		) {
			$is_paid = true;
		}

		return $is_paid;
	}

	/**
	 * Prevent the pending cancellation for Reepay Orders if allowed
	 *
	 * @param bool     $maybe_cancel default value.
	 * @param WC_Order $order        order to check.
	 *
	 * @return bool
	 * @see wc_cancel_unpaid_orders()
	 */
	public function cancel_unpaid_order( bool $maybe_cancel, WC_Order $order ): bool {
		if ( $maybe_cancel && rp_is_order_paid_via_reepay( $order ) && 'yes' !== reepay()->get_setting( 'enable_order_autocancel' ) ) {
			$maybe_cancel = false;
		}

		return $maybe_cancel;
	}

	/**
	 * Order Status Change: Capture/Cancel
	 *
	 * @param int      $order_id current order id.
	 * @param string   $from     old status.
	 * @param string   $to       current status.
	 * @param WC_Order $order    current order.
	 *
	 * @throws Exception If error with payment capture.
	 */
	public function order_status_changed( int $order_id, string $from, string $to, WC_Order $order ) {
		if ( ! rp_is_order_paid_via_reepay( $order ) || order_contains_subscription( $order ) ) {
			return;
		}

		$gateway = rp_get_payment_method( $order );

		switch ( $to ) {
			case 'cancelled':
				// Cancel payment.
				if ( $gateway->can_cancel( $order ) ) {
					try {
						$gateway->cancel_payment( $order );
					} catch ( Exception $e ) {
						$message = $e->getMessage();
						WC_Admin_Meta_Boxes::add_error( $message );

						// Rollback.
						// translators: %s error message.
						$order->update_status( $from, sprintf( __( 'Order status rollback. %s', 'reepay-checkout-gateway' ), $message ) );
					}
				}
				break;
			case 'refunded':
				break;
			case self::$status_sync_enabled ? self::$status_settled : 'processing':
				// BWPM-249: respect the global "Disable auto-settle" setting, mirroring.
				if ( 'yes' === reepay()->get_setting( 'disable_auto_settle' ) ) {
					break;
				}

				// skip the processing when instant settle physical products and status settle is processing.
				$settle_types = reepay()->get_setting( 'settle' ) ?: array();

				if ( in_array( 'physical', $settle_types, true ) ) {
					break;
				}

				// Capture payment.
				$value = get_transient( 'reepay_order_complete_should_settle_' . $order->get_id() );
				$this->log(
					sprintf(
						'Order ID %d - transient value: %s, can_capture: %s',
						$order_id,
						wp_json_encode( $value ),
						$gateway->can_capture( $order ) ? 'true' : 'false'
					)
				);

				// BWPM-270/BWPM-265: Skip only for the real authorization event, not when
				// the order should be settled. Otherwise, if Authorized and Settled use the
				// same WC status (e.g. Processing), the order may be captured too early.
				if ( false === $value && self::$status_authorized === $to ) {
					$this->log(
						sprintf(
							'Order ID %d - skipping auto-settle: status_authorized equals status_settled — authorization event, not a settle intent.',
							$order_id
						)
					);
					break;
				}

				if ( ( '1' === $value || false === $value ) && $gateway->can_capture( $order ) ) {
					try {
						$order_data = reepay()->api( $gateway )->get_invoice_data( $order );
						if ( is_wp_error( $order_data ) ) {
							throw new Exception( $order_data->get_error_message() );
						}

						$amount_to_capture = rp_make_initial_amount( $order_data['authorized_amount'] - $order_data['settled_amount'], $order->get_currency() );
						// BWPM-270: Instant Settle only controls settlement at authorization.
						// Auto-settle on Completed must capture the full remaining amount when enabled,
						// regardless of the product type selected for Instant Settle.
						if ( $amount_to_capture > 0 ) {
							$amount_to_capture = rp_prepare_amount( $amount_to_capture, $order->get_currency() );
							// BWPM-286: $amount_to_capture is the entire outstanding balance (not a
							// partial amount), so mark items settled to prevent OrderCapture's own
							// auto-settle handler - hooked to this same status change - from resending
							// the same total a second time and overcharging via its "amount higher than
							// authorized" retry fallback.
							$gateway->capture_payment( $order, $amount_to_capture, true );
						}
					} catch ( Exception $e ) {
						$message = $e->getMessage();
						WC_Admin_Meta_Boxes::add_error(
							sprintf(
							// translators: %1$s order edit url, #%2$u order id.
								__( 'Error with order <a href="%1$s">#%2$u</a>. View order notes for more info', 'reepay-checkout-gateway' ),
								$order->get_edit_order_url(),
								$order_id
							)
						);

						// Rollback.
						$order->update_status(
							$from,
							// translators: %s rollback message.
							sprintf( __( 'Order status rollback. %s', 'reepay-checkout-gateway' ), $message )
						);
					}
				}
				break;
		}
	}
}

// Disable WooCommerce's global saved tokens list when a Frisbii gateway is available.
add_filter(
	'woocommerce_get_saved_payment_methods_list_html',
	function ( $html, $available_gateways ) {
		if ( ! is_checkout() || empty( $available_gateways ) ) {
			return $html;
		}
		foreach ( $available_gateways as $gateway ) {
			if ( strpos( $gateway->id, 'reepay_' ) === 0 ) {
				return ''; // Hide the global list; Frisbii renders its own token selector.
			}
		}
		return $html;
	},
	10,
	2
);

// Also ensure items array is empty if some themes/templates still call the list builder directly.
add_filter(
	'woocommerce_saved_payment_methods_list',
	function ( $payment_methods ) {
		return is_checkout() ? array() : $payment_methods;
	},
	10
);
