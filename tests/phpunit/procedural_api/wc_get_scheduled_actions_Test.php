<?php

/**
 * Class as_get_scheduled_actions_Test
 */
class as_get_scheduled_actions_Test extends ActionScheduler_UnitTestCase {
	/** @var array<int, string> */
	private $hooks = array();

	/** @var array<int, string> */
	private $args = array();

	/** @var array<int, string> */
	private $groups = array();

	public function setUp(): void {
		parent::setUp();

		$store = ActionScheduler::store();

		for ( $i = 0; $i < 10; $i++ ) {
			$this->hooks[ $i ]  = md5( wp_rand() );
			$this->args[ $i ]   = md5( wp_rand() );
			$this->groups[ $i ] = md5( wp_rand() );
		}

		for ( $i = 0; $i < 10; $i++ ) {
			for ( $j = 0; $j < 10; $j++ ) {
				$schedule = new ActionScheduler_SimpleSchedule( as_get_datetime_object( $j - 3 . 'days' ) );
				$group    = $this->groups[ ( $i + $j ) % 10 ];
				$action   = new ActionScheduler_Action( $this->hooks[ $i ], array( $this->args[ $j ] ), $schedule, $group );
				$store->save_action( $action );
			}
		}
	}

	/**
	 * A DateTime filter must represent the same instant as its Unix timestamp.
	 *
	 * @testWith ["date"]
	 *           ["modified"]
	 *
	 * @param string $field Date field to filter.
	 */
	public function test_scheduled_action_queries_respect_datetime_timezone( $field ) {
		$hook      = uniqid();
		$action_id = as_schedule_single_action( time(), $hook );
		ActionScheduler::store()->log_execution( $action_id );

		// An hour ago in Kolkata is still ahead of the current UTC wall time.
		$since    = new DateTime( '-1 hour', new DateTimeZone( 'Asia/Kolkata' ) );
		$query    = array(
			'hook'              => $hook,
			$field . '_compare' => '>=',
			$field              => $since->getTimestamp(),
		);
		$expected = as_get_scheduled_actions( $query, 'ids' );
		$this->assertContains( $action_id, array_map( 'intval', $expected ) );

		$query[ $field ] = $since;
		$this->assertSame( $expected, as_get_scheduled_actions( $query, 'ids' ) );
		$this->assertSame( 'Asia/Kolkata', $since->getTimezone()->getName() );
	}

	public function test_date_queries() {
		$actions = as_get_scheduled_actions(
			array(
				'date'     => as_get_datetime_object( gmdate( 'Y-m-d 00:00:00' ) ),
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 30, $actions );

		$actions = as_get_scheduled_actions(
			array(
				'date'         => as_get_datetime_object( gmdate( 'Y-m-d 00:00:00' ) ),
				'date_compare' => '>=',
				'per_page'     => -1,
			),
			'ids'
		);
		$this->assertCount( 70, $actions );
	}

	public function test_hook_queries() {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $this->hooks[2],
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 10, $actions );

		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $this->hooks[2],
				'date'     => as_get_datetime_object( gmdate( 'Y-m-d 00:00:00' ) ),
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 3, $actions );
	}

	public function test_args_queries() {
		$actions = as_get_scheduled_actions(
			array(
				'args'     => array( $this->args[5] ),
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 10, $actions );

		$actions = as_get_scheduled_actions(
			array(
				'args'     => array( $this->args[5] ),
				'hook'     => $this->hooks[3],
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 1, $actions );

		$actions = as_get_scheduled_actions(
			array(
				'args'     => array( $this->args[5] ),
				'hook'     => $this->hooks[3],
				'date'     => as_get_datetime_object( gmdate( 'Y-m-d 00:00:00' ) ),
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 0, $actions );
	}

	public function test_group_queries() {
		$actions = as_get_scheduled_actions(
			array(
				'group'    => $this->groups[1],
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 10, $actions );

		$actions = as_get_scheduled_actions(
			array(
				'group'    => $this->groups[1],
				'hook'     => $this->hooks[9],
				'per_page' => -1,
			),
			'ids'
		);
		$this->assertCount( 1, $actions );
	}
}
