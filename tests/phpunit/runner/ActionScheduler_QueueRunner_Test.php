<?php

/**
 * Class ActionScheduler_QueueRunner_Test
 * @group runners
 */
class ActionScheduler_QueueRunner_Test extends ActionScheduler_UnitTestCase {
	public function test_create_runner() {
		$store       = ActionScheduler::store();
		$runner      = ActionScheduler_Mocker::get_queue_runner( $store );
		$actions_run = $runner->run();

		$this->assertEquals( 0, $actions_run );
	}

	public function test_run() {
		$store  = ActionScheduler::store();
		$runner = ActionScheduler_Mocker::get_queue_runner( $store );
		$mock   = new MockAction();
		$random = md5( wp_rand() );

		add_action( $random, array( $mock, 'action' ) );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		for ( $i = 0; $i < 5; $i++ ) {
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$actions_run = $runner->run();

		remove_action( $random, array( $mock, 'action' ) );

		$this->assertEquals( 5, $mock->get_call_count() );
		$this->assertEquals( 5, $actions_run );
	}

	/**
	 * If a claim cannot be recorded, the runner should stop without executing anything, rather than running unclaimed
	 * actions (or looping over already-finished ones) indefinitely.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/419
	 */
	public function test_run_stops_when_claim_cannot_be_recorded() {
		global $wpdb;

		$store    = ActionScheduler::store();
		$runner   = ActionScheduler_Mocker::get_queue_runner( $store );
		$mock     = new MockAction();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );
		$attempts = 0;

		add_action( $hook, array( $mock, 'action' ) );
		$store->save_action( new ActionScheduler_Action( $hook, array( 'pending' ), $schedule ) );
		$store->mark_complete( $store->save_action( new ActionScheduler_Action( $hook, array( 'completed' ), $schedule ) ) );

		// Count execution attempts, and stop the runner after a few of them so that a regression fails rather than hangs.
		$count_attempts = function () use ( &$attempts ) {
			++$attempts;
		};
		$cap_attempts   = function ( $exceeded ) use ( &$attempts ) {
			return $exceeded || $attempts >= 10;
		};
		add_action( 'action_scheduler_before_execute', $count_attempts );
		add_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', $cap_attempts );

		$claims_table                 = $wpdb->actionscheduler_claims;
		$wpdb->actionscheduler_claims = $wpdb->prefix . 'actionscheduler_missing_claims_table';
		$suppress_errors              = $wpdb->suppress_errors( true );
		$exception                    = null;

		try {
			$runner->run();
		} catch ( RuntimeException $e ) {
			$exception = $e;
		} finally {
			$wpdb->actionscheduler_claims = $claims_table;
			$wpdb->suppress_errors( $suppress_errors );
			remove_action( 'action_scheduler_before_execute', $count_attempts );
			remove_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', $cap_attempts );
			remove_action( $hook, array( $mock, 'action' ) );
		}

		$this->assertInstanceOf( RuntimeException::class, $exception, 'The runner should stop with an exception.' );
		$this->assertSame( 0, $attempts, 'No actions should be attempted.' );
		$this->assertSame( 0, $mock->get_call_count(), 'The pending action should not run.' );
	}

	public function test_run_with_future_actions() {
		$store  = ActionScheduler::store();
		$runner = ActionScheduler_Mocker::get_queue_runner( $store );
		$mock   = new MockAction();
		$random = md5( wp_rand() );

		add_action( $random, array( $mock, 'action' ) );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( 'tomorrow' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$actions_run = $runner->run();

		remove_action( $random, array( $mock, 'action' ) );

		$this->assertEquals( 3, $mock->get_call_count() );
		$this->assertEquals( 3, $actions_run );
	}

	/**
	 * When an action is processed, it is set to "in-progress" (running) status immediately before the
	 * callback is invoked. If this fails (which could be because it is already in progress) then the
	 * action should be skipped.
	 *
	 * @return void
	 */
	public function test_run_with_action_that_is_already_in_progress() {
		$store     = ActionScheduler::store();
		$hook      = uniqid();
		$callback  = function () {};
		$count     = 0;
		$actions   = array();
		$completed = array();
		$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$actions[] = $store->save_action( new ActionScheduler_Action( $hook, array( $hook ), $schedule ) );
		}

		/**
		 * This function "sabotages" the next action by prematurely setting its status to "in-progress", simulating
		 * an edge case where a concurrent process runs the action.
		 */
		$saboteur = function () use ( &$count, $store, $actions ) {
			if ( 0 === $count++ ) {
				$store->log_execution( $actions[1] );
			}
		};

		/**
		 * @param int $action_id The ID of the recently completed action.
		 *
		 * @return void
		 */
		$spy = function ( $action_id ) use ( &$completed ) {
			$completed[] = $action_id;
		};

		add_action( 'action_scheduler_begin_execute', $saboteur );
		add_action( 'action_scheduler_completed_action', $spy );
		add_action( $hook, $callback );

		$actions_attempted = ActionScheduler_Mocker::get_queue_runner( $store )->run();

		remove_action( 'action_scheduler_begin_execute', $saboteur );
		remove_action( 'action_scheduler_completed_action', $spy );
		remove_action( $hook, $callback );

		$this->assertEquals( 3, $actions_attempted, 'The queue runner attempted to process all 3 actions.' );
		$this->assertEquals( array( $actions[0], $actions[2] ), $completed, 'Only two of the three actions were completed (one was skipped, because it was processed by a concurrent request).' );
	}

