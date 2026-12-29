<?php

/**
 * Class ActionScheduler_CronSchedule_Test
 * @group schedules
 */
class ActionScheduler_CronSchedule_Test extends ActionScheduler_UnitTestCase {
	public function test_creation() {
		$time  = as_get_datetime_object( 'tomorrow' );
		$cron  = CronExpression::factory( '@daily' );
		$start = clone $time;
		$start->modify( '-1 hour' );
		$schedule = new ActionScheduler_CronSchedule( $start, $cron );
		$this->assertEquals( $time, $schedule->get_date() );
		$this->assertEquals( $start, $schedule->get_first_date() );

		// Test delaying for a future start date.
		$start->modify( '+1 week' );
		$time->modify( '+1 week' );

		$schedule = new ActionScheduler_CronSchedule( $start, $cron );
		$this->assertEquals( $time, $schedule->get_date() );
		$this->assertEquals( $start, $schedule->get_first_date() );
	}

	public function test_creation_with_first_date() {
		$time  = as_get_datetime_object( 'tomorrow' );
		$cron  = CronExpression::factory( '@daily' );
		$start = clone $time;
		$start->modify( '-1 hour' );
		$schedule = new ActionScheduler_CronSchedule( $start, $cron );
		$this->assertEquals( $time, $schedule->get_date() );
		$this->assertEquals( $start, $schedule->get_first_date() );

		// Test delaying for a future start date.
		$first = clone $time;
		$first->modify( '-1 day' );
		$start->modify( '+1 week' );
		$time->modify( '+1 week' );

		$schedule = new ActionScheduler_CronSchedule( $start, $cron, $first );
		$this->assertEquals( $time, $schedule->get_date() );
		$this->assertEquals( $first, $schedule->get_first_date() );
	}

	public function test_next() {
		$time     = as_get_datetime_object( '2013-06-14' );
		$cron     = CronExpression::factory( '@daily' );
		$schedule = new ActionScheduler_CronSchedule( $time, $cron );
		$this->assertEquals( as_get_datetime_object( 'tomorrow' ), $schedule->get_next( as_get_datetime_object() ) );
	}

	public function test_is_recurring() {
		$schedule = new ActionScheduler_CronSchedule( as_get_datetime_object( '2013-06-14' ), CronExpression::factory( '@daily' ) );
		$this->assertTrue( $schedule->is_recurring() );
	}

	public function test_cron_format() {
		$time     = as_get_datetime_object( '2014-01-01' );
		$cron     = CronExpression::factory( '0 0 10 10 *' );
		$schedule = new ActionScheduler_CronSchedule( $time, $cron );
		$this->assertEquals( as_get_datetime_object( '2014-10-10' ), $schedule->get_date() );

		$cron     = CronExpression::factory( '0 0 L 1/2 *' );
		$schedule = new ActionScheduler_CronSchedule( $time, $cron );
		$this->assertEquals( as_get_datetime_object( '2014-01-31' ), $schedule->get_date() );
		$this->assertEquals( as_get_datetime_object( '2014-07-31' ), $schedule->get_next( as_get_datetime_object( '2014-06-01' ) ) );
		$this->assertEquals( as_get_datetime_object( '2028-11-30' ), $schedule->get_next( as_get_datetime_object( '2028-11-01' ) ) );

		$cron     = CronExpression::factory( '30 14 * * MON#3 *' );
		$schedule = new ActionScheduler_CronSchedule( $time, $cron );
		$this->assertEquals( as_get_datetime_object( '2014-01-20 14:30:00' ), $schedule->get_date() );
		$this->assertEquals( as_get_datetime_object( '2014-05-19 14:30:00' ), $schedule->get_next( as_get_datetime_object( '2014-05-01' ) ) );
	}

	/**
	 * Steps count from the first value of a field. That is 1 for months and days of the month, and 0 for the others.
	 *
	 * @dataProvider provide_cron_steps
	 *
	 * @param string   $expression Cron expression.
	 * @param string[] $expected   The first dates after 2026-01-01 00:00:00.
	 */
	public function test_cron_steps( $expression, $expected ) {
		$cron   = CronExpression::factory( $expression );
		$date   = as_get_datetime_object( '2026-01-01' );
		$actual = array();

		foreach ( $expected as $unused ) {
			$date     = $cron->getNextRunDate( $date );
			$actual[] = $date->format( 'Y-m-d H:i' );
		}

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Data provider for test_cron_steps().
	 *
	 * @return array<string, array{string, string[]}>
	 */
	public function provide_cron_steps() {
		return array(
			'every third month'    => array( '0 0 1 */3 *', array( '2026-04-01 00:00', '2026-07-01 00:00', '2026-10-01 00:00', '2027-01-01 00:00' ) ),
			'every tenth day'      => array( '0 0 */10 * *', array( '2026-01-11 00:00', '2026-01-21 00:00', '2026-01-31 00:00', '2026-02-01 00:00' ) ),
			'every sixth hour'     => array( '0 */6 * * *', array( '2026-01-01 06:00', '2026-01-01 12:00', '2026-01-01 18:00', '2026-01-02 00:00' ) ),
			'every second weekday' => array( '0 0 * * */2', array( '2026-01-03 00:00', '2026-01-04 00:00', '2026-01-06 00:00', '2026-01-08 00:00' ) ),
		);
	}
}
