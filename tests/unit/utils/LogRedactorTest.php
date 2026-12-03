<?php
/**
 * Class LogRedactorTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;
use Reepay\Checkout\Utils\LogRedactor;

/**
 * LogRedactorTest.
 *
 * @covers \Reepay\Checkout\Utils\LogRedactor
 * @group utils_log_redactor
 */
class LogRedactorTest extends Reepay_UnitTestCase {

	/**
	 * Keys that must be masked.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function sensitive_key_provider(): array {
		return array(
			'secret'           => array( 'secret' ),
			'webhook_secret'   => array( 'webhook_secret' ),
			'password'         => array( 'password' ),
			'passwd'           => array( 'db_passwd' ),
			'authorization'    => array( 'Authorization' ),
			'token'            => array( 'access_token' ),
			'private_key'      => array( 'private_key_test' ),
			'api_key'          => array( 'api_key' ),
			'key exact'        => array( 'key' ),
			'username exact'   => array( 'username' ),
			'auth exact'       => array( 'auth' ),
			'mixed case'       => array( 'WebHook_SECRET' ),
			'mixed case exact' => array( 'UserName' ),
		);
	}

	/**
	 * Test @see LogRedactor::is_sensitive_key flags credential keys.
	 *
	 * @dataProvider sensitive_key_provider
	 *
	 * @param string $key key name.
	 */
	public function test_is_sensitive_key_true( string $key ) {
		$this->assertTrue( LogRedactor::is_sensitive_key( $key ) );
	}

	/**
	 * Keys that must be kept.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function plain_key_provider(): array {
		return array(
			'urls'        => array( 'urls' ),
			'event_types' => array( 'event_types' ),
			'handle'      => array( 'handle' ),
			'state'       => array( 'state' ),
			'amount'      => array( 'amount' ),
			'keyword'     => array( 'keyword' ),
			'author'      => array( 'author' ),
			'int key'     => array( 0 ),
		);
	}

	/**
	 * Test @see LogRedactor::is_sensitive_key leaves other keys alone.
	 *
	 * @dataProvider plain_key_provider
	 *
	 * @param mixed $key key name.
	 */
	public function test_is_sensitive_key_false( $key ) {
		$this->assertFalse( LogRedactor::is_sensitive_key( $key ) );
	}

	/**
	 * Test @see LogRedactor::redact masks nested and mixed-case keys and keeps the rest.
	 */
	public function test_redact_masks_nested_keys_and_keeps_others() {
		$input = array(
			'urls'        => array( 'https://example.test/' ),
			'event_types' => array( 'invoice_settled' ),
			'handle'      => 'order-1',
			'Secret'      => 's1',
			'nested'      => array(
				'deeper' => array(
					'PASSWORD' => 'p1',
					'state'    => 'settled',
				),
			),
		);

		$result = LogRedactor::redact( $input );

		$this->assertSame( LogRedactor::MASK, $result['Secret'] );
		$this->assertSame( LogRedactor::MASK, $result['nested']['deeper']['PASSWORD'] );
		$this->assertSame( 'settled', $result['nested']['deeper']['state'] );
		$this->assertSame( $input['urls'], $result['urls'] );
		$this->assertSame( $input['event_types'], $result['event_types'] );
		$this->assertSame( 'order-1', $result['handle'] );
	}

	/**
	 * Test @see LogRedactor::redact masks the whole value when a sensitive key holds an array.
	 */
	public function test_redact_masks_array_value_of_sensitive_key() {
		$result = LogRedactor::redact(
			array(
				'auth' => array(
					'username' => 'u1',
					'password' => 'p1',
				),
			)
		);

		$this->assertSame( array( 'auth' => LogRedactor::MASK ), $result );
	}

	/**
	 * Test @see LogRedactor::redact returns scalars unchanged.
	 */
	public function test_redact_returns_scalar_unchanged() {
		$this->assertSame( 'plain', LogRedactor::redact( 'plain' ) );
	}

	/**
	 * Test @see LogRedactor::redact_json masks keys in a JSON object body.
	 */
	public function test_redact_json_masks_json_body() {
		$body = wp_json_encode(
			array(
				'urls'     => array( 'https://example.test/' ),
				'secret'   => 's1',
				'username' => 'u1',
				'password' => 'p1',
			)
		);

		$result = LogRedactor::redact_json( $body );

		$this->assertStringNotContainsString( 's1', $result );
		$this->assertStringNotContainsString( 'u1', $result );
		$this->assertStringNotContainsString( 'p1', $result );
		$this->assertStringContainsString( 'example.test', $result );
		$this->assertStringContainsString( LogRedactor::MASK, $result );
	}

	/**
	 * Test @see LogRedactor::redact_json leaves a body without sensitive data unchanged.
	 */
	public function test_redact_json_keeps_plain_body() {
		$body = '{"handle":"order-1","state":"settled"}';

		$this->assertSame( $body, LogRedactor::redact_json( $body ) );
	}

