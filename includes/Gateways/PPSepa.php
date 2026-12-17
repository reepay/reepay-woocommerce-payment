<?php
/**
 * PPSepa gateway
 *
 * @package Reepay\Checkout\Gateways
 */

namespace Reepay\Checkout\Gateways;

use Reepay\Checkout\Frontend\Assets;
use Reepay\Checkout\Utils\MetaField;
use WC_Order;

defined( 'ABSPATH' ) || exit();

/**
 * Class PPSepa
 *
 * @package Reepay\Checkout\Gateways
 */
class PPSepa extends ReepayGateway {
	/**
	 * Gateway ID.
	 */
	public const ID = 'reepay_pp_sepa';

	/**
	 * Provider: SEPA Direct Debit through PPRO (default).
	 */
	const PROVIDER_PPRO = 'ppro';

	/**
	 * Provider: SEPA Direct Debit through EBICS (merchant's own bank link, recurring only).
	 */
	const PROVIDER_EBICS = 'ebics';

	/**
	 * Frisbii payment method sent for each provider.
	 */
	const PROVIDER_PAYMENT_METHODS = array(
		self::PROVIDER_PPRO  => 'pp_sepa',
		self::PROVIDER_EBICS => 'sepa_ebics',
	);

	/**
	 * Frisbii agreement type that makes each provider active (types from GET /v1/agreement).
	 */
	const PROVIDER_AGREEMENT_NEEDLES = array(
		self::PROVIDER_PPRO  => 'pp_sepa',
		self::PROVIDER_EBICS => 'sepa_ebics',
	);

	/**
	 * Logos
	 *
	 * @var array
	 */
	public array $logos = array(
		'sepa',
	);

	/**
	 * Payment methods.
	 *
	 * @var array
	 */
	public array $payment_methods = array(
		'pp_sepa',
	);

	/**
	 * PPSepa constructor.
	 */
	public function __construct() {
		$this->id                   = self::ID;
		$this->has_fields           = true;
		$this->method_title         = __( 'Frisbii Pay - SEPA Direct Debit', 'reepay-checkout-gateway' );
		$this->supports             = array(
			'products',
			'refunds',
			'add_payment_method',
			'tokenization',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
			'multiple_subscriptions',
		);
		$this->logos                = array( 'sepa' );
		$this->supported_currencies = array( 'EUR' );

		parent::__construct();

		$this->apply_parent_settings();

		$this->payment_methods = array( self::PROVIDER_PAYMENT_METHODS[ $this->get_provider() ] );

		add_action( 'wp_ajax_reepay_card_store_' . $this->id, array( $this, 'reepay_card_store' ) );
		add_action( 'wp_ajax_nopriv_reepay_card_store_' . $this->id, array( $this, 'reepay_card_store' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'exclude_payment_gateway_based_on_currency' ) );
	}

	/**
	 * Initialise settings form fields: the shared gateway fields plus the SEPA provider.
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$this->form_fields['provider'] = array(
			'title'       => __( 'Provider', 'reepay-checkout-gateway' ),
			'type'        => 'select',
			'options'     => array(
				self::PROVIDER_PPRO  => __( 'PPRO', 'reepay-checkout-gateway' ),
				self::PROVIDER_EBICS => __( 'EBICS', 'reepay-checkout-gateway' ),
			),
			'default'     => self::PROVIDER_PPRO,
			'description' => __( 'EBICS only works for subscription/recurring orders, not one-off orders.', 'reepay-checkout-gateway' ),
			'desc_tip'    => false,
		);
	}

	/**
	 * Get the selected SEPA provider.
	 *
	 * Reads the stored option directly instead of $this->get_option(): the parent constructor
	 * builds the form fields (and checks the agreement status) before the settings are loaded,
	 * and get_option() would load them by building the form fields again.
	 *
	 * @return string One of self::PROVIDER_PPRO or self::PROVIDER_EBICS.
	 */
	public function get_provider(): string {
		$settings = get_option( 'woocommerce_' . $this->id . '_settings', array() );
		$provider = is_array( $settings ) ? ( $settings['provider'] ?? '' ) : '';

		return is_string( $provider ) && isset( self::PROVIDER_PAYMENT_METHODS[ $provider ] ) ? $provider : self::PROVIDER_PPRO;
	}

