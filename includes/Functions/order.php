<?php
/**
 * Order functions
 *
 * @package Reepay\Checkout\Functions
 */

use Reepay\Checkout\OrderFlow\OrderStatuses;
use Reepay\Checkout\Utils\TimeKeeper;
use WC_Reepay_Renewals as WCRR;

defined( 'ABSPATH' ) || exit();

if ( ! function_exists( 'rp_get_order_handle' ) ) {
	/**
	 * Get from meta or create reepay order handle.
	 *
	 * @param WC_Order $order  order to get handle.
	 * @param bool     $unique if true create new handle with timestamp.
	 *
	 * @return string
	 */
	function rp_get_order_handle( WC_Order $order, bool $unique = false ): ?string {
		$current_time = TimeKeeper::get();
		if ( $unique ) {
			$handle = null;
			$order->delete_meta_data( '_reepay_order' );
		} else {
			$handle = $order->get_meta( '_reepay_order' );
		}

		if ( empty( $handle ) ) {
			$prefix = reepay()->get_setting( 'order_handle_prefix' );

			if ( empty( $prefix ) ) {
				$prefix = '';
			}

			if ( $unique ) {
				$handle = $prefix . $order->get_order_number() . '-' . $current_time;
			} else {
				$handle = $prefix . $order->get_order_number();
			}

			$order->add_meta_data( '_reepay_order', $handle );

			$order->save_meta_data();
		}

		return $handle;
	}
}

if ( ! function_exists( 'rp_get_order_by_handle' ) ) {
	/**
	 * Get order by reepay order handle.
	 *
	 * @param string $handle reepay order handle.
	 *
	 * @return false|WC_Order
	 */
	function rp_get_order_by_handle( string $handle ) {

		if ( rp_hpos_enabled() ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_query' => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => '_reepay_order',
							'value' => $handle,
						),

					),
				)
			);
		} else {
			$orders = wc_get_orders(
				array(
					'limit'        => 1,
					'meta_key'     => '_reepay_order', //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'   => $handle, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_compare' => '=',
				)
			);
		}

		if ( ! empty( $orders ) ) {
			$order_id = reset( $orders )->get_id();
			clean_post_cache( $order_id );

			return wc_get_order( $order_id );
		}

		return false;
	}
}

if ( ! function_exists( 'rp_get_not_subs_order_by_handle' ) ) {
	/**
	 * Get not subscription order by reepay order handle.
	 *
	 * @param string $handle reepay order handle.
	 *
	 * @return false|WC_Order
	 */
	function rp_get_not_subs_order_by_handle( string $handle ) {

		if ( rp_hpos_enabled() ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_query' => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => '_reepay_order',
							'value' => $handle,
						),
						array(
							'key'     => '_reepay_is_subscription',
							'compare' => 'NOT EXISTS',
						),

					),
				)
			);
		} else {
			$orders = wc_get_orders(
				array(
					'limit'        => 1,
					'meta_key'     => '_reepay_order', //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'   => $handle, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_compare' => '=',
					'meta_query'   => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_reepay_is_subscription',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
		}

		if ( ! empty( $orders ) ) {
			$order_id = reset( $orders )->get_id();
			clean_post_cache( $order_id );

			return wc_get_order( $order_id );
		}

		return false;
	}
}

if ( ! function_exists( 'rp_get_order_by_session' ) ) {
	/**
	 * Get order by reepay order session.
	 *
	 * @param string $session_id reepay order session.
	 * @param string $handle reepay order handle.
	 *
	 * @return false|WC_Order
	 */
	function rp_get_order_by_session( ?string $session_id = null, ?string $handle = null ) {
		if ( ! is_null( $session_id ) ) {
			if ( rp_hpos_enabled() ) {
				$orders = wc_get_orders(
					array(
						'limit'      => 1,
						'meta_query' => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							array(
								'key'   => 'reepay_session_id',
								'value' => $session_id,
							),

						),
					)
				);
			} else {
				$orders = wc_get_orders(
					array(
						'limit'        => 1,
						'meta_key'     => 'reepay_session_id', //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value'   => $session_id, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'meta_compare' => '=',
					)
				);
			}

			if ( ! empty( $orders ) ) {
				$order_id = reset( $orders )->get_id();
				clean_post_cache( $order_id );
				return wc_get_order( $order_id );
			} elseif ( ! is_null( $handle ) ) {
				$order = rp_get_order_by_customer( $handle );
				return $order;
			}

			return false;
		} elseif ( ! is_null( $handle ) ) {
			$order = rp_get_order_by_customer( $handle );
			return $order;
		} else {
			return false;
		}
	}
}

