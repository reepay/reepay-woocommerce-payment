<?php
/**
 * Class PPSepaTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Gateways\PPSepa;
use Reepay\Checkout\Tests\Helpers\PLUGINS_STATE;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * PPSepaTest.
 *
 * Covers the SEPA "Provider" setting (BWPM-358): PPRO sends pp_sepa, EBICS sends sepa_ebics.
 */
class PPSepaTest extends Reepay_UnitTestCase {

	/**
	 * Option name holding the SEPA gateway settings.
	 */
	const SETTINGS_OPTION = 'woocommerce_reepay_pp_sepa_settings';

	/**
	 * Runs before each test.
	 */
	public function set_up() {
		parent::set_up();

		// check_is_active() caches the agreements for a few seconds.
		delete_transient( 'gateways_reepay' );
	}

	/**
	 * Runs after each test.
	 */
	public function tear_down() {
		global $wp;

		delete_option( self::SETTINGS_OPTION );
		delete_option( 'woocommerce_myaccount_page_id' );
		delete_transient( 'gateways_reepay' );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		unset( $wp->query_vars['order-pay'], $wp->query_vars['add-payment-method'] );
		unset( $_GET['tab'], $_GET['section'], $_POST['woocommerce_reepay_pp_sepa_provider'] );

		parent::tear_down();
	}

	/**
	 * Let the Frisbii API return active agreements of the given types.
	 *
	 * @param string ...$types Agreement types.
	 */
	private function mock_agreements( string ...$types ) {
		$this->api_mock->method( 'request' )->willReturn(
			array_map(
				function ( $type ) {
					return array( 'type' => $type );
				},
				$types
			)
		);
	}

	/**
	 * Simulate the order-pay page for an order, the way WooCommerce detects it.
	 *
	 * @param int $order_id Order being paid.
	 */
	private function go_to_order_pay_page( int $order_id ) {
		global $wp;

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		$wp->query_vars['order-pay'] = $order_id;
	}

	/**
	 * Store the SEPA gateway settings with an optional provider.
	 *
	 * @param string|null $provider Provider value, or null to simulate an existing install without the key.
	 */
	private function set_provider( ?string $provider ) {
		$settings = array(
			'enabled' => 'yes',
		);

		if ( null !== $provider ) {
			$settings['provider'] = $provider;
		}

		update_option( self::SETTINGS_OPTION, $settings );
	}

	/**
	 * AC1: an existing install without a provider setting keeps PPRO and sends pp_sepa.
	 */
	public function test_default_provider_is_ppro_for_existing_install() {
		$this->set_provider( null );

		$gateway = new PPSepa();

		$this->assertSame( 'ppro', $gateway->get_provider() );
		$this->assertSame( array( 'pp_sepa' ), $gateway->payment_methods );
	}

	/**
	 * AC2: EBICS sends sepa_ebics.
	 */
	public function test_ebics_provider_sends_sepa_ebics() {
		$this->set_provider( 'ebics' );

		$gateway = new PPSepa();

		$this->assertSame( array( 'sepa_ebics' ), $gateway->payment_methods );
		$this->assertTrue( $gateway->is_ebics() );
	}

	/**
	 * An unknown stored provider value falls back to PPRO, never an empty payment_methods.
	 */
	public function test_unknown_provider_falls_back_to_ppro() {
		$this->set_provider( 'stripe' );

		$gateway = new PPSepa();

		$this->assertSame( 'ppro', $gateway->get_provider() );
		$this->assertSame( array( 'pp_sepa' ), $gateway->payment_methods );
		$this->assertFalse( $gateway->is_ebics() );
	}

	/**
	 * The provider is read from the stored option, not from loaded settings.
	 *
	 * Guards against recursion: the parent constructor builds the form fields (which check the
	 * agreement status) before the settings are loaded.
	 */
	public function test_get_provider_reads_raw_option_without_settings_loaded() {
		$this->set_provider( null );
		$gateway = new PPSepa();

		$this->set_provider( 'ebics' );
		$gateway->settings    = array();
		$gateway->form_fields = array();

		$this->assertSame( 'ebics', $gateway->get_provider() );
		// Must not load settings (which would rebuild the form fields and could recurse).
		$this->assertSame( array(), $gateway->settings );
		$this->assertSame( array(), $gateway->form_fields );
	}

