<?php

use Action_Scheduler\Tests\DataStores\AbstractStoreTest;

/**
 * Class ActionScheduler_DBStore_Test
 * @group tables
 */
class ActionScheduler_DBStore_Test extends AbstractStoreTest {

	/**
	 * Saved instance of wpdb to restore in cases where we replace the global instance with a mock.
	 *
	 * @see $this->test_db_supports_skip_locked()
	 *
	 * @var \wpdb
	 */
	private $original_wpdb;

	public function setUp(): void {
		global $wpdb;

		// Delete all actions and claims before each test.
		$wpdb->query( "DELETE FROM {$wpdb->actionscheduler_actions}" );
		$wpdb->query( "DELETE FROM {$wpdb->actionscheduler_claims}" );

		parent::setUp();
	}

	/**
	 * Restore the original wpdb global instance for tests that have replaced it.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		global $wpdb;
		if ( null !== $this->original_wpdb ) {
			$wpdb                = $this->original_wpdb;
			$this->original_wpdb = null;
		}
		parent::tearDown();
	}

	/**
	 * Get data store for tests.
	 *
	 * @return ActionScheduler_DBStore
	 */
	protected function get_store() {
		return new ActionScheduler_DBStore();
	}

	public function test_create_action() {
		$time      = as_get_datetime_object();
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$action    = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( $action );

		$this->assertNotEmpty( $action_id );
	}