if ( ! function_exists( 'rp_get_order_by_customer' ) ) {
	/**
	 * Get order by reepay order customer.
	 *
	 * @param string $customer_id reepay order customer.
	 *
	 * @return false|WC_Order
	 */
	function rp_get_order_by_customer( string $customer_id ) {
		$reepay_list_invoice = reepay()->api( 'list-invoice' )->request( 'GET', 'https://api.reepay.com/v1/list/invoice?' . http_build_query( array( 'customer' => $customer_id ) ) );

		if ( is_wp_error( $reepay_list_invoice ) || empty( $reepay_list_invoice['content'] ) ) {
			return '';
		}
		$subscription_order = null;
		foreach ( $reepay_list_invoice['content'] as $content ) {
			$search_string = strpos( $content['handle'], 'order-' );
			if ( false !== $search_string ) {
				$handle = $content['handle'];
				if ( rp_hpos_enabled() ) {
					$orders = wc_get_orders(
						array(
							'limit'      => 1,
							'meta_query' => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
								array(
									'key'   => '_reepay_order',
									'value' => $handle,
								),

							),
						)
					);
				} else {
					$orders = wc_get_orders(
						array(
							'limit'        => 1,
							'meta_key'     => '_reepay_order', //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
							'meta_value'   => $handle, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value	
							'meta_compare' => '=',
						)
					);
				}

				if ( ! empty( $orders ) ) {
					$order_id = reset( $orders )->get_id();
					$order    = wc_get_order( $order_id );
					if ( class_exists( WCRR::class ) && WCRR::is_order_contain_subscription( $order ) || order_contains_subscription( $order ) ) {
						$subscription_order = $order;
					}
				}
			}
		}
		if ( null !== $subscription_order ) {
			return $subscription_order;
		} else {
			return '';
		}
	}
}

if ( ! function_exists( 'rp_is_order_paid_via_reepay' ) ) {
	/**
	 * Check if payment method is reepay payment method
	 *
	 * @param WC_Order $order order to check.
	 */
	function rp_is_order_paid_via_reepay( WC_Order $order ): bool {
		return rp_is_reepay_payment_method( $order->get_payment_method() );
	}
}

if ( ! function_exists( 'rp_get_order_vat_number' ) ) {
	/**
	 * Get the customer VAT/CVR number stored on the order by a supported VAT plugin.
	 *
	 * Checks `_billing_eu_vat_number` (EU/UK VAT Validation Manager for WooCommerce)
	 * first, then falls back to `_billing_vat_number` (legacy EU VAT Number for
	 * WooCommerce). Returns an empty string if neither meta is set.
	 *
	 * @param WC_Order $order order to read VAT meta from.
	 *
	 * @return string
	 */
	function rp_get_order_vat_number( WC_Order $order ): string {
		$vat = $order->get_meta( '_billing_eu_vat_number' );

		if ( empty( $vat ) ) {
			$vat = $order->get_meta( '_billing_vat_number' );
		}

		return $vat ? sanitize_text_field( trim( $vat ) ) : '';
	}
}

