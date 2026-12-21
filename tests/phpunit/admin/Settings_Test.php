<?php

use Action_Scheduler\Admin\Settings;

/**
 * Tests for the settings overrides.
 */
class Settings_Test extends ActionScheduler_UnitTestCase {

	/**
	 * @var Settings
	 */
	private $settings;

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION_NAME );
		$this->settings = new Settings();
	}

	public function tear_down() {
		$this->settings->remove_overrides();
		delete_option( Settings::OPTION_NAME );
		remove_all_filters( 'action_scheduler_retention_period' );
		remove_all_filters( 'action_scheduler_retention_period_for_failed' );
		ActionScheduler::logger()->init(); // Re-hook any logger callbacks a test removed (add_action() ignores duplicates).
		parent::tear_down();
	}

	/**
	 * The settings screen seeds its form from the baseline, so it must interpret retention filter results the same way
	 * the queue cleaner does. Otherwise, saving the form could pin retention to 0 and delete every completed action.
	 *
	 * @dataProvider provide_non_numeric_retention_values
	 *
	 * @param mixed $value Value returned by a retention filter callback.
	 */
	public function test_baseline_retention_falls_back_to_defaults_for_non_numeric_filter_results( $value ) {
		$callback = function () use ( $value ) {
			return $value;
		};
		add_filter( 'action_scheduler_retention_period', $callback );
		add_filter( 'action_scheduler_retention_period_for_failed', $callback );

		$baseline = $this->settings->get_baseline_values();

		$this->assertSame( 31, $baseline['retention_period'] );
		$this->assertSame( 93, $baseline['retention_period_failed'] );
	}

	public function provide_non_numeric_retention_values() {
		return array(
			'null'         => array( null ),
			'empty string' => array( '' ),
			'false'        => array( false ),
			'text'         => array( '1 month' ),
		);
	}

	public function test_baseline_retention_rounds_partial_days_up_and_negative_values_to_zero() {
		add_filter(
			'action_scheduler_retention_period',
			function () {
				return 6 * HOUR_IN_SECONDS;
			}
		);
		add_filter(
			'action_scheduler_retention_period_for_failed',
			function () {
				return -5;
			}
		);

		$baseline = $this->settings->get_baseline_values();

		$this->assertSame( 1, $baseline['retention_period'] );
		$this->assertSame( 0, $baseline['retention_period_failed'] );
	}

	public function test_baseline_ignores_and_then_restores_enabled_overrides() {
		update_option(
			Settings::OPTION_NAME,
			array(
				'enabled'          => true,
				'retention_period' => 5,
			)
		);
		$this->settings->add_overrides();

		$baseline = $this->settings->get_baseline_values();

		$this->assertSame( 31, $baseline['retention_period'], 'The baseline excludes our own override.' );
		$this->assertSame( 5 * DAY_IN_SECONDS, apply_filters( 'action_scheduler_retention_period', 31 * DAY_IN_SECONDS ), 'The override is restored afterwards.' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in ActionScheduler_QueueCleaner.
	}

	/**
	 * Logger callbacks must stay hooked unless overrides are enabled with a reduced logging mode, for the current site.
	 *
	 * @dataProvider provide_settings_that_keep_routine_logging
	 *
	 * @param array $stored Stored settings.
	 */
	public function test_remove_logger_callbacks_keeps_routine_logging( $stored ) {
		update_option( Settings::OPTION_NAME, $stored );
		$logger = ActionScheduler::logger();

		$this->settings->remove_logger_callbacks();

		$this->assertSame( 10, has_action( 'action_scheduler_stored_action', array( $logger, 'log_stored_action' ) ) );
		$this->assertSame( 10, has_action( 'action_scheduler_begin_execute', array( $logger, 'log_started_action' ) ) );
	}

	public function provide_settings_that_keep_routine_logging() {
		return array(
			'overrides on, log everything'   => array(
				array(
					'enabled' => true,
					'logging' => Settings::LOGGING_ALL,
				),
			),
			'overrides off, reduced logging' => array(
				array(
					'enabled' => false,
					'logging' => Settings::LOGGING_NO_ROUTINE,
				),
			),
		);
	}

	public function test_remove_logger_callbacks_unhooks_routine_logging_when_enabled() {
		update_option(
			Settings::OPTION_NAME,
			array(
				'enabled' => true,
				'logging' => Settings::LOGGING_NO_ROUTINE,
			)
		);
		$logger = ActionScheduler::logger();

		$this->settings->remove_logger_callbacks();

		$this->assertFalse( has_action( 'action_scheduler_stored_action', array( $logger, 'log_stored_action' ) ) );
		$this->assertSame( 10, has_action( 'action_scheduler_failed_execution', array( $logger, 'log_failed_action' ) ), 'Failures are still logged.' );
	}

	public function test_settings_screen_filter_disables_overrides_and_screen() {
		update_option(
			Settings::OPTION_NAME,
			array(
				'enabled'    => true,
				'batch_size' => 7,
			)
		);
		add_filter( 'action_scheduler_enable_settings_screen', '__return_false' );

		$this->settings->init();

		$this->assertFalse( $this->settings->is_available() );
		$this->assertFalse( has_filter( 'action_scheduler_queue_runner_batch_size', array( $this->settings, 'filter_batch_size' ) ), 'Saved overrides are not applied.' );

		remove_filter( 'action_scheduler_enable_settings_screen', '__return_false' );
		$this->settings = new Settings(); // Fresh instance, so this half does not depend on what the first init() did.
		$this->settings->init();

		$this->assertTrue( $this->settings->is_available() );
		$this->assertSame( Settings::FILTER_PRIORITY, has_filter( 'action_scheduler_queue_runner_batch_size', array( $this->settings, 'filter_batch_size' ) ) );
	}

	/**
	 * The callbacks are attached for the whole request, but after switch_to_blog() the current site may not have
	 * overrides enabled: its values must then pass through untouched.
	 */
	public function test_override_callbacks_pass_values_through_when_overrides_are_disabled() {
		update_option(
			Settings::OPTION_NAME,
			array(
				'enabled'    => false,
				'batch_size' => 7,
			)
		);

		$this->assertSame( 42, $this->settings->filter_batch_size( 42 ) );
		$this->assertSame( 3, $this->settings->filter_concurrent_batches( 3 ) );
		$this->assertSame( 100, $this->settings->filter_retention_period( 100 ) );
		$this->assertSame( 200, $this->settings->filter_retention_period_failed( 200 ) );
		$this->assertFalse( $this->settings->filter_async_runner( false ) );

		update_option(
			Settings::OPTION_NAME,
			array(
				'enabled'    => true,
				'batch_size' => 7,
			)
		);

		$this->assertSame( 7, $this->settings->filter_batch_size( 42 ) );
	}
}
