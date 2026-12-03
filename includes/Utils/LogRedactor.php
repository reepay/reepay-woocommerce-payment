<?php
/**
 * Masks credentials, customers' personal data and order keys before data is written to the log.
 *
 * @package Reepay\Checkout\Utils
 */

namespace Reepay\Checkout\Utils;

defined( 'ABSPATH' ) || exit();

/**
 * Class LogRedactor
 *
 * @package Reepay\Checkout\Utils
 */
class LogRedactor {
	/**
	 * Placeholder written instead of a sensitive value.
	 */
	const MASK = '***REDACTED***';

	/**
	 * A key that contains one of these parts is sensitive (case-insensitive).
	 */
	const SENSITIVE_KEY_PARTS = array(
		'secret',
		'password',
		'passwd',
		'authorization',
		'token',
		'private_key',
		'api_key',
	);

	/**
	 * A key that is exactly one of these is sensitive (case-insensitive).
	 */
	const SENSITIVE_KEYS = array(
		'key',
		'username',
		'auth',
	);

	/**
	 * Keys that hold a customer's personal data (case-insensitive), as used in the Frisbii
	 * customer, billing_address and shipping_address objects (RWP-04).
	 */
	const PERSONAL_DATA_KEYS = array(
		'email',
		'phone',
		'address',
		'address2',
		'first_name',
		'last_name',
		'company',
		'vat',
		'vat_number',
		'postal_code',
		'city',
		'attention',
		'state_or_province',
	);

	/**
	 * Free text patterns that are masked: WooCommerce order keys, WordPress nonces in a query
	 * string, and e-mail addresses.
	 */
	const STRING_PATTERNS = array(
		'/wc_order_[A-Za-z0-9]+/'                    => 'wc_order_***',
		'/([?&;]_?wpnonce=)[A-Za-z0-9]+/i'           => '$1***',
		'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '***@***',
	);

	/**
	 * Check whether a key holds a credential.
	 *
	 * @param mixed $key array key.
	 *
	 * @return bool
	 */
	public static function is_sensitive_key( $key ): bool {
		if ( ! is_string( $key ) ) {
			return false;
		}

		$key = strtolower( $key );

		if ( in_array( $key, self::SENSITIVE_KEYS, true ) ) {
			return true;
		}

		foreach ( self::SENSITIVE_KEY_PARTS as $part ) {
			if ( false !== strpos( $key, $part ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return a copy of the data with the whole value of every sensitive key masked, at any depth.
	 *
	 * @param mixed $data data to redact.
	 *
	 * @return mixed data with the same shape.
	 */
	public static function redact( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $value ) {
			$data[ $key ] = self::is_sensitive_key( $key ) ? self::MASK : self::redact( $value );
		}

		return $data;
	}

	/**
	 * Redact a raw response body for the log.
	 *
	 * A JSON object or array is decoded, redacted and encoded again. Any other body that
	 * mentions a secret or password is replaced with the mask.
	 *
	 * @param string $body raw body.
	 *
	 * @return string body safe for logging.
	 */
	public static function redact_json( string $body ): string {
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			return preg_match( '/secret|password/i', $body ) ? self::MASK : self::mask_string( $body );
		}

		$redacted = self::remove_personal_data( self::redact( $data ) );

		return $redacted === $data ? $body : (string) wp_json_encode( $redacted );
	}

	/**
	 * Check whether a key holds a customer's personal data.
	 *
	 * @param mixed $key array key.
	 *
	 * @return bool
	 */
	public static function is_personal_data_key( $key ): bool {
		return is_string( $key ) && in_array( strtolower( $key ), self::PERSONAL_DATA_KEYS, true );
	}

	/**
	 * Return a copy of the data without the customer's personal data, at any depth: every non-empty
	 * personal data value is masked, and order keys, nonces and e-mail addresses in strings are masked.
	 * Handles, amounts, currency, states and flags are kept. Objects are replaced with a short summary
	 * (see summarize_object()), because print_r() would write all their properties to the log.
	 *
	 * @param mixed $data data to clean.
	 *
	 * @return mixed data with the same shape.
	 */
	public static function remove_personal_data( $data ) {
		if ( is_string( $data ) ) {
			return self::mask_string( $data );
		}

		if ( is_object( $data ) ) {
			return self::remove_personal_data( self::summarize_object( $data ) );
		}

		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $value ) {
			if ( self::is_personal_data_key( $key ) && '' !== $value && null !== $value ) {
				$data[ $key ] = self::MASK;
			} else {
				$data[ $key ] = self::remove_personal_data( $value );
			}
		}

		return $data;
	}

	/**
	 * Replace an object with a short array that is safe to log.
	 *
	 * An order item holds its whole order (billing and shipping address, phone, e-mail, order key,
	 * customer IP), so it is logged by ID, type, name, quantity and total only. Other WooCommerce
	 * objects are logged by class and ID, a WP_Error or an exception by its codes and messages, and a
	 * date by its ISO 8601 value. Any other object is logged by its class only.
	 *
	 * @param object $data object to summarize.
	 *
	 * @return array|string
	 */
	private static function summarize_object( $data ) {
		if ( $data instanceof \WC_Order_Item ) {
			$summary = array(
				'id'   => $data->get_id(),
				'type' => $data->get_type(),
				'name' => $data->get_name(),
			);

			if ( is_callable( array( $data, 'get_quantity' ) ) ) {
				$summary['quantity'] = $data->get_quantity();
			}

			if ( is_callable( array( $data, 'get_total' ) ) ) {
				$summary['total'] = $data->get_total();
			}

			return $summary;
		}

		if ( $data instanceof \WC_Data ) {
			return array(
				'object' => get_class( $data ),
				'id'     => $data->get_id(),
			);
		}

		if ( $data instanceof \WP_Error ) {
			return array(
				'codes'  => $data->get_error_codes(),
				'errors' => $data->get_error_messages(),
			);
		}

		if ( $data instanceof \Throwable ) {
			return array(
				'exception' => get_class( $data ),
				'code'      => $data->getCode(),
				'message'   => $data->getMessage(),
			);
		}

		if ( $data instanceof \DateTimeInterface ) {
			return $data->format( DATE_ATOM );
		}

		return 'object(' . get_class( $data ) . ')';
	}

	/**
	 * Mask order keys, nonces and e-mail addresses in free text.
	 *
	 * @param string $text text.
	 *
	 * @return string
	 */
	public static function mask_string( string $text ): string {
		return (string) preg_replace( array_keys( self::STRING_PATTERNS ), array_values( self::STRING_PATTERNS ), $text );
	}
}