if ( ! function_exists( 'rp_get_discount_tax_percent' ) ) {
	/**
	 * Get the VAT percent to send to Reepay/Frisbii for an order's synthetic "Discount" line.
	 *
	 * WooCommerce only exposes the discount total excl. tax and incl. tax already
	 * rounded to the order currency's minor unit (e.g. 22.90 / 28.62). Reconstructing
	 * the VAT rate as `tax / discount * 100` from those rounded figures amplifies
	 * their rounding error (a 0.005 kr tax rounding can shift the recovered rate by
	 * several hundredths of a percent), which in turn makes Reepay/Frisbii settle the
	 * discount line for a different amount than WooCommerce's own total. Prefer the
	 * order's actual configured tax rate when it is unambiguous (exactly one distinct
	 * rate applied), falling back to the historical ratio-based estimate otherwise
	 * (e.g. orders mixing multiple tax classes).
	 *
	 * @param WC_Order $order             order the discount belongs to.
	 * @param float    $discount          discount total excl. tax.
	 * @param float    $discount_with_tax discount total incl. tax.
	 *
	 * @return float VAT percent, e.g. 25 for 25%.
	 */
	function rp_get_discount_tax_percent( WC_Order $order, float $discount, float $discount_with_tax ): float {
		$rates = array();

		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			/**
			 * Order tax line item.
			 *
			 * @var WC_Order_Item_Tax $tax_item
			 */
			$rate = $tax_item->get_rate_percent();

			if ( '' !== $rate && null !== $rate ) {
				$rates[ (string) $rate ] = true;
			}
		}

		if ( 1 === count( $rates ) ) {
			return (float) key( $rates );
		}

		$tax = $discount_with_tax - $discount;

		return ( $tax > 0 && $discount > 0 ) ? round( 100 / ( $discount / $tax ), 2 ) : 0;
	}
}

if ( ! function_exists( 'rp_get_item_tax_percent' ) ) {
	/**
	 * Get the VAT percent of an order item from the tax line of the order. A rate calculated back from rounded
	 * amounts can be wrong, e.g. 6.35 / 25.38 = 25.02% instead of 25% (BWPM-337).
	 *
	 * @param WC_Order_Item $item  order item.
	 * @param WC_Order      $order order of the item.
	 *
	 * @return float|null VAT percent, e.g. 25.0, or null if the item does not have exactly one rate that matches its amounts.
	 */
	function rp_get_item_tax_percent( WC_Order_Item $item, WC_Order $order ): ?float {
		if ( ! is_callable( array( $item, 'get_taxes' ) ) || ! is_callable( array( $item, 'get_total' ) ) ) {
			return null;
		}

		$taxes = $item->get_taxes();
		$net   = (float) $item->get_total();
		$rates = array_filter( array_map( 'floatval', $taxes['total'] ?? array() ) );

		// A fully discounted item has VAT on its price before the discount only.
		if ( empty( $rates ) && is_callable( array( $item, 'get_subtotal' ) ) ) {
			$net   = (float) $item->get_subtotal();
			$rates = array_filter( array_map( 'floatval', $taxes['subtotal'] ?? array() ) );
		}

		if ( 1 !== count( $rates ) || $net <= 0 || current( $rates ) <= 0 ) {
			return null;
		}

		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			/**
			 * Order tax line item.
			 *
			 * @var WC_Order_Item_Tax $tax_item
			 */
			if ( (int) $tax_item->get_rate_id() !== (int) key( $rates ) ) {
				continue;
			}

			$percent = (float) $tax_item->get_rate_percent();

			// VAT that was changed by hand does not match the rate. Rounding explains up to one minor unit.
			$is_match = abs( $net * $percent / 100 - current( $rates ) ) <= 10 ** - wc_get_price_decimals() + 0.0001;

			return $percent > 0 && $is_match ? $percent : null;
		}

		return null;
	}
}