	/**
	 * AC3: the Provider dropdown is the last field, after Description, with the required options and caption.
	 */
	public function test_provider_field_is_last_and_configured() {
		$fields = ( new PPSepa() )->get_form_fields();
		$keys   = array_keys( $fields );

		$this->assertSame( 'provider', array_key_last( $fields ) );
		$this->assertSame( 'description', $keys[ count( $keys ) - 2 ] );
		$this->assertSame( 'select', $fields['provider']['type'] );
		$this->assertSame( 'Provider', $fields['provider']['title'] );
		$this->assertSame( 'ppro', $fields['provider']['default'] );
		$this->assertSame(
			array(
				'ppro'  => 'PPRO',
				'ebics' => 'EBICS',
			),
			$fields['provider']['options']
		);
		$this->assertSame(
			'EBICS only works for subscription/recurring orders, not one-off orders.',
			$fields['provider']['description']
		);
	}

	/**
	 * Build an enabled SEPA gateway with the given provider.
	 *
	 * @param string $provider Provider value.
	 *
	 * @return PPSepa
	 */
	private function gateway( string $provider ): PPSepa {
		$this->set_provider( $provider );

		$gateway          = new PPSepa();
		$gateway->enabled = 'yes';

		return $gateway;
	}

	/**
	 * AC1: PPRO keeps SEPA available for one-off carts, as before.
	 */
	public function test_ppro_available_for_simple_cart() {
		$this->cart_generator->new_cart( 'simple' );

		$this->assertTrue( $this->gateway( 'ppro' )->is_available() );
	}

	/**
	 * AC4: EBICS is not offered for a cart with only regular products.
	 */
	public function test_ebics_hidden_for_simple_cart() {
		$this->cart_generator->new_cart( 'simple' );

		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * AC2: EBICS is offered for a cart with only Frisbii Billing subscription products.
	 */
	public function test_ebics_available_for_rp_sub_only_cart() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->cart_generator->new_cart( 'rp_sub' );

		$this->assertTrue( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * EBICS is not offered when a regular product is mixed with a subscription.
	 */
	public function test_ebics_hidden_for_mixed_cart() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->cart_generator->new_cart( array( 'rp_sub', 'simple' ) );

		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * EBICS is only for Frisbii Billing subscriptions, not WooCommerce Subscriptions products.
	 */
	public function test_ebics_hidden_for_woo_sub_only_cart() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'woo_sub' );
		$this->cart_generator->new_cart( 'woo_sub' );

		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * An empty cart counts as "only Frisbii Billing products" in Frisbii Billing, so it must be checked separately.
	 */
	public function test_ebics_hidden_for_empty_cart() {
		$this->cart_generator->new_cart( array() );

		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * Blocks checkout asks through the Store API, where is_checkout() is false: the rule must use the cart.
	 */
	public function test_ebics_available_for_rp_sub_cart_outside_checkout_page() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->cart_generator->new_cart( 'rp_sub' );

		$this->assertFalse( is_checkout() );
		$this->assertTrue( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * A disabled gateway stays unavailable whatever the cart holds.
	 */
	public function test_ebics_hidden_when_gateway_disabled() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->cart_generator->new_cart( 'rp_sub' );

		$gateway          = $this->gateway( 'ebics' );
		$gateway->enabled = 'no';

		$this->assertFalse( $gateway->is_available() );
	}

	/**
	 * Order-pay page: an order with only Frisbii Billing subscription items qualifies.
	 */
	public function test_order_has_only_frisbii_subscriptions() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->order_generator->add_product( 'rp_sub' );

		$this->assertTrue( $this->gateway( 'ebics' )->order_has_only_frisbii_subscriptions( $this->order_generator->order() ) );
	}

	/**
	 * Order-pay page: an order with a regular product does not qualify.
	 */
	public function test_order_with_simple_item_is_not_only_frisbii_subscriptions() {
		$this->order_generator->add_product( 'simple' );

		$this->assertFalse( $this->gateway( 'ebics' )->order_has_only_frisbii_subscriptions( $this->order_generator->order() ) );
	}

	/**
	 * Order-pay page: EBICS is offered for a subscription order, judged by the order, not the cart.
	 */
	public function test_ebics_available_on_order_pay_page_for_subscription_order() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->order_generator->add_product( 'rp_sub' );
		$this->order_generator->order()->save();
		$this->cart_generator->new_cart( 'simple' );

		$this->go_to_order_pay_page( $this->order_generator->order()->get_id() );

		$this->assertTrue( is_checkout_pay_page() );
		$this->assertTrue( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * Order-pay page: an order with a regular product hides EBICS, even if the cart holds a subscription.
	 */
	public function test_ebics_hidden_on_order_pay_page_for_simple_order() {
		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->order_generator->add_product( 'simple' );
		$this->order_generator->order()->save();
		$this->cart_generator->new_cart( 'rp_sub' );

		$this->go_to_order_pay_page( $this->order_generator->order()->get_id() );

		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
	}

	/**
	 * My account → Add payment method: EBICS can't add a stand-alone mandate, so SEPA is hidden there,
	 * even when the cart holds only a subscription.
	 */
	public function test_ebics_hidden_on_add_payment_method_page() {
		global $wp;

		PLUGINS_STATE::maybe_skip_test_by_product_type( 'rp_sub' );
		$this->cart_generator->new_cart( 'rp_sub' );

		$myaccount_page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'My account',
			)
		);
		update_option( 'woocommerce_myaccount_page_id', $myaccount_page );
		$this->go_to( get_permalink( $myaccount_page ) );
		$wp->query_vars['add-payment-method'] = '';

		$this->assertTrue( is_add_payment_method_page() );
		$this->assertFalse( $this->gateway( 'ebics' )->is_available() );
		$this->assertTrue( $this->gateway( 'ppro' )->is_available(), 'PPRO keeps SEPA on the add payment method page' );
	}