	/**
	 * Check if EBICS is the selected SEPA provider.
	 *
	 * @return bool
	 */
	public function is_ebics(): bool {
		return self::PROVIDER_EBICS === $this->get_provider();
	}

	/**
	 * Check if the selected provider has an active agreement in Frisbii.
	 *
	 * The parent matches the gateway ID ("pp_sepa"), which an EBICS agreement ("sepa_ebics") never contains.
	 *
	 * @return bool
	 */
	public function check_is_active(): bool {
		$agreements = get_transient( 'gateways_reepay' );
		if ( empty( $agreements ) ) {
			$agreements = reepay()->api( $this )->request( 'GET', 'https://api.reepay.com/v1/agreement?only_active=true' );
			set_transient( 'gateways_reepay', $agreements, 5 );
		}

		$provider        = $this->get_provider();
		$agreement_types = ! empty( $agreements ) && is_array( $agreements ) ? array_column( $agreements, 'type' ) : array();
		$is_active       = false;

		foreach ( $agreement_types as $type ) {
			if ( is_string( $type ) && stripos( $type, self::PROVIDER_AGREEMENT_NEEDLES[ $provider ] ) !== false ) {
				$is_active = true;
				break;
			}
		}

		if ( $this->is_gateway_settings_page() ) {
			$this->log_debug(
				array(
					'source'          => 'pp_sepa_check_is_active',
					'provider'        => $provider,
					'agreement_types' => $agreement_types,
					'is_active'       => $is_active,
				)
			);
		}

		return $is_active;
	}

	/**
	 * Save the settings, then rebuild the form so the page shown after saving reflects the
	 * agreement of the provider just saved.
	 *
	 * @return bool Whether the settings were saved.
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		$this->init_form_fields();

		return $saved;
	}

	/**
	 * EBICS only supports recurring payments, so with EBICS the gateway is offered only when
	 * everything being paid is a Frisbii Billing subscription.
	 *
	 * Uses the cart rather than is_checkout(): Blocks checkout asks through the Store API,
	 * where is_checkout() is false.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		global $wp;

		if ( ! parent::is_available() ) {
			return false;
		}

		if ( ! $this->is_ebics() ) {
			return true;
		}

		if ( is_add_payment_method_page() ) {
			return false;
		}

		if ( is_checkout_pay_page() ) {
			// Read the order ID where WooCommerce does (is_checkout_pay_page(), pay_action()).
			$order = wc_get_order( absint( $wp->query_vars['order-pay'] ?? 0 ) );

			return $order instanceof WC_Order && $this->order_has_only_frisbii_subscriptions( $order );
		}

		$cart = WC()->cart;

		return $cart && ! $cart->is_empty() && wcr_cart_only_reepay_subscriptions();
	}

	/**
	 * Check if every item of an order is a Frisbii Billing subscription product.
	 *
	 * @param WC_Order $order Order to check.
	 *
	 * @return bool False for an order without items.
	 */
	public function order_has_only_frisbii_subscriptions( WC_Order $order ): bool {
		$items = $order->get_items();

		if ( empty( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			$product = $item->get_product();

			if ( ! $product || ! wcr_is_subscription_product( $product ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * If There are no payment fields show the description if set.
	 *
	 * @return void
	 */
	public function payment_fields() {
		parent::payment_fields();

		$this->tokenization_script();

		// Don't show saved cards if there are age restricted products in the cart.
		if ( ! $this->has_age_restricted_products_in_cart() ) {
			$this->saved_payment_methods();
		}

		$this->save_payment_method_checkbox();
	}

	/**
	 * Check if there are age restricted products in the cart
	 *
	 * @return bool True if there are age restricted products in cart
	 */
	private function has_age_restricted_products_in_cart(): bool {
		// On the order-pay page this checks the order being paid, as process_payment() does.
		return MetaField::checkout_requires_age_verification();
	}
}