if ( ! function_exists( 'rp_split_discount_line' ) ) {
	/**
	 * Split the "Discount" line into one line per VAT rate of the discounted items. One line with one rate
	 * would also take VAT off the discount of items with another rate, e.g. 25% of the discount of an
	 * untaxed product (BWPM-337). The sum of the lines is the amount of the original line.
	 *
	 * @param array           $line  discount line, with a negative 'amount' in minor units.
	 * @param WC_Order_Item[] $items order items the discount belongs to.
	 * @param WC_Order        $order order of the items.
	 *
	 * @return array[] the original line when all discounted items have the same rate.
	 */
	function rp_split_discount_line( array $line, array $items, WC_Order $order ): array {
		$groups = array();

		foreach ( $items as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$discount     = (float) $item->get_subtotal() - (float) $item->get_total();
			$discount_tax = (float) $item->get_subtotal_tax() - (float) $item->get_total_tax();
			$weight       = empty( $line['amount_incl_vat'] ) ? $discount : $discount + $discount_tax;

			if ( $weight <= 0 ) {
				continue;
			}

			$percent = 0.0;

			if ( $discount_tax > 0 ) {
				// VAT changed by hand can leave discount tax without a net discount, so there is no rate to work out.
				$percent = rp_get_item_tax_percent( $item, $order ) ?? ( $discount > 0 ? round( 100 * $discount_tax / $discount, 2 ) : 0.0 );
			}

			$key              = (string) $percent;
			$groups[ $key ][] = $weight;
		}

		if ( count( $groups ) < 2 ) {
			return array( $line );
		}

		krsort( $groups, SORT_NUMERIC );

		$weights = array_map( 'array_sum', $groups );
		$total   = array_sum( $weights );
		$amount  = (int) round( $line['amount'] );
		$lines   = array();

		foreach ( $weights as $percent => $weight ) {
			$lines[] = array_merge(
				$line,
				array(
					'ordertext' => sprintf( '%s (%s%%)', $line['ordertext'], wc_format_localized_decimal( (float) $percent ) ),
					'amount'    => (int) round( $amount * $weight / $total ),
					'vat'       => round( (float) $percent / 100, 4 ),
				)
			);
		}

		// Rounding each part can change the sum by a minor unit, so the largest part takes the difference.
		$largest                      = array_search( max( $weights ), array_values( $weights ), true );
		$lines[ $largest ]['amount'] += $amount - array_sum( array_column( $lines, 'amount' ) );

		return $lines;
	}
}

if ( ! function_exists( 'rp_reconcile_discount_amount' ) ) {
	/**
	 * Nudge the "Discount" line amount (minor currency units) to whatever makes the
	 * itemized lines sum to WooCommerce's own order total, but only when that nudge is
	 * exactly the ±1 minor unit a half-minor-unit tax rounding boundary can introduce
	 * (e.g. a 10% discount at 25% VAT: 22.90 * 0.25 = 5.725 kr, an amount with no single
	 * "correct" rounding). WooCommerce's own `get_total_discount()` /
	 * `get_total_discount( false )` round that case independently of how the order's
	 * grand total was originally computed, so the directly-calculated discount amount
	 * can end up 1 minor unit off from what's needed to reconcile.
	 *
	 * A larger mismatch means `$items_so_far` doesn't represent the whole order (e.g. a
	 * partial settle, or items excluded by settle-type settings) and `get_total()` is
	 * not a safe reconciliation target — in that case the direct calculation is kept
	 * unchanged.
	 *
	 * @param WC_Order $order                  order being charged/settled.
	 * @param array    $items_so_far           order lines already built for this
	 *                                         charge/settle call, each with 'amount',
	 *                                         'quantity', 'vat' and 'amount_incl_vat'.
	 * @param int      $direct_discount_amount the discount amount computed directly
	 *                                         from WC's discount accessors.
	 *
	 * @return int minor-unit amount (incl. tax) for the discount line.
	 */
	function rp_reconcile_discount_amount( WC_Order $order, array $items_so_far, int $direct_discount_amount ): int {
		$sum_incl_vat = 0;

		foreach ( $items_so_far as $item ) {
			$line_amount = (float) $item['amount'] * (int) ( $item['quantity'] ?? 1 );

			if ( ! empty( $item['vat'] ) && empty( $item['amount_incl_vat'] ) ) {
				$line_amount *= ( 1 + $item['vat'] );
			}

			$sum_incl_vat += round( $line_amount );
		}

		$target                    = rp_prepare_amount( $order->get_total(), $order->get_currency() );
		$remainder_discount_amount = (int) ( $target - $sum_incl_vat );

		if ( abs( $remainder_discount_amount - $direct_discount_amount ) <= 1 ) {
			return $remainder_discount_amount;
		}

		return $direct_discount_amount;
	}
}

if ( ! function_exists( 'rp_get_order_lines_total' ) ) {
	/**
	 * Get the total incl. VAT of order lines, in minor units. Each line is rounded to a whole minor unit.
	 *
	 * @param array $lines order lines, each with 'amount', 'quantity', 'vat' and 'amount_incl_vat'.
	 *
	 * @return int
	 */
	function rp_get_order_lines_total( array $lines ): int {
		$total = 0;

		foreach ( $lines as $line ) {
			$amount = (float) $line['amount'] * (int) ( $line['quantity'] ?? 1 );

			if ( ! empty( $line['vat'] ) && empty( $line['amount_incl_vat'] ) ) {
				$amount *= 1 + $line['vat'];
			}

			$total += (int) round( $amount );
		}

		return $total;
	}
}

