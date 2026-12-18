<?php

/**
 * Class ActionScheduler_DBLogger_Test
 * @package test_cases\logging
 * @group tables
 */
class ActionScheduler_DBLogger_Test extends ActionScheduler_UnitTestCase {

	/**
	 * Hook used to schedule follow-up batches when logs are deleted.
	 *
	 * @var string
	 */
	const CONTINUATION_HOOK = 'action_scheduler_clear_deleted_action_logs_hook';

	/**
	 * An action ID that does not exist in the actions table, so its log rows are orphaned.
	 *
	 * @var int
	 */
	const ORPHAN_ACTION_ID = 999999;

	/**
	 * Remove the data a child process commits before the isolated test runs.
	 *
	 * A test running in its own process bootstraps WordPress again, which reinstalls the database and
	 * thereby resets the migration state held in options. Action Scheduler responds by scheduling a
	 * migration action, and that happens before (and therefore outside of) the transaction the test
	 * itself runs in, so the rollback does not undo it. Removing it here, in the child process, keeps
	 * it from being inherited by the rest of the suite.
	 */
	public function tear_down() {
		parent::tear_down();

		if ( ! $this->isInIsolation() ) {
			return;
		}

		global $wpdb;

		$hook      = \Action_Scheduler\Migration\Scheduler::HOOK;
		$log_query = "DELETE FROM {$wpdb->actionscheduler_logs} WHERE action_id IN ( SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook = %s )";
		$query     = "DELETE FROM {$wpdb->actionscheduler_actions} WHERE hook = %s";

		$wpdb->query( $wpdb->prepare( $log_query, $hook ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( $query, $hook ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Autocommit is disabled for the duration of a test, so the deletions above need committing.
		self::commit_transaction();
	}

	public function test_default_logger() {
		$logger = ActionScheduler::logger();
		$this->assertInstanceOf( 'ActionScheduler_Logger', $logger );
		$this->assertInstanceOf( ActionScheduler_DBLogger::class, $logger );
	}

	public function test_add_log_entry() {
		$action_id = as_schedule_single_action( time(), __METHOD__ );
		$logger    = ActionScheduler::logger();
		$message   = 'Logging that something happened';
		$log_id    = $logger->log( $action_id, $message );
		$entry     = $logger->get_entry( $log_id );

		$this->assertEquals( $action_id, $entry->get_action_id() );
		$this->assertEquals( $message, $entry->get_message() );
	}

	public function test_storage_logs() {
		$action_id = as_schedule_single_action( time(), __METHOD__ );
		$logger    = ActionScheduler::logger();
		$logs      = $logger->get_logs( $action_id );
		$expected  = new ActionScheduler_LogEntry( $action_id, 'action created' );
		$this->assertCount( 1, $logs );
		$this->assertEquals( $expected->get_action_id(), $logs[0]->get_action_id() );
		$this->assertEquals( $expected->get_message(), $logs[0]->get_message() );
	}

	public function test_execution_logs() {
		$action_id = as_schedule_single_action( time(), ActionScheduler_Callbacks::HOOK_WITH_CALLBACK );
		$logger    = ActionScheduler::logger();
		$started   = new ActionScheduler_LogEntry( $action_id, 'action started via Unit Tests' );
		$finished  = new ActionScheduler_LogEntry( $action_id, 'action complete via Unit Tests' );

		$runner = ActionScheduler_Mocker::get_queue_runner();
		$runner->run( 'Unit Tests' );

		// Expect 3 logs with the correct action ID.
		$logs = $logger->get_logs( $action_id );
		$this->assertCount( 3, $logs );
		foreach ( $logs as $log ) {
			$this->assertEquals( $action_id, $log->get_action_id() );
		}

		// Expect created, then started, then completed.
		$this->assertEquals( 'action created', $logs[0]->get_message() );
		$this->assertEquals( $started->get_message(), $logs[1]->get_message() );
		$this->assertEquals( $finished->get_message(), $logs[2]->get_message() );
	}

	public function test_failed_execution_logs() {
		$hook = __METHOD__;
		add_action( $hook, array( $this, 'a_hook_callback_that_throws_an_exception' ) );
		$action_id = as_schedule_single_action( time(), $hook );
		$logger    = ActionScheduler::logger();
		$started   = new ActionScheduler_LogEntry( $action_id, 'action started via Unit Tests' );
		$finished  = new ActionScheduler_LogEntry( $action_id, 'action complete via Unit Tests' );
		$failed    = new ActionScheduler_LogEntry( $action_id, 'action failed via Unit Tests: Execution failed' );

		$runner = ActionScheduler_Mocker::get_queue_runner();
		$runner->run( 'Unit Tests' );

		// Expect 3 logs with the correct action ID.
		$logs = $logger->get_logs( $action_id );
		$this->assertCount( 3, $logs );
		foreach ( $logs as $log ) {
			$this->assertEquals( $action_id, $log->get_action_id() );
			$this->assertNotEquals( $finished->get_message(), $log->get_message() );
		}

		// Expect created, then started, then failed.
		$this->assertEquals( 'action created', $logs[0]->get_message() );
		$this->assertEquals( $started->get_message(), $logs[1]->get_message() );
		$this->assertEquals( $failed->get_message(), $logs[2]->get_message() );
	}

	public function test_fatal_error_log() {
		$action_id = as_schedule_single_action( time(), __METHOD__ );
		$logger    = ActionScheduler::logger();
		$args      = array(
			'type'    => E_ERROR,
			'message' => 'Test error',
			'file'    => __FILE__,
			'line'    => __LINE__,
		);

		do_action( 'action_scheduler_unexpected_shutdown', $action_id, $args );

		$logs      = $logger->get_logs( $action_id );
		$found_log = false;
		foreach ( $logs as $l ) {
			if ( strpos( $l->get_message(), 'unexpected shutdown' ) === 0 ) {
				$found_log = true;
			}
		}
		$this->assertTrue( $found_log, 'Unexpected shutdown log not found' );
	}

	public function test_canceled_action_log() {
		$action_id = as_schedule_single_action( time(), __METHOD__ );
		as_unschedule_action( __METHOD__ );
		$logger   = ActionScheduler::logger();
		$logs     = $logger->get_logs( $action_id );
		$expected = new ActionScheduler_LogEntry( $action_id, 'action canceled' );
		$this->assertEquals( $expected->get_message(), end( $logs )->get_message() );
	}

	public function test_deleted_action_cleanup() {
		$time      = as_get_datetime_object( '-10 minutes' );
		$schedule  = new \ActionScheduler_SimpleSchedule( $time );
		$action    = new \ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( $action );

		$logger = new ActionScheduler_DBLogger();
		$logs   = $logger->get_logs( $action_id );
		$this->assertNotEmpty( $logs );

		$store->delete_action( $action_id );
		$logs = $logger->get_logs( $action_id );
		$this->assertEmpty( $logs );
	}

	/**
	 * In a WP-CLI context, clear_deleted_action_logs() must work through every
	 * batch in-process: all of the action's logs are gone by the time it
	 * returns, and no continuation actions are left behind.
	 *
	 * More rows are inserted than a single batch holds, so that a single
	 * unbounded (or at least non-repeating) deletion would be detectable.
	 *
	 * WP_CLI cannot be undefined once it is defined, and defining it here would
	 * otherwise leak into every test that runs afterwards. It is therefore
	 * confined to a separate process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_clear_deleted_action_logs_processes_all_batches_in_wp_cli() {
		if ( ! defined( 'WP_CLI' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulates a WP-CLI request, confined to this process.
			define( 'WP_CLI', true );
		}

		$this->assertTrue( WP_CLI, 'The test must run in a WP-CLI context.' );

		$log_count = 4500;
		$this->insert_orphan_logs( self::ORPHAN_ACTION_ID, $log_count );

		$logger = new ActionScheduler_DBLogger();
		$logger->clear_deleted_action_logs( self::ORPHAN_ACTION_ID );

		$this->assertSame(
			0,
			$this->count_logs( self::ORPHAN_ACTION_ID ),
			'WP-CLI cleanup must delete every log row before returning, rather than leaving the remainder to a follow-up action.'
		);
		$this->assertSame(
			array(),
			$this->get_scheduled_continuations(),
			'WP-CLI cleanup must not schedule continuation actions.'
		);
	}

	/**
	 * When a subclass overrides clear_deleted_action_logs_single_batch()
	 * without returning anything, WP-CLI cleanup must keep the previous
	 * single-batch behavior: the override is called exactly once with the
	 * original single-batch arguments, and the synchronous loop (which relies
	 * on the default implementation returning the deleted row count) is not
	 * used.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_clear_deleted_action_logs_uses_single_batch_for_overrides_in_wp_cli() {
		if ( ! defined( 'WP_CLI' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulates a WP-CLI request, confined to this process.
			define( 'WP_CLI', true );
		}

		$this->assertTrue( WP_CLI, 'The test must run in a WP-CLI context.' );

		$this->insert_orphan_logs( self::ORPHAN_ACTION_ID, 4500 );

		$logger = new class() extends ActionScheduler_DBLogger {
			/**
			 * Number of times the override has been called.
			 *
			 * @var int
			 */
			public $calls = 0;

			/**
			 * Arguments of the most recent call.
			 *
			 * @var array
			 */
			public $args = array();

			/**
			 * Override the single-batch cleanup without returning anything, as
			 * existing custom logger implementations may: the method historically
			 * returned void.
			 *
			 * @param int $action_id     Action ID.
			 * @param int $cutoff_log_id Cutoff log ID.
			 * @param int $batch         Batch index.
			 * @param int $batch_size    Batch size.
			 */
			public function clear_deleted_action_logs_single_batch( $action_id, $cutoff_log_id, $batch, $batch_size ) {
				++$this->calls;
				$this->args = array( $action_id, $cutoff_log_id, $batch, $batch_size );
			}
		};

		$logger->clear_deleted_action_logs( self::ORPHAN_ACTION_ID );

		$this->assertSame(
			1,
			$logger->calls,
			'The overridden method must be called exactly once: the synchronous loop may only run against the default implementation.'
		);
		$this->assertSame(
			array( self::ORPHAN_ACTION_ID, -1, 1, 4000 ),
			$logger->args,
			'The override must receive the original single-batch arguments.'
		);
	}

	/**
	 * Outside of WP-CLI, a single batch is deleted per call: any remainder is
	 * handed to a follow-up action, so that user requests never run a long
	 * DELETE query.
	 */
	public function test_clear_deleted_action_logs_deletes_a_single_batch_in_a_web_request() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->markTestSkipped( 'The web request behavior cannot be exercised in a WP-CLI context.' );
			return;
		}

