<?php

use Action_Scheduler\WP_CLI\Action\Cancel_Command;

/**
 * @group wp-cli
 */
class ActionScheduler_WPCLI_Cancel_Command_Test extends ActionScheduler_UnitTestCase {

	/**
	 * Load the command and WP-CLI dependencies used by the test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		$root = dirname( __DIR__, 3 );
		$cli  = $root . '/vendor/wp-cli/wp-cli/php';
		require_once $cli . '/class-wp-cli.php';
		require_once $cli . '/class-wp-cli-command.php';
		require_once $cli . '/utils.php';
		require_once $cli . '/WP_CLI/ExitException.php';
		require_once $root . '/classes/WP_CLI/Action/Cancel_Command.php';
	}

	/**
	 * Invalid JSON must not turn a filtered cancellation into a hook-wide cancellation.
	 */
	public function test_invalid_args_leave_actions_pending() {
		$id      = as_schedule_single_action( time(), 'example_hook', array( 42 ) );
		$command = new class() extends Cancel_Command {
			/** Supply the options without starting a WP-CLI process. */
			public function __construct() {
				$this->args       = array( 'example_hook' );
				$this->assoc_args = array(
					'all'  => true,
					'args' => '[42',
				);
			}
		};

		// Ask WP-CLI to throw instead of exiting the test process.
		$capture = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$capture->setAccessible( true );
		}
		$original = $capture->getValue();
		$capture->setValue( null, true );
		try {
			$this->expectException( WP_CLI\ExitException::class );
			$command->execute();
		} finally {
			$capture->setValue( null, $original );
			$this->assertSame( ActionScheduler_Store::STATUS_PENDING, ActionScheduler::store()->get_status( $id ) );
		}
	}
}
