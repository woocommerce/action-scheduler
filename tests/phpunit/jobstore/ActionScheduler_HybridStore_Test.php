<?php


use Action_Scheduler\Migration\Config;
use ActionScheduler_NullAction as NullAction;
use ActionScheduler_wpCommentLogger as CommentLogger;
use ActionScheduler_wpPostStore as PostStore;

/**
 * Class ActionScheduler_HybridStore_Test
 * @group tables
 */
class ActionScheduler_HybridStore_Test extends ActionScheduler_UnitTestCase {
	/** @var int */
	private $demarkation_id = 1000;

	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( PostStore::GROUP_TAXONOMY ) ) {
			// register the post type and taxonomy necessary for the store to work.
			$store = new PostStore();
			$store->init();
		}
		update_option( ActionScheduler_HybridStore::DEMARKATION_OPTION, $this->demarkation_id );
		$hybrid = new ActionScheduler_HybridStore();
		$hybrid->set_autoincrement( '', ActionScheduler_StoreSchema::ACTIONS_TABLE );
	}

	public function tearDown(): void {
		parent::tearDown();

		// reset the autoincrement index.
		/** @var \wpdb $wpdb */
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->actionscheduler_actions}" );
		$wpdb->query( "TRUNCATE TABLE {$wpdb->actionscheduler_logs}" );
		delete_option( ActionScheduler_HybridStore::DEMARKATION_OPTION );
	}

	public function test_actions_are_migrated_on_find() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );

		$time      = as_get_datetime_object( '10 minutes ago' );
		$schedule  = new ActionScheduler_SimpleSchedule( $time );
		$action    = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );
		$source_id = $source_store->save_action( $action );

		$found = $hybrid_store->find_action( __FUNCTION__, array() );

		$this->assertNotEquals( $source_id, $found );
		$this->assertGreaterThanOrEqual( $this->demarkation_id, $found );

		$found_in_source = $source_store->fetch_action( $source_id );
		$this->assertInstanceOf( NullAction::class, $found_in_source );
	}

	public function test_actions_are_migrated_on_query() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );

		$source_actions      = array();
		$destination_actions = array();

		for ( $i = 0; $i < 10; $i++ ) {
			// create in instance in the source store.
			$time     = as_get_datetime_object( ( $i * 10 + 1 ) . ' minutes' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$source_actions[] = $source_store->save_action( $action );

			// create an instance in the destination store.
			$time     = as_get_datetime_object( ( $i * 10 + 5 ) . ' minutes' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$destination_actions[] = $destination_store->save_action( $action );
		}

		$found = $hybrid_store->query_actions(
			array(
				'hook'     => __FUNCTION__,
				'per_page' => 6,
			)
		);

		$this->assertCount( 6, $found );
		foreach ( $found as $key => $action_id ) {
			$this->assertNotContains( $action_id, $source_actions );
			$this->assertGreaterThanOrEqual( $this->demarkation_id, $action_id );
			if ( 0 === $key % 2 ) { // it should have been in the source store.
				$this->assertNotContains( $action_id, $destination_actions );
			} else { // it should have already been in the destination store.
				$this->assertContains( $action_id, $destination_actions );
			}
		}

		// six of the original 10 should have migrated to the new store,
		// even though only three were retrieve in the final query.
		$found_in_source = $source_store->query_actions(
			array(
				'hook'     => __FUNCTION__,
				'per_page' => 10,
			)
		);
		$this->assertCount( 4, $found_in_source );
	}


	public function test_actions_are_migrated_on_claim() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );

		$source_actions      = array();
		$destination_actions = array();

		for ( $i = 0; $i < 10; $i++ ) {
			// create in instance in the source store.
			$time     = as_get_datetime_object( ( $i * 10 + 1 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$source_actions[] = $source_store->save_action( $action );

			// create an instance in the destination store.
			$time     = as_get_datetime_object( ( $i * 10 + 5 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$destination_actions[] = $destination_store->save_action( $action );
		}

		$claim = $hybrid_store->stake_claim( 6 );

		$claimed_actions = $claim->get_actions();
		$this->assertCount( 6, $claimed_actions );
		$this->assertCount( 3, array_intersect( $destination_actions, $claimed_actions ) );

		// six of the original 10 should have migrated to the new store,
		// even though only three were retrieve in the final claim.
		$found_in_source = $source_store->query_actions(
			array(
				'hook'     => __FUNCTION__,
				'per_page' => 10,
			)
		);
		$this->assertCount( 4, $found_in_source );

		$this->assertEquals( 0, $source_store->get_claim_count() );
		$this->assertEquals( 1, $destination_store->get_claim_count() );
		$this->assertEquals( 1, $hybrid_store->get_claim_count() );
	}

	public function test_claim_by_group_with_actions_only_in_primary_store() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$group              = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hook         = __FUNCTION__;
		$hybrid_store = new ActionScheduler_HybridStore( $config );
		$action_id    = $destination_store->save_action( new ActionScheduler_Action( $hook, array(), $schedule, $group ) );

		$claim = $hybrid_store->stake_claim( 10, null, array( $hook ), $group );

		$this->assertSame( array( $action_id ), $claim->get_actions() );
	}

	public function test_claim_by_group_migrates_matching_secondary_actions() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$group              = md5( wp_rand() );
		$other_group        = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store     = new ActionScheduler_HybridStore( $config );
		$source_action_id = $source_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $group ) );
		$other_action_id  = $source_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $other_group ) );

		$claim = $hybrid_store->stake_claim( 10, null, array(), $group );

		$this->assertCount( 1, $claim->get_actions() );
		$this->assertGreaterThanOrEqual( $this->demarkation_id, $claim->get_actions()[0] );
		$this->assertInstanceOf( NullAction::class, $source_store->fetch_action( $source_action_id ) );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $source_store->get_status( $other_action_id ) );
	}

	public function test_claim_by_group_with_no_eligible_primary_actions_returns_empty_claim() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$group              = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );
		$action_id    = $destination_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $group ) );

		$claim = $hybrid_store->stake_claim( 10, as_get_datetime_object(), array(), $group );

		$this->assertSame( array(), $claim->get_actions() );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $destination_store->get_status( $action_id ) );
	}

	public function test_claim_by_secondary_group_with_no_matching_hook_returns_empty_claim() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$group              = md5( wp_rand() );
		$other_group        = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store     = new ActionScheduler_HybridStore( $config );
		$source_action_id = $source_store->save_action( new ActionScheduler_Action( __FUNCTION__ . '_source', array(), $schedule, $group ) );
		$other_action_id  = $destination_store->save_action( new ActionScheduler_Action( __FUNCTION__ . '_other', array(), $schedule, $other_group ) );

		$claim = $hybrid_store->stake_claim( 10, null, array( __FUNCTION__ . '_missing' ), $group );

		$this->assertSame( array(), $claim->get_actions() );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $source_store->get_status( $source_action_id ) );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $destination_store->get_status( $other_action_id ) );
	}

	public function test_claim_by_secondary_group_with_no_due_actions_returns_empty_claim() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$group              = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '+1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store     = new ActionScheduler_HybridStore( $config );
		$source_action_id = $source_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $group ) );

		$claim = $hybrid_store->stake_claim( 10, as_get_datetime_object(), array(), $group );

		$this->assertSame( array(), $claim->get_actions() );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $source_store->get_status( $source_action_id ) );
	}

	public function test_claim_by_missing_group_throws_exception_without_claiming_other_groups() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();
		$missing_group      = md5( wp_rand() );
		$other_group        = md5( wp_rand() );
		$schedule           = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '-1 hour' ) );

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store      = new ActionScheduler_HybridStore( $config );
		$source_action_id  = $source_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $other_group ) );
		$primary_action_id = $destination_store->save_action( new ActionScheduler_Action( __FUNCTION__, array(), $schedule, $other_group ) );

		try {
			$hybrid_store->stake_claim( 10, null, array(), $missing_group );
			$this->fail( 'Expected an exception for a group missing from both stores.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertSame( 'The group "' . $missing_group . '" does not exist.', $exception->getMessage() );
		}

		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $source_store->get_status( $source_action_id ) );
		$this->assertSame( ActionScheduler_Store::STATUS_PENDING, $destination_store->get_status( $primary_action_id ) );
	}

	public function test_fetch_respects_demarkation() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );

		$source_actions      = array();
		$destination_actions = array();

		for ( $i = 0; $i < 2; $i++ ) {
			// create in instance in the source store.
			$time     = as_get_datetime_object( ( $i * 10 + 1 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$source_actions[] = $source_store->save_action( $action );

			// create an instance in the destination store.
			$time     = as_get_datetime_object( ( $i * 10 + 5 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$destination_actions[] = $destination_store->save_action( $action );
		}

		foreach ( $source_actions as $action_id ) {
			$action = $hybrid_store->fetch_action( $action_id );
			$this->assertInstanceOf( ActionScheduler_Action::class, $action );
			$this->assertNotInstanceOf( NullAction::class, $action );
		}

		foreach ( $destination_actions as $action_id ) {
			$action = $hybrid_store->fetch_action( $action_id );
			$this->assertInstanceOf( ActionScheduler_Action::class, $action );
			$this->assertNotInstanceOf( NullAction::class, $action );
		}
	}

	public function test_mark_complete_respects_demarkation() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$hybrid_store = new ActionScheduler_HybridStore( $config );

		$source_actions      = array();
		$destination_actions = array();

		for ( $i = 0; $i < 2; $i++ ) {
			// create in instance in the source store.
			$time     = as_get_datetime_object( ( $i * 10 + 1 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$source_actions[] = $source_store->save_action( $action );

			// create an instance in the destination store.
			$time     = as_get_datetime_object( ( $i * 10 + 5 ) . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( __FUNCTION__, array(), $schedule );

			$destination_actions[] = $destination_store->save_action( $action );
		}

		foreach ( $source_actions as $action_id ) {
			$hybrid_store->mark_complete( $action_id );
			$action = $hybrid_store->fetch_action( $action_id );
			$this->assertInstanceOf( ActionScheduler_FinishedAction::class, $action );
		}

		foreach ( $destination_actions as $action_id ) {
			$hybrid_store->mark_complete( $action_id );
			$action = $hybrid_store->fetch_action( $action_id );
			$this->assertInstanceOf( ActionScheduler_FinishedAction::class, $action );
		}
	}

	/**
	 * @testdox purge_orphan_claims() is delegated to the table data store.
	 */
	public function test_purge_orphan_claims_uses_destination_store() {
		$destination_store = $this->getMockBuilder( ActionScheduler_DBStore::class )->getMock();
		$destination_store->expects( $this->once() )->method( 'purge_orphan_claims' )->willReturn( 7 );

		$config = new Config();
		$config->set_source_store( new PostStore() );
		$config->set_source_logger( new CommentLogger() );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( new ActionScheduler_DBLogger() );

		$hybrid_store = new ActionScheduler_HybridStore( $config );
		$this->assertSame( 7, $hybrid_store->purge_orphan_claims() );
	}
}