		$log_count = 4500;
		$this->insert_orphan_logs( self::ORPHAN_ACTION_ID, $log_count );

		// The cleanup retains logs recorded after it begins, starting from the highest existing log ID.
		$cutoff_log_id = $this->get_cutoff_log_id( self::ORPHAN_ACTION_ID );

		$logger = new ActionScheduler_DBLogger();
		$logger->clear_deleted_action_logs( self::ORPHAN_ACTION_ID );

		$this->assertSame(
			500,
			$this->count_logs( self::ORPHAN_ACTION_ID ),
			'Only a single batch of 4000 rows may be deleted per web request.'
		);

		$continuations = $this->get_scheduled_continuations();
		$this->assertCount( 1, $continuations, 'The remainder must be handed to a single follow-up action.' );

		$continuation = reset( $continuations );
		$this->assertSame(
			array( self::ORPHAN_ACTION_ID, $cutoff_log_id, 2, 4000 ),
			$continuation->get_args(),
			'The follow-up action must carry the original cutoff and the next batch index.'
		);
	}

	/**
	 * Insert log rows that reference an action which no longer exists.
	 *
	 * @param int $action_id Action ID the logs are attached to.
	 * @param int $log_count Number of log rows to insert.
	 */
	private function insert_orphan_logs( $action_id, $log_count ) {
		global $wpdb;

		$row  = $wpdb->prepare( '(%d, %s, %s, %s)', $action_id, 'orphan log', '2020-01-01 00:00:00', '2020-01-01 00:00:00' );
		$rows = array_fill( 0, $log_count, $row );

		$wpdb->query( "INSERT INTO {$wpdb->actionscheduler_logs} (action_id, message, log_date_gmt, log_date_local) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$this->assertSame( $log_count, $this->count_logs( $action_id ), 'All of the orphan logs were inserted.' );
	}

	/**
	 * Count the log rows stored for an action.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return int
	 */
	private function count_logs( $action_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_logs} WHERE action_id = %d", $action_id ) );
	}

	/**
	 * Get the cutoff log ID a new cleanup run for an action starts with.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return int
	 */
	private function get_cutoff_log_id( $action_id ) {
		global $wpdb;

		return 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(log_id) FROM {$wpdb->actionscheduler_logs} WHERE action_id = %d", $action_id ) );
	}

	/**
	 * Get the pending continuation actions scheduled to delete more logs.
	 *
	 * @return ActionScheduler_Action[]
	 */
	private function get_scheduled_continuations() {
		return as_get_scheduled_actions(
			array(
				'hook'     => self::CONTINUATION_HOOK,
				'per_page' => -1,
			)
		);
	}

	public function a_hook_callback_that_throws_an_exception() {
		throw new \RuntimeException( 'Execution failed' );
	}
}
