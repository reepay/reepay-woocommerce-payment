<?php
/**
 * Class OrderDetailsTemplateTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Tests\Helpers\PLUGINS_STATE;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * Thank-you page order overview (templates/checkout/order-details.php).
 */
class OrderDetailsTemplateTest extends Reepay_UnitTestCase {

	/**
	 * Frisbii Billing API properties changed by a test, with their original values.
	 *
	 * @var array
	 */
	private array $original_api_props = array();

	/**
	 * Fake Frisbii API filter, if registered.
	 *
	 * @var callable|null
	 */
	private $api_filter = null;

	/**
	 * Runs after each test.
	 */
	public function tear_down() {
		if ( null !== $this->api_filter ) {
			remove_filter( 'pre_http_request', $this->api_filter );
			$this->api_filter = null;
		}

		foreach ( $this->original_api_props as $prop => $value ) {
			$this->billing_api_prop( $prop )->setValue( WC_Reepay_Subscription_API::get_instance(), $value );
		}
		$this->original_api_props = array();

		parent::tear_down();
	}

	/**
	 * Accessible reflection of a private Frisbii Billing API client property.
	 *
	 * @param string $prop Property name.
	 *
	 * @return ReflectionProperty
	 */
	private function billing_api_prop( string $prop ): ReflectionProperty {
		$ref = new ReflectionProperty( WC_Reepay_Subscription_API::get_instance(), $prop );
		$ref->setAccessible( true );

		return $ref;
	}

	/**
	 * Set a private property of the Frisbii Billing API client; tear_down() puts the original back.
	 *
	 * @param string $prop  Property name.
	 * @param mixed  $value New value.
	 */
	private function set_billing_api_prop( string $prop, $value ) {
		$ref = $this->billing_api_prop( $prop );

		if ( ! array_key_exists( $prop, $this->original_api_props ) ) {
			$this->original_api_props[ $prop ] = $ref->getValue( WC_Reepay_Subscription_API::get_instance() );
		}

		$ref->setValue( WC_Reepay_Subscription_API::get_instance(), $value );
	}

	/**
	 * Answer Frisbii Billing's API calls (wp_remote_request) with fixed JSON per endpoint.
	 *
	 * @param array $responses Response bodies keyed by URL ending, e.g. 'invoice/inv-1'.
	 */
	private function fake_frisbii_api( array $responses ) {
		$this->api_filter = function ( $preempt, $args, $url ) use ( $responses ) {
			foreach ( $responses as $endpoint => $body ) {
				if ( str_ends_with( $url, $endpoint ) ) {
					return array(
						'headers'  => array(),
						'body'     => wp_json_encode( $body ),
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies'  => array(),
					);
				}
			}

			return $preempt;
		};
		add_filter( 'pre_http_request', $this->api_filter, 10, 3 );

		$this->set_billing_api_prop( 'private_key_test', 'test-key-reepay' );
		$this->set_billing_api_prop( 'test_mode', true );
	}

	/**
	 * A currency that is not the store currency, so the order and the store differ.
	 *
	 * @return string
	 */
	private function other_currency(): string {
		return 'EUR' === get_woocommerce_currency() ? 'DKK' : 'EUR';
	}

	/**
	 * Render the order overview for the current test order.
	 *
	 * @return string
	 */
	private function render_order_details(): string {
		return reepay()->get_template(
			'checkout/order-details.php',
			array( 'order' => $this->order_generator->order() ),
			true
		);
	}

	/**
	 * The "Total" of an order in another currency than the store's shows the order currency.
	 */
	public function test_total_uses_order_currency() {
		$currency = $this->other_currency();
		$this->order_generator->set_props(
			array(
				'currency' => $currency,
				'total'    => 12.5,
			)
		);

		$output = $this->render_order_details();

		$this->assertStringContainsString( get_woocommerce_currency_symbol( $currency ), $output );
		$this->assertStringNotContainsString( get_woocommerce_currency_symbol( get_woocommerce_currency() ), $output );
	}

	/**
	 * A zero-total order shows the "_real_total" meta, also in the order currency.
	 */
	public function test_real_total_uses_order_currency() {
		$currency = $this->other_currency();
		$this->order_generator->set_props(
			array(
				'currency' => $currency,
				'total'    => 0,
			)
		);
		$this->order_generator->set_meta( '_real_total', 7.25 );

		$output = $this->render_order_details();

		$this->assertStringContainsString( get_woocommerce_currency_symbol( $currency ), $output );
		$this->assertStringNotContainsString( get_woocommerce_currency_symbol( get_woocommerce_currency() ), $output );
	}

	/**
	 * A prorated Frisbii Billing subscription shows "Paid for partial period" and "Successively per period"
	 * in the order currency.
	 */
	public function test_prorated_amounts_use_order_currency() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );

		$currency = $this->other_currency();
		$this->order_generator->set_props(
			array(
				'currency'       => $currency,
				'payment_method' => reepay()->gateways()->checkout()->id,
			)
		);
		$this->order_generator->add_product(
			'rp_sub',
			array(
				'_reepay_subscription_schedule_type' => 'interval',
				'_reepay_subscription_interval'      => array( 'period' => 'bill_prorated' ),
			)
		);
		$this->order_generator->set_meta( '_reepay_order', 'inv-prorated' );

		$this->fake_frisbii_api(
			array(
				'invoice/inv-prorated'       => array(
					'plan'         => 'plan-prorated',
					'subscription' => 'sub-prorated',
					'amount'       => 4250,
				),
				'plan/plan-prorated/current' => array( 'partial_proration_days' => false ),
				'subscription/sub-prorated/next_invoice_preview' => array( 'amount' => 9900 ),
			)
		);

		$output = $this->render_order_details();

		$this->assertStringContainsString( 'Paid for partial period:', $output, 'Prorated branch rendered' );
		$this->assertSame( 2, substr_count( $output, get_woocommerce_currency_symbol( $currency ) ), 'Both prorated amounts in the order currency' );
		$this->assertStringNotContainsString( get_woocommerce_currency_symbol( get_woocommerce_currency() ), $output );
	}
}
