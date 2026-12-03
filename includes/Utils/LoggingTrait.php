<?php
/**
 * Trait for logging
 *
 * @package Reepay\Checkout\Utils
 */

namespace Reepay\Checkout\Utils;

defined( 'ABSPATH' ) || exit();

/**
 * Class logging
 *
 * @package Reepay\Checkout\Utils
 */
trait LoggingTrait {
	/**
	 * Logging method.
	 *
	 * The customer's personal data, order keys and nonces are removed before the message is
	 * written (RWP-04).
	 *
	 * @param mixed $message Log message.
	 *
	 * @return void
	 * @see WC_Log_Levels
	 */
	public function log( $message ) {
		$message = LogRedactor::remove_personal_data( $message );

		if ( ! is_string( $message ) ) {
			$message = print_r( $message, true ); //phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		}

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug(
				$message,
				array(
					'source'  => $this->logging_source,
					'_legacy' => true,
				)
			);
		} else {
			// if Woocommerce disabled.
			error_log( print_r( $message, true ) ); //phpcs:ignore
		}
	}

	/**
	 * Log a step by step trace entry, only when the Debug setting is on. Errors use log().
	 *
	 * @param mixed $message Log message.
	 *
	 * @return void
	 */
	public function log_debug( $message ) {
		if ( 'yes' === reepay()->get_setting( 'debug' ) ) {
			$this->log( $message );
		}
	}
}
