<?php

/**
 * @group wp-cli
 * @group runners
 */
class ActionScheduler_WPCLI_QueueRunner_Test extends ActionScheduler_UnitTestCase {

	/**
	 * When there are no due actions, setup() should not leave a claim row behind, as run() (which would otherwise
	 * release it) is never called.
	 */
	public function test_setup_releases_the_claim_when_no_actions_are_claimed() {
		$claims_before = $this->count_claim_rows();

		$this->assertSame( 0, $this->get_runner()->setup( 10 ) );
		$this->assertSame( $claims_before, $this->count_claim_rows() );
	}

	/**
	 * When actions are claimed, setup() should keep the claim, so that run() can process them.
	 */
	public function test_setup_keeps_the_claim_when_actions_are_claimed() {
		as_schedule_single_action( time() - 1, __METHOD__ );
		$claims_before = $this->count_claim_rows();

		$this->assertSame( 1, $this->get_runner()->setup( 10 ) );
		$this->assertSame( $claims_before + 1, $this->count_claim_rows() );
	}

	/**
	 * The runner's constructor refuses to work outside of WP-CLI, which the test suite does not load, so we bypass it
	 * and call the parent constructor instead.
	 *
	 * @return ActionScheduler_WPCLI_QueueRunner
	 */
	private function get_runner() {
		$runner = ( new ReflectionClass( ActionScheduler_WPCLI_QueueRunner::class ) )->newInstanceWithoutConstructor();
		( new ReflectionMethod( ActionScheduler_Abstract_QueueRunner::class, '__construct' ) )->invoke( $runner, ActionScheduler::store() );

		return $runner;
	}

	/**
	 * @return int Number of rows in the claims table.
	 */
	private function count_claim_rows() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_claims}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
