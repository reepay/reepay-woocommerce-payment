<?php
/**
 * Per minute budget for log lines written for requests that anyone can send
 *
 * @package Reepay\Checkout\Utils
 */

namespace Reepay\Checkout\Utils;

defined( 'ABSPATH' ) || exit();

/**
 * Class LogBudget
 *
 * Counts log lines per calendar minute in one options row per minute. When the budget is used
 * up, one more line may be written to say so, and then nothing until the next minute (RWP-07).
 *
 * The count is raised with one conditional UPDATE, so requests that arrive at the same time
 * cannot lose counts (a transient read and written back by PHP can), and a request over the
 * budget changes no row.
 *
 * @package Reepay\Checkout\Utils
 */
class LogBudget {
	/**
	 * The line may be written.
	 */
	const ALLOW = 'allow';

	/**
	 * The budget was just used up: write one line that says so instead of the line.
	 */
	const LIMIT_REACHED = 'limit_reached';

	/**
	 * The budget is used up and the limit line was written: write nothing.
	 */
	const DENY = 'deny';

	/**
	 * Prefix of the option names.
	 */
	const OPTION_PREFIX = 'reepay_log_budget_';

	/**
	 * Count one log line against the budget.
	 *
	 * @param string $name  Budget name, for example webhook_unverified.
	 * @param int    $limit Lines allowed per minute.
	 *
	 * @return string One of ALLOW, LIMIT_REACHED or DENY.
	 */
	public static function take( string $name, int $limit ): string {
		global $wpdb;

		$prefix = self::OPTION_PREFIX . $name . '_';
		$key    = $prefix . intdiv( TimeKeeper::get(), MINUTE_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the counter must be raised in the database in one statement; no cache is used.
		$created = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $key ) );

		if ( $created ) {
			// First line of a new minute: remove the rows of earlier minutes of this budget only
			// (the rest after the prefix must be digits, so a budget named name_other is kept).
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s AND SUBSTRING( option_name, %d ) REGEXP '^[0-9]+$'",
					$wpdb->esc_like( $prefix ) . '%',
					$key,
					strlen( $prefix ) + 1
				)
			);
		}

		// Raise the count only while it is within the budget; LAST_INSERT_ID() returns the new count of this connection.
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( option_value + 1 ) WHERE option_name = %s AND option_value <= %d", $key, $limit ) );

		if ( ! $taken ) {
			return self::DENY;
		}

		$count = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $count > $limit ? self::LIMIT_REACHED : self::ALLOW;
	}
}