if ( ! function_exists( 'rp_make_order_lines_whole' ) ) {
	/**
	 * Send lines whose total incl. VAT has a fraction of a minor unit as whole VAT-inclusive amounts, with the
	 * same VAT rate. Otherwise the total depends on how Frisbii rounds the fraction (BWPM-302, BWPM-343).
	 *
	 * @param array $lines order lines.
	 *
	 * @return array
	 */
	function rp_make_order_lines_whole( array $lines ): array {
		foreach ( $lines as $key => $line ) {
			if ( empty( $line['vat'] ) || ! empty( $line['amount_incl_vat'] ) ) {
				continue;
			}

			$gross = (float) $line['amount'] * ( 1 + $line['vat'] );
			$total = $gross * (int) ( $line['quantity'] ?? 1 );

			if ( abs( $total - round( $total ) ) > 0.0001 ) {
				$lines[ $key ]['amount']          = round( $gross );
				$lines[ $key ]['amount_incl_vat'] = true;
			}
		}

		return $lines;
	}
}

if ( ! function_exists( 'rp_get_price_rounding_step' ) ) {
	/**
	 * Get the smallest price step of the shop, in minor units of the currency. A DKK shop that shows prices with
	 * 0 decimals rounds taxes and order totals to whole kroner, so its step is 100 øre (BWPM-357).
	 *
	 * @param string $currency currency code.
	 *
	 * @return int 1 when the shop shows all minor units of the currency.
	 */
	function rp_get_price_rounding_step( string $currency ): int {
		$step = rp_get_currency_multiplier( $currency ) / ( 10 ** max( 0, wc_get_price_decimals() ) );

		return max( 1, (int) round( $step ) );
	}
}

if ( ! function_exists( 'rp_is_rounding_difference' ) ) {
	/**
	 * Check if a difference can be explained by rounding the unit prices of the order lines.
	 * The net and the gross unit price can each be off by half a minor unit, which is 1.125 per unit at 25% VAT,
	 * so more than 1.25 per unit (plus one) is not rounding.
	 *
	 * When the shop shows fewer decimals than the currency has (BWPM-357), WooCommerce also rounds the tax of each
	 * line and the order total to that step, so each line and the total can be off by half a step more.
	 *
	 * @param int    $difference difference in minor units.
	 * @param array  $lines      order lines.
	 * @param string $currency   currency of the order; empty to allow only the rounding of minor units.
	 *
	 * @return bool
	 */
	function rp_is_rounding_difference( int $difference, array $lines, string $currency = '' ): bool {
		$limit = 1;

		foreach ( $lines as $line ) {
			$limit += 1.25 * max( 1, (int) ( $line['quantity'] ?? 1 ) );
		}

		$step = '' === $currency ? 1 : rp_get_price_rounding_step( $currency );
		if ( $step > 1 ) {
			$limit += $step / 2 * ( count( $lines ) + 1 );
		}

		return 0 !== $difference && abs( $difference ) <= $limit;
	}
}

if ( ! function_exists( 'rp_add_rounding_line' ) ) {
	/**
	 * Add a zero-VAT line so the order lines add up to the target (BWPM-343).
	 * A difference that rounding cannot explain is left unchanged.
	 *
	 * @param array  $lines    order lines.
	 * @param int    $target   total the lines must add up to, in minor units.
	 * @param string $currency currency of the order, so the rounding of the shop's price decimals is allowed (BWPM-357).
	 *
	 * @return array
	 */
	function rp_add_rounding_line( array $lines, int $target, string $currency = '' ): array {
		$difference = $target - rp_get_order_lines_total( $lines );

		if ( rp_is_rounding_difference( $difference, $lines, $currency ) ) {
			$lines[] = array(
				'ordertext'       => __( 'Rounding adjustment', 'reepay-checkout-gateway' ),
				'quantity'        => 1,
				'amount'          => $difference,
				'vat'             => 0,
				'amount_incl_vat' => true,
			);
		}

		return $lines;
	}
}

