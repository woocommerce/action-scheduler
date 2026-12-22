<?php


use Action_Scheduler\Migration\Config;
use Action_Scheduler\Migration\Runner;
use ActionScheduler_wpCommentLogger as CommentLogger;
use ActionScheduler_wpPostStore as PostStore;

/**
 * Class Runner_Test
 * @group migration
 */
class Runner_Test extends ActionScheduler_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( PostStore::GROUP_TAXONOMY ) ) {
			// register the post type and taxonomy necessary for the store to work.
			$store = new PostStore();
			$store->init();
		}
	}

	/**
	 * A dry run must reach the end even though it leaves every source action in place.
	 */
	public function test_dry_run_visits_each_action_once() {
		$source      = new PostStore();
		$destination = new ActionScheduler_DBStore();
		$config      = new Config();
		$config->set_source_store( $source );
		$config->set_source_logger( new CommentLogger() );
		$config->set_destination_store( $destination );
		$config->set_destination_logger( new ActionScheduler_DBLogger() );
		$config->set_dry_run( true );

		$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( '1 hour ago' ) );
		$hook     = ActionScheduler_Callbacks::HOOK_WITH_CALLBACK;
		$ids      = array(
			$source->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
			$source->save_action( new ActionScheduler_FinishedAction( $hook, array(), $schedule ) ),
			$source->save_action( new ActionScheduler_Action( $hook, array(), $schedule ) ),
		);

		$seen = array();
		add_action(
			'action_scheduler/migrate_action_dry_run',
			static function ( $id ) use ( &$seen ) {
				$seen[] = (int) $id;
			}
		);

		$runner = new Runner( $config );
		$this->assertSame( 2, $runner->run( 2 ) );
		$this->assertSame( 1, $runner->run( 2 ) );
		$this->assertSame( 0, $runner->run( 2 ) );
		$this->assertSame( $ids, $seen );

		// An unbounded query ignores the offset, so it must not run twice.
		$runner = new Runner( $config );
		$this->assertSame( 3, $runner->run( 0 ) );
		$this->assertSame( 0, $runner->run( 0 ) );

		$this->assertCount( 3, $source->query_actions( array( 'hook' => $hook ) ) );
		$this->assertCount( 0, $destination->query_actions( array( 'hook' => $hook ) ) );
	}

	public function test_migrate_batches() {
		$source_store       = new PostStore();
		$destination_store  = new ActionScheduler_DBStore();
		$source_logger      = new CommentLogger();
		$destination_logger = new ActionScheduler_DBLogger();

		$config = new Config();
		$config->set_source_store( $source_store );
		$config->set_source_logger( $source_logger );
		$config->set_destination_store( $destination_store );
		$config->set_destination_logger( $destination_logger );

		$runner = new Runner( $config );

		$processed_counts = array();
		$contexts         = array();
		$record_count     = function ( $count, $context ) use ( &$processed_counts, &$contexts ) {
			$processed_counts[] = $count;
			$contexts[]         = $context;
		};
		add_action( 'action_scheduler_runner_item_processed', $record_count, 10, 2 );

		$due      = array();
		$future   = array();
		$complete = array();

		for ( $i = 0; $i < 5; $i ++ ) {
			$time     = as_get_datetime_object( $i + 1 . ' minutes' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
			$future[] = $source_store->save_action( $action );

			$time     = as_get_datetime_object( $i + 1 . ' minutes ago' );
			$schedule = new ActionScheduler_SimpleSchedule( $time );
			$action   = new ActionScheduler_Action( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
			$due[]    = $source_store->save_action( $action );

			$time       = as_get_datetime_object( $i + 1 . ' minutes ago' );
			$schedule   = new ActionScheduler_SimpleSchedule( $time );
			$action     = new ActionScheduler_FinishedAction( ActionScheduler_Callbacks::HOOK_WITH_CALLBACK, array(), $schedule );
			$complete[] = $source_store->save_action( $action );
		}

		$created = $source_store->query_actions( array( 'per_page' => 0 ) );
		$this->assertCount( 15, $created );

		$runner->run( 10 );

		$args = array(
			'per_page' => 0,
			'hook'     => ActionScheduler_Callbacks::HOOK_WITH_CALLBACK,
		);

		// due actions should migrate in the first batch.
		$migrated = $destination_store->query_actions( $args );
		$this->assertCount( 5, $migrated );

		$remaining = $source_store->query_actions( $args );
		$this->assertCount( 10, $remaining );

		$runner->run( 10 );

		// pending actions should migrate in the second batch.
		$migrated = $destination_store->query_actions( $args );
		$this->assertCount( 10, $migrated );

		$remaining = $source_store->query_actions( $args );
		$this->assertCount( 5, $remaining );

		$runner->run( 10 );

		// completed actions should migrate in the third batch.
		$migrated = $destination_store->query_actions( $args );
		$this->assertCount( 15, $migrated );

		$remaining = $source_store->query_actions( $args );
		$this->assertCount( 0, $remaining );

		// The count carries across batches rather than restarting with each one.
		$this->assertSame( range( 1, 15 ), $processed_counts );
		$this->assertSame( array( 'migration' ), array_unique( $contexts ) );
	}

}
