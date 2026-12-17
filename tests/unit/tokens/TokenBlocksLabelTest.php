<?php
/**
 * Class TokenBlocksLabelTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase_Trait_Tokens;
use Reepay\Checkout\Tokens\ReepayTokens;
use Reepay\Checkout\Tokens\TokenReepayMS;
use Reepay\Checkout\Tokens\TokenReepayVR;

/**
 * Saved Vipps MobilePay Recurring and MobilePay Subscriptions tokens on the Blocks checkout.
 *
 * Since WooCommerce 11 the saved methods list has a display_name (from get_display_name()), which the Blocks
 * checkout and My account show as plain text. It must not contain the <img> of get_display_name(), and the logo
 * is added with CSS instead.
 *
 * @covers \Reepay\Checkout\Tokens\TokenReepayVR
 * @covers \Reepay\Checkout\Tokens\TokenReepayMS
 * @covers \Reepay\Checkout\Tokens\ReepayTokens::add_blocks_token_logo
 * @group tokens_blocks_label
 */
class TokenBlocksLabelTest extends Reepay_UnitTestCase {
	use Reepay_UnitTestCase_Trait_Tokens;

	/**
	 * Vipps MobilePay Recurring token.
	 *
	 * @param string $token_value Token value.
	 * @param int    $user_id     Owner; a new user when 0.
	 *
	 * @return TokenReepayVR
	 */
	private function generate_token_vr( string $token_value, int $user_id = 0 ): TokenReepayVR {
		$token = new TokenReepayVR();
		$token->set_gateway_id( 'reepay_vipps_recurring' );
		$token->set_token( $token_value );
		$token->set_user_id( $user_id ? $user_id : $this->generate_user_for_token() );
		$token->save();

		return $token;
	}

	/**
	 * The list item as WooCommerce 11 builds it, filtered like wc_get_account_saved_payment_methods_list() does.
	 *
	 * @param WC_Payment_Token $token Token.
	 *
	 * @return array
	 */
	private function list_item( WC_Payment_Token $token ): array {
		$item = array(
			'method'       => array( 'gateway' => $token->get_gateway_id() ),
			'expires'      => 'N/A',
			'is_default'   => false,
			'display_name' => $token->get_display_name(),
			'actions'      => array(),
		);

		return apply_filters( 'woocommerce_payment_methods_list_item', $item, $token );
	}

	/**
	 * Inline CSS of the saved token logos.
	 *
	 * @return string
	 */
	private function logo_css(): string {
		$after = wp_styles()->get_data( ReepayTokens::BLOCKS_TOKEN_LOGO_STYLE, 'after' );

		return is_array( $after ) ? implode( "\n", $after ) : '';
	}

	/**
	 * The Vipps MobilePay Recurring display_name is plain text with the token, without HTML.
	 */
	public function test_vipps_recurring_display_name_is_plain_text() {
		$token = $this->generate_token_vr( 'ca_bwpm_vr_1' );

		$item = $this->list_item( $token );

		$this->assertSame( 'Frisbii Pay - Vipps MobilePay Recurring [ca_bwpm_vr_1]', $item['display_name'] );
		$this->assertStringNotContainsString( '<', $item['display_name'] );
		$this->assertSame( $token->get_id(), $item['method']['id'] );
	}

	/**
	 * The MobilePay Subscriptions display_name is plain text with the token, without HTML.
	 */
	public function test_mobilepay_subscriptions_display_name_is_plain_text() {
		$token = $this->generate_token( 'reepay_ms', array( 'token' => 'ms_bwpm_1' ) );

		$item = $this->list_item( $token );

		$this->assertSame( 'Frisbii Pay - Mobilepay Subscriptions [ms_bwpm_1]', $item['display_name'] );
		$this->assertStringNotContainsString( '<', $item['display_name'] );
	}

	/**
	 * The Blocks checkout gets a CSS logo for the radio button of each listed token.
	 */
	public function test_logo_css_is_added_for_each_listed_token() {
		$vr = $this->generate_token_vr( 'ca_bwpm_vr_2' );
		$ms = $this->generate_token(
			'reepay_ms',
			array(
				'token'   => 'ms_bwpm_2',
				'user_id' => $vr->get_user_id(),
			)
		);

		$this->list_item( $vr );
		$this->list_item( $ms );

		$this->assertTrue( wp_style_is( ReepayTokens::BLOCKS_TOKEN_LOGO_STYLE, 'enqueued' ) );

		$css = $this->logo_css();
		$this->assertStringContainsString( 'input[name="radio-control-wc-payment-method-saved-tokens"][value="' . $vr->get_id() . '"]', $css );
		$this->assertStringContainsString( 'input[name="radio-control-wc-payment-method-saved-tokens"][value="' . $ms->get_id() . '"]', $css );
		$this->assertStringContainsString( TokenReepayVR::get_logo_url(), $css );
		$this->assertStringContainsString( TokenReepayMS::get_logo_url(), $css );
	}

	/**
	 * Listing the same token twice adds its CSS only once.
	 */
	public function test_logo_css_is_added_once_per_token() {
		$token = $this->generate_token_vr( 'ca_bwpm_vr_3' );

		$this->list_item( $token );
		$this->list_item( $token );

		$this->assertSame( 1, substr_count( $this->logo_css(), '[value="' . $token->get_id() . '"]' ) );
	}

	/**
	 * Other tokens keep their list item: no display_name change and no logo CSS.
	 */
	public function test_other_tokens_are_not_changed() {
		$token = $this->generate_token( 'simple' );

		$item = $this->list_item( $token );

		$this->assertSame( $token->get_display_name(), $item['display_name'] );
		$this->assertStringNotContainsString( '[value="' . $token->get_id() . '"]', $this->logo_css() );
	}

	/**
	 * The classic checkout and My account still show the logo image from get_display_name().
	 */
	public function test_get_display_name_still_has_logo_image() {
		$token = $this->generate_token_vr( 'ca_bwpm_vr_4' );

		$this->assertStringContainsString( '<img src="' . esc_url( TokenReepayVR::get_logo_url() ) . '"', $token->get_display_name() );
		$this->assertStringContainsString( 'Frisbii Pay - Vipps MobilePay Recurring [ca_bwpm_vr_4]', $token->get_display_name() );
	}
}