if ( ! function_exists( 'rp_is_authorized_for_order_total' ) ) {
	/**
	 * Check that the authorization still matches the order total, so capturing what is left of it
	 * cannot charge more than an order that was lowered after the authorization (BWPM-286, BWPM-343).
	 *
	 * @param WC_Order    $order   order to check.
	 * @param array|mixed $invoice invoice data from the API.
	 *
	 * @return bool
	 */
	function rp_is_authorized_for_order_total( WC_Order $order, $invoice ): bool {
		if ( ! is_array( $invoice ) || ! isset( $invoice['authorized_amount'], $invoice['settled_amount'] ) ) {
			return false;
		}

		$order_total = (int) rp_prepare_amount( (float) $order->get_total(), $order->get_currency() );

		return abs( (int) $invoice['authorized_amount'] - $order_total ) <= OrderStatuses::AMOUNT_TOLERANCE;
	}
}

if ( ! function_exists( 'rp_get_invoice_surcharge_lines' ) ) {
	/**
	 * Get the card surcharge lines Frisbii added to an invoice at authorization (origin "surcharge_fee").
	 *
	 * @param array|mixed $invoice invoice data from the API.
	 *
	 * @return array[]
	 */
	function rp_get_invoice_surcharge_lines( $invoice ): array {
		if ( ! is_array( $invoice ) || empty( $invoice['order_lines'] ) || ! is_array( $invoice['order_lines'] ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$invoice['order_lines'],
				function ( $line ) {
					return is_array( $line ) && 'surcharge_fee' === ( $line['origin'] ?? '' ) && is_numeric( $line['amount'] ?? null );
				}
			)
		);
	}
}

if ( ! function_exists( 'rp_get_invoice_surcharge' ) ) {
	/**
	 * Get the card surcharge Frisbii added to an invoice, in minor units.
	 *
	 * @param array|mixed $invoice invoice data from the API.
	 *
	 * @return int
	 */
	function rp_get_invoice_surcharge( $invoice ): int {
		$surcharge = 0;

		foreach ( rp_get_invoice_surcharge_lines( $invoice ) as $line ) {
			$surcharge += (int) $line['amount'];
		}

		return $surcharge;
	}
}

if ( ! function_exists( 'rp_get_order_card_fees_total' ) ) {
	/**
	 * Get the total of the card surcharge fees already added to the order, in minor units.
	 *
	 * @param WC_Order $order order.
	 *
	 * @return int
	 */
	function rp_get_order_card_fees_total( WC_Order $order ): int {
		$total = 0;

		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( $item->get_meta( '_is_card_fee' ) ) {
				$total += (int) rp_prepare_amount( (float) $item->get_total() + (float) $item->get_total_tax(), $order->get_currency() );
			}
		}

		return $total;
	}
}

if ( ! function_exists( 'rp_add_surcharge_fee_to_order' ) ) {
	/**
	 * Add the card surcharge lines of an invoice to the order as fees, so the order total includes what the
	 * customer paid. A fee with the same name already on the order is not added again.
	 *
	 * @param WC_Order    $order   order.
	 * @param array|mixed $invoice invoice data from the API.
	 *
	 * @return bool True if a fee was added.
	 */
	function rp_add_surcharge_fee_to_order( WC_Order $order, $invoice ): bool {
		$added = false;

		foreach ( rp_get_invoice_surcharge_lines( $invoice ) as $line ) {
			$name = (string) ( $line['ordertext'] ?? '' );

			foreach ( $order->get_items( 'fee' ) as $item ) {
				if ( $item->get_name() === $name ) {
					continue 2;
				}
			}

			$fee = new WC_Order_Item_Fee();
			$fee->set_name( $name );
			$fee->set_amount( rp_make_initial_amount( (int) ( $line['unit_amount'] ?? $line['amount'] ), $order->get_currency() ) );
			$fee->set_total( rp_make_initial_amount( (int) $line['amount'], $order->get_currency() ) );
			$fee->set_tax_status( 'none' );
			$fee->add_meta_data( '_is_card_fee', true );
			$order->add_item( $fee );
			$added = true;
		}

		if ( $added ) {
			$order->calculate_totals( false );
			$order->save();
		}

		return $added;
	}
}
