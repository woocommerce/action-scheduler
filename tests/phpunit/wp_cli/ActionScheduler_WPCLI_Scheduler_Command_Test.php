<?php

/**
 * @group wp-cli
 */
class ActionScheduler_WPCLI_Scheduler_Command_Test extends ActionScheduler_UnitTestCase {

	/**
	 * WP-CLI is not loaded by the test suite, so supply its base command class from the dev dependency.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		if ( ! class_exists( 'WP_CLI_Command', false ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/class-wp-cli-command.php';
		}
	}

	/**
	 * Report an incomplete schema as a command failure, then succeed after repair.
	 */
	public function test_fix_schema_reports_failed_update() {
		global $wpdb;

		$wp_cli = dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php';
		require_once $wp_cli . '/class-wp-cli.php';
		require_once $wp_cli . '/WP_CLI/ExitException.php';
		require_once $wp_cli . '/WP_CLI/Runner.php';

		$logger = new class() {
			/** @var string[] Successful registration messages. */
			public $successes = array();

			/** @var string[] Warnings sent to the operator. */
			public $warnings = array();

			public function success( $message ) {
				$this->successes[] = $message;
			}

			public function warning( $message ) {
				$this->warnings[] = $message;
			}
		};

		$previous_logger = WP_CLI::get_logger();
		$runner          = WP_CLI::get_runner();
		$runner_config   = new ReflectionProperty( $runner, 'config' );
		$capture_exit    = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$capture_exit->setAccessible( true );
			$runner_config->setAccessible( true );
		}
		$previous_capture = $capture_exit->getValue();
		$capture_exit->setValue( null, true );

		$previous_config = $runner->config;
		$runner_config->setValue( $runner, array( 'debug' => false ) + $previous_config );
		WP_CLI::set_logger( $logger );

		$fail_add_column = function ( $query ) {
			return false !== strpos( $query, 'ADD COLUMN priority' ) ? 'SELECT * FROM as_test_table_that_does_not_exist' : $query;
		};

		$previous_version = get_option( 'schema-ActionScheduler_StoreSchema' );
		$suppress_errors  = $wpdb->suppress_errors( true );
		$command          = new ActionScheduler_WPCLI_Scheduler_command();