	public function test_create_action_with_scheduled_date() {
		$time        = as_get_datetime_object( strtotime( '-1 week' ) );
		$action      = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), new ActionScheduler_SimpleSchedule( $time ) );
		$store       = new ActionScheduler_DBStore();
		$action_id   = $store->save_action( $action, $time );
		$action_date = $store->get_date( $action_id );

		$this->assertEquals( $time->format( 'U' ), $action_date->format( 'U' ) );
	}

	public function test_retrieve_action() {
		$time      = as_get_datetime_object();
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$action    = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule, 'my_group' );
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( $action );

		$retrieved = $store->fetch_action( $action_id );
		$this->assertEquals( $action->get_hook(), $retrieved->get_hook() );
		$this->assertEqualSets( $action->get_args(), $retrieved->get_args() );
		$this->assertEquals( $action->get_schedule()->get_date()->format( 'U' ), $retrieved->get_schedule()->get_date()->format( 'U' ) );
		$this->assertEquals( $action->get_group(), $retrieved->get_group() );
	}

	public function test_cancel_action() {
		$time      = as_get_datetime_object();
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$action    = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule, 'my_group' );
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( $action );
		$store->cancel_action( $action_id );

		$fetched = $store->fetch_action( $action_id );
		$this->assertInstanceOf( 'ActionScheduler_CanceledAction', $fetched );
	}

	public function test_cancel_actions_by_hook() {
		$store   = new ActionScheduler_DBStore();
		$actions = array();
		$hook    = 'by_hook_test';
		for ( $day = 1; $day <= 3; $day++ ) {
			$delta     = sprintf( '+%d day', $day );
			$time      = as_get_datetime_object( $delta );
			$schedule  = new ActionScheduler_SimpleSchedule( $time );
			$action    = new ActionScheduler_Action( $hook, array(), $schedule, 'my_group' );
			$actions[] = $store->save_action( $action );
		}
		$store->cancel_actions_by_hook( $hook );

		foreach ( $actions as $action_id ) {
			$fetched = $store->fetch_action( $action_id );
			$this->assertInstanceOf( 'ActionScheduler_CanceledAction', $fetched );
		}
	}

	/**
	 * @testdox Bulk cancellation stops, rather than looping forever, when the actions cannot be updated.
	 */
	public function test_bulk_cancel_continues_past_actions_that_cannot_be_updated() {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_bulk_cancel_' . md5( wp_rand() );
		$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 day' ) );
		$stuck_id  = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );
		$others    = array(
			$store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
			$store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
		);
		$attempts  = 0;
		$canceled  = array();
		$on_cancel = function ( $action_ids ) use ( &$canceled ) {
			$canceled = array_merge( $canceled, array_map( 'intval', $action_ids ) );
		};

		/*
		 * Make any batch containing the stuck action fail. So that a regression fails the test rather than hanging it,
		 * the query is only made to fail a limited number of times.
		 */
		$fail_stuck_batch = function ( $sql ) use ( $stuck_id, &$attempts ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE {$wpdb->actionscheduler_actions} SET status = 'canceled'" ) || ! preg_match( '/IN \(([\d,\s]+)\)/', $sql, $matches ) ) {
				return $sql;
			}

			++$attempts;
			$ids = array_map( 'intval', explode( ',', $matches[1] ) );

			return in_array( $stuck_id, $ids, true ) && $attempts <= 10 ? 'SELECT * FROM as_test_table_that_does_not_exist' : $sql;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$bulk_cancel      = new ReflectionMethod( $store, 'bulk_cancel_actions' );
		if ( PHP_VERSION_ID < 80100 ) {
			$bulk_cancel->setAccessible( true );
		}

		add_filter( 'query', $fail_stuck_batch );
		add_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );

		try {
			// One action per batch, so that the stuck action fails a batch of its own.
			$bulk_cancel->invoke(
				$store,
				array(
					'hook'     => $hook,
					'per_page' => 1,
				)
			);
		} finally {
			remove_filter( 'query', $fail_stuck_batch );
			remove_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		sort( $canceled );
		$this->assertSame( 3, $attempts, 'Each action is attempted once.' );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $stuck_id ), 'The stuck action is left pending.' );
		$this->assertSame( $others, $canceled, 'The bulk cancel hook fires for the other actions only.' );
		foreach ( $others as $action_id ) {
			$this->assertSame( ActionScheduler_Store::STATUS_CANCELED, $store->get_status( $action_id ), 'The other actions are canceled.' );
		}
		$this->assertStringContainsString( "Action Scheduler: unable to cancel 1 action(s), including {$stuck_id}.", stream_get_contents( $error_capture ) );
	}

	public function test_bulk_cancel_continues_past_actions_left_unchanged() {
		$store     = new ActionScheduler_DBStore();
		$hook      = 'as_test_bulk_cancel_' . md5( wp_rand() );
		$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 day' ) );
		$stuck_id  = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );
		$others    = array(
			$store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
			$store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
		);
		$attempts  = 0;
		$canceled  = array();
		$on_cancel = function ( $action_ids ) use ( &$canceled ) {
			$canceled = array_merge( $canceled, array_map( 'intval', $action_ids ) );
		};

		// Let the update succeed, but leave the stuck action untouched.
		$skip_stuck_action = function ( $sql ) use ( $stuck_id, &$attempts ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE {$wpdb->actionscheduler_actions} SET status = 'canceled'" ) ) {
				return $sql;
			}

			++$attempts;

			return $attempts <= 10 ? "{$sql} AND action_id <> {$stuck_id}" : $sql;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		add_filter( 'query', $skip_stuck_action );
		add_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );

		try {
			$store->cancel_actions_by_hook( $hook );
		} finally {
			remove_filter( 'query', $skip_stuck_action );
			remove_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		sort( $canceled );
		$this->assertSame( 1, $attempts, 'The stuck action is not attempted again.' );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $stuck_id ), 'The stuck action is left pending.' );
		$this->assertSame( $others, $canceled, 'The bulk cancel hook fires for the other actions only.' );
		$this->assertStringContainsString( "Action Scheduler: unable to cancel 1 action(s), including {$stuck_id}.", stream_get_contents( $error_capture ) );
	}

	public function test_bulk_cancel_stops_once_too_many_actions_fail() {
		$store      = new ActionScheduler_DBStore();
		$hook       = 'as_test_bulk_cancel_' . md5( wp_rand() );
		$schedule   = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 day' ) );
		$action_ids = array();
		$attempted  = array();
		$hook_calls = 0;
		for ( $i = 0; $i < 10; $i++ ) {
			$action_ids[] = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );
		}

		$on_cancel = function () use ( &$hook_calls ) {
			++$hook_calls;
		};

		/*
		 * Make every bulk update fail, as it does when the unique_key column is missing. So that a regression fails the
		 * test rather than hanging it, the query is only made to fail a limited number of times.
		 */
		$fail_bulk_cancel = function ( $sql ) use ( &$attempted ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE {$wpdb->actionscheduler_actions} SET status = 'canceled'" ) || ! preg_match( '/IN \(([\d,\s]+)\)/', $sql, $matches ) ) {
				return $sql;
			}

			$attempted[] = array_map( 'intval', explode( ',', $matches[1] ) );

			return count( $attempted ) <= 20 ? 'SELECT * FROM as_test_table_that_does_not_exist' : $sql;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$bulk_cancel      = new ReflectionMethod( $store, 'bulk_cancel_actions' );
		if ( PHP_VERSION_ID < 80100 ) {
			$bulk_cancel->setAccessible( true );
		}

		add_filter( 'query', $fail_bulk_cancel );
		add_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );

		try {
			// Batches of 2, so the cap is reached after 3 batches (6 actions), leaving 4 actions never attempted.
			$bulk_cancel->invoke(
				$store,
				array(
					'hook'     => $hook,
					'per_page' => 2,
				)
			);
		} finally {
			remove_filter( 'query', $fail_bulk_cancel );
			remove_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$attempted_ids = array_unique( array_merge( ...$attempted ) );
		$this->assertCount( 3, $attempted, 'Three batches are attempted before giving up.' );
		$this->assertCount( 6, $attempted_ids, 'Each attempted action is tried once.' );
		$this->assertCount( 4, array_diff( $action_ids, $attempted_ids ), 'The remaining actions are not attempted.' );
		foreach ( $action_ids as $action_id ) {
			$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $action_id ), 'Every action is left pending.' );
		}
		$this->assertSame( 0, $hook_calls, 'The bulk cancel hook does not fire.' );

		$log = stream_get_contents( $error_capture );
		$this->assertStringContainsString( 'Action Scheduler: unable to cancel 6 action(s), including ', $log );
		$this->assertStringContainsString( 'Cancellation stopped early, so any other matching actions were not attempted.', $log );
	}

	public function test_bulk_cancel_accepts_actions_canceled_concurrently() {
		$store       = new ActionScheduler_DBStore();
		$hook        = 'as_test_bulk_cancel_' . md5( wp_rand() );
		$schedule    = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 day' ) );
		$action_ids  = array();
		$hook_calls  = array();
		$bulk_update = 0;
		for ( $i = 0; $i < 3; $i++ ) {
			$action_ids[] = $store->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) );
		}
		$concurrent_id = $action_ids[1];

		$on_cancel = function ( $canceled ) use ( &$hook_calls ) {
			$ids = array_map( 'intval', $canceled );
			sort( $ids );
			$hook_calls[] = $ids;
		};

		// Just before the bulk update, have "another process" cancel one of the batch's actions.
		$cancel_one_first = function ( $sql ) use ( $concurrent_id, &$bulk_update ) {
			global $wpdb;

			if ( 0 !== strpos( $sql, "UPDATE {$wpdb->actionscheduler_actions} SET status = 'canceled'" ) ) {
				return $sql;
			}

			if ( 1 === ++$bulk_update ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->actionscheduler_actions} SET `status` = 'canceled' WHERE action_id = %d", $concurrent_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}

			return $sql;
		};

		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		add_filter( 'query', $cancel_one_first );
		add_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );

		try {
			$store->cancel_actions_by_hook( $hook );
		} finally {
			remove_filter( 'query', $cancel_one_first );
			remove_action( 'action_scheduler_bulk_cancel_actions', $on_cancel );
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		foreach ( $action_ids as $action_id ) {
			$this->assertSame( ActionScheduler_Store::STATUS_CANCELED, $store->get_status( $action_id ), 'Every action ends up canceled.' );
		}
		$this->assertSame( 1, $bulk_update, 'The bulk update runs once.' );
		$this->assertSame( array( $action_ids ), $hook_calls, 'The bulk cancel hook fires once, with the whole batch.' );
		$this->assertStringNotContainsString( 'unable to cancel', stream_get_contents( $error_capture ), 'Actions canceled elsewhere are not reported as failures.' );
	}

	public function test_cancel_actions_by_group() {
		$store   = new ActionScheduler_DBStore();
		$actions = array();
		$group   = 'by_group_test';
		for ( $day = 1; $day <= 3; $day++ ) {
			$delta     = sprintf( '+%d day', $day );
			$time      = as_get_datetime_object( $delta );
			$schedule  = new ActionScheduler_SimpleSchedule( $time );
			$action    = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule, $group );
			$actions[] = $store->save_action( $action );
		}
		$store->cancel_actions_by_group( $group );

		foreach ( $actions as $action_id ) {
			$fetched = $store->fetch_action( $action_id );
			$this->assertInstanceOf( 'ActionScheduler_CanceledAction', $fetched );
		}
	}

	public function test_claim_actions() {
		$created_actions = array();
		$store           = new ActionScheduler_DBStore();
		for ( $i = 3; $i > - 3; $i -- ) {
			$time     = as_get_datetime_object( $i . ' hours' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule, 'my_group' );

			$created_actions[] = $store->save_action( $action );
		}

		$claim = $store->stake_claim();
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );

		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions, 3, 3 ), $claim->get_actions() );
	}

	/**
	 * If the claim cannot be recorded, no actions should be claimed. Otherwise every unclaimed action (which carries a
	 * claim ID of zero) would be returned, and queue runners could run them without holding a claim.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/419
	 */
	public function test_stake_claim_throws_when_claim_cannot_be_recorded() {
		global $wpdb;

		$store     = new ActionScheduler_DBStore();
		$schedule  = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 hour ago' ) );
		$pending   = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'pending' ), $schedule ) );
		$completed = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'completed' ), $schedule ) );
		$store->mark_complete( $completed );

		$claims_table                 = $wpdb->actionscheduler_claims;
		$wpdb->actionscheduler_claims = $wpdb->prefix . 'actionscheduler_missing_claims_table';
		$suppress_errors              = $wpdb->suppress_errors( true );
		$exception                    = null;
		$claim                        = null;

		try {
			$claim = $store->stake_claim();
		} catch ( RuntimeException $e ) {
			$exception = $e;
		} finally {
			$wpdb->actionscheduler_claims = $claims_table;
			$wpdb->suppress_errors( $suppress_errors );
		}

		$this->assertNull( $claim, 'No claim should be returned.' );
		$this->assertInstanceOf( RuntimeException::class, $exception, 'An exception should be thrown.' );
		$this->assertStringContainsString( 'actionscheduler_missing_claims_table', $exception->getMessage(), 'The database error should be included.' );
		$this->assertStringNotContainsString( '&#039;', $exception->getMessage(), 'The message should not be HTML-escaped.' );
		$this->assertSame( 0, $store->get_claim_id( $pending ), 'The pending action should not have been claimed.' );
		$this->assertEquals( array( $pending ), $store->stake_claim()->get_actions(), 'Only the pending action should be available to a working claim.' );
	}

	public function test_claim_actions_order() {

		$store           = new ActionScheduler_DBStore();
		$schedule        = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );
		$created_actions = array(
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 1 ), $schedule, 'my_group' ) ),
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 1 ), $schedule, 'my_group' ) ),
		);

		$claim = $store->stake_claim();
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );

		// Verify uniqueness of action IDs.
		$this->assertEquals( 2, count( array_unique( $created_actions ) ) );

		// Verify the count and order of the actions.
		$claimed_actions = $claim->get_actions();
		$this->assertCount( 2, $claimed_actions );
		$this->assertEquals( $created_actions, $claimed_actions );

		// Verify the reversed order doesn't pass.
		$reversed_actions = array_reverse( $created_actions );
		$this->assertNotEquals( $reversed_actions, $claimed_actions );
	}

	public function test_claim_actions_by_hooks() {
		$created_actions_by_hook = array();
		$created_actions         = array();

		$store           = new ActionScheduler_DBStore();
		$unique_hook_one = 'my_unique_hook_one';
		$unique_hook_two = 'my_unique_hook_two';
		$unique_hooks    = array(
			$unique_hook_one,
			$unique_hook_two,
		);

		for ( $i = 3; $i > - 3; $i -- ) {
			foreach ( $unique_hooks as $unique_hook ) {
				$time      = as_get_datetime_object( $i . ' hours' );
				$schedule  = new ActionScheduler_SimpleSchedule( $time );
				$action    = new ActionScheduler_Action( $unique_hook, array( $i ), $schedule, 'my_group' );
				$action_id = $store->save_action( $action );

				$created_actions[]                         = $action_id;
				$created_actions_by_hook[ $unique_hook ][] = $action_id;
			}
		}

		$claim = $store->stake_claim( 10, null, $unique_hooks );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 6, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions, 6, 6 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 10, null, array( $unique_hook_one ) );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_one ], 3, 3 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 10, null, array( $unique_hook_two ) );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_two ], 3, 3 ), $claim->get_actions() );
	}

	public function test_claim_actions_by_group() {
		$created_actions  = array();
		$store            = new ActionScheduler_DBStore();
		$unique_group_one = 'my_unique_group_one';
		$unique_group_two = 'my_unique_group_two';
		$unique_groups    = array(
			$unique_group_one,
			$unique_group_two,
		);

		for ( $i = 3; $i > - 3; $i -- ) {
			foreach ( $unique_groups as $unique_group ) {
				$time     = as_get_datetime_object( $i . ' hours' );
				$schedule = new ActionScheduler_SimpleSchedule( $time );
				$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule, $unique_group );

				$created_actions[ $unique_group ][] = $store->save_action( $action );
			}
		}

		$claim = $store->stake_claim( 10, null, array(), $unique_group_one );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions[ $unique_group_one ], 3, 3 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 10, null, array(), $unique_group_two );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions[ $unique_group_two ], 3, 3 ), $claim->get_actions() );
	}

	/**
	 * The DBStore allows one or more groups to be excluded from a claim.
	 */
	public function test_claim_actions_with_group_exclusions() {
		$created_actions = array();
		$store           = new ActionScheduler_DBStore();
		$groups          = array( 'foo', 'bar', 'baz' );
		$schedule        = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		// Create 6 actions (with 2 in each test group).
		foreach ( $groups as $group_slug ) {
			$action = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule, $group_slug );

			$created_actions[ $group_slug ] = array(
				$store->save_action( $action ),
				$store->save_action( $action ),
			);
		}

		// If we exclude group 'foo' (representing 2 actions) the remaining 4 actions from groups 'bar' and 'baz' should still be claimed.
		$store->set_claim_filter( 'exclude-groups', 'foo' );
		$claim = $store->stake_claim();
		$this->assertEquals(
			array_merge( $created_actions['bar'], $created_actions['baz'] ),
			$claim->get_actions(),
			'A single group can successfully be excluded from claims.'
		);
		$store->release_claim( $claim );

		// If we exclude groups 'bar' and 'baz' (representing 4 actions) the remaining 2 actions from group 'foo' should still be claimed.
		$store->set_claim_filter( 'exclude-groups', array( 'bar', 'baz' ) );
		$claim = $store->stake_claim();
		$this->assertEquals(
			$created_actions['foo'],
			$claim->get_actions(),
			'Multiple groups can successfully be excluded from claims.'
		);
		$store->release_claim( $claim );

		// If we include group 'foo' (representing 2 actions) after excluding all groups, the inclusion should 'win'.
		$store->set_claim_filter( 'exclude-groups', array( 'foo', 'bar', 'baz' ) );
		$claim = $store->stake_claim( 10, null, array(), 'foo' );
		$this->assertEquals(
			$created_actions['foo'],
			$claim->get_actions(),
			'Including a specific group takes precedence over group exclusions.'
		);
		$store->release_claim( $claim );
	}

	public function test_claim_actions_by_hook_and_group() {
		$created_actions_by_hook = array();
		$created_actions         = array();
		$store                   = new ActionScheduler_DBStore();

		$unique_hook_one = 'my_other_unique_hook_one';
		$unique_hook_two = 'my_other_unique_hook_two';
		$unique_hooks    = array(
			$unique_hook_one,
			$unique_hook_two,
		);

		$unique_group_one = 'my_other_other_unique_group_one';
		$unique_group_two = 'my_other_unique_group_two';
		$unique_groups    = array(
			$unique_group_one,
			$unique_group_two,
		);

		for ( $i = 3; $i > - 3; $i -- ) {
			foreach ( $unique_hooks as $unique_hook ) {
				foreach ( $unique_groups as $unique_group ) {
					$time      = as_get_datetime_object( $i . ' hours' );
					$schedule  = new ActionScheduler_SimpleSchedule( $time );
					$action    = new ActionScheduler_Action( $unique_hook, array( $i ), $schedule, $unique_group );
					$action_id = $store->save_action( $action );

					$created_actions[ $unique_group ][]                         = $action_id;
					$created_actions_by_hook[ $unique_hook ][ $unique_group ][] = $action_id;
				}
			}
		}

		/** Test Both Hooks with Each Group */

		$claim = $store->stake_claim( 10, null, $unique_hooks, $unique_group_one );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 6, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions[ $unique_group_one ], 6, 6 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 10, null, $unique_hooks, $unique_group_two );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 6, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions[ $unique_group_two ], 6, 6 ), $claim->get_actions() );

		$store->release_claim( $claim );

		/** Test Just One Hook with Group One */

		$claim = $store->stake_claim( 10, null, array( $unique_hook_one ), $unique_group_one );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_one ][ $unique_group_one ], 3, 3 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 24, null, array( $unique_hook_two ), $unique_group_one );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_two ][ $unique_group_one ], 3, 3 ), $claim->get_actions() );

		$store->release_claim( $claim );

		/** Test Just One Hook with Group Two */

		$claim = $store->stake_claim( 10, null, array( $unique_hook_one ), $unique_group_two );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_one ][ $unique_group_two ], 3, 3 ), $claim->get_actions() );

		$store->release_claim( $claim );

		$claim = $store->stake_claim( 24, null, array( $unique_hook_two ), $unique_group_two );
		$this->assertInstanceof( 'ActionScheduler_ActionClaim', $claim );
		$this->assertCount( 3, $claim->get_actions() );
		$this->assertEqualSets( array_slice( $created_actions_by_hook[ $unique_hook_two ][ $unique_group_two ], 3, 3 ), $claim->get_actions() );
	}

	/**
	 * Confirm that priorities are respected when claiming actions.
	 *
	 * @return void
	 */
	public function test_claim_actions_respecting_priority() {
		$store = new ActionScheduler_DBStore();

		$schedule         = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-2 hours' ) );
		$routine_action_1 = $store->save_action( new ActionScheduler_Action( 'routine_past_due', array(), $schedule, '' ) );

		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );
		$action   = new ActionScheduler_Action( 'high_priority_past_due', array(), $schedule, '' );
		$action->set_priority( 5 );
		$priority_action = $store->save_action( $action );

		$schedule         = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-4 hours' ) );
		$routine_action_2 = $store->save_action( new ActionScheduler_Action( 'routine_past_due', array(), $schedule, '' ) );

		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 hour' ) );
		$action   = new ActionScheduler_Action( 'high_priority_future', array(), $schedule, '' );
		$action->set_priority( 2 );
		$priority_future_action = $store->save_action( $action );

		$claim = $store->stake_claim();
		$this->assertEquals(
			array( $priority_action, $routine_action_2, $routine_action_1 ),
			$claim->get_actions(),
			'High priority actions take precedence over older but lower priority actions.'
		);
	}

	/**
	 * The query used to claim actions explicitly ignores future pending actions, but it
	 * is still possible under unusual conditions (such as if MySQL runs out of temporary
	 * storage space) for such actions to be returned.
	 *
	 * When this happens, we still expect the store to filter them out, otherwise there is
	 * a risk that actions will be unexpectedly processed ahead of time.
	 *
	 * @see https://github.com/woocommerce/action-scheduler/issues/634
	 */
	public function test_claim_filters_out_unexpected_future_actions() {
		$group = __METHOD__;
		$store = new ActionScheduler_DBStore();

		// Create 4 actions: 2 that are already due (-3hrs and -1hrs) and 2 that are not yet due (+1hr and +3hrs).
		for ( $i = -3; $i <= 3; $i += 2 ) {
			$schedule     = new ActionScheduler_SimpleSchedule( as_get_datetime_object( $i . ' hours' ) );
			$action_ids[] = $store->save_action( new ActionScheduler_Action( 'test_' . $i, array(), $schedule, $group ) );
		}

		// This callback is used to simulate the unusual conditions whereby MySQL might unexpectedly return future
		// actions, contrary to the conditions used by the store object when staking its claim.
		$simulate_unexpected_db_behavior = function( $sql ) use ( $action_ids ) {
			global $wpdb;

			// Look out for the claim update query, ignore all others.
			if (
				0 !== strpos( $sql, "UPDATE $wpdb->actionscheduler_actions" )
				|| ! preg_match( "/claim_id = 0 AND scheduled_date_gmt <= '([0-9:\-\s]{19})'/", $sql, $matches )
				|| count( $matches ) !== 2
			) {
				return $sql;
			}

			// Now modify the query, forcing it to also return the future actions we created.
			return str_replace( $matches[1], as_get_datetime_object( '+4 hours' )->format( 'Y-m-d H:i:s' ), $sql );
		};

		add_filter( 'query', $simulate_unexpected_db_behavior );
		$claim           = $store->stake_claim( 10, null, array(), $group );
		$claimed_actions = $claim->get_actions();
		$this->assertCount( 2, $claimed_actions );

		// Cleanup.
		remove_filter( 'query', $simulate_unexpected_db_behavior );
		$store->release_claim( $claim );
	}

	public function test_duplicate_claim() {
		$created_actions = array();
		$store           = new ActionScheduler_DBStore();
		for ( $i = 0; $i > - 3; $i -- ) {
			$time     = as_get_datetime_object( $i . ' hours' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule, 'my_group' );

			$created_actions[] = $store->save_action( $action );
		}

		$claim1 = $store->stake_claim();
		$claim2 = $store->stake_claim();
		$this->assertCount( 3, $claim1->get_actions() );
		$this->assertCount( 0, $claim2->get_actions() );
	}

	public function test_release_claim() {
		$created_actions = array();
		$store           = new ActionScheduler_DBStore();
		for ( $i = 0; $i > - 3; $i -- ) {
			$time     = as_get_datetime_object( $i . ' hours' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule, 'my_group' );

			$created_actions[] = $store->save_action( $action );
		}

		$claim1 = $store->stake_claim();

		$store->release_claim( $claim1 );
		$this->assertCount( 0, $store->find_actions_by_claim_id( $claim1->get_id() ) );

		$claim2 = $store->stake_claim();
		$this->assertCount( 3, $claim2->get_actions() );
		$store->release_claim( $claim2 );
		$this->assertCount( 0, $store->find_actions_by_claim_id( $claim1->get_id() ) );

	}

	public function test_search() {
		$created_actions = array();
		$store           = new ActionScheduler_DBStore();
		for ( $i = - 3; $i <= 3; $i ++ ) {
			$time     = as_get_datetime_object( $i . ' hours' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule, 'my_group' );

			$created_actions[] = $store->save_action( $action );
		}

		$next_no_args = $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK );
		$this->assertEquals( $created_actions[0], $next_no_args );

		$next_with_args = $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'args' => array( 1 ) ) );
		$this->assertEquals( $created_actions[4], $next_with_args );

		$non_existent = $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'args' => array( 17 ) ) );
		$this->assertNull( $non_existent );
	}

	public function test_search_by_group() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( 'tomorrow' ) );

		$abc = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 1 ), $schedule, 'abc' ) );
		$def = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 1 ), $schedule, 'def' ) );
		$ghi = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 1 ), $schedule, 'ghi' ) );

		$this->assertEquals( $abc, $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'group' => 'abc' ) ) );
		$this->assertEquals( $def, $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'group' => 'def' ) ) );
		$this->assertEquals( $ghi, $store->find_action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( 'group' => 'ghi' ) ) );
	}

	public function test_get_run_date() {
		$time      = as_get_datetime_object( '-10 minutes' );
		$schedule  = new ActionScheduler_IntervalSchedule( $time, HOUR_IN_SECONDS );
		$action    = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( $action );

		$this->assertEquals( $time->format( 'U' ), $store->get_date( $action_id )->format( 'U' ) );

		$action = $store->fetch_action( $action_id );
		$action->execute();
		$now = as_get_datetime_object();
		$store->mark_complete( $action_id );

		$this->assertEquals( $now->format( 'U' ), $store->get_date( $action_id )->format( 'U' ) );

		$next          = $action->get_schedule()->get_next( $now );
		$new_action_id = $store->save_action( $action, $next );

		$this->assertEquals( (int) ( $now->format( 'U' ) ) + HOUR_IN_SECONDS, $store->get_date( $new_action_id )->format( 'U' ) );
	}

	/**
	 * Test creating a unique action.
	 */
	public function test_create_action_unique() {
		$time     = as_get_datetime_object();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( $time );
		$store    = new ActionScheduler_DBStore();
		$action   = new ActionScheduler_Action( $hook, array(), $schedule );

		$action_id = $store->save_action( $action );
		$this->assertNotEquals( 0, $action_id );
		$action_from_db = $store->fetch_action( $action_id );
		$this->assertTrue( is_a( $action_from_db, ActionScheduler_Action::class ) );

		$action              = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id_duplicate = $store->save_unique_action( $action );
		$this->assertEquals( 0, $action_id_duplicate );
	}

	/**
	 * Test saving unique actions across different groups. Different groups should be saved, same groups shouldn't.
	 */
	public function test_create_action_unique_with_different_groups() {
		$time     = as_get_datetime_object();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( $time );
		$store    = new ActionScheduler_DBStore();
		$action   = new ActionScheduler_Action( $hook, array(), $schedule, 'group1' );

		$action_id      = $store->save_action( $action );
		$action_from_db = $store->fetch_action( $action_id );
		$this->assertNotEquals( 0, $action_id );
		$this->assertTrue( is_a( $action_from_db, ActionScheduler_Action::class ) );

		$action2          = new ActionScheduler_Action( $hook, array(), $schedule, 'group2' );
		$action_id_group2 = $store->save_unique_action( $action2 );
		$this->assertNotEquals( 0, $action_id_group2 );
		$action_2_from_db = $store->fetch_action( $action_id_group2 );
		$this->assertTrue( is_a( $action_2_from_db, ActionScheduler_Action::class ) );

		$action3                 = new ActionScheduler_Action( $hook, array(), $schedule, 'group2' );
		$action_id_group2_double = $store->save_unique_action( $action3 );
		$this->assertEquals( 0, $action_id_group2_double );
	}

	/**
	 * Test saving a unique action first, and then successfully scheduling a non-unique action.
	 */
	public function test_create_action_unique_and_then_non_unique() {
		$time     = as_get_datetime_object();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( $time );
		$store    = new ActionScheduler_DBStore();
		$action   = new ActionScheduler_Action( $hook, array(), $schedule );

		$action_id = $store->save_unique_action( $action );
		$this->assertNotEquals( 0, $action_id );
		$action_from_db = $store->fetch_action( $action_id );
		$this->assertTrue( is_a( $action_from_db, ActionScheduler_Action::class ) );

		// Non unique action is scheduled even if the previous one was unique.
		$action              = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id_duplicate = $store->save_action( $action );
		$this->assertNotEquals( 0, $action_id_duplicate );
		$action_from_db_duplicate = $store->fetch_action( $action_id_duplicate );
		$this->assertTrue( is_a( $action_from_db_duplicate, ActionScheduler_Action::class ) );
	}

	/**
	 * Test that a unique action with non-empty args does not block a unique action with empty args on the same hook/group,
	 * since they have different args and are legitimately distinct actions.
	 */
	public function test_create_action_unique_with_empty_array() {
		$time     = as_get_datetime_object();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( $time );
		$store    = new ActionScheduler_DBStore();
		$action   = new ActionScheduler_Action( $hook, array( 'foo' => 'bar' ), $schedule );

		$action_id = $store->save_unique_action( $action );
		$this->assertNotEquals( 0, $action_id );
		$action_from_db = $store->fetch_action( $action_id );
		$this->assertTrue( is_a( $action_from_db, ActionScheduler_Action::class ) );

		$action_with_empty_args = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id_empty_args   = $store->save_unique_action( $action_with_empty_args );
		$this->assertNotEquals( 0, $action_id_empty_args );
	}

	/**
	 * Test that unique actions with different args on the same hook/group are both schedulable.
	 * Uniqueness checks hook + group + args, so different args should not block each other.
	 */
	public function test_create_action_unique_with_different_args() {
		$time     = as_get_datetime_object();
		$hook     = md5( wp_rand() );
		$schedule = new ActionScheduler_SimpleSchedule( $time );
		$store    = new ActionScheduler_DBStore();
		$action   = new ActionScheduler_Action( $hook, array( 'foo' => 'bar' ), $schedule );

		$action_id = $store->save_unique_action( $action );
		$this->assertNotEquals( 0, $action_id );
		$action_from_db = $store->fetch_action( $action_id );
		$this->assertTrue( is_a( $action_from_db, ActionScheduler_Action::class ) );

		$action_with_diff_args = new ActionScheduler_Action( $hook, array( 'foo' => 'bazz' ), $schedule );
		$action_id_diff_args   = $store->save_unique_action( $action_with_diff_args );
		$this->assertNotEquals( 0, $action_id_diff_args );
	}

	/**
	 * Test that the unique action key column is nullable and database-enforced.
	 */
	public function test_unique_action_key_schema() {
		global $wpdb;

		$column = $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->actionscheduler_actions} LIKE 'unique_key'", ARRAY_A );
		$index  = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->actionscheduler_actions} WHERE Key_name = 'unique_key'", ARRAY_A );

		$this->assertNotNull( $column );
		$this->assertSame( 'YES', $column['Null'] );
		$this->assertNull( $column['Default'] );
		$this->assertNotNull( $index );
		$this->assertSame( '0', $index['Non_unique'] );
	}

	/**
	 * Test that non-unique actions leave the unique key empty.
	 */
	public function test_non_unique_action_does_not_store_unique_key() {
		global $wpdb;

		$time      = as_get_datetime_object();
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$store     = new ActionScheduler_DBStore();
		$action    = new ActionScheduler_Action( md5( wp_rand() ), array(), $schedule );
		$action_id = $store->save_action( $action );

		$this->assertNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
					$action_id
				)
			)
		);
	}

	/**
	 * A terminal action retaining its key is repaired during the next insert.
	 *
	 * @dataProvider stale_unique_status_provider
	 * @param string $status Terminal status left by a custom store.
	 */
	public function test_unique_action_insert_recovers_stale_key( $status ) {
		global $wpdb;

		$time       = as_get_datetime_object();
		$hook       = md5( wp_rand() );
		$schedule   = new ActionScheduler_SimpleSchedule( $time );
		$store      = new ActionScheduler_DBStore();
		$action     = new ActionScheduler_Action( $hook, array( 'foo' => 'bar' ), $schedule, 'my_group' );
		$action_id  = $store->save_unique_action( $action );
		$unique_key = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
				$action_id
			)
		);

		$this->assertNotEmpty( $unique_key );

		// Simulate a custom terminal transition that does not release the unique key.
		$wpdb->update(
			$wpdb->actionscheduler_actions,
			array( 'status' => $status ),
			array( 'action_id' => $action_id ),
			array( '%s' ),
			array( '%d' )
		);

		$replacement_id = $store->save_unique_action( $action );
		$this->assertGreaterThan( $action_id, $replacement_id );
		$this->assertSame( $status, $store->get_status( $action_id ) );
		$this->assertSame( 0, $store->save_unique_action( $action ), 'The replacement remains unique.' );
		$this->assertSame(
			'1',
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} WHERE unique_key = %s",
					$unique_key
				)
			)
		);
	}

	/**
	 * A competing insert after key recovery still wins without a duplicate or retry loop.
	 */
	public function test_stale_key_retry_preserves_competing_insert() {
		global $wpdb;

		$store       = new ActionScheduler_DBStore();
		$action      = new ActionScheduler_Action( 'stale_key_retry_race', array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object() ) );
		$original_id = $store->save_unique_action( $action );
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'status' => ActionScheduler_Store::STATUS_COMPLETE ), array( 'action_id' => $original_id ) );
		$inserts       = 0;
		$competitor_id = 0;
		$interleave    = function ( $sql ) use ( &$interleave, &$inserts, &$competitor_id, $store, $action, $wpdb ) {
			if ( false !== strpos( $sql, 'INSERT INTO ' . $wpdb->actionscheduler_actions ) && false !== strpos( $sql, 'stale_key_retry_race' ) ) {
				++$inserts;
				if ( 2 === $inserts ) {
					remove_filter( 'query', $interleave );
					$competitor_id = $store->save_unique_action( $action );
					add_filter( 'query', $interleave );
				}
			}
			return $sql;
		};
		add_filter( 'query', $interleave );
		try {
			$this->assertSame( 0, $store->save_unique_action( $action ) );
		} finally {
			remove_filter( 'query', $interleave );
		}
		$this->assertSame( 2, $inserts );
		$this->assertGreaterThan( $original_id, $competitor_id );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $competitor_id ) );
		$this->assertSame( 0, $store->save_unique_action( $action ) );
	}

	/**
	 * @return array[] Terminal statuses that can release a stale key.
	 */
	public function stale_unique_status_provider() {
		return array(
			'completed' => array( ActionScheduler_Store::STATUS_COMPLETE ),
			'failed'    => array( ActionScheduler_Store::STATUS_FAILED ),
			'canceled'  => array( ActionScheduler_Store::STATUS_CANCELED ),
		);
	}

	/**
	 * Test that an in-progress action retains its key and continues blocking duplicates.
	 */
	public function test_in_progress_unique_action_retains_key() {
		global $wpdb;

		$time       = as_get_datetime_object();
		$hook       = md5( wp_rand() );
		$schedule   = new ActionScheduler_SimpleSchedule( $time );
		$store      = new ActionScheduler_DBStore();
		$action     = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id  = $store->save_unique_action( $action );
		$unique_key = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
				$action_id
			)
		);

		$store->log_execution( $action_id );

		$this->assertNotEmpty( $unique_key );
		$this->assertSame(
			$unique_key,
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
					$action_id
				)
			)
		);
		$this->assertSame( 0, $store->save_unique_action( $action ) );
	}

	/**
	 * Test that terminal status transitions release the unique key.
	 *
	 * @dataProvider terminal_status_transition_provider
	 *
	 * @param string $transition Store method used to move the action to a terminal status.
	 */
	public function test_terminal_status_releases_unique_action_key( $transition ) {
		global $wpdb;

		$time      = as_get_datetime_object();
		$hook      = md5( wp_rand() );
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$store     = new ActionScheduler_DBStore();
		$action    = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id = $store->save_unique_action( $action );

		$store->$transition( $action_id );

		$this->assertNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
					$action_id
				)
			)
		);
		$this->assertNotSame( 0, $store->save_unique_action( $action ) );
	}

	/**
	 * Terminal status transitions that must release an action's unique key.
	 *
	 * @return array[]
	 */
	public function terminal_status_transition_provider() {
		return array(
			'completed' => array( 'mark_complete' ),
			'failed'    => array( 'mark_failure' ),
			'canceled'  => array( 'cancel_action' ),
		);
	}

	/**
	 * Scheduled cleanup repairs terminal rows without deleting their history.
	 */
	public function test_scheduled_cleanup_releases_stale_unique_action_keys() {
		global $wpdb;

		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object() );
		$actions  = array();
		$statuses = array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_FAILED, ActionScheduler_Store::STATUS_CANCELED );
		$store->init();

		foreach ( $statuses as $status ) {
			$action    = new ActionScheduler_Action( 'stale_unique_' . $status, array(), $schedule );
			$action_id = $store->save_unique_action( $action );
			// Simulate an older store override that updates the status without releasing the key.
			$wpdb->update(
				$wpdb->actionscheduler_actions,
				array(
					'status'           => $status,
					'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'action_id' => $action_id )
			);
			$actions[ $action_id ] = $action;
		}

		do_action( 'action_scheduler_run_actions_cleanup_hook' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Invoke an existing hook, not a new declaration.

		foreach ( $actions as $action_id => $action ) {
			$this->assertNotSame( 0, $store->save_unique_action( $action ) );
			$this->assertContains( $store->get_status( $action_id ), $statuses, 'Cleanup must retain action history.' );
		}
	}

	/**
	 * Cleanup must not release keys belonging to pending or running actions.
	 */
	public function test_scheduled_cleanup_preserves_active_unique_action_keys() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object() );
		$pending  = new ActionScheduler_Action( 'pending_unique_cleanup', array(), $schedule );
		$running  = new ActionScheduler_Action( 'running_unique_cleanup', array(), $schedule );
		$store->init();

		$pending_id = $store->save_unique_action( $pending );
		$running_id = $store->save_unique_action( $running );
		$store->log_execution( $running_id );

		do_action( 'action_scheduler_run_actions_cleanup_hook' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Invoke an existing hook, not a new declaration.

		$this->assertSame( 0, $store->save_unique_action( $pending ) );
		$this->assertSame( 0, $store->save_unique_action( $running ) );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $store->get_status( $pending_id ) );
		$this->assertSame( ActionScheduler_Store::STATUS_RUNNING, $store->get_status( $running_id ) );
	}

	/**
	 * Bounded cleanup continues past a running batch and reuses a pending continuation.
	 */
	public function test_stale_unique_key_cleanup_continues_while_cleanup_is_running() {
		global $wpdb;

		$store             = new ActionScheduler_DBStore();
		$continuation_hook = 'action_scheduler_continue_actions_cleanup_hook';
		$running_id        = as_schedule_single_action( time(), $continuation_hook, array(), 'ActionScheduler', true, 0 );
		ActionScheduler::store()->log_execution( $running_id );

		$values = array();
		for ( $i = 0; $i < 2001; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s)', 'stale_cleanup_batch', ActionScheduler_Store::STATUS_COMPLETE, 'stale-' . $i, gmdate( 'Y-m-d H:i:s' ) );
		}
		$wpdb->query( "INSERT INTO {$wpdb->actionscheduler_actions} (hook, status, unique_key, last_attempt_gmt) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Execute only this store callback, retaining WordPress's running-hook context.
		$callbacks = clone $GLOBALS['wp_filter'][ $continuation_hook ];
		remove_all_actions( $continuation_hook );
		add_action( $continuation_hook, array( $store, 'release_stale_unique_action_keys' ), 10, 0 );
		try {
			do_action( $continuation_hook ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Invoke an existing hook, not a new declaration.
		} finally {
			$GLOBALS['wp_filter'][ $continuation_hook ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the callbacks isolated by this test.
		}

		$remaining_sql = "SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} WHERE hook = 'stale_cleanup_batch' AND unique_key IS NOT NULL";
		$this->assertSame( '1001', $wpdb->get_var( $remaining_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$pending_query = array(
			'hook'     => $continuation_hook,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 10,
		);
		$pending       = as_get_scheduled_actions( $pending_query, 'ids' );
		$this->assertCount( 1, $pending, 'A running continuation must allow the next batch.' );

		$store->release_stale_unique_action_keys();
		$this->assertSame( '1', $wpdb->get_var( $remaining_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( $pending, as_get_scheduled_actions( $pending_query, 'ids' ), 'Reuse an already pending continuation.' );

		$store->release_stale_unique_action_keys();
		$this->assertSame( '0', $wpdb->get_var( $remaining_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( '2001', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} WHERE hook = 'stale_cleanup_batch'" ) );
		$this->assertSame( ActionScheduler_Store::STATUS_RUNNING, ActionScheduler::store()->get_status( $running_id ) );
	}

	/**
	 * A failed update must not schedule another cleanup batch.
	 */
	public function test_stale_unique_key_cleanup_reports_database_failure() {
		global $wpdb;

		$original_wpdb                 = $wpdb;
		$wpdb                          = $this->getMockBuilder( wpdb::class )->disableOriginalConstructor()->onlyMethods( array( 'query', 'prepare' ) )->getMock(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a database failure without damaging the test schema.
		$wpdb->actionscheduler_actions = $original_wpdb->actionscheduler_actions;
		$wpdb->last_error              = 'Cleanup test failure';
		$wpdb->expects( $this->once() )->method( 'query' )->willReturn( false );
		$wpdb->method( 'prepare' )->willReturnCallback( array( $original_wpdb, 'prepare' ) );
		$error_capture    = tmpfile();
		$actual_error_log = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$continued        = false;
		$store            = new ActionScheduler_DBStore();
		$after_cleanup    = static function () use ( &$continued ) {
			$continued = true;
		};
		$hook             = new WP_Hook();
		$hook->add_filter( 'cleanup', array( $store, 'release_stale_unique_action_keys' ), 10, 0 );
		$hook->add_filter( 'cleanup', $after_cleanup, 20, 0 );

		try {
			$hook->do_action( array() ); // phpcs:ignore WooCommerce.Commenting.CommentHooks -- Exercise isolated callbacks on the existing cleanup hook.
			$this->assertTrue( $continued, 'A failed cleanup must not interrupt later hook handlers.' );
			rewind( $error_capture );
			$this->assertStringContainsString( 'Unable to release stale unique action keys: Cleanup test failure', stream_get_contents( $error_capture ) );
		} finally {
			ini_set( 'error_log', $actual_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			fclose( $error_capture ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the temporary log capture.
			$wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database connection after the simulated failure.
		}

		$this->assertFalse( as_has_scheduled_action( 'action_scheduler_continue_actions_cleanup_hook' ) );
	}

	/**
	 * Test that bulk cancellation releases unique keys.
	 */
	public function test_bulk_cancel_releases_unique_action_key() {
		global $wpdb;

		$time      = as_get_datetime_object();
		$hook      = md5( wp_rand() );
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$store     = new ActionScheduler_DBStore();
		$action    = new ActionScheduler_Action( $hook, array(), $schedule );
		$action_id = $store->save_unique_action( $action );

		$store->cancel_actions_by_hook( $hook );

		$this->assertNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT unique_key FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d",
					$action_id
				)
			)
		);
		$this->assertNotSame( 0, $store->save_unique_action( $action ) );
	}

	/**
	 * When a set of claimed actions are processed, they should be executed in the expected order (by priority,
	 * then by least number of attempts, then by scheduled date, then finally by action ID).
	 *
	 * @return void
	 */
	public function test_actions_are_processed_in_correct_order() {
		global $wpdb;

		$now          = time();
		$actual_order = array();

		// When `foo` actions are processed, record the sequence number they supply.
		$watcher = function ( $number ) use ( &$actual_order ) {
			$actual_order[] = $number;
		};

		as_schedule_single_action( $now - 10, 'foo', array( 4 ), '', false, 10 );
		as_schedule_single_action( $now - 20, 'foo', array( 3 ), '', false, 10 );
		as_schedule_single_action( $now - 5, 'foo', array( 2 ), '', false, 5 );
		as_schedule_single_action( $now - 20, 'foo', array( 1 ), '', false, 5 );
		$reattempted = as_schedule_single_action( $now - 40, 'foo', array( 7 ), '', false, 20 );
		as_schedule_single_action( $now - 40, 'foo', array( 5 ), '', false, 20 );
		as_schedule_single_action( $now - 40, 'foo', array( 6 ), '', false, 20 );

		// Modify the `attempt` count on one of our test actions, to change expectations about its execution order.
		$wpdb->update(
			$wpdb->actionscheduler_actions,
			array( 'attempts' => 5 ),
			array( 'action_id' => $reattempted )
		);

		add_action( 'foo', $watcher );
		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();
		remove_action( 'foo', $watcher );

		$this->assertEquals( range( 1, 7 ), $actual_order, 'When a claim is processed, individual actions execute in the expected order.' );
	}

	/**
	 * When a set of claimed actions are processed, they should be executed in the expected order (by priority,
	 * then by least number of attempts, then by scheduled date, then finally by action ID). This should be true
	 * even if actions are scheduled from within other scheduled actions.
	 *
	 * This test is a variation of `test_actions_are_processed_in_correct_order`, see discussion in
	 * https://github.com/woocommerce/action-scheduler/issues/951 to see why this specific nuance is tested.
	 *
	 * @return void
	 */
	public function test_child_actions_are_processed_in_correct_order() {
		$time          = time() - 10;
		$actual_order  = array();
		$watcher       = function ( $number ) use ( &$actual_order ) {
			$actual_order[] = $number;
		};
		$parent_action = function () use ( $time ) {
			// We generate 20 test actions because this is optimal for reproducing the conditions in the
			// linked bug report. With fewer actions, the error condition is less likely to surface.
			for ( $i = 1; $i <= 20; $i++ ) {
				as_schedule_single_action( $time, 'foo', array( $i ) );
			}
		};

		add_action( 'foo', $watcher );
		add_action( 'parent', $parent_action );

		as_schedule_single_action( $time, 'parent' );
		ActionScheduler_Mocker::get_queue_runner( ActionScheduler::store() )->run();

		remove_action( 'foo', $watcher );
		add_action( 'parent', $parent_action );

		$this->assertEquals( range( 1, 20 ), $actual_order, 'Once claimed, scheduled actions are executed in the expected order, including if "child actions" are scheduled from within another action.' );
	}

	/**
	 * @param bool   $expected_result
	 * @param string $db_server_info
	 *
	 * @return void
	 *
	 * @dataProvider db_supports_skip_locked_provider
	 */
	public function test_db_supports_skip_locked( bool $expected_result, string $db_server_info ) {
		global $wpdb;

		// Stash the original since we're overwriting it with a partial mock. Self::tear_down() will restore this.
		$this->original_wpdb = $wpdb;

		$wpdb = $this->getMockBuilder( get_class( $wpdb ) )
		             ->setMethods( [ 'db_server_info' ] )
		             ->disableOriginalConstructor()
		             ->getMock();

		$wpdb->method( 'db_server_info' )->willReturn( $db_server_info );

		$reflection = new \ReflectionClass( ActionScheduler_DBStore::class );
		$method     = $reflection->getMethod( 'db_supports_skip_locked' );
		$method->setAccessible( true );
		$db_store = new ActionScheduler_DBStore();
		$this->assertSame( $expected_result, $method->invoke( $db_store ) );
	}

	/**
	 * Data Provider for ::test_db_supports_skip_locked().
	 *
	 * @return array[]
	 */
	public static function db_supports_skip_locked_provider(): array {
		// PHP <= 8.0.15 didn't strip the 5.5.5- prefix for MariaDB.
		$maria_db_prefix = PHP_VERSION_ID < 80016 ? '5.5.5-' : '';

		return array(
			'MySQL 5.6.1 does not support skip locked'    => array(
				false,
				'5.6.1'
			),
			'MySQL 8.0.0 does not support skip locked'    => array(
				false,
				'8.0.0'
			),
			'MySQL 8.0.1 does support skip locked'        => array(
				true,
				'8.0.1'
			),
			'MySQL 8.4.4 does support skip locked'        => array(
				true,
				'8.4.4'
			),
			'MariaDB 10.5.0 does not support skip locked' => array(
				false,
				$maria_db_prefix . '10.5.0-MariaDB'
			),
			'MariaDB 10.6.0 does support skip locked'     => array(
				true,
				$maria_db_prefix . '10.6.0-MariaDB'
			),
			'MariaDB 11.5.0 does support skip locked'     => array(
				true,
				$maria_db_prefix . '11.5.0-MariaDB'
			),
		);
	}

	/**
	 * @testdox get_claim_count() returns 0 when no claims exist.
	 */
	public function test_get_claim_count_returns_zero_when_no_claims() {
		$store = new ActionScheduler_DBStore();
		$this->assertSame( 0, $store->get_claim_count() );
	}

	/**
	 * @testdox get_claim_count() returns the correct count with pending claimed actions.
	 */
	public function test_get_claim_count_with_pending_actions() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule ) );
		}

		$claim = $store->stake_claim();
		$this->assertSame( 1, $store->get_claim_count() );
		$store->release_claim( $claim );
	}

	/**
	 * @testdox get_claim_count() returns the correct count with multiple claims.
	 */
	public function test_get_claim_count_with_multiple_claims() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		for ( $i = 0; $i < 10; $i++ ) {
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule ) );
		}

		$claim1 = $store->stake_claim( 3 );
		$claim2 = $store->stake_claim( 3 );
		$this->assertSame( 2, $store->get_claim_count() );

		$store->release_claim( $claim1 );
		$store->release_claim( $claim2 );
	}

	/**
	 * @testdox get_claim_count() excludes released claims.
	 */
	public function test_get_claim_count_excludes_released_claims() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule ) );
		}

		$claim = $store->stake_claim();
		$this->assertSame( 1, $store->get_claim_count() );

		$store->release_claim( $claim );
		$this->assertSame( 0, $store->get_claim_count() );
	}

	/**
	 * @testdox get_claim_count() excludes claims whose actions are all completed.
	 */
	public function test_get_claim_count_excludes_completed_actions() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule ) );
		}

		$claim = $store->stake_claim();
		$this->assertSame( 1, $store->get_claim_count() );

		foreach ( $claim->get_actions() as $action_id ) {
			$store->mark_complete( $action_id );
		}
		$this->assertSame( 0, $store->get_claim_count() );
		$store->release_claim( $claim );
	}

	/**
	 * @testdox get_claim_count() includes claims with in-progress actions.
	 */
	public function test_get_claim_count_includes_in_progress_actions() {
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array( $i ), $schedule ) );
		}

		$claim      = $store->stake_claim();
		$action_ids = $claim->get_actions();

		// Mark first action as in-progress, complete the rest.
		$store->log_execution( $action_ids[0] );
		for ( $i = 1; $i < count( $action_ids ); $i++ ) {
			$store->mark_complete( $action_ids[ $i ] );
		}

		$this->assertSame( 1, $store->get_claim_count() );
		$store->release_claim( $claim );
	}

	/**
	 * @testdox get_claim_count() returns an integer.
	 */
	public function test_get_claim_count_returns_integer() {
		$store = new ActionScheduler_DBStore();
		$this->assertIsInt( $store->get_claim_count() );
	}

	/**
	 * @testdox get_group_ids() resolves a pre-cached slug, a cold slug, and an empty slug; populates the object cache for all three groups.
	 */
	public function test_get_group_ids_resolves_mixed_cached_and_uncached_slugs() {
		$store    = new class() extends ActionScheduler_DBStore {
			// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
			public function get_group_ids( $slugs, $create_if_not_exists = true ) {
				return parent::get_group_ids( $slugs, $create_if_not_exists );
			}
		};
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object() );

		// Saving an action warms the object cache for 'cached_group'.
		$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule, 'cached_group' ) );
		$ids = $store->get_group_ids( array( 'cached_group', 'uncached_group', '' ) );

		$this->assertCount( 3, $ids );
		$this->assertGreaterThan( 0, $ids[0] );
		$this->assertGreaterThan( 0, $ids[1] );
		$this->assertGreaterThan( 0, $ids[2] );
		$this->assertSame( (int) wp_cache_get( 'cached_group', ActionScheduler_DBStore::GROUP_IDS_CACHE_GROUP ), $ids[0] );
		$this->assertSame( (int) wp_cache_get( 'uncached_group', ActionScheduler_DBStore::GROUP_IDS_CACHE_GROUP ), $ids[1] );
		$this->assertSame( (int) wp_cache_get( ActionScheduler_DBStore::GROUP_IDS_DEFAULT_CACHE_KEY, ActionScheduler_DBStore::GROUP_IDS_CACHE_GROUP ), $ids[2] );
	}

	/**
	 * Test partial_args_matching with both 'like' and 'json' modes for short and extended args.
	 *
	 * Each case also saves a decoy action under the same hook, with args of the other length, so that the query has
	 * to cope with both storage formats at once (on MySQL, JSON_EXTRACT() fails on the hash stored in `args` for long
	 * args, which used to break JSON matching for every action sharing the hook).
	 *
	 * @dataProvider partial_args_matching_provider
	 *
	 * @param string $mode              Partial args matching mode: 'like' or 'json'.
	 * @param bool   $use_extended_args Whether the target action's args are long enough to be stored in extended_args.
	 */
	public function test_partial_args_matching( $mode, $use_extended_args ) {
		if ( 'json' === $mode ) {
			try {
				$store = new ActionScheduler_DBStore();
				$store->query_actions(
					array(
						'hook'                  => 'nonexistent_hook',
						'args'                  => array( 'test' => 'value' ),
						'partial_args_matching' => 'json',
					)
				);
			} catch ( \RuntimeException $e ) {
				$this->markTestSkipped( 'JSON functions not supported by database' );
			}
		}

		global $wpdb;
		$store    = new ActionScheduler_DBStore();
		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( 'tomorrow' ) );
		$hook     = "test_hook_{$mode}";

		$long_args  = array(
			'key1' => str_repeat( 'a', 200 ),
			'key2' => 'findme',
		);
		$short_args = array(
			'key1' => 'value1',
			'key2' => 'findme',
		);

		$args       = $use_extended_args ? $long_args : $short_args;
		$decoy_args = $use_extended_args ? $short_args : $long_args;

		$decoy_args['key2'] = 'decoy';

		$action_id = $store->save_action( new ActionScheduler_Action( $hook, $args, $schedule ) );
		$decoy_id  = $store->save_action( new ActionScheduler_Action( $hook, $decoy_args, $schedule ) );

		$long_id = $use_extended_args ? $action_id : $decoy_id;
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT args, extended_args FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d", $long_id ) );
		$this->assertNotNull( $row->extended_args, 'Extended args should be set for long args' );

		$query = function ( $value ) use ( $store, $hook, $mode ) {
			return array_map(
				'intval',
				$store->query_actions(
					array(
						'hook'                  => $hook,
						'args'                  => array( 'key2' => $value ),
						'partial_args_matching' => $mode,
					)
				)
			);
		};

		$this->assertSame( array( $action_id ), $query( 'findme' ), 'Only the target action should match.' );
		$this->assertSame( array( $decoy_id ), $query( 'decoy' ), 'Only the decoy action should match.' );
		$this->assertSame( array(), $query( 'notfound' ), 'No action should match.' );
	}

	/**
	 * Data provider for partial_args_matching tests.
	 *
	 * @return array Test cases with mode and extended_args flag.
	 */
	public function partial_args_matching_provider() {
		return array(
			'like mode with short args'    => array( 'like', false ),
			'like mode with extended args' => array( 'like', true ),
			'json mode with short args'    => array( 'json', false ),
			'json mode with extended args' => array( 'json', true ),
		);
	}

	/**
	 * @testdox purge_orphan_claims() deletes old claims that no action references, and returns how many it deleted.
	 */
	public function test_purge_orphan_claims_returns_count() {
		global $wpdb;
		$store = new ActionScheduler_DBStore();

		for ( $i = 0; $i < 3; $i++ ) {
			$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => '2020-01-01 00:00:00' ) );
		}

		$this->assertSame( 3, $store->purge_orphan_claims() );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_claims}" ) );
	}

	/**
	 * @testdox purge_orphan_claims() keeps claims that are still referenced by an action.
	 */
	public function test_purge_orphan_claims_keeps_referenced_claims() {
		global $wpdb;
		$store = new ActionScheduler_DBStore();
		$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) ) ) );

		$claim = $store->stake_claim();
		$this->assertCount( 1, $claim->get_actions() );

		// Age the referenced claim past the purge cutoff, so that only the action reference protects it.
		$wpdb->update( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => '2020-01-01 00:00:00' ), array( 'claim_id' => $claim->get_id() ) );
		$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => '2020-01-01 00:00:00' ) );
		$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => '2020-01-01 00:00:00' ) );

		$this->assertSame( 2, $store->purge_orphan_claims() );
		$this->assertSame( array( (string) $claim->get_id() ), $wpdb->get_col( "SELECT claim_id FROM {$wpdb->actionscheduler_claims}" ) );
	}

	/**
	 * @testdox purge_orphan_claims() deletes the old claim of a deleted action.
	 */
	public function test_purge_orphan_claims_clears_claim_after_action_deletion() {
		global $wpdb;
		$store     = new ActionScheduler_DBStore();
		$action_id = $store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) ) ) );

		$claim = $store->stake_claim();
		$wpdb->update( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => '2020-01-01 00:00:00' ), array( 'claim_id' => $claim->get_id() ) );
		$this->assertSame( 0, $store->purge_orphan_claims(), 'The claim is kept while its action exists.' );

		$store->delete_action( $action_id );

		$this->assertSame( 1, $store->purge_orphan_claims() );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_claims}" ) );
	}

	/**
	 * @testdox purge_orphan_claims() keeps recent claims even if no action references them yet.
	 */
	public function test_purge_orphan_claims_keeps_recent_orphans() {
		global $wpdb;
		$store = new ActionScheduler_DBStore();

		$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => as_get_datetime_object()->format( 'Y-m-d H:i:s' ) ) );
		$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => as_get_datetime_object( '23 hours ago' )->format( 'Y-m-d H:i:s' ) ) );
		$wpdb->insert( $wpdb->actionscheduler_claims, array( 'date_created_gmt' => as_get_datetime_object( '25 hours ago' )->format( 'Y-m-d H:i:s' ) ) );

		$this->assertSame( 1, $store->purge_orphan_claims() );
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_claims}" ) );
	}

	/**
	 * @testdox purge_orphan_claims() does not delete a claim created between claim row insertion and action assignment.
	 */
	public function test_purge_orphan_claims_does_not_delete_claim_being_staked() {
		global $wpdb;
		$store = new ActionScheduler_DBStore();
		$store->save_action( new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) ) ) );

		// Simulate a concurrent cleaner running after generate_claim_id() but before claim_actions() assigns the claim.
		$fired  = false;
		$filter = function ( $sql ) use ( $store, &$fired ) {
			if ( ! $fired && 0 === strpos( trim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'SET claim_id=' ) ) {
				$fired = true;
				$store->purge_orphan_claims();
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$claim = $store->stake_claim();
		remove_filter( 'query', $filter );

		$this->assertTrue( $fired, 'The claim assignment query was intercepted.' );
		$this->assertCount( 1, $claim->get_actions() );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_claims} WHERE claim_id = %d", $claim->get_id() ) ), 'The live claim row survived the purge.' );
		$this->assertSame( 1, $store->get_claim_count(), 'The active claim is still counted for concurrency limiting.' );
	}

	/**
	 * @testdox purge_orphan_claims() deletes at most 1000 claims per call.
	 */
	public function test_purge_orphan_claims_is_bounded() {
		global $wpdb;
		$store = new ActionScheduler_DBStore();

		$wpdb->query( "INSERT INTO {$wpdb->actionscheduler_claims} (date_created_gmt) VALUES " . implode( ',', array_fill( 0, 1001, "('2020-01-01 00:00:00')" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( 1000, $store->purge_orphan_claims() );
		$this->assertSame( 1, $store->purge_orphan_claims() );
		$this->assertSame( 0, $store->purge_orphan_claims() );
	}

	/**
	 * Builds args which, when encoded as JSON, are exactly the requested length.
	 *
	 * @param int $length Desired length of the JSON-encoded args.
	 * @return array
	 */
	private function get_args_of_json_length( $length ) {
		$args = array( 'payload' => str_repeat( 'a', $length - strlen( '{"payload":""}' ) ) );
		$this->assertSame( $length, strlen( wp_json_encode( $args ) ) );
		return $args;
	}

	/**
	 * Saves an action with the supplied args, returning the action ID.
	 *
	 * @param array $args Action args.
	 * @return int
	 */
	private function save_action_with_args( array $args ) {
		$action = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, $args, new ActionScheduler_SimpleSchedule( as_get_datetime_object() ) );
		return ( new ActionScheduler_DBStore() )->save_action( $action );
	}

	/**
	 * @testdox Args longer than the legacy 8000 character limit can be saved, fetched and matched.
	 */
	public function test_args_longer_than_legacy_limit() {
		$args      = $this->get_args_of_json_length( 20000 );
		$action_id = $this->save_action_with_args( $args );
		$store     = new ActionScheduler_DBStore();

		$this->assertSame( $args, $store->fetch_action( $action_id )->get_args() );
		$this->assertSame(
			array( $action_id ),
			array_map(
				'intval',
				$store->query_actions(
					array(
						'hook' => ActionScheduler_Callbacks::HOOK_WITH_CALLBACK,
						'args' => $args,
					)
				)
			)
		);
	}

	/**
	 * @testdox Args are accepted up to 65535 characters (encoded as JSON), and rejected beyond that.
	 */
	public function test_args_max_length() {
		$args      = $this->get_args_of_json_length( 65535 );
		$action_id = $this->save_action_with_args( $args );
		$this->assertSame( $args, ( new ActionScheduler_DBStore() )->fetch_action( $action_id )->get_args() );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'should not be more than 65535 characters' );
		$this->save_action_with_args( $this->get_args_of_json_length( 65536 ) );
	}

	/**
	 * @testdox The legacy 8000 character limit applies while the extended_args column has not been widened.
	 */
	public function test_legacy_args_max_length_applies_before_column_is_widened() {
		$this->set_extended_args_column_type( 'varchar(8000) DEFAULT NULL' );

		try {
			$this->assertNotEmpty( $this->save_action_with_args( $this->get_args_of_json_length( 8000 ) ) );

			$exception = null;
			try {
				$this->save_action_with_args( $this->get_args_of_json_length( 20000 ) );
			} catch ( RuntimeException $e ) {
				$exception = $e;
			}
			$this->assertInstanceOf( RuntimeException::class, $exception );
			$this->assertStringContainsString( 'should not be more than 8000 characters', $exception->getMessage() );
		} finally {
			$this->set_extended_args_column_type( 'longtext' );
		}

		$args      = $this->get_args_of_json_length( 20000 );
		$action_id = $this->save_action_with_args( $args );
		$this->assertSame( $args, ( new ActionScheduler_DBStore() )->fetch_action( $action_id )->get_args() );
	}

	/**
	 * @testdox A pending schema update is skipped while another request holds the schema update lock, unless forced.
	 */
	public function test_schema_update_is_skipped_while_locked() {
		$option_name = 'schema-' . ActionScheduler_StoreSchema::class;
		$updates     = 0;
		$counter     = function () use ( &$updates ) {
			++$updates;
		};

		$this->release_schema_update_lock();
		add_action( 'action_scheduler_before_schema_update', $counter );
		update_option( $option_name, '9.0.1' );
		$this->assertTrue( ActionScheduler::lock()->set( 'schema_update_' . ActionScheduler_StoreSchema::class ) );

		try {
			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertSame( 0, $updates, 'The update was skipped while locked.' );
			$this->assertSame( '9.0.1', get_option( $option_name ), 'The schema version was left unchanged.' );

			( new ActionScheduler_StoreSchema() )->register_tables( true );
			$this->assertGreaterThan( 0, $updates, 'A forced update ignores the lock.' );
			$this->assertTrue( version_compare( get_option( $option_name ), '10', '>=' ) );

			$updates = 0;
			update_option( $option_name, '9.0.1' );
			$this->release_schema_update_lock();

			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertGreaterThan( 0, $updates, 'The update ran once the lock was available.' );
			$this->assertTrue( version_compare( get_option( $option_name ), '10', '>=' ) );
		} finally {
			remove_action( 'action_scheduler_before_schema_update', $counter );
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			$this->release_schema_update_lock();

			// Schema updates can implicitly commit the test transaction (and with it, the lock), so commit its removal too.
			self::commit_transaction();
		}
	}

	/**
	 * @testdox A new install creates the tables even while the schema update lock is held.
	 */
	public function test_new_install_ignores_schema_update_lock() {
		$option_name = 'schema-' . ActionScheduler_StoreSchema::class;
		$updates     = 0;
		$counter     = function () use ( &$updates ) {
			++$updates;
		};

		$this->release_schema_update_lock();
		add_action( 'action_scheduler_before_schema_update', $counter );
		delete_option( $option_name );
		$this->assertTrue( ActionScheduler::lock()->set( 'schema_update_' . ActionScheduler_StoreSchema::class ) );

		try {
			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertGreaterThan( 0, $updates );
			$this->assertTrue( version_compare( get_option( $option_name ), '10', '>=' ) );
		} finally {
			remove_action( 'action_scheduler_before_schema_update', $counter );
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			$this->release_schema_update_lock();

			// Schema updates can implicitly commit the test transaction (and with it, the lock), so commit its removal too.
			self::commit_transaction();
		}
	}

	/**
	 * @testdox A schema update that fails to add a column is not marked complete, and is retried once the lock expires.
	 */
	public function test_failed_schema_update_is_not_marked_complete() {
		global $wpdb;

		$option_name   = 'schema-' . ActionScheduler_StoreSchema::class;
		$error_capture = tmpfile();
		$error_log     = ini_set( 'error_log', stream_get_meta_data( $error_capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$this->release_schema_update_lock();
		$this->drop_unique_key_column();
		update_option( $option_name, '9.0.1' );
		add_filter( 'query', array( $this, 'fail_unique_key_column_addition' ) );

		try {
			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertSame( '9.0.1', get_option( $option_name ), 'The schema version is left unchanged when the column could not be added.' );
			$this->assertStringContainsString( 'did not complete (Added column', stream_get_contents( $error_capture ) );

			remove_filter( 'query', array( $this, 'fail_unique_key_column_addition' ) );
			$this->release_schema_update_lock();

			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertNotEmpty( $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->actionscheduler_actions} LIKE 'unique_key'" ), 'The column is added when the update is retried.' );
			$this->assertTrue( version_compare( get_option( $option_name ), '10', '>=' ), 'The retried update is marked complete.' );
		} finally {
			remove_filter( 'query', array( $this, 'fail_unique_key_column_addition' ) );
			ini_set( 'error_log', $error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			$this->release_schema_update_lock();
			self::commit_transaction();
		}
	}

	/**
	 * @testdox A new install is marked complete even if a column could not be added, so it is not retried on every request.
	 */
	public function test_new_install_is_marked_complete_without_verification() {
		$option_name = 'schema-' . ActionScheduler_StoreSchema::class;

		$this->release_schema_update_lock();
		$this->drop_unique_key_column();
		delete_option( $option_name );
		add_filter( 'query', array( $this, 'fail_unique_key_column_addition' ) );

		try {
			( new ActionScheduler_StoreSchema() )->register_tables();
			$this->assertTrue( version_compare( get_option( $option_name ), '10', '>=' ) );
		} finally {
			remove_filter( 'query', array( $this, 'fail_unique_key_column_addition' ) );
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			$this->release_schema_update_lock();
			self::commit_transaction();
		}
	}

	public function test_every_bundled_schema_is_verified_after_an_update() {
		$verified = ( new ReflectionClass( 'ActionScheduler_Abstract_Schema' ) )->getConstant( 'VERIFIED_SCHEMA_CLASSES' );
		$bundled  = array();

		foreach ( glob( ActionScheduler::plugin_path( 'classes/schema/*.php' ) ) as $file ) {
			$class = basename( $file, '.php' );
			if ( is_subclass_of( $class, 'ActionScheduler_Abstract_Schema' ) ) {
				$bundled[] = $class;
			}
		}

		sort( $verified );
		sort( $bundled );
		$this->assertNotEmpty( $bundled, 'The bundled schemas are found.' );
		$this->assertSame( $bundled, $verified, 'Each bundled schema is listed in ActionScheduler_Abstract_Schema::VERIFIED_SCHEMA_CLASSES.' );
	}

	/**
	 * Filter callback that turns the query adding the unique_key column into one that fails.
	 *
	 * @param string $sql SQL query.
	 *
	 * @return string
	 */
	public function fail_unique_key_column_addition( $sql ) {
		return false !== strpos( $sql, 'ADD COLUMN unique_key' ) ? 'SELECT * FROM as_test_table_that_does_not_exist' : $sql;
	}

	/**
	 * Drops the unique_key column (and with it, its index), clearing wpdb's cached column metadata.
	 */
	private function drop_unique_key_column(): void {
		global $wpdb;

		$wpdb->query( "ALTER TABLE {$wpdb->actionscheduler_actions} DROP COLUMN unique_key" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertEmpty( $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->actionscheduler_actions} LIKE 'unique_key'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$property = new ReflectionProperty( $wpdb, 'col_meta' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $wpdb, array() );
	}

	/**
	 * Removes the store schema's update lock, if held.
	 */
	private function release_schema_update_lock() {
		$lock_option = 'action_scheduler_lock_schema_update_' . ActionScheduler_StoreSchema::class;
		delete_option( $lock_option );
		wp_cache_delete( $lock_option, 'action_scheduler_locks' );
	}

	/**
	 * Changes the type of the extended_args column, clearing wpdb's cached table and column metadata.
	 *
	 * @param string $definition Column definition.
	 */
	private function set_extended_args_column_type( $definition ) {
		global $wpdb;

		$wpdb->query( "ALTER TABLE {$wpdb->actionscheduler_actions} MODIFY extended_args {$definition}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( array( 'col_meta', 'table_charset' ) as $cache ) {
			$property = new ReflectionProperty( $wpdb, $cache );
			$property->setAccessible( true );
			$property->setValue( $wpdb, array() );
		}
	}
}
