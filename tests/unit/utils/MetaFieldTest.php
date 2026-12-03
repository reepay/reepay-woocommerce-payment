<?php
/**
 * Class MetaFieldTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;
use Reepay\Checkout\Utils\MetaField;

/**
 * MetaFieldTest.
 *
 * @covers \Reepay\Checkout\Utils\MetaField
 * @group utils_meta_field
 */
class MetaFieldTest extends Reepay_UnitTestCase {

	// -------------------------------------------------------------------------
	// is_age_verification_enabled
	// -------------------------------------------------------------------------

	/**
	 * Test @see MetaField::is_age_verification_enabled returns true when meta is 'yes'.
	 */
	public function test_is_age_verification_enabled_true() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );

		$this->assertTrue( MetaField::is_age_verification_enabled( $product_id ) );
	}

	/**
	 * Test @see MetaField::is_age_verification_enabled returns false when meta is not set.
	 */
	public function test_is_age_verification_enabled_false() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		// No meta set.

		$this->assertFalse( MetaField::is_age_verification_enabled( $product_id ) );
	}

	// -------------------------------------------------------------------------
	// get_minimum_age
	// -------------------------------------------------------------------------

	/**
	 * Test @see MetaField::get_minimum_age returns integer when meta is set.
	 */
	public function test_get_minimum_age_set() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		update_post_meta( $product_id, '_reepay_minimum_age', '18' );

		$this->assertSame( 18, MetaField::get_minimum_age( $product_id ) );
	}

	/**
	 * Test @see MetaField::get_minimum_age returns null when meta is not set.
	 */
	public function test_get_minimum_age_not_set() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();

		$this->assertNull( MetaField::get_minimum_age( $product_id ) );
	}

	// -------------------------------------------------------------------------
	// is_global_age_verification_enabled
	// -------------------------------------------------------------------------

	/**
	 * Test @see MetaField::is_global_age_verification_enabled returns true when WP option is 'yes'.
	 */
	public function test_is_global_age_verification_enabled_true() {
		update_option(
			'woocommerce_reepay_checkout_settings',
			array( 'age_verification' => 'yes' )
		);

		$this->assertTrue( MetaField::is_global_age_verification_enabled() );
	}

	/**
	 * Test @see MetaField::is_global_age_verification_enabled returns false when WP option is not 'yes'.
	 */
	public function test_is_global_age_verification_enabled_false() {
		update_option(
			'woocommerce_reepay_checkout_settings',
			array( 'age_verification' => 'no' )
		);

		$this->assertFalse( MetaField::is_global_age_verification_enabled() );
	}

	// -------------------------------------------------------------------------
	// validate_age_verification
	// -------------------------------------------------------------------------

	/**
	 * Test @see MetaField::validate_age_verification returns empty array for a valid product.
	 */
	public function test_validate_age_verification_valid() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );
		update_post_meta( $product_id, '_reepay_minimum_age', '18' );

		$errors = MetaField::validate_age_verification( $product_id );

		$this->assertIsArray( $errors );
		$this->assertEmpty( $errors );
	}

	/**
	 * Test @see MetaField::validate_age_verification returns errors when age is enabled but minimum age is missing.
	 */
	public function test_validate_age_verification_missing_minimum_age() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );
		// No minimum age set.

		$errors = MetaField::validate_age_verification( $product_id );

		$this->assertIsArray( $errors );
		$this->assertNotEmpty( $errors );
	}

	/**
	 * Test @see MetaField::validate_age_verification returns errors when minimum age is not in allowed options.
	 */
	public function test_validate_age_verification_invalid_age() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );
		update_post_meta( $product_id, '_reepay_minimum_age', '99' ); // not in allowed options.

		$errors = MetaField::validate_age_verification( $product_id );

		$this->assertIsArray( $errors );
		$this->assertNotEmpty( $errors );
	}

	/**
	 * Test @see MetaField::validate_age_verification returns empty array when age verification is disabled.
	 */
	public function test_validate_age_verification_disabled() {
		$product_id = self::$product_generator->generate( 'simple' )->get_id();
		// Age verification not enabled, so no errors regardless.

		$errors = MetaField::validate_age_verification( $product_id );

		$this->assertIsArray( $errors );
		$this->assertEmpty( $errors );
	}

	// -------------------------------------------------------------------------
	// Order based age verification (RWP-03)
	// -------------------------------------------------------------------------

	/**
	 * Turn the global Age Verification setting on or off, keeping the other gateway settings.
	 *
	 * @param bool $enabled Whether age verification is enabled.
	 */
	private function set_global_age_verification( bool $enabled ) {
		$settings                     = (array) get_option( 'woocommerce_reepay_checkout_settings', array() );
		$settings['age_verification'] = $enabled ? 'yes' : 'no';
		update_option( 'woocommerce_reepay_checkout_settings', $settings );
	}

	/**
	 * Add a product to the generated order.
	 *
	 * @param int|null $minimum_age Minimum age for the product, or null for an unrestricted product.
	 */
	private function add_order_product( ?int $minimum_age ) {
		$product_id = self::$product_generator->generate( 'simple', array( 'regular_price' => '10' ) )->get_id();
		if ( null !== $minimum_age ) {
			update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );
			update_post_meta( $product_id, '_reepay_minimum_age', (string) $minimum_age );
		}

		$this->order_generator->order()->add_product( wc_get_product( $product_id ), 1 );
		$this->order_generator->order()->save();
	}

	/**
	 * The requirement is read from the order, also when the cart is empty.
	 */
	public function test_order_requires_age_verification_with_empty_cart() {
		$this->set_global_age_verification( true );
		$this->add_order_product( 18 );
		$this->cart_generator->replace_global_cart();

		$order = $this->order_generator->order();

		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertTrue( MetaField::order_requires_age_verification( $order ) );
		$this->assertSame( 18, MetaField::get_order_maximum_age( $order ) );
	}

	/**
	 * The highest minimum age of the order's products is used.
	 */
	public function test_get_order_maximum_age_uses_highest_age() {
		$this->set_global_age_verification( true );
		$this->add_order_product( 16 );
		$this->add_order_product( 18 );
		$this->add_order_product( null );

		$this->assertSame( 18, MetaField::get_order_maximum_age( $this->order_generator->order() ) );
	}

	/**
	 * An order without restricted products needs no age verification.
	 */
	public function test_order_without_restricted_products_needs_no_age_verification() {
		$this->set_global_age_verification( true );
		$this->add_order_product( null );

		$order = $this->order_generator->order();

		$this->assertFalse( MetaField::order_requires_age_verification( $order ) );
		$this->assertNull( MetaField::get_order_maximum_age( $order ) );
	}

	/**
	 * Restricted products need no age verification when the global setting is off.
	 */
	public function test_order_requires_no_age_verification_when_global_setting_is_off() {
		$this->set_global_age_verification( false );
		$this->add_order_product( 18 );

		$this->assertFalse( MetaField::order_requires_age_verification( $this->order_generator->order() ) );
	}

	/**
	 * A product with age verification enabled but no minimum age set is not restricted,
	 * the same as the cart based check.
	 */
	public function test_order_product_without_minimum_age_is_not_restricted() {
		$this->set_global_age_verification( true );
		$product_id = self::$product_generator->generate( 'simple', array( 'regular_price' => '10' ) )->get_id();
		update_post_meta( $product_id, '_reepay_enable_age_verification', 'yes' );
		$this->order_generator->order()->add_product( wc_get_product( $product_id ), 1 );
		$this->order_generator->order()->save();

		$this->assertFalse( MetaField::order_requires_age_verification( $this->order_generator->order() ) );
	}
}