		try {
			$wpdb->query( "ALTER TABLE {$wpdb->actionscheduler_actions} DROP INDEX claim_id_status_priority_scheduled_date_gmt, DROP COLUMN priority" );
			delete_option( 'schema-ActionScheduler_StoreSchema' );
			add_filter( 'query', $fail_add_column );

			$exit_status = 0;
			$this->capture_error_log(
				function () use ( $command, &$exit_status ) {
					try {
						$command->fix_schema( array(), array() );
					} catch ( WP_CLI\ExitException $exception ) {
						$exit_status = $exception->getCode();
					}
				}
			);

			$this->assertNull( $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->actionscheduler_actions} LIKE 'priority'" ) );
			$this->assertSame( 1, $exit_status );
			$this->assertSame( array( 'Registered schema for ActionScheduler_LoggerSchema' ), $logger->successes );
			$this->assertSame( array( 'Could not complete the schema update for ActionScheduler_StoreSchema.' ), $logger->warnings );
			$this->assertFalse( get_option( 'schema-ActionScheduler_StoreSchema' ) );

			remove_filter( 'query', $fail_add_column );
			$command->fix_schema( array(), array() );
			$this->assertSame( 'Registered schema for ActionScheduler_StoreSchema', end( $logger->successes ) );
			$this->assertSame( 'priority', $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->actionscheduler_actions} LIKE 'priority'" ) );
		} finally {
			remove_filter( 'query', $fail_add_column );
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			update_option( 'schema-ActionScheduler_StoreSchema', $previous_version );
			$wpdb->suppress_errors( $suppress_errors );
			WP_CLI::set_logger( $previous_logger );
			$runner_config->setValue( $runner, $previous_config );
			$capture_exit->setValue( null, $previous_capture );
			self::commit_transaction();
		}
	}

	/**
	 * @dataProvider comma_separated_string_provider
	 *
	 * @param string $input    Raw option value.
	 * @param array  $expected Parsed values.
	 */
	public function test_parse_comma_separated_string( $input, $expected ) {
		$method = new ReflectionMethod( ActionScheduler_WPCLI_Scheduler_command::class, 'parse_comma_separated_string' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$deprecations = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler(
			function ( $errno, $errstr ) use ( &$deprecations ) {
				$deprecations[] = $errstr;
				return true;
			},
			E_DEPRECATED
		);

		try {
			$result = $method->invoke( new ActionScheduler_WPCLI_Scheduler_command(), $input );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $deprecations );
		$this->assertSame( $expected, array_values( $result ) );
	}

	/**
	 * @return array[]
	 */
	public function comma_separated_string_provider() {
		return array(
			'empty (the --exclude-groups default)' => array( '', array() ),
			'single value'                         => array( 'group-a', array( 'group-a' ) ),
			'multiple values'                      => array( 'group-a,group-b', array( 'group-a', 'group-b' ) ),
			'quoted value containing a comma'      => array( '"group,a",group-b', array( 'group,a', 'group-b' ) ),
		);
	}

	/**
	 * @dataProvider force_batch_provider
	 *
	 * @param int      $claims      Number of claims in progress.
	 * @param bool     $force       Value of the --force flag.
	 * @param int|null $force_up_to Value of the --force-up-to option.
	 * @param bool     $expected    Whether the batch should be forced.
	 */
	public function test_should_force_batch( $claims, $force, $force_up_to, $expected ) {
		$store = ActionScheduler::store();

		for ( $i = 0; $i < $claims; $i++ ) {
			as_schedule_single_action( time() - 1, __METHOD__ );
			$store->stake_claim( 1 );
		}

		$this->assertSame( $claims, $store->get_claim_count() );

		$method = new ReflectionMethod( ActionScheduler_WPCLI_Scheduler_command::class, 'should_force_batch' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( new ActionScheduler_WPCLI_Scheduler_command(), $force, $force_up_to ) );
	}

	/**
	 * @return array[]
	 */
	public function force_batch_provider() {
		return array(
			'neither option'                              => array( 2, false, null, false ),
			'--force'                                     => array( 2, true, null, true ),
			'--force-up-to above the claim count'         => array( 2, false, 3, true ),
			'--force-up-to equal to the claim count'      => array( 2, false, 2, false ),
			'--force-up-to below the claim count'         => array( 2, false, 1, false ),
			'--force-up-to takes precedence over --force' => array( 2, true, 2, false ),
		);
	}

	/**
	 * The poll check must agree with what a run would claim: due, pending, unclaimed, and matching --hooks and --group.
	 */
	public function test_has_due_actions() {
		$store = ActionScheduler::store();

		$this->assertFalse( $this->has_due_actions( array(), '' ), 'An empty queue has nothing due.' );

		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'poll_hook_a', array(), 'poll-group-a' );
		$this->assertFalse( $this->has_due_actions( array(), '' ), 'Future actions are not due.' );

		$due_id = as_schedule_single_action( time() - 1, 'poll_hook_a', array(), 'poll-group-a' );
		$this->assertTrue( $this->has_due_actions( array(), '' ), 'A past-due action is due.' );
		$this->assertTrue( $this->has_due_actions( array( 'poll_hook_b', 'poll_hook_a' ), '' ), 'Any one of several hooks matches.' );
		$this->assertFalse( $this->has_due_actions( array( 'poll_hook_b' ), '' ), 'Other hooks do not match.' );
		$this->assertTrue( $this->has_due_actions( array(), 'poll-group-a' ), 'The action\'s group matches.' );
		$this->assertFalse( $this->has_due_actions( array(), 'poll-group-b' ), 'Other groups do not match.' );
		$this->assertFalse( $this->has_due_actions( array( 'poll_hook_a' ), 'poll-group-b' ), 'Hook and group must both match.' );

		$claim = $store->stake_claim( 10 );
		$this->assertSame( array( $due_id ), $claim->get_actions() );
		$this->assertFalse( $this->has_due_actions( array(), '' ), 'Claimed actions are being handled by another batch.' );

		$store->release_claim( $claim );
		$this->assertTrue( $this->has_due_actions( array(), '' ), 'Released actions are due again.' );

		$store->mark_complete( $due_id );
		$this->assertFalse( $this->has_due_actions( array(), '' ), 'Completed actions are not due.' );
	}

	/**
	 * @dataProvider can_start_batch_provider
	 *
	 * @param int      $claims      Number of claims in progress.
	 * @param bool     $force       Value of the --force flag.
	 * @param int|null $force_up_to Value of the --force-up-to option.
	 * @param bool     $expected    Whether a batch can start.
	 */
	public function test_can_start_batch( $claims, $force, $force_up_to, $expected ) {
		$store = ActionScheduler::store();

		for ( $i = 0; $i < $claims; $i++ ) {
			as_schedule_single_action( time() - 1, __METHOD__ );
			$store->stake_claim( 1 );
		}

		$method = new ReflectionMethod( ActionScheduler_WPCLI_Scheduler_command::class, 'can_start_batch' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( new ActionScheduler_WPCLI_Scheduler_command(), $force, $force_up_to ) );
	}

	/**
	 * With the default limit of one concurrent batch.
	 *
	 * @return array[]
	 */
	public function can_start_batch_provider() {
		return array(
			'no batches in progress'             => array( 0, false, null, true ),
			'limit reached'                      => array( 1, false, null, false ),
			'limit reached, with --force'        => array( 1, true, null, true ),
			'limit reached, below --force-up-to' => array( 1, false, 2, true ),
			'limit reached, at --force-up-to'    => array( 2, false, 2, false ),
		);
	}

	/**
	 * Calls the command's private has_due_actions() method.
	 *
	 * @param array  $hooks Hooks to match.
	 * @param string $group Group to match.
	 *
	 * @return bool
	 */
	private function has_due_actions( $hooks, $group ) {
		$method = new ReflectionMethod( ActionScheduler_WPCLI_Scheduler_command::class, 'has_due_actions' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( new ActionScheduler_WPCLI_Scheduler_command(), $hooks, $group );
	}
}
