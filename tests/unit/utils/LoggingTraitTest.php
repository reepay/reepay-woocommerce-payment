<?php
/**
 * Class LoggingTraitTest
 *
 * @package Reepay\Checkout
 */

use Reepay\Checkout\Tests\Helpers\Reepay_UnitTestCase;
use Reepay\Checkout\Utils\LoggingTrait;

/**
 * LoggingTraitTest.
 *
 * Log lines are captured with `woocommerce_logger_log_message`, so nothing is written to a log file.
 *
 * @covers \Reepay\Checkout\Utils\LoggingTrait
 * @group utils_logging
 */
class LoggingTraitTest extends Reepay_UnitTestCase {

	/**
	 * Log messages written during the test.
	 *
	 * @var string[]
	 */
	private array $logs = array();

	/**
	 * Class that uses the trait.
	 *
	 * @var object
	 */
	private $logger;

	/**
	 * Starts the log capture.
	 */
	public function set_up() {
		parent::set_up();

		$this->logs   = array();
		$this->logger = new class() {
			use LoggingTrait;

			/**
			 * Log source.
			 *
			 * @var string
			 */
			private string $logging_source = 'rwp04-logging-test';
		};

		add_filter( 'woocommerce_logger_log_message', array( $this, 'capture' ) );
	}

	/**
	 * Stops the log capture.
	 */
	public function tear_down() {
		remove_filter( 'woocommerce_logger_log_message', array( $this, 'capture' ) );

		parent::tear_down();
	}

	/**
	 * Filter callback that stores each message once.
	 *
	 * @param mixed $message message.
	 *
	 * @return mixed
	 */
	public function capture( $message ) {
		if ( ! in_array( (string) $message, $this->logs, true ) ) {
			$this->logs[] = (string) $message;
		}

		return $message;
	}

	/**
	 * Test @see LoggingTrait::log removes personal data from an array message.
	 */
	public function test_log_removes_personal_data_from_array() {
		$this->logger->log(
			array(
				'source'        => 'process_payment_updating_customer',
				'order_id'      => 42,
				'customer_data' => array(
					'handle' => 'cust-42',
					'email'  => 'jane@example.com',
					'phone'  => '+4512345678',
				),
			)
		);

		$text = implode( "\n", $this->logs );
		$this->assertStringContainsString( 'process_payment_updating_customer', $text );
		$this->assertStringContainsString( 'cust-42', $text );
		$this->assertStringNotContainsString( 'jane@example.com', $text );
		$this->assertStringNotContainsString( '+4512345678', $text );
	}

	/**
	 * Test @see LoggingTrait::log masks the order key in a string message.
	 */
	public function test_log_masks_order_key_in_string() {
		$this->logger->log( 'Redirect to https://shop.test/checkout/order-received/42/?key=wc_order_AbC123xyz' );

		$text = implode( "\n", $this->logs );
		$this->assertStringContainsString( 'order-received/42', $text );
		$this->assertStringNotContainsString( 'AbC123xyz', $text );
	}

	/**
	 * Test @see LoggingTrait::log_debug writes nothing when the Debug setting is off.
	 */
	public function test_log_debug_skipped_when_debug_is_off() {
		self::$options->set_option( 'debug', 'no' );

		$this->logger->log_debug( array( 'source' => 'rwp04_debug_only_entry' ) );

		$this->assertStringNotContainsString( 'rwp04_debug_only_entry', implode( "\n", $this->logs ) );
	}

	/**
	 * Test @see LoggingTrait::log_debug writes the message when the Debug setting is on.
	 */
	public function test_log_debug_written_when_debug_is_on() {
		self::$options->set_option( 'debug', 'yes' );

		$this->logger->log_debug( array( 'source' => 'rwp04_debug_only_entry' ) );

		$this->assertStringContainsString( 'rwp04_debug_only_entry', implode( "\n", $this->logs ) );
	}
}
