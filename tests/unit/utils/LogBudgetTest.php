<?php
/**
 * Class LogBudgetTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Utils\LogBudget;
use Reepay\Checkout\Utils\TimeKeeper;
use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;

/**
 * LogBudgetTest (RWP-07).
 *
 * @covers \Reepay\Checkout\Utils\LogBudget
 */
class LogBudgetTest extends Reepay_UnitTestCase {

	/**
	 * Fixed time at the start of a minute.
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Fixes the time and removes earlier counters.
	 */
	public function set_up() {
		parent::set_up();

		$this->now = intdiv( time(), MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS;
		TimeKeeper::set( $this->now );
		$this->delete_counters();
	}

	/**
	 * Restores the time and removes the counters.
	 */
	public function tear_down() {
		TimeKeeper::$current_time = null;
		$this->delete_counters();
		parent::tear_down();
	}

	/**
	 * Delete the counter rows of the test budget.
	 */
	private function delete_counters() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'reepay_log_budget_test_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Number of counter rows of the test budget.
	 *
	 * @return int
	 */
	private function count_rows(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'reepay_log_budget_test_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The budget allows the limit, then reports the limit once, then denies.
	 */
	public function test_allow_then_limit_reached_once_then_deny() {
		$this->assertSame( LogBudget::ALLOW, LogBudget::take( 'test', 2 ) );
		$this->assertSame( LogBudget::ALLOW, LogBudget::take( 'test', 2 ) );
		$this->assertSame( LogBudget::LIMIT_REACHED, LogBudget::take( 'test', 2 ) );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test', 2 ) );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test', 2 ) );
	}

	/**
	 * A budget of 0 reports the limit once and then denies.
	 */
	public function test_zero_budget() {
		$this->assertSame( LogBudget::LIMIT_REACHED, LogBudget::take( 'test', 0 ) );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test', 0 ) );
	}

	/**
	 * The count starts again in the next minute, and the row of the earlier minute is removed.
	 */
	public function test_budget_starts_again_in_the_next_minute() {
		LogBudget::take( 'test', 1 );
		LogBudget::take( 'test', 1 );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test', 1 ) );

		TimeKeeper::set( $this->now + 59 );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test', 1 ), 'Still the same minute' );

		TimeKeeper::set( $this->now + MINUTE_IN_SECONDS );
		$this->assertSame( LogBudget::ALLOW, LogBudget::take( 'test', 1 ) );
		$this->assertSame( 1, $this->count_rows() );
	}

	/**
	 * A request over the budget does not change the counter row.
	 */
	public function test_no_write_over_budget() {
		global $wpdb;

		LogBudget::take( 'test', 0 );
		$key    = 'reepay_log_budget_test_' . intdiv( $this->now, MINUTE_IN_SECONDS );
		$before = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		LogBudget::take( 'test', 0 );
		LogBudget::take( 'test', 0 );

		$this->assertSame( '1', $before );
		$this->assertSame( $before, $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Budgets with different names are counted separately.
	 */
	public function test_budgets_are_separate() {
		$this->assertSame( LogBudget::ALLOW, LogBudget::take( 'test_a', 1 ) );
		$this->assertSame( LogBudget::ALLOW, LogBudget::take( 'test_b', 1 ) );
		$this->assertSame( LogBudget::LIMIT_REACHED, LogBudget::take( 'test_a', 1 ) );

		// A new minute of the budget "test" does not remove the rows of "test_a".
		TimeKeeper::set( $this->now + MINUTE_IN_SECONDS );
		LogBudget::take( 'test', 1 );
		TimeKeeper::set( $this->now );
		$this->assertSame( LogBudget::DENY, LogBudget::take( 'test_a', 1 ) );
	}
}