	/**
	 * Test @see LogRedactor::redact_json replaces a non-JSON body that mentions a credential.
	 *
	 * @testWith ["secret=abc123"]
	 *           ["<error>bad Password</error>"]
	 *
	 * @param string $body raw body.
	 */
	public function test_redact_json_masks_non_json_body_with_credential( string $body ) {
		$this->assertSame( LogRedactor::MASK, LogRedactor::redact_json( $body ) );
	}

	/**
	 * Test @see LogRedactor::redact_json keeps a non-JSON body without a credential word.
	 */
	public function test_redact_json_keeps_plain_non_json_body() {
		$this->assertSame( 'Bad Gateway', LogRedactor::redact_json( 'Bad Gateway' ) );
	}

	// -----------------------------------------------------------------------
	// Personal data and order keys (RWP-04)
	// -----------------------------------------------------------------------

	/**
	 * Charge session parameters as built by the gateway, with personal data and the order key.
	 *
	 * @return array
	 */
	private function session_params(): array {
		$customer = array(
			'test'        => true,
			'handle'      => 'cust-42',
			'email'       => 'jane@example.com',
			'address'     => 'Privatvej 7',
			'address2'    => '2. th',
			'city'        => 'Copenhagen',
			'phone'       => '+4512345678',
			'company'     => 'Jane ApS',
			'vat'         => 'DK12345678',
			'first_name'  => 'Jane',
			'last_name'   => 'Doe',
			'postal_code' => '1000',
		);

		return array(
			'order'      => array(
				'handle'           => 'order-42',
				'amount'           => 2000,
				'currency'         => 'DKK',
				'customer'         => $customer,
				'billing_address'  => $customer + array( 'country' => 'DK' ),
				'shipping_address' => $customer + array( 'country' => 'DK' ),
			),
			'accept_url' => 'https://shop.test/checkout/order-received/42/?key=wc_order_AbC123xyz',
			'cancel_url' => 'https://shop.test/cart/?cancel_order=true&amp;order=wc_order_AbC123xyz&amp;order_id=42&amp;redirect&amp;_wpnonce=a2987212de',
		);
	}

	/**
	 * Test @see LogRedactor::remove_personal_data masks personal data at any depth and keeps
	 * the technical fields support needs.
	 */
	public function test_remove_personal_data_masks_customer_and_addresses() {
		$result = LogRedactor::remove_personal_data( $this->session_params() );
		$text   = print_r( $result, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		foreach ( array( 'jane@example.com', 'Privatvej 7', '2. th', 'Copenhagen', '+4512345678', 'Jane ApS', 'DK12345678', 'Jane', 'Doe', '1000' ) as $value ) {
			$this->assertStringNotContainsString( $value, $text, "Personal data '$value' must not be logged" );
		}

		$this->assertSame( 'order-42', $result['order']['handle'] );
		$this->assertSame( 2000, $result['order']['amount'] );
		$this->assertSame( 'DKK', $result['order']['currency'] );
		$this->assertSame( 'cust-42', $result['order']['customer']['handle'] );
		$this->assertTrue( $result['order']['customer']['test'] );
		$this->assertSame( 'DK', $result['order']['billing_address']['country'] );
		$this->assertSame( LogRedactor::MASK, $result['order']['customer']['email'] );
	}

	/**
	 * Test @see LogRedactor::remove_personal_data masks the order key and nonce in URLs but keeps the URL itself.
	 */
	public function test_remove_personal_data_masks_order_key_and_nonce_in_urls() {
		$result = LogRedactor::remove_personal_data( $this->session_params() );

		$this->assertStringNotContainsString( 'AbC123xyz', $result['accept_url'] );
		$this->assertStringNotContainsString( 'AbC123xyz', $result['cancel_url'] );
		$this->assertStringNotContainsString( 'a2987212de', $result['cancel_url'] );
		$this->assertStringContainsString( 'https://shop.test/checkout/order-received/42/', $result['accept_url'] );
		$this->assertStringContainsString( 'order_id=42', $result['cancel_url'] );
	}

	/**
	 * Test @see LogRedactor::remove_personal_data leaves an empty personal field empty, so the log
	 * still shows that it was not filled in.
	 */
	public function test_remove_personal_data_keeps_empty_values() {
		$result = LogRedactor::remove_personal_data(
			array(
				'company' => '',
				'vat'     => null,
			)
		);

		$this->assertSame( '', $result['company'] );
		$this->assertNull( $result['vat'] );
	}

	/**
	 * Test @see LogRedactor::mask_string masks order keys, nonces and e-mail addresses in free text.
	 *
	 * @testWith ["Redirect #!reepay-pay?rid=cs_1&accept_url=https://shop.test/order-received/42/?key=wc_order_AbC123xyz", "AbC123xyz"]
	 *           ["https://shop.test/wp-admin/admin-ajax.php?action=reepay_finalize&key=wc_order_AbC123xyz&_wpnonce=f00dbeef12", "f00dbeef12"]
	 *           ["Customer e-mail jane.doe+shop@example.co.uk changed", "jane.doe+shop@example.co.uk"]
	 *
	 * @param string $text   free text.
	 * @param string $secret value that must be removed.
	 */
	public function test_mask_string_masks_order_key_nonce_and_email( string $text, string $secret ) {
		$this->assertStringNotContainsString( $secret, LogRedactor::mask_string( $text ) );
	}

	/**
	 * Test @see LogRedactor::mask_string keeps text without personal data or keys unchanged.
	 */
	public function test_mask_string_keeps_plain_text() {
		$text = 'WebHook: Success event type: invoice_authorized order-42';

		$this->assertSame( $text, LogRedactor::mask_string( $text ) );
	}

	/**
	 * Test @see LogRedactor::redact_json also removes personal data from a JSON response body.
	 */
	public function test_redact_json_removes_personal_data() {
		$body = wp_json_encode(
			array(
				'handle'          => 'order-42',
				'billing_address' => array(
					'email'   => 'jane@example.com',
					'phone'   => '+4512345678',
					'country' => 'DK',
				),
			)
		);

		$result = LogRedactor::redact_json( $body );

		$this->assertStringNotContainsString( 'jane@example.com', $result );
		$this->assertStringNotContainsString( '+4512345678', $result );
		$this->assertStringContainsString( 'order-42', $result );
	}

	/**
	 * Create an order with billing and shipping data and one product line, the way a checkout does.
	 *
	 * @return \WC_Order_Item order item that holds its order, as order items do on WooCommerce 11.
	 */
	private function order_item_with_customer_data(): \WC_Order_Item {
		$this->order_generator->set_props(
			array(
				'billing_first_name'  => 'Jane',
				'billing_last_name'   => 'Doe',
				'billing_address_1'   => '123 Secret Street',
				'billing_postcode'    => '9999',
				'billing_city'        => 'Hiddenville',
				'billing_phone'       => '+4587654321',
				'billing_email'       => 'jane@example.com',
				'shipping_address_1'  => '123 Secret Street',
				'customer_ip_address' => '203.0.113.7',
				'customer_user_agent' => 'SecretBrowser/1.0',
			)
		);
		$item_id = $this->order_generator->add_product( 'simple', array( 'name' => 'Test hoodie' ) );
		$order   = $this->order_generator->order();
		$order->save();

		$item = $order->get_item( $item_id );
		$item->get_order(); // The item now keeps the whole order in a private property.

		return $item;
	}

	/**
	 * Assert that the log output of the data contains none of the customer's personal data.
	 *
	 * @param mixed     $data  logged data.
	 * @param \WC_Order $order order the data belongs to.
	 */
	private function assert_no_personal_data_logged( $data, \WC_Order $order ) {
		$output = print_r( LogRedactor::remove_personal_data( $data ), true ); //phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		foreach ( array( '123 Secret Street', '+4587654321', 'jane@example.com', 'Hiddenville', '203.0.113.7', 'SecretBrowser', $order->get_order_key() ) as $value ) {
			$this->assertStringNotContainsString( $value, $output );
		}
	}