	public function test_completed_action_status() {
		$store     = ActionScheduler::store();
		$runner    = ActionScheduler_Mocker::get_queue_runner( $store );
		$random    = md5( wp_rand() );
		$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '12 hours ago' ) );
		$action    = new ActionScheduler_Action( $random, array(), $schedule );
		$action_id = $store->save_action( $action );

		$runner->run();

		$finished_action = $store->fetch_action( $action_id );

		$this->assertTrue( $finished_action->is_finished() );
	}

	public function test_next_instance_of_cron_action() {
		// Use a time of day that is always 11-12 hours away. With a fixed time, such as midnight, the test would fail if
		// run during the matching minute: a cron schedule starting 'now' then treats the current minute as its first run.
		$date = as_get_datetime_object( '+12 hours' );
		$date->setTime( (int) $date->format( 'G' ), 0 );

		// Create an action with a daily Cron expression.
		$random    = md5( wp_rand() );
		$action_id = ActionScheduler::factory()->cron( $random, array(), null, $date->format( '0 G * * *' ) );
		$store     = ActionScheduler::store();
		$runner    = ActionScheduler_Mocker::get_queue_runner( $store );

		// Make sure the 1st instance of the action is scheduled to occur at the expected time, and not before.
		$date->modify( '-1 minute' );
		$claim = $store->stake_claim( 10, $date );
		$this->assertCount( 0, $claim->get_actions() );

		$store->release_claim( $claim );

		$date->modify( '+1 minute' );

		$claim   = $store->stake_claim( 10, $date );
		$actions = $claim->get_actions();
		$this->assertCount( 1, $actions );

		$fetched_action_id = reset( $actions );
		$fetched_action    = $store->fetch_action( $fetched_action_id );

		$this->assertEquals( $fetched_action_id, $action_id );
		$this->assertEquals( $random, $fetched_action->get_hook() );
		$this->assertEqualsWithDelta( $date->getTimestamp(), $fetched_action->get_schedule()->get_date()->getTimestamp(), 1 );

		$store->release_claim( $claim );

		// Make sure the 2nd instance of the cron action is still scheduled to occur at the expected time.
		$runner->process_action( $action_id );

		$claim   = $store->stake_claim( 10, $date );
		$actions = $claim->get_actions();
		$this->assertCount( 1, $actions );

		$fetched_action_id = reset( $actions );
		$fetched_action    = $store->fetch_action( $fetched_action_id );

		$this->assertNotEquals( $fetched_action_id, $action_id );
		$this->assertEquals( $random, $fetched_action->get_hook() );
		$this->assertEqualsWithDelta( $date->getTimestamp(), $fetched_action->get_schedule()->get_date()->getTimestamp(), 1 );
	}

	public function test_next_instance_of_interval_action() {
		$random = md5( wp_rand() );
		$date   = as_get_datetime_object( '12 hours ago' );
		$store  = ActionScheduler::store();
		$runner = ActionScheduler_Mocker::get_queue_runner( $store );

		// Create an action to recur every 24 hours, with the first instance scheduled to run 12 hours ago.
		$action_id = ActionScheduler::factory()->create(
			array(
				'type'     => 'recurring',
				'hook'     => $random,
				'when'     => $date->getTimestamp(),
				'pattern'  => DAY_IN_SECONDS,
				'priority' => 2,
			)
		);

		// Make sure the 1st instance of the action is scheduled to occur 12 hours ago.
		$claim   = $store->stake_claim( 10, $date );
		$actions = $claim->get_actions();
		$this->assertCount( 1, $actions );

		$fetched_action_id = reset( $actions );
		$fetched_action    = $store->fetch_action( $fetched_action_id );

		$this->assertEquals( $fetched_action_id, $action_id );
		$this->assertEquals( $random, $fetched_action->get_hook() );
		$this->assertEqualsWithDelta( $date->getTimestamp(), $fetched_action->get_schedule()->get_date()->getTimestamp(), 1 );

		$store->release_claim( $claim );

		// Make sure after the queue is run, the 2nd instance of the action is scheduled to occur in 24 hours.
		$runner->run();

		$date    = as_get_datetime_object( '+1 day' );
		$claim   = $store->stake_claim( 10, $date );
		$actions = $claim->get_actions();
		$this->assertCount( 1, $actions );

		$fetched_action_id = reset( $actions );
		$fetched_action    = $store->fetch_action( $fetched_action_id );

		$this->assertNotEquals( $fetched_action_id, $action_id );
		$this->assertEquals( $random, $fetched_action->get_hook() );
		$this->assertEqualsWithDelta( $date->getTimestamp(), $fetched_action->get_schedule()->get_date()->getTimestamp(), 1 );
		$this->assertEquals( 2, $fetched_action->get_priority(), 'The replacement action should inherit the same priority as the original action.' );
		$store->release_claim( $claim );

		// Make sure the 3rd instance of the cron action is scheduled for 24 hours from now, as the action was run early, ahead of schedule.
		$runner->process_action( $fetched_action_id );
		$date = as_get_datetime_object( '+1 day' );

		$claim   = $store->stake_claim( 10, $date );
		$actions = $claim->get_actions();
		$this->assertCount( 1, $actions );

		$fetched_action_id = reset( $actions );
		$fetched_action    = $store->fetch_action( $fetched_action_id );

		$this->assertNotEquals( $fetched_action_id, $action_id );
		$this->assertEquals( $random, $fetched_action->get_hook() );
		$this->assertEqualsWithDelta( $date->getTimestamp(), $fetched_action->get_schedule()->get_date()->getTimestamp(), 1 );
	}

	/**
	 * As soon as one recurring action has been executed its replacement will be scheduled.
	 *
	 * This is true even if the current action fails. This makes sense, since a failure may be temporary in nature.
	 * However, if the same recurring action consistently fails then it is likely that there is a problem and we should
	 * stop creating new instances. This test outlines the expected behavior in this regard.
	 *
	 * @return void
	 */
	public function test_failing_recurring_actions_are_not_rescheduled_when_threshold_met() {
		$store           = ActionScheduler_Store::instance();
		$runner          = ActionScheduler_Mocker::get_queue_runner( $store );
		$created_actions = array();

		// Create 4 failed actions (one below the threshold of what counts as 'consistently failing').
		for ( $i = 0; $i < 3; $i++ ) {
			// We give each action a unique set of args, this illustrates that in the context of determining consistent
			// failure we care only about the hook and not other properties of the action.
			$args      = array( 'unique-' . $i => hash( 'md5', $i ) );
			$hook      = 'will-fail';
			$date      = as_get_datetime_object( 12 - $i . ' hours ago' );
			$action_id = as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, $hook, $args );
			$store->mark_failure( $action_id );
			$created_actions[] = $action_id;
		}

		// Now create a further action using the same hook, that is also destined to fail.
		$date              = as_get_datetime_object( '6 hours ago' );
		$pending_action_id = as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, $hook, $args );
		$created_actions[] = $pending_action_id;

		// Process the queue!
		$runner->run();

		$pending_actions = $store->query_actions(
			array(
				'hook'   => $hook,
				'args'   => $args,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);

		$new_pending_action_id = current( $pending_actions );

		// We now have 5 instances of the same recurring action. 4 have already failed, one is pending.
		$this->assertCount( 1, $pending_actions, 'If the threshold for consistent failure has not been met, a replacement action should have been scheduled.' );
		$this->assertNotContains( $new_pending_action_id, $created_actions, 'Confirm that the replacement action is new, and not one of those we created manually earlier in the test.' );

		// Process the pending action (we do this directly instead of via `$runner->run()` because it won't actually
		// become due for another hour).
		$runner->process_action( $new_pending_action_id );
		$pending_actions = $store->query_actions(
			array(
				'hook'   => $hook,
				'args'   => $args,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);

		// Now 5 instances of the same recurring action have all failed, therefore the threshold for consistent failure
		// has been met and, this time, a new action should *not* have been scheduled.
		$this->assertCount( 0, $pending_actions, 'The failure threshold (5 consecutive fails for recurring actions with the same signature) having been met, no further actions were scheduled.' );
	}

	/**
	 * If a corrupted action entry is being processed, it'll be canceled and its logs truncated leaving only a single log
	 * explaining the corrupted state. Cancelling should enable the recurring actions being re-created.
	 *
	 * @return void
	 */
	public function test_corrupted_actions_are_unscheduled() {
		global $wpdb;

		$store  = ActionScheduler_Store::instance();
		$logger = ActionScheduler_Logger::instance();
		$runner = ActionScheduler_Mocker::get_queue_runner( $store );

		$action_id = as_schedule_recurring_action( time(), HOUR_IN_SECONDS, 'corrupted-action' );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $action_id ) );

		// Mimic the corrupted state: truncate the schedule field to break unserialization and action object population.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->actionscheduler_actions} SET schedule = SUBSTRING(schedule, 1, 30) WHERE action_id = %d",
				$action_id
			)
		);

		$runner->process_action( $action_id );
		$logs = $logger->get_logs( $action_id );

		$this->assertSame( ActionScheduler_Store::STATUS_CANCELED, $store->get_status( $action_id ) );
		$this->assertCount( 1, $logs );
		$this->assertStringContainsString( 'This action data appears to be corrupt.', $logs[0]->get_message() );

		// Verify that a canceled corrupted action is visible in the user interface.
		$action = $store->fetch_action( $action_id );
		$this->assertInstanceOf( ActionScheduler_FinishedAction::class, $action );
		$this->assertInstanceOf( ActionScheduler_NullSchedule::class, $action->get_schedule() );

		$store->delete_action( $action_id );
	}

	/**
	 * If an action fails and the store then cannot mark it as failed, because another process deleted the action or
	 * already marked it as failed, the error is logged instead of escalating into a fatal error.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/970
	 *
	 * @return void
	 */
	public function test_action_that_cannot_be_marked_as_failed_does_not_cause_a_fatal_error() {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_970_' . md5( wp_rand() );
		$action_id = $store->save_action( new ActionScheduler_Action( $hook, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 minute ago' ) ) ) );

		$callback = function () {
			throw new Exception( 'Simulated failure of the action callback.' );
		};

		// Make the query that marks the action as failed update no rows, as it does when another process got there first.
		$update_no_rows = function ( $sql ) use ( $action_id ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE `{$wpdb->actionscheduler_actions}` SET `status` = 'failed'" ) ) {
				return $sql;
			}

			return str_replace( "WHERE `action_id` = {$action_id}", 'WHERE `action_id` = 0', $sql );
		};

		$execution_error     = null;
		$on_failed_execution = function ( $failed_action_id, $e ) use ( &$execution_error ) {
			$execution_error = $e;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		add_action( $hook, $callback );
		add_filter( 'query', $update_no_rows );
		add_action( 'action_scheduler_failed_execution', $on_failed_execution, 10, 2 );

		ActionScheduler_Mocker::get_queue_runner( $store )->process_action( $action_id );

		remove_action( $hook, $callback );
		remove_filter( 'query', $update_no_rows );
		remove_action( 'action_scheduler_failed_execution', $on_failed_execution, 10 );
		ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$this->assertInstanceOf( Exception::class, $execution_error, 'The action_scheduler_failed_execution hook still fires.' );
		$this->assertEquals( 'Simulated failure of the action callback.', $execution_error->getPrevious()->getMessage(), 'The hook receives the error raised by the action, not the one raised while marking it as failed.' );
		$this->assertStringContainsString( "Caught exception while marking action {$action_id} as failed: Unidentified action {$action_id}", stream_get_contents( $error_capture ) );
	}

	/**
	 * A recurring action may be deleted while its callback runs.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/970
	 * @dataProvider provide_recurring_action_callback_outcomes
	 *
	 * @param bool $callback_fails Whether the action callback throws.
	 */
	public function test_recurring_action_deleted_while_running_does_not_cause_a_fatal_error( $callback_fails ) {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_970_' . md5( wp_rand() );
		$schedule  = new ActionScheduler_IntervalSchedule( as_get_datetime_object( '1 minute ago' ), HOUR_IN_SECONDS );
		$action_id = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );

		// Delete the action while it runs, as another process might.
		$callback = function () use ( $store, $action_id, $callback_fails ) {
			$store->delete_action( $action_id );

			if ( $callback_fails ) {
				throw new Exception( 'Simulated failure of the action callback.' );
			}
		};

		add_action( $hook, $callback );

		$error_log = $this->capture_error_log(
			function () use ( $store, $action_id ) {
				ActionScheduler_Mocker::get_queue_runner( $store )->process_action( $action_id );
			}
		);

		$this->assertSame( 1, did_action( $hook ) );
		$this->assertFalse( as_has_scheduled_action( $hook ), 'The deleted action should not be rescheduled.' );
		$this->assertStringContainsString( "Did not schedule the next instance of action {$action_id}", $error_log, 'Skipping the next instance should be logged.' );
	}

	/**
	 * Data provider for test_recurring_action_deleted_while_running_does_not_cause_a_fatal_error().
	 *
	 * @return array<string, array{bool}>
	 */
	public function provide_recurring_action_callback_outcomes() {
		return array(
			'callback fails'    => array( true ),
			'callback succeeds' => array( false ),
		);
	}

	/**
	 * An action whose callback succeeds but deletes the action (or whose action another process deletes while it
	 * runs) has not failed, so it is not reported as a failure.
	 *
	 * @dataProvider provide_schedules_for_deleted_while_running
	 *
	 * @param ActionScheduler_Schedule $schedule Schedule of the action.
	 *
	 * @return void
	 */
	public function test_action_deleted_while_running_is_not_reported_as_failed( $schedule ) {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_deleted_while_running_' . md5( wp_rand() );
		$action_id = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );

		$callback = function () use ( $store, $action_id ) {
			$store->delete_action( $action_id );
		};

		$failed_executions   = 0;
		$on_failed_execution = function () use ( &$failed_executions ) {
			++$failed_executions;
		};

		add_action( $hook, $callback );
		add_action( 'action_scheduler_failed_execution', $on_failed_execution );

		try {
			$error_log = $this->capture_error_log(
				function () use ( $store, $action_id ) {
					ActionScheduler_Mocker::get_queue_runner( $store )->process_action( $action_id );
				}
			);
		} finally {
			remove_action( $hook, $callback );
			remove_action( 'action_scheduler_failed_execution', $on_failed_execution );
		}

		$this->assertSame( 1, did_action( $hook ), 'The callback ran.' );
		$this->assertSame( 0, $failed_executions, 'The action_scheduler_failed_execution hook does not fire.' );
		$this->assertStringNotContainsString( "Caught exception while marking action {$action_id} as failed", $error_log );
		$this->assertFalse( as_has_scheduled_action( $hook ), 'The deleted action is not rescheduled.' );
	}

	/**
	 * Data provider for test_action_deleted_while_running_is_not_reported_as_failed().
	 *
	 * @return array<string, array{ActionScheduler_Schedule}>
	 */
	public function provide_schedules_for_deleted_while_running() {
		return array(
			'single action'    => array( new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 minute ago' ) ) ),
			'recurring action' => array( new ActionScheduler_IntervalSchedule( as_get_datetime_object( '1 minute ago' ), HOUR_IN_SECONDS ) ),
		);
	}

	/**
	 * If an action that still exists cannot be marked as complete, that is still treated as a failure.
	 *
	 * @return void
	 */
	public function test_action_that_cannot_be_marked_as_complete_is_reported_as_failed() {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_cannot_mark_complete_' . md5( wp_rand() );
		$action_id = $store->save_action( new ActionScheduler_Action( $hook, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 minute ago' ) ) ) );

		$callback = function () {};

		// Make the query that marks the action as complete update no rows, while leaving the action in place.
		$update_no_rows = function ( $sql ) use ( $action_id ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE `{$wpdb->actionscheduler_actions}` SET `status` = 'complete'" ) ) {
				return $sql;
			}

			return str_replace( "WHERE `action_id` = {$action_id}", 'WHERE `action_id` = 0', $sql );
		};

		$execution_error     = null;
		$on_failed_execution = function ( $failed_action_id, $e ) use ( &$execution_error ) {
			$execution_error = $e;
		};

		add_action( $hook, $callback );
		add_filter( 'query', $update_no_rows );
		add_action( 'action_scheduler_failed_execution', $on_failed_execution, 10, 2 );

		try {
			ActionScheduler_Mocker::get_queue_runner( $store )->process_action( $action_id );
		} finally {
			remove_action( $hook, $callback );
			remove_filter( 'query', $update_no_rows );
			remove_action( 'action_scheduler_failed_execution', $on_failed_execution, 10 );
		}

		$this->assertInstanceOf( Exception::class, $execution_error, 'The action_scheduler_failed_execution hook fires.' );
		$this->assertStringContainsString( "Unidentified action {$action_id}", $execution_error->getMessage() );
		$this->assertSame( ActionScheduler_Store::STATUS_FAILED, $store->get_status( $action_id ) );
	}

	/**
	 * If a recurring action continually fails, it will not be re-scheduled. However, a hook makes it possible to
	 * exempt specific actions from this behavior (without impacting other unrelated recurring actions).
	 *
	 * @see self::test_failing_recurring_actions_are_not_rescheduled_when_threshold_met()
	 * @return void
	 */
	public function test_exceptions_can_be_made_for_failing_recurring_actions() {
		$store    = ActionScheduler_Store::instance();
		$runner   = ActionScheduler_Mocker::get_queue_runner( $store );
		$observed = 0;

		// Create 2 sets of 5 actions that have already past and have already failed (five being the threshold of what
		// counts as 'consistently failing').
		for ( $i = 0; $i < 4; $i++ ) {
			$date = as_get_datetime_object( 12 - $i . ' hours ago' );
			$store->mark_failure( as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, 'foo' ) );
			$store->mark_failure( as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, 'bar' ) );
		}

		// Add one more action (pending and past-due) to each set.
		$date = as_get_datetime_object( '6 hours ago' );
		as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, 'foo' );
		as_schedule_recurring_action( $date->getTimestamp(), HOUR_IN_SECONDS, 'bar' );

		// Define a filter function that allows scheduled actions for hook 'foo' to still be rescheduled, despite its
		// history of consistent failure.
		$filter = function( $is_failing, $action ) use ( &$observed ) {
			$observed++;
			return 'foo' === $action->get_hook() ? false : $is_failing;
		};

		// Process the queue with our consistent-failure filter function in place.
		add_filter( 'action_scheduler_recurring_action_is_consistently_failing', $filter, 10, 2 );
		$runner->run();

		// Check how many (if any) of our test actions were re-scheduled.
		$pending_foo_actions = $store->query_actions(
			array(
				'hook'   => 'foo',
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);
		$pending_bar_actions = $store->query_actions(
			array(
				'hook'   => 'bar',
				'status' => ActionScheduler_Store::STATUS_PENDING,
			)
		);

		// Expectations...
		$this->assertCount( 1, $pending_foo_actions, 'We expect a new instance of action "foo" will have been scheduled.' );
		$this->assertCount( 0, $pending_bar_actions, 'We expect no further instances of action "bar" will have been scheduled.' );
		$this->assertEquals( 2, $observed, 'We expect our callback to have been invoked twice, once in relation to each test action.' );

		// Clean-up...
		remove_filter( 'action_scheduler_recurring_action_is_consistently_failing', $filter, 10, 2 );
	}

	public function test_hooked_into_wp_cron() {
		$next = wp_next_scheduled( ActionScheduler_QueueRunner::WP_CRON_HOOK, array( 'WP Cron' ) );
		$this->assertNotEmpty( $next );
	}

	public function test_batch_count_limit() {
		$store  = ActionScheduler::store();
		$runner = ActionScheduler_Mocker::get_queue_runner( $store );
		$mock   = new MockAction();
		$random = md5( wp_rand() );

		add_action( $random, array( $mock, 'action' ) );
		$schedule = new ActionScheduler_SimpleSchedule( new ActionScheduler_DateTime( '1 day ago' ) );

		for ( $i = 0; $i < 2; $i++ ) {
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$claim = $store->stake_claim();

		$actions_run = $runner->run();

		$this->assertEquals( 0, $mock->get_call_count() );
		$this->assertEquals( 0, $actions_run );

		$store->release_claim( $claim );

		$actions_run = $runner->run();

		$this->assertEquals( 2, $mock->get_call_count() );
		$this->assertEquals( 2, $actions_run );

		remove_action( $random, array( $mock, 'action' ) );
	}

	public function test_changing_batch_count_limit() {
		$store    = ActionScheduler::store();
		$runner   = ActionScheduler_Mocker::get_queue_runner( $store );
		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( new ActionScheduler_DateTime( '1 day ago' ) );

		for ( $i = 0; $i < 30; $i++ ) {
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$claims = array();

		for ( $i = 0; $i < 5; $i++ ) {
			$claims[] = $store->stake_claim( 5 );
		}

		$mock1 = new MockAction();
		add_action( $random, array( $mock1, 'action' ) );
		$actions_run = $runner->run();
		remove_action( $random, array( $mock1, 'action' ) );

		$this->assertEquals( 0, $mock1->get_call_count() );
		$this->assertEquals( 0, $actions_run );

		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'return_6' ) );

		$mock2 = new MockAction();
		add_action( $random, array( $mock2, 'action' ) );
		$actions_run = $runner->run();
		remove_action( $random, array( $mock2, 'action' ) );

		$this->assertEquals( 5, $mock2->get_call_count() );
		$this->assertEquals( 5, $actions_run );

		remove_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'return_6' ) );

		for ( $i = 0; $i < 5; $i++ ) { // to make up for the actions we just processed.
			$action = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$store->save_action( $action );
		}

		$mock3 = new MockAction();
		add_action( $random, array( $mock3, 'action' ) );
		$actions_run = $runner->run();
		remove_action( $random, array( $mock3, 'action' ) );

		$this->assertEquals( 0, $mock3->get_call_count() );
		$this->assertEquals( 0, $actions_run );

		remove_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'return_6' ) );
	}

	public function return_6() {
		return 6;
	}

	public function test_store_fetch_action_failure_schedule_next_instance() {
		$random    = md5( wp_rand() );
		$schedule  = new ActionScheduler_IntervalSchedule( as_get_datetime_object( '12 hours ago' ), DAY_IN_SECONDS );
		$action    = new ActionScheduler_Action( $random, array(), $schedule );
		$action_id = ActionScheduler::store()->save_action( $action );

		// Set up a mock store that will throw an exception when fetching actions.
		$store = $this
					->getMockBuilder( 'ActionScheduler_wpPostStore' )
					->setMethods( array( 'fetch_action' ) )
					->getMock();
		$store
			->method( 'fetch_action' )
			->with( array( $action_id ) )
			->will( $this->throwException( new Exception() ) );

		// Set up a mock queue runner to verify that schedule_next_instance()
		// isn't called for an undefined $action.
		$runner = $this
					->getMockBuilder( 'ActionScheduler_QueueRunner' )
					->setConstructorArgs( array( $store ) )
					->setMethods( array( 'schedule_next_instance' ) )
					->getMock();
		$runner
			->expects( $this->never() )
			->method( 'schedule_next_instance' );

		$runner->run();

		// Set up a mock store that will throw an exception when fetching actions.
		$store2 = $this
					->getMockBuilder( 'ActionScheduler_wpPostStore' )
					->setMethods( array( 'fetch_action' ) )
					->getMock();
		$store2
			->method( 'fetch_action' )
			->with( array( $action_id ) )
			->willReturn( null );

		// Set up a mock queue runner to verify that schedule_next_instance()
		// isn't called for an undefined $action.
		$runner2 = $this
					->getMockBuilder( 'ActionScheduler_QueueRunner' )
					->setConstructorArgs( array( $store ) )
					->setMethods( array( 'schedule_next_instance' ) )
					->getMock();
		$runner2
			->expects( $this->never() )
			->method( 'schedule_next_instance' );

		$runner2->run();
	}

	/**
	 * Checks that actions are processed in the correct order. Specifically, that past-due actions are not
	 * penalized in favor of newer async actions.
	 *
	 * @return void
	 */
	public function test_order_in_which_actions_are_processed() {
		/** @var ActionScheduler_Store $store */
		$store           = ActionScheduler::store();
		$runner          = ActionScheduler_Mocker::get_queue_runner( $store );
		$execution_order = array();
		$past_due_action = as_schedule_single_action( time() - HOUR_IN_SECONDS, __METHOD__, array( 'execute' => 'first' ) );
		$async_action    = as_enqueue_async_action( __METHOD__, array( 'execute' => 'second' ) );

		$monitor = function ( $order ) use ( &$execution_order ) {
			$execution_order[] = $order;
		};

		add_action( __METHOD__, $monitor );
		$runner->run();
		remove_action( __METHOD__, $monitor );

		$this->assertEquals(
			array(
				'first',
				'second',
			),
			$execution_order
		);
	}

	/**
	 * Tests the ability of the queue runner to accommodate a range of error conditions (raised recoverable errors
	 * under PHP 5.6, thrown errors under PHP 7.0 upwards, and exceptions under all supported versions).
	 *
	 * @return void
	 */
	public function test_recoverable_errors_do_not_break_queue_runner() {
		$executed = 0;
		as_enqueue_async_action( 'foo' );
		as_enqueue_async_action( 'bar' );
		as_enqueue_async_action( 'baz' );
		as_enqueue_async_action( 'foobar' );

		/**
		 * Trigger a custom user error.
		 *
		 * @return void
		 */
		$foo = function () use ( &$executed ) {
			$executed++;
			trigger_error( 'Trouble.', E_USER_ERROR ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		};

		/**
		 * Throw an exception.
		 *
		 * @throws Exception Intentionally raised for testing purposes.
		 *
		 * @return void
		 */
		$bar = function () use ( &$executed ) {
			$executed++;
			throw new Exception( 'More trouble.' );
		};

		/**
		 * Trigger a recoverable fatal error. Under PHP 5.6 the error will be raised, and under PHP 7.0 and higher the
		 * error will be thrown (different mechanisms are needed to support this difference).
		 *
		 * @throws Throwable Intentionally raised for testing purposes.
		 *
		 * @return void
		 */
		$baz = function () use ( &$executed ) {
			$executed++;
			(string) (object) array();
		};

		/**
		 * A problem-free callback.
		 *
		 * @return void
		 */
		$foobar = function () use ( &$executed ) {
			$executed++;
		};

		add_action( 'foo', $foo );
		add_action( 'bar', $bar );
		add_action( 'baz', $baz );
		add_action( 'foobar', $foobar );

		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();
		$this->assertEquals( 4, $executed, 'All enqueued actions ran as expected despite errors and exceptions being raised by the first actions in the set.' );

		remove_action( 'foo', $foo );
		remove_action( 'bar', $bar );
		remove_action( 'baz', $baz );
		remove_action( 'foobar', $foobar );
	}

	/**
	 * Test that init() sets up the WP Cron event and the async request dispatcher.
	 */
	public function test_init_sets_up_cron_and_async_dispatch() {
		$runner = ActionScheduler_Mocker::get_queue_runner();
		$this->clear_queue_runner_cron_event();

		$runner->init();

		$this->assertNotFalse(
			wp_next_scheduled( ActionScheduler_QueueRunner::WP_CRON_HOOK, array( 'WP Cron' ) ),
			'The WP Cron event to run the queue should be scheduled.'
		);
		$this->assertNotFalse(
			has_action( 'shutdown', array( $runner, 'maybe_dispatch_async_request' ) ),
			'The async request dispatcher should be hooked into shutdown.'
		);
	}

	/**
	 * Test that init() sets up no queue callback, cron event or shutdown callback during a plugin uninstall.
	 *
	 * WordPress deletes the host plugin's files later in the same request, so anything that runs after
	 * that point would fatal on the missing classes, and the cron event would outlive the code that serves it.
	 */
	public function test_init_skips_cron_and_async_dispatch_when_uninstalling() {
		$runner       = ActionScheduler_Mocker::get_queue_runner();
		$run_callback = array( ActionScheduler_QueueRunner::instance(), 'run' );
		$priority     = has_action( ActionScheduler_QueueRunner::WP_CRON_HOOK, $run_callback );
		$this->clear_queue_runner_cron_event();
		remove_action( ActionScheduler_QueueRunner::WP_CRON_HOOK, $run_callback, $priority );
		$was_uninstalling = $this->set_uninstalling( true );

		try {
			$runner->init();

			$this->assertFalse(
				has_action( ActionScheduler_QueueRunner::WP_CRON_HOOK, $run_callback ),
				'The queue runner should not be hooked into the WP Cron hook during an uninstall.'
			);
			$this->assertFalse(
				wp_next_scheduled( ActionScheduler_QueueRunner::WP_CRON_HOOK, array( 'WP Cron' ) ),
				'No WP Cron event should be scheduled during an uninstall.'
			);
			$this->assertFalse(
				has_action( 'shutdown', array( $runner, 'maybe_dispatch_async_request' ) ),
				'The async request dispatcher should not be hooked into shutdown during an uninstall.'
			);
		} finally {
			$this->set_uninstalling( $was_uninstalling );

			if ( false !== $priority ) {
				add_action( ActionScheduler_QueueRunner::WP_CRON_HOOK, $run_callback, $priority );
			}
		}
	}

	/**
	 * An action that schedules several new actions with its own hook while it is being executed (for instance, when
	 * splitting work into batches) should be reported in a single log entry on that action, rather than one entry per
	 * new action. Actions it schedules with other hooks should not be included.
	 *
	 * @return void
	 */
	public function test_action_rescheduling_itself_several_times_is_logged_once() {
		$hook           = __METHOD__;
		$runner         = ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() );
		$new_action_ids = array();

		$fan_out = function () use ( $hook, &$new_action_ids ) {
			foreach ( array( 1, 2, 3 ) as $batch ) {
				$new_action_ids[] = as_enqueue_async_action( $hook, array( $batch ) );
				as_enqueue_async_action( $hook . '_other', array( $batch ) );
			}
		};

		add_action( $hook, $fan_out );
		$action_id = as_enqueue_async_action( $hook );
		$runner->process_action( $action_id, 'Unit Tests' );
		remove_action( $hook, $fan_out );

		$this->assertSame( 1, did_action( 'action_scheduler_rescheduled_during_execution' ), 'The rescheduling was reported once.' );
		$this->assertContains(
			'action rescheduled itself during execution (new action IDs: ' . implode( ', ', $new_action_ids ) . ')',
			$this->get_log_messages( $action_id ),
			'The executing action was logged as having rescheduled itself, listing only the same-hook IDs, in order.'
		);
	}

	/**
	 * The next instance of a recurring action is scheduled by the queue runner after execution, which is routine and
	 * should not be reported.
	 *
	 * @return void
	 */
	public function test_routine_scheduling_of_the_next_recurring_instance_is_not_logged() {
		$hook   = __METHOD__;
		$runner = ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() );

		add_action( $hook, '__return_null' );
		$action_id = as_schedule_recurring_action( time() - MINUTE_IN_SECONDS, HOUR_IN_SECONDS, $hook );
		$runner->process_action( $action_id, 'Unit Tests' );
		remove_action( $hook, '__return_null' );

		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'The next instance of the recurring action was scheduled.'
		);
		$this->assertSame( 0, did_action( 'action_scheduler_rescheduled_during_execution' ), 'The next recurring instance is not treated as rescheduling.' );
	}

	/**
	 * Rescheduling should still be detected if the action subsequently fails.
	 *
	 * @return void
	 */
	public function test_action_rescheduling_itself_before_failing_is_logged() {
		$hook          = __METHOD__;
		$runner        = ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() );
		$new_action_id = 0;

		$reschedule_then_fail = function () use ( $hook, &$new_action_id ) {
			$new_action_id = as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, array( 'retry' ) );
			throw new Exception( 'Execution failed' );
		};

		add_action( $hook, $reschedule_then_fail );
		$action_id = as_enqueue_async_action( $hook );
		$runner->process_action( $action_id, 'Unit Tests' );
		remove_action( $hook, $reschedule_then_fail );

		$this->assertSame( ActionScheduler_Store::STATUS_FAILED, ActionScheduler::store()->get_status( $action_id ) );
		$this->assertContains( "action rescheduled itself during execution (new action IDs: {$new_action_id})", $this->get_log_messages( $action_id ) );
	}

	/**
	 * Custom stores may only pass the action ID to the action_scheduler_stored_action hook, in which case the stored
	 * action should be fetched in order to compare hooks.
	 *
	 * @return void
	 */
	public function test_rescheduling_is_detected_when_the_store_only_passes_the_action_id() {
		$hook             = __METHOD__;
		$runner           = ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() );
		$same_hook_id     = as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, array( 'same hook' ) );
		$other_hook_id    = as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook . '_other' );
		$mimic_old_stores = function () use ( $same_hook_id, $other_hook_id ) {
			foreach ( array( $other_hook_id, $same_hook_id ) as $stored_action_id ) {
				do_action( 'action_scheduler_stored_action', $stored_action_id ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Invoke an existing hook, not a new declaration.
			}
		};

		add_action( $hook, $mimic_old_stores );
		$action_id = as_enqueue_async_action( $hook );
		$runner->process_action( $action_id, 'Unit Tests' );
		remove_action( $hook, $mimic_old_stores );

		$this->assertContains( "action rescheduled itself during execution (new action IDs: {$same_hook_id})", $this->get_log_messages( $action_id ) );
	}

	/**
	 * Detection runs inside the store's save routine, so if fetching the stored action throws, that should not cause
	 * the action being executed to fail.
	 *
	 * @return void
	 */
	public function test_failure_to_fetch_a_stored_action_does_not_fail_the_running_action() {
		$hook          = __METHOD__;
		$unfetchable   = as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, array( 'unfetchable' ) );
		$store         = new class( $unfetchable ) extends ActionScheduler_DBStore {
			/**
			 * @var int ID of the action that cannot be fetched.
			 */
			private $unfetchable;

			/**
			 * @param int $unfetchable ID of the action that cannot be fetched.
			 */
			public function __construct( $unfetchable ) {
				$this->unfetchable = $unfetchable;
			}

			/**
			 * @param int $action_id Action ID.
			 *
			 * @return ActionScheduler_Action
			 * @throws RuntimeException When asked for the unfetchable action.
			 */
			public function fetch_action( $action_id ) {
				if ( (int) $action_id === $this->unfetchable ) {
					throw new RuntimeException( 'Unable to fetch action.' );
				}

				return parent::fetch_action( $action_id );
			}
		};
		$runner        = ActionScheduler_Mocker::get_queue_runner( $store );
		$mimic_storage = function () use ( $unfetchable ) {
			do_action( 'action_scheduler_stored_action', $unfetchable ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Invoke an existing hook, not a new declaration.
		};

		add_action( $hook, $mimic_storage );
		$action_id = as_enqueue_async_action( $hook );
		$runner->process_action( $action_id, 'Unit Tests' );
		remove_action( $hook, $mimic_storage );

		$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, $store->get_status( $action_id ) );
		$this->assertSame( 0, did_action( 'action_scheduler_rescheduled_during_execution' ), 'An action that cannot be fetched is not reported.' );
	}

	/**
	 * Returns the log messages recorded for an action, oldest first.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return string[]
	 */
	private function get_log_messages( $action_id ) {
		return array_map(
			function ( $entry ) {
				return $entry->get_message();
			},
			ActionScheduler_Logger::instance()->get_logs( $action_id )
		);
	}

	/**
	 * When a recurring action completes, its next instance should already exist. Otherwise, code that checks for an
	 * existing action before scheduling one (a common pattern on `init`) can find nothing and create a duplicate.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/698
	 */
	public function test_next_instance_of_recurring_action_exists_before_completion() {
		$hook      = 'as_test_698_' . md5( wp_rand() );
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '1 minute ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );
		$found     = null;

		add_action( $hook, '__return_null' );

		// Simulate concurrent requests, which try to schedule the same action at the moment the current one completes.
		$on_complete = function ( $completed_action_id ) use ( $action_id, $hook, &$found ) {
			if ( $completed_action_id !== $action_id ) {
				return;
			}

			$found = as_has_scheduled_action( $hook );

			if ( ! $found ) {
				as_schedule_recurring_action( time(), HOUR_IN_SECONDS, $hook );
			}

			as_schedule_recurring_action( time(), HOUR_IN_SECONDS, $hook, array(), '', true );
		};

		add_action( 'action_scheduler_completed_action', $on_complete );
		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();
		remove_action( 'action_scheduler_completed_action', $on_complete );

		$this->assertTrue( $found, 'The next instance exists by the time the current action is marked complete.' );
		$this->assertEquals( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( $action_id ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'Exactly one pending instance of the recurring action exists.'
		);
	}

	/**
	 * If the action cannot be marked as complete after its next instance was scheduled, it is marked as failed, but a
	 * second instance must not be scheduled.
	 */
	public function test_recurring_action_is_rescheduled_once_if_marking_complete_fails() {
		$hook      = 'as_test_698_' . md5( wp_rand() );
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '1 minute ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );
		add_action( $hook, '__return_null' );

		$on_complete = function ( $completed_action_id ) use ( $action_id ) {
			if ( $completed_action_id === $action_id ) {
				throw new Exception( 'Simulated failure while marking the action as complete.' );
			}
		};

		add_action( 'action_scheduler_completed_action', $on_complete );
		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();
		remove_action( 'action_scheduler_completed_action', $on_complete );

		$this->assertEquals( ActionScheduler_Store::STATUS_FAILED, ActionScheduler::store()->get_status( $action_id ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'Exactly one pending instance of the recurring action exists.'
		);
	}

	/**
	 * A recurring action that ran successfully is still marked complete if scheduling its next instance raises an
	 * error. As before, the error is not swallowed.
	 */
	public function test_recurring_action_is_marked_complete_if_rescheduling_errors() {
		$store     = ActionScheduler::store();
		$hook      = 'as_test_698_' . md5( wp_rand() );
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '1 minute ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );
		$error     = null;

		add_action( $hook, '__return_null' );

		$runner = new class( $store ) extends ActionScheduler_QueueRunner {
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
			protected function schedule_next_instance( ActionScheduler_Action $action, $action_id ) {
				throw new Error( 'Simulated error while scheduling the next instance.' );
			}
		};

		try {
			$runner->process_action( $action_id );
		} catch ( Error $e ) {
			$error = $e;
		}

		$this->assertInstanceOf( Error::class, $error, 'The error raised while scheduling the next instance is re-thrown.' );
		$this->assertEquals( 'Simulated error while scheduling the next instance.', $error->getMessage() );
		$this->assertEquals( ActionScheduler_Store::STATUS_COMPLETE, $store->get_status( $action_id ), 'The action is marked complete.' );
	}

	/**
	 * When a recurring action fails, its next instance should already exist by the time it is marked as failed, as on
	 * success. Otherwise, code that checks for an existing action before scheduling one can find nothing and create a
	 * duplicate.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/1416
	 */
	public function test_next_instance_of_recurring_action_exists_before_failure() {
		$hook      = 'as_test_1416_' . md5( wp_rand() );
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '1 minute ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );
		$found     = null;

		$fail = function () {
			throw new Exception( 'Simulated failure of a recurring action.' );
		};

		// Simulate concurrent requests, which try to schedule the same action at the moment the current one fails.
		$on_failure = function ( $failed_action_id ) use ( $action_id, $hook, &$found ) {
			if ( $failed_action_id !== $action_id ) {
				return;
			}

			$found = as_has_scheduled_action( $hook );

			if ( ! $found ) {
				as_schedule_recurring_action( time(), HOUR_IN_SECONDS, $hook );
			}

			as_schedule_recurring_action( time(), HOUR_IN_SECONDS, $hook, array(), '', true );
		};

		add_action( $hook, $fail );
		add_action( 'action_scheduler_failed_execution', $on_failure );
		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();
		remove_action( 'action_scheduler_failed_execution', $on_failure );
		remove_action( $hook, $fail );

		$this->assertTrue( $found, 'The next instance exists by the time the current action is marked as failed.' );
		$this->assertEquals( ActionScheduler_Store::STATUS_FAILED, ActionScheduler::store()->get_status( $action_id ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'Exactly one pending instance of the recurring action exists.'
		);
	}

	/**
	 * A failing recurring action is still marked as failed if scheduling its next instance raises an error, and the
	 * error is not swallowed.
	 */
	public function test_failing_recurring_action_is_marked_failed_if_rescheduling_errors() {
		$store     = ActionScheduler::store();
		$hook      = 'as_test_1416_' . md5( wp_rand() );
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '1 minute ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );
		$error     = null;

		$fail = function () {
			throw new Exception( 'Simulated failure of a recurring action.' );
		};
		add_action( $hook, $fail );

		$runner = new class( $store ) extends ActionScheduler_QueueRunner {
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
			protected function schedule_next_instance( ActionScheduler_Action $action, $action_id ) {
				throw new Error( 'Simulated error while scheduling the next instance.' );
			}
		};

		try {
			$runner->process_action( $action_id );
		} catch ( Error $e ) {
			$error = $e;
		}

		remove_action( $hook, $fail );

		$this->assertInstanceOf( Error::class, $error, 'The error raised while scheduling the next instance is re-thrown.' );
		$this->assertEquals( 'Simulated error while scheduling the next instance.', $error->getMessage() );
		$this->assertEquals( ActionScheduler_Store::STATUS_FAILED, $store->get_status( $action_id ), 'The action is marked as failed.' );
	}

	/**
	 * Whether a failing recurring action is consistently failing is now decided before it is marked as failed. The
	 * consistent-failure filter must still run once per failure, and a consistently failing action must still not be
	 * rescheduled, nor its next instance be created and then removed.
	 */
	public function test_consistently_failing_recurring_action_is_assessed_once_and_not_rescheduled() {
		$store    = ActionScheduler::store();
		$hook     = 'as_test_1416_' . md5( wp_rand() );
		$observed = 0;
		$stored   = 0;

		// Four earlier failures, then a pending, past-due instance that will fail too: five in a row.
		for ( $i = 0; $i < 4; $i++ ) {
			$store->mark_failure( as_schedule_recurring_action( as_get_datetime_object( 12 - $i . ' hours ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook ) );
		}
		$action_id = as_schedule_recurring_action( as_get_datetime_object( '6 hours ago' )->getTimestamp(), HOUR_IN_SECONDS, $hook );

		$fail              = function () {
			throw new Exception( 'Simulated failure of a recurring action.' );
		};
		$count_assessments = function ( $is_failing ) use ( &$observed ) {
			++$observed;
			return $is_failing;
		};
		$count_stored      = function ( $stored_action_id ) use ( $action_id, &$stored ) {
			if ( $stored_action_id !== $action_id ) {
				++$stored;
			}
		};

		add_action( $hook, $fail );
		add_filter( 'action_scheduler_recurring_action_is_consistently_failing', $count_assessments );
		add_action( 'action_scheduler_stored_action', $count_stored );
		ActionScheduler_Mocker::get_queue_runner( $store )->process_action( $action_id );
		remove_action( 'action_scheduler_stored_action', $count_stored );
		remove_filter( 'action_scheduler_recurring_action_is_consistently_failing', $count_assessments );
		remove_action( $hook, $fail );

		$this->assertEquals( ActionScheduler_Store::STATUS_FAILED, $store->get_status( $action_id ) );
		$this->assertEquals( 1, $observed, 'The consistent-failure filter runs once.' );
		$this->assertEquals( 0, $stored, 'No next instance is stored for a consistently failing action.' );
		$this->assertCount(
			0,
			as_get_scheduled_actions(
				array(
					'hook'   => $hook,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'A consistently failing recurring action is not rescheduled.'
		);
	}

	/**
	 * Unschedule the queue runner cron event scheduled while bootstrapping the test suite.
	 *
	 * @return void
	 */
	private function clear_queue_runner_cron_event() {
		wp_clear_scheduled_hook( ActionScheduler_QueueRunner::WP_CRON_HOOK, array( 'WP Cron' ) );
		wp_clear_scheduled_hook( ActionScheduler_QueueRunner::WP_CRON_HOOK );
	}
}
