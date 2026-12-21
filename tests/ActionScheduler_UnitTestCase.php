<?php
// phpcs:disable WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set

/**
 * Class ActionScheduler_UnitTestCase
 */
class ActionScheduler_UnitTestCase extends WP_UnitTestCase {

	/**
	 * Timezone string.
	 *
	 * @var string
	 */
	protected $existing_timezone;

	/**
	 * Perform test set-up work.
	 */
	public function set_up() {
		ActionScheduler_Callbacks::add_callbacks();
		parent::set_up();
	}

	/**
	 * Perform test tear-down work.
	 */
	public function tear_down() {
		ActionScheduler_Callbacks::remove_callbacks();
		ActionScheduler::store()->flush_caches();
		parent::tear_down();
	}

	/**
	 * Set Action Scheduler's uninstall flag, returning its previous value.
	 *
	 * ActionScheduler::init() captures the flag once per request, so there is no other way for a test
	 * to arrange for ActionScheduler::is_uninstalling() to report true.
	 *
	 * @param bool $is_uninstalling Whether Action Scheduler should report that it is uninstalling.
	 *
	 * @return bool The previous value.
	 */
	protected function set_uninstalling( $is_uninstalling ) {
		$property = new ReflectionProperty( ActionScheduler::class, 'is_uninstalling' );
		$property->setAccessible( true );
		$previous = $property->getValue();
		$property->setValue( null, $is_uninstalling );

		return $previous;
	}

	/**
	 * Runs a callback, returning what it wrote to the error log.
	 *
	 * @param callable $callback Callback.
	 *
	 * @return string
	 */
	protected function capture_error_log( callable $callback ): string {
		$capture  = tmpfile();
		$original = ini_set( 'error_log', stream_get_meta_data( $capture )['uri'] ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$callback();
		} finally {
			ini_set( 'error_log', $original ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		return (string) stream_get_contents( $capture );
	}

	/**
	 * Counts the number of test cases executed by run(TestResult result).
	 *
	 * @return int
	 */
	public function count(): int {
		return ( 'UTC' === date_default_timezone_get() ) ? 2 : 3;
	}

	/**
	 * We want to run every test multiple times using a different timezone to make sure
	 * that they are unaffected by changes to PHP's timezone.
	 *
	 * @param null|\PHPUnit\Framework\TestResult $result Test result.
	 */
	public function run( ?PHPUnit\Framework\TestResult $result = null ): \PHPUnit\Framework\TestResult {

		if ( is_null( $result ) ) {
			$result = $this->createResult();
		}

		/*
		 * Tests annotated with @runInSeparateProcess are delegated to PHPUnit's own implementation of
		 * run(), which executes them in a child process. The timezone repetition below is skipped for
		 * these tests: they run exactly once, without it.
		 */
		$annotations = $this->getAnnotations();

		if ( ! empty( $annotations['method']['runInSeparateProcess'] ) ) {
			// Inherited by the child process: see tests/bootstrap.php.
			putenv( 'ACTION_SCHEDULER_TESTS_CHILD_PROCESS=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv

			try {
				return parent::run( $result );
			} finally {
				putenv( 'ACTION_SCHEDULER_TESTS_CHILD_PROCESS' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
			}
		}

		$this->existing_timezone = date_default_timezone_get();

		if ( 'UTC' !== $this->existing_timezone ) {
			date_default_timezone_set( 'UTC' );
			$result->run( $this );
		}

		date_default_timezone_set( 'Pacific/Fiji' ); // UTC+12.
		$result->run( $this );

		date_default_timezone_set( 'Pacific/Tahiti' ); // UTC-10: it's a magical place.
		$result->run( $this );

		date_default_timezone_set( $this->existing_timezone );

		return $result;
	}
}