	/**
	 * Test @see LogRedactor::remove_personal_data does not log the whole order held by an order item,
	 * and keeps the item ID, type and name for support.
	 */
	public function test_remove_personal_data_summarises_order_item() {
		$item  = $this->order_item_with_customer_data();
		$order = $this->order_generator->order();

		$this->assert_no_personal_data_logged( $item, $order );

		$result = LogRedactor::remove_personal_data( $item );
		$this->assertSame( $item->get_id(), $result['id'] );
		$this->assertSame( 'line_item', $result['type'] );
		$this->assertSame( 'Test hoodie', $result['name'] );
	}

	/**
	 * Test @see LogRedactor::remove_personal_data cleans order items inside an array, as in the
	 * OrderCapture log entries ('$line_items' => $line_items).
	 */
	public function test_remove_personal_data_summarises_order_items_in_array() {
		$item  = $this->order_item_with_customer_data();
		$order = $this->order_generator->order();

		$data = array(
			'order' => $order->get_id(),
			'data'  => array(
				'$line_items' => array( $item->get_id() => $item ),
				'$total_all'  => 10000,
			),
		);

		$this->assert_no_personal_data_logged( $data, $order );

		$result = LogRedactor::remove_personal_data( $data );
		$this->assertSame( 10000, $result['data']['$total_all'] );
		$this->assertSame( $item->get_id(), $result['data']['$line_items'][ $item->get_id() ]['id'] );
	}

	/**
	 * Test @see LogRedactor::remove_personal_data logs only the ID of an order object.
	 */
	public function test_remove_personal_data_summarises_order() {
		$this->order_item_with_customer_data();
		$order = $this->order_generator->order();

		$this->assert_no_personal_data_logged( array( 'order' => $order ), $order );

		$result = LogRedactor::remove_personal_data( $order );
		$this->assertSame( $order->get_id(), $result['id'] );
	}

	/**
	 * Test @see LogRedactor::remove_personal_data keeps the error messages of a WP_Error, masked.
	 */
	public function test_remove_personal_data_keeps_wp_error_messages() {
		$error = new \WP_Error( 'api_error', 'Invoice not found for jane@example.com' );

		$result = LogRedactor::remove_personal_data( array( 'error' => $error ) );

		$this->assertSame( array( 'Invoice not found for ***@***' ), $result['error']['errors'] );
	}
}
