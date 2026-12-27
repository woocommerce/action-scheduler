<?php

/**
 * Class ActionScheduler_QueueCleaner_Test
 */
class ActionScheduler_QueueCleaner_Test extends ActionScheduler_UnitTestCase {

	/**
	 * @testdox clean_actions() invokes purge_orphan_claims() once at the end of a cleaning pass.
	 */
	public function test_clean_actions_purges_orphan_claims_once() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();

		// No actions to delete, so delete_action() is never called.
		$store->expects( $this->never() )->method( 'delete_action' );

		// But purge_orphan_claims() must be called exactly once, after the loop over statuses.
		$store->expects( $this->once() )
			->method( 'purge_orphan_claims' )
			->willReturn( 0 );

		// query_actions() returns 0 matching actions for every status, so no batches are processed.
		$store->expects( $this->any() )
			->method( 'query_actions' )
			->willReturn( array() );

		$statuses = array( 'complete', 'canceled' );
		$cutoff   = as_get_datetime_object( '31 days ago' );

		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->clean_actions( $statuses, $cutoff, 100, 'CLI' );
	}

	/**
	 * @testdox clean_actions() calls purge_orphan_claims() even when the cleaning pass actually deleted actions.
	 */
	public function test_clean_actions_purges_orphan_claims_after_real_deletions() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();

		// Two fake action IDs will be deleted.
		$store->expects( $this->exactly( 2 ) )
			->method( 'delete_action' )
			->willReturn( true );

		// query_actions() returns two pending IDs, then an empty list so the loop terminates.
		$store->expects( $this->any() )
			->method( 'query_actions' )
			->willReturnOnConsecutiveCalls( array( 1, 2 ), array() );

		// purge_orphan_claims() is called exactly once after the loop finishes.
		$store->expects( $this->once() )
			->method( 'purge_orphan_claims' )
			->willReturn( 1 );

		$statuses = array( 'complete', 'canceled' );
		$cutoff   = as_get_datetime_object( '31 days ago' );

		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$deleted = $cleaner->clean_actions( $statuses, $cutoff, 20, 'CLI' );

		$this->assertCount( 2, $deleted );
	}

	public function test_delete_old_actions() {
		$store    = ActionScheduler::store();
		$runner   = ActionScheduler_Mocker::get_queue_runner( $store );
		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		$created_actions = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$action            = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $random ), $schedule );
			$created_actions[] = $store->save_action( $action );
		}

		$runner->run();

		add_filter( 'action_scheduler_retention_period', '__return_zero' ); // delete any finished job.
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaned = $cleaner->delete_old_actions();
		remove_filter( 'action_scheduler_retention_period', '__return_zero' );

		$this->assertIsArray( $cleaned, 'ActionScheduler_QueueCleaner::delete_old_actions() returns an array.' );
		$this->assertCount( 5, $cleaned, 'ActionScheduler_QueueCleaner::delete_old_actions() deleted the expected number of actions.' );

		foreach ( $created_actions as $action_id ) {
			$action = $store->fetch_action( $action_id );
			$this->assertFalse( $action->is_finished() ); // it's a NullAction.
		}
	}

	public function test_invalid_retention_period_filter_hook() {
		// Non-integer inputs are managed through type casting and range checking.
		add_filter( 'action_scheduler_retention_period', '__return_null' );
		$cleaner = new ActionScheduler_QueueCleaner( ActionScheduler::store() );
		$result  = $cleaner->delete_old_actions();
		remove_filter( 'action_scheduler_retention_period', '__return_null' );

		$this->assertIsArray(
			$result,
			'ActionScheduler_QueueCleaner::delete_old_actions() can be invoked without a fatal error, even if the retention period was invalid.'
		);

		$this->assertCount(
			0,
			$result,
			'ActionScheduler_QueueCleaner::delete_old_actions() will not delete any actions if the retention period was invalid.'
		);
	}

	public function test_delete_canceled_actions() {
		$store = ActionScheduler::store();

		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		$created_actions = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$action    = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$action_id = $store->save_action( $action );
			$store->cancel_action( $action_id );
			$created_actions[] = $action_id;
		}

		// track the actions that are deleted.
		$mock_action = new MockAction();
		add_action( 'action_scheduler_deleted_action', array( $mock_action, 'action' ), 10, 1 );
		add_filter( 'action_scheduler_retention_period', '__return_zero' ); // delete any finished job.

		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_retention_period', '__return_zero' );
		remove_action( 'action_scheduler_deleted_action', array( $mock_action, 'action' ), 10 );

		$deleted_actions = array();
		foreach ( $mock_action->get_args() as $action ) {
			$deleted_actions[] = reset( $action );
		}

		$this->assertEqualSets( $created_actions, $deleted_actions );
	}

	public function test_cleanup_respects_unattempted_canceled_action_schedule() {
		$store   = new ActionScheduler_DBStore();
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$old     = $store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '45 days ago' ) ) ) );
		$recent  = $store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) ) ) );
		$store->cancel_action( $old );
		$store->cancel_action( $recent );

		$this->assertEqualSets( array( $old ), $cleaner->delete_old_actions() );
		$this->assertSame( ActionScheduler_Store::STATUS_CANCELED, $store->get_status( $recent ) );
	}

	public function test_cleanup_respects_unattempted_pending_action_schedule_and_batch_size() {
		global $wpdb;

		$store    = new ActionScheduler_DBStore();
		$cleaner  = new ActionScheduler_QueueCleaner( $store );
		$cutoff   = as_get_datetime_object( '2020-01-01 00:00:00' );
		$schedule = new ActionScheduler_SimpleSchedule( $cutoff );
		$zero     = ActionScheduler_StoreSchema::DEFAULT_DATE;
		$fixtures = array(
			array( '2020-01-01 00:00:00', $zero, true ),
			array( '2019-12-31 23:59:59', null, true ),
			array( '2020-01-01 00:00:01', $zero, false ),
			array( '2020-01-01 00:00:01', null, false ),
			array( $zero, $zero, false ),
			array( null, null, false ),
		);

		$eligible = array();
		$retained = array();
		foreach ( $fixtures as list( $scheduled, $last_attempt, $should_delete ) ) {
			$action_id = $store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule ) );
			$updated   = $wpdb->update(
				$wpdb->actionscheduler_actions,
				array(
					'scheduled_date_gmt' => $scheduled,
					'last_attempt_gmt'   => $last_attempt,
				),
				array( 'action_id' => $action_id )
			);
			$this->assertNotFalse( $updated );
			if ( $should_delete ) {
				$eligible[] = $action_id;
			} else {
				$retained[] = $action_id;
			}
		}

		$statuses = array( ActionScheduler_Store::STATUS_PENDING );
		$first    = $cleaner->clean_actions( $statuses, $cutoff, 1, 'CLI' );
		$second   = $cleaner->clean_actions( $statuses, $cutoff, 1, 'CLI' );

		$this->assertCount( 1, $first );
		$this->assertCount( 1, $second );
		$this->assertEqualSets( $eligible, array_merge( $first, $second ) );
		$this->assertSame( array(), $cleaner->clean_actions( $statuses, $cutoff, 1, 'CLI' ) );
		foreach ( $retained as $action_id ) {
			$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $action_id ) );
		}
	}

	public function test_cleanup_prefers_last_attempt_to_scheduled_date() {
		global $wpdb;

		$store    = new ActionScheduler_DBStore();
		$cleaner  = new ActionScheduler_QueueCleaner( $store );
		$older    = '2020-01-01 00:00:00';
		$newer    = '2020-01-02 00:00:00';
		$statuses = array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_FAILED, ActionScheduler_Store::STATUS_RUNNING );
		$eligible = array();
		$retained = array();

		$attempt_dates = array(
			$older => $newer,
			$newer => $older,
		);
		foreach ( $statuses as $status ) {
			foreach ( $attempt_dates as $scheduled => $last_attempt ) {
				$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( $scheduled ) );
				$action_id = $store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule ) );
				$this->assertSame(
					1,
					$wpdb->update(
						$wpdb->actionscheduler_actions,
						array(
							'status'           => $status,
							'last_attempt_gmt' => $last_attempt,
						),
						array( 'action_id' => $action_id )
					)
				);
				if ( $older === $last_attempt ) {
					$eligible[] = $action_id;
				} else {
					$retained[ $action_id ] = $status;
				}
			}
		}

		$this->assertEqualSets( $eligible, $cleaner->clean_actions( $statuses, as_get_datetime_object( $older ) ) );
		foreach ( $retained as $action_id => $status ) {
			$this->assertSame( $status, $store->get_status( $action_id ) );
		}
	}

	public function test_cleanup_uses_post_store_modification_date() {
		global $wpdb;

		$store = new ActionScheduler_wpPostStore();
		if ( ! taxonomy_exists( ActionScheduler_wpPostStore::GROUP_TAXONOMY ) ) {
			$store->init();
		}

		$cleaner  = new ActionScheduler_QueueCleaner( $store );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '2020-01-01 00:00:00' ) );
		$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );
		$old      = $store->save_action( $action );
		$recent   = $store->save_action( $action );
		$store->cancel_action( $old );
		$store->cancel_action( $recent );

		$cutoff = as_get_datetime_object( '2020-01-02 00:00:00' );
		$this->assertSame( 1, $wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $cutoff->format( 'Y-m-d H:i:s' ) ), array( 'ID' => $old ) ) );
		$this->assertEqualSets( array( $old ), $cleaner->clean_actions( array( ActionScheduler_Store::STATUS_CANCELED ), $cutoff ) );
		$this->assertSame( ActionScheduler_Store::STATUS_CANCELED, $store->get_status( $recent ) );
	}

	public function test_do_not_delete_recent_actions() {
		$store    = ActionScheduler::store();
		$runner   = ActionScheduler_Mocker::get_queue_runner( $store );
		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		$created_actions = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$action            = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$created_actions[] = $store->save_action( $action );
		}

		$runner->run();

		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->delete_old_actions();

		foreach ( $created_actions as $action_id ) {
			$action = $store->fetch_action( $action_id );
			$this->assertTrue( $action->is_finished() ); // It's a FinishedAction.
		}
	}

	public function test_reset_unrun_actions() {
		$store = ActionScheduler::store();

		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		$created_actions = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$action            = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$created_actions[] = $store->save_action( $action );
		}

		$store->stake_claim( 10 );

		// don't actually process the jobs, to simulate a request that timed out.

		add_filter( 'action_scheduler_timeout_period', '__return_zero' ); // delete any finished job.
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->reset_timeouts();

		remove_filter( 'action_scheduler_timeout_period', '__return_zero' );

		$claim = $store->stake_claim( 10 );
		$this->assertEqualSets( $created_actions, $claim->get_actions() );
	}

	public function test_do_not_reset_failed_action() {
		$store    = ActionScheduler::store();
		$random   = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );

		$created_actions = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$action            = new ActionScheduler_Action( $random, array( $random ), $schedule );
			$created_actions[] = $store->save_action( $action );
		}

		$claim = $store->stake_claim( 10 );
		foreach ( $claim->get_actions() as $action_id ) {
			// simulate the first action interrupted by an uncatchable fatal error.
			$store->log_execution( $action_id );
			break;
		}

		add_filter( 'action_scheduler_timeout_period', '__return_zero' ); // delete any finished job.
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->reset_timeouts();
		remove_filter( 'action_scheduler_timeout_period', '__return_zero' );

		$new_claim = $store->stake_claim( 10 );
		$this->assertCount( 4, $new_claim->get_actions() );

		add_filter( 'action_scheduler_failure_period', '__return_zero' );
		$cleaner->mark_failures();
		remove_filter( 'action_scheduler_failure_period', '__return_zero' );

		$failed = $store->query_actions( array( 'status' => ActionScheduler_Store::STATUS_FAILED ) );
		$this->assertEquals( $created_actions[0], $failed[0] );
		$this->assertCount( 1, $failed );
	}

	/**
	 * @testdox A timed-out action that cannot be marked as failed is logged and skipped, rather than stopping the others.
	 */
	public function test_mark_failures_continues_past_an_action_that_cannot_be_updated() {
		$store    = new ActionScheduler_DBStore();
		$hook     = 'as_test_mark_failures_' . md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 day ago' ) );
		$stuck_id = $store->save_action( new ActionScheduler_Action( $hook, array( 1 ), $schedule ) );
		$other_id = $store->save_action( new ActionScheduler_Action( $hook, array( 2 ), $schedule ) );

		// Both actions were interrupted by an uncatchable fatal error.
		$store->log_execution( $stuck_id );
		$store->log_execution( $other_id );

		// Make the query that marks the first action as failed update no rows, as it would if that query failed.
		$update_no_rows = function ( $sql ) use ( $stuck_id ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE `{$wpdb->actionscheduler_actions}` SET `status` = 'failed'" ) ) {
				return $sql;
			}

			return str_replace( "WHERE `action_id` = {$stuck_id}", 'WHERE `action_id` = 0', $sql );
		};

		$failed_hook_ids = array();
		$on_failed       = function ( $action_id ) use ( &$failed_hook_ids ) {
			$failed_hook_ids[] = (int) $action_id;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		add_filter( 'query', $update_no_rows );
		add_filter( 'action_scheduler_failure_period', '__return_zero' );
		add_action( 'action_scheduler_failed_action', $on_failed );

		try {
			( new ActionScheduler_QueueCleaner( $store ) )->mark_failures();
		} finally {
			remove_filter( 'query', $update_no_rows );
			remove_filter( 'action_scheduler_failure_period', '__return_zero' );
			remove_action( 'action_scheduler_failed_action', $on_failed );
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assertSame( ActionScheduler_Store::STATUS_RUNNING, $store->get_status( $stuck_id ), 'The action that could not be updated is left as it was.' );
		$this->assertSame( ActionScheduler_Store::STATUS_FAILED, $store->get_status( $other_id ), 'The other action is still marked as failed.' );
		$this->assertSame( array( $other_id ), $failed_hook_ids, 'The failed action hook only fires for the action that was marked as failed.' );
		$this->assertStringContainsString( "while marking timed-out action {$stuck_id} as failed", stream_get_contents( $error_capture ) );
	}

	/**
	 * Ensures deleting old actions in stock state handles failed actions as well.
	 *
	 * @return void
	 */
	public function test_delete_old_failed_actions_separately_by_default() {
		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->expects( $this->exactly( 2 ) )
			->method( 'clean_actions' )
			->withConsecutive(
				array( array( ActionScheduler_Store::STATUS_FAILED ), $this->anything(), 20 ),
				array( array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_CANCELED ), $this->anything(), 20 )
			)
			->willReturnOnConsecutiveCalls( array( '...', '...', '...', '...', '...', '...' ), array( '-' ) );

		$deleted = $cleaner->delete_old_actions();

		$this->assertSame( array( '...', '...', '...', '...', '...', '...', '-' ), $deleted );
	}

	/**
	 * Ensures deleting old actions handles failed actions in backward compatible way when the failed status is
	 * injected 'via action_scheduler_default_cleaner_statuses' and not processed separately compared to the stock state.
	 *
	 * @return void
	 */
	public function test_delete_old_failed_actions_with_other_statuses() {
		$filter = function () {
			return array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_FAILED );
		};
		add_filter( 'action_scheduler_default_cleaner_statuses', $filter );

		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->expects( $this->once() )
			->method( 'clean_actions' )
			->with( array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_FAILED ), $this->anything(), 20 )
			->willReturn( array( '...', '...' ) );

		$deleted = $cleaner->delete_old_actions();

		$this->assertSame( array( '...', '...' ), $deleted );

		remove_filter( 'action_scheduler_default_cleaner_statuses', $filter );
	}

	/**
	 * Ensures failed action cleanup can be turned off entirely via the dedicated filter.
	 *
	 * @return void
	 */
	public function test_failed_cleanup_can_be_disabled() {
		add_filter( 'action_scheduler_enable_failed_action_cleanup', '__return_false' );

		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->expects( $this->once() )
			->method( 'clean_actions' )
			->with( array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_CANCELED ), $this->anything(), 20 )
			->willReturn( array( 'x' ) );

		$deleted = $cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_enable_failed_action_cleanup', '__return_false' );

		$this->assertSame( array( 'x' ), $deleted );
	}

	/**
	 * Ensures an empty default cleaner status list stops completed/canceled actions from being purged.
	 *
	 * @return void
	 */
	public function test_empty_cleaner_statuses_skips_default_purge() {
		$filter = function () {
			return array();
		};
		add_filter( 'action_scheduler_default_cleaner_statuses', $filter );

		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->expects( $this->once() )
			->method( 'clean_actions' )
			->with( array( ActionScheduler_Store::STATUS_FAILED ), $this->anything(), 20 )
			->willReturn( array( 'f' ) );

		$deleted = $cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_default_cleaner_statuses', $filter );

		$this->assertSame( array( 'f' ), $deleted );
	}

	/**
	 * Ensures a non-array return (e.g. a filter that forgot to return) falls back to the default statuses
	 * rather than disabling the purge the way an explicit empty array does.
	 *
	 * @return void
	 */
	public function test_null_cleaner_statuses_falls_back_to_defaults() {
		$filter = function () {
			return null;
		};
		add_filter( 'action_scheduler_default_cleaner_statuses', $filter );

		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->expects( $this->exactly( 2 ) )
			->method( 'clean_actions' )
			->withConsecutive(
				array( array( ActionScheduler_Store::STATUS_FAILED ), $this->anything(), 20 ),
				array( array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_CANCELED ), $this->anything(), 20 )
			)
			->willReturnOnConsecutiveCalls( array( 'f' ), array( 'd' ) );

		$deleted = $cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_default_cleaner_statuses', $filter );

		$this->assertSame( array( 'f', 'd' ), $deleted );
	}

	/**
	 * Ensures a zero failed retention period purges immediately rather than disabling the cleanup.
	 *
	 * @return void
	 */
	public function test_failed_retention_zero_purges_immediately() {
		add_filter( 'action_scheduler_retention_period_for_failed', '__return_zero' );

		$cutoff  = $this->capture_failed_cutoff();
		$cleaner = $cutoff['cleaner'];
		$cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_retention_period_for_failed', '__return_zero' );

		$this->assertInstanceOf( DateTime::class, $cutoff['captured'](), 'Failed actions are still purged when the retention period is zero.' );
		$this->assertLessThanOrEqual( 5, abs( time() - $cutoff['captured']()->getTimestamp() ), 'A zero retention period purges failed actions as of now.' );
	}

	/**
	 * Ensures a negative failed retention period is clamped to zero (immediate) rather than a future cutoff.
	 *
	 * @return void
	 */
	public function test_negative_failed_retention_clamps_to_immediate() {
		$negative = function () {
			return -DAY_IN_SECONDS;
		};
		add_filter( 'action_scheduler_retention_period_for_failed', $negative );

		$cutoff  = $this->capture_failed_cutoff();
		$cleaner = $cutoff['cleaner'];
		$cleaner->delete_old_actions();

		remove_filter( 'action_scheduler_retention_period_for_failed', $negative );

		$this->assertInstanceOf( DateTime::class, $cutoff['captured'](), 'A negative retention period still purges failed actions.' );
		$this->assertLessThanOrEqual( 5, abs( time() - $cutoff['captured']()->getTimestamp() ), 'A negative retention period is clamped to now, not a future cutoff.' );
	}

	/**
	 * Build a cleaner whose clean_actions() records the cutoff used for the failed status.
	 *
	 * @return array{cleaner: ActionScheduler_QueueCleaner, captured: callable}
	 */
	private function capture_failed_cutoff() {
		$captured = null;

		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )
			->setConstructorArgs( array() )
			->setMethodsExcept( array( 'delete_old_actions', 'get_batch_size' ) )
			->getMock();
		$cleaner->method( 'clean_actions' )
			->willReturnCallback(
				function ( $statuses, $cutoff ) use ( &$captured ) {
					if ( array( ActionScheduler_Store::STATUS_FAILED ) === $statuses ) {
						$captured = $cutoff;
					}
					return array();
				}
			);

		return array(
			'cleaner'  => $cleaner,
			'captured' => function () use ( &$captured ) {
				return $captured;
			},
		);
	}

	/**
	 * Verify that custom cleaners perform direct cleanup rather than task-based cleanup.
	 */
	public function test_custom_cleaner_performs_cleanup_in_queue_run_only() {
		$cleaner = $this->getMockBuilder( ActionScheduler_QueueCleaner::class )->disableOriginalConstructor()->getMock();
		$cleaner->expects( $this->never() )->method( 'register_cleaner_hooks' );
		$cleaner->expects( $this->once() )->method( 'clean' );

		$async_runner = $this->getMockBuilder( ActionScheduler_AsyncRequest_QueueRunner::class )->disableOriginalConstructor()->getMock();
		$runner       = new ActionScheduler_QueueRunner( ActionScheduler::store(), null, $cleaner, $async_runner );

		$runner->init();

		// Verify that custom cleaners perform direct cleanup rather than task-based cleanup.
		$this->assertFalse( has_action( 'action_scheduler_run_actions_cleanup_hook', array( $cleaner, 'delete_old_actions' ) ) );
		$this->assertFalse( has_action( 'action_scheduler_ensure_recurring_actions', array( $cleaner, 'register_recurring_actions' ) ) );

		$runner->run();
	}

	/**
	 * Verify that the default cleaner is limited to task-based cleanup.
	 */
	public function test_standard_cleaner_splits_cleanup_between_queue_and_action() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();
		$store->expects( $this->exactly( 2 ) )
			->method( 'query_actions' )
			->with(
				$this->callback(
					static function( $query ) {
						// These statuses are relevant for releasing stale claims during queue processing.
						return ActionScheduler_Store::STATUS_PENDING === $query['status'] || ActionScheduler_Store::STATUS_RUNNING === $query['status'];
					}
				)
			)
			->willReturn( array() );
		$store->expects( $this->once() )->method( 'stake_claim' )->willReturn( new ActionScheduler_ActionClaim( 1, array() ) );

		$cleaner      = new ActionScheduler_QueueCleaner( $store );
		$async_runner = $this->getMockBuilder( ActionScheduler_AsyncRequest_QueueRunner::class )->disableOriginalConstructor()->getMock();
		$runner       = new ActionScheduler_QueueRunner( $store, null, $cleaner, $async_runner );

		$runner->init();

		// Verify that the default cleaner performs task-based cleanup rather than direct cleanup.
		$this->assertNotFalse( has_action( 'action_scheduler_run_actions_cleanup_hook', array( $cleaner, 'delete_old_actions' ) ) );
		$this->assertNotFalse( has_action( 'action_scheduler_ensure_recurring_actions', array( $cleaner, 'register_recurring_actions' ) ) );

		do_action( 'action_scheduler_ensure_recurring_actions' );
		$runner->run();
	}

	/**
	 * Verify that cleanup was executed as it does during the queue run, confirming that throughput optimization was bypassed.
	 */
	public function test_clean_actions_behaviour_as_cleanup_in_queue_run() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();
		$store->expects( $this->exactly( 3 ) )
			->method( 'query_actions' )
			->withConsecutive(
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_FAILED === $query['status'] && 20 === $query['per_page'];
						}
					),
				),
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_COMPLETE === $query['status'] && 20 === $query['per_page'];
						}
					),
				),
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_CANCELED === $query['status'] && 20 === $query['per_page'];
						}
					),
				)
			)
			->willReturnOnConsecutiveCalls(
				array( 1 ),
				array( 2 ),
				array( 3 )
			);
		$store->expects( $this->exactly( 3 ) )
			->method( 'delete_action' )
			->withConsecutive(
				array( 1 ),
				array( 2 ),
				array( 3 )
			);

		// Verify that cleanup was executed as it does during the queue run, confirming that throughput optimization was bypassed.
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->clean_actions(
			array( ActionScheduler_Store::STATUS_FAILED, ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_CANCELED ),
			as_get_datetime_object( '0 seconds ago' )
		);
	}

	/**
	 * Verify that cleanup was executed during the scheduled task, confirming that throughput optimization was applied.
	 */
	public function test_clean_actions_behaviour_as_scheduled_action_leverages_execution_budget() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();
		$store->expects( $this->exactly( 3 ) )
			->method( 'query_actions' )
			->withConsecutive(
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_CANCELED === $query['status'] && 250 === $query['per_page'];
						}
					),
				),
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_FAILED === $query['status'] && 499 === $query['per_page'];
						}
					),
				),
				array(
					$this->callback(
						static function( $query ) {
							return ActionScheduler_Store::STATUS_COMPLETE === $query['status'] && 748 === $query['per_page'];
						}
					),
				)
			)
			->willReturnOnConsecutiveCalls(
				array( 1 ),
				array( 2 ),
				array( 3 )
			);
		$store->expects( $this->exactly( 3 ) )
			->method( 'delete_action' )
			->withConsecutive(
				array( 1 ),
				array( 2 ),
				array( 3 )
			);

		$filter_statuses = function () {
			return array( ActionScheduler_Store::STATUS_FAILED, ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_CANCELED );
		};
		add_filter( 'action_scheduler_default_cleaner_statuses', $filter_statuses );
		$trail              = 0;
		$filter_as_schedule = function ( $pre_option, $timestamp, $hook, $args, $group, $priority, $unique ) use ( &$trail ) {
			$trail += (int) ( 'action_scheduler_run_actions_cleanup_hook' === $hook );
			return $pre_option;
		};
		add_filter( 'pre_as_schedule_single_action', $filter_as_schedule, 10, 7 );

		// Verify that cleanup was executed during the scheduled task, confirming that throughput optimization was applied.
		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->register_cleaner_hooks();
		do_action( 'action_scheduler_run_actions_cleanup_hook' );

		$this->assertSame( 0, (int) $trail );

		remove_filter( 'action_scheduler_default_cleaner_statuses', $filter_statuses );
		remove_filter( 'pre_as_schedule_single_action', $filter_as_schedule );
		remove_action( 'action_scheduler_run_actions_cleanup_hook', array( $cleaner, 'delete_old_actions' ) );
	}

	/**
	 * Verify the follow-up cleanup is scheduled on the continuation hook with unique=true.
	 */
	public function test_clean_actions_behaviour_as_scheduled_action_spawns_trailing_action() {
		$store = $this->getMockBuilder( ActionScheduler_Store::class )->disableOriginalConstructor()->getMock();
		$store->expects( $this->once() )
			->method( 'query_actions' )
			->with(
				$this->callback(
					static function( $query ) {
						return ActionScheduler_Store::STATUS_FAILED === $query['status'] && 250 === $query['per_page'];
					}
				)
			)
			->willReturn( array_fill( 0, 250, 1 ) );
		$store->expects( $this->exactly( 250 ) )
			->method( 'delete_action' )
			->with( 1 );

		$filter_statuses = function () {
			return array( ActionScheduler_Store::STATUS_FAILED );
		};
		add_filter( 'action_scheduler_default_cleaner_statuses', $filter_statuses );
		$continuation_scheduled  = 0;
		$continuation_was_unique = false;
		$filter_as_schedule      = function ( $pre_option, $timestamp, $hook, $args, $group, $priority, $unique ) use ( &$continuation_scheduled, &$continuation_was_unique ) {
			if ( 'action_scheduler_continue_actions_cleanup_hook' === $hook ) {
				$continuation_scheduled++;
				$continuation_was_unique = (bool) $unique;
			}
			return $pre_option;
		};
		add_filter( 'pre_as_schedule_single_action', $filter_as_schedule, 10, 7 );

		$cleaner = new ActionScheduler_QueueCleaner( $store );
		$cleaner->register_cleaner_hooks();
		do_action( 'action_scheduler_run_actions_cleanup_hook' );

		$this->assertSame( 1, $continuation_scheduled );
		$this->assertTrue( $continuation_was_unique );

		remove_filter( 'action_scheduler_default_cleaner_statuses', $filter_statuses );
		remove_filter( 'pre_as_schedule_single_action', $filter_as_schedule );
		remove_action( 'action_scheduler_run_actions_cleanup_hook', array( $cleaner, 'delete_old_actions' ) );
		remove_action( 'action_scheduler_continue_actions_cleanup_hook', array( $cleaner, 'delete_old_actions' ) );
	}
}