	/**
	 * Order-pay page: an order without items does not qualify.
	 */
	public function test_order_without_items_is_not_only_frisbii_subscriptions() {
		$this->assertFalse( $this->gateway( 'ebics' )->order_has_only_frisbii_subscriptions( $this->order_generator->order() ) );
	}

	/**
	 * Status in Frisbii Pay: PPRO is active with a pp_sepa agreement.
	 */
	public function test_ppro_active_with_pp_sepa_agreement() {
		$this->mock_agreements( 'pp_sepa' );

		$this->assertTrue( $this->gateway( 'ppro' )->check_is_active() );
	}

	/**
	 * Status in Frisbii Pay: an EBICS agreement alone does not make PPRO active.
	 */
	public function test_ppro_inactive_with_only_ebics_agreement() {
		$this->mock_agreements( 'sepa_ebics' );

		$this->assertFalse( $this->gateway( 'ppro' )->check_is_active() );
	}

	/**
	 * Status in Frisbii Pay: EBICS is active with a sepa_ebics agreement.
	 */
	public function test_ebics_active_with_ebics_agreement() {
		$this->mock_agreements( 'card', 'sepa_ebics' );

		$this->assertTrue( $this->gateway( 'ebics' )->check_is_active() );
	}

	/**
	 * Status in Frisbii Pay: a PPRO agreement alone does not make EBICS active.
	 */
	public function test_ebics_inactive_with_only_ppro_agreement() {
		$this->mock_agreements( 'pp_sepa' );

		$this->assertFalse( $this->gateway( 'ebics' )->check_is_active() );
	}

	/**
	 * Status in Frisbii Pay: an API error means inactive.
	 */
	public function test_inactive_on_api_error() {
		$this->api_mock->method( 'request' )->willReturn( new WP_Error( 'http', 'Request failed' ) );

		$this->assertFalse( $this->gateway( 'ppro' )->check_is_active() );
		$this->assertFalse( $this->gateway( 'ebics' )->check_is_active() );
	}

	/**
	 * Saving a new provider rebuilds the settings form, so the page shown after Save locks or
	 * unlocks "Enable" for the agreement of the provider just saved.
	 */
	public function test_form_fields_rebuilt_after_save() {
		$this->mock_agreements( 'sepa_ebics' );
		$_GET['tab']     = 'checkout';
		$_GET['section'] = PPSepa::ID;

		$gateway = $this->gateway( 'ppro' );
		$this->assertTrue( $gateway->get_form_fields()['enabled']['disabled'], 'PPRO has no agreement, so Enable is locked' );

		$_POST['woocommerce_reepay_pp_sepa_provider'] = 'ebics';
		$gateway->process_admin_options();

		$this->assertSame( 'ebics', $gateway->get_provider() );
		$this->assertArrayHasKey( 'provider', $gateway->get_form_fields() );
		$this->assertFalse( $gateway->get_form_fields()['enabled']['disabled'], 'EBICS has an agreement, so Enable is unlocked' );
	}
}
