<?php

/**
 * Class ActionScheduler_Settings
 *
 * Stores administrator-defined overrides for a handful of Action Scheduler's performance and retention settings, and
 * (when overrides are enabled) applies them via the relevant filter hooks at a late priority.
 *
 * Experimental: see the experiment/settings-visualizer branch.
 */
class ActionScheduler_Settings {

	/**
	 * Option used to store the settings.
	 */
	const OPTION_NAME = 'action_scheduler_settings';

	/**
	 * Priority at which overrides are applied. Late, so they generally win over other callbacks.
	 */
	const FILTER_PRIORITY = 999;

	/**
	 * Instance.
	 *
	 * @var null|self
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return ActionScheduler_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Setup hooks.
	 */
	public function init() {
		if ( $this->get( 'enabled' ) ) {
			$this->add_overrides();
		}

		if ( is_admin() ) {
			ActionScheduler_SettingsPage::instance()->init( $this );
		}
	}

	/**
	 * The default value for each setting. With the exception of `enabled`, these mirror Action Scheduler's own
	 * defaults.
	 *
	 * @return array
	 */
	public function get_defaults() {
		return array(
			'enabled'                 => false,
			'concurrent_batches'      => 1,
			'batch_size'              => 25,
			'async_runner'            => true,
			'retention_period'        => 31,  // Days (matches ActionScheduler_QueueCleaner's 31-day month).
			'retention_period_failed' => 93,  // Days.
		);
	}

	/**
	 * Get all settings, merged with defaults.
	 *
	 * @return array
	 */
	public function get_all() {
		$stored = get_option( self::OPTION_NAME, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return $this->sanitize( array_merge( $this->get_defaults(), $stored ) );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( $key ) {
		$settings = $this->get_all();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Sanitize a (possibly partial or untrusted) settings array.
	 *
	 * Checkbox fields are treated as false when absent, so this should receive either a full settings array or the
	 * raw form submission.
	 *
	 * @param mixed $input Settings to sanitize.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = $this->get_defaults();

		$int = function ( $key, $min, $max ) use ( $input, $defaults ) {
			$value = isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $defaults[ $key ];
			return max( $min, min( $max, $value ) );
		};

		return array(
			'enabled'                 => ! empty( $input['enabled'] ),
			'concurrent_batches'      => $int( 'concurrent_batches', 1, 50 ),
			'batch_size'              => $int( 'batch_size', 1, 1000 ),
			'async_runner'            => ! empty( $input['async_runner'] ),
			'retention_period'        => $int( 'retention_period', 0, 3650 ),
			'retention_period_failed' => $int( 'retention_period_failed', 0, 3650 ),
		);
	}

	/**
	 * Map of setting key => array( filter hook, callback method ).
	 *
	 * @return array
	 */
	private function get_filter_map() {
		return array(
			'concurrent_batches'      => array( 'action_scheduler_queue_runner_concurrent_batches', 'filter_concurrent_batches' ),
			'batch_size'              => array( 'action_scheduler_queue_runner_batch_size', 'filter_batch_size' ),
			'async_runner'            => array( 'action_scheduler_allow_async_request_runner', 'filter_async_runner' ),
			'retention_period'        => array( 'action_scheduler_retention_period', 'filter_retention_period' ),
			'retention_period_failed' => array( 'action_scheduler_retention_period_for_failed', 'filter_retention_period_failed' ),
		);
	}

	/**
	 * Attach override callbacks.
	 */
	public function add_overrides() {
		foreach ( $this->get_filter_map() as $filter ) {
			add_filter( $filter[0], array( $this, $filter[1] ), self::FILTER_PRIORITY );
		}
	}

	/**
	 * Detach override callbacks.
	 */
	public function remove_overrides() {
		foreach ( $this->get_filter_map() as $filter ) {
			remove_filter( $filter[0], array( $this, $filter[1] ), self::FILTER_PRIORITY );
		}
	}

	/**
	 * Determine the value each setting would have if our overrides were not in place (that is, Action Scheduler's
	 * default as modified by any other filter callbacks).
	 *
	 * The async runner is excluded, because its filter's input depends on the current state of the queue.
	 *
	 * @return array
	 */
	public function get_baseline_values() {
		$this->remove_overrides();

		// The filters below are documented where Action Scheduler itself applies them.
		// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingHookComment
		$values = array(
			'concurrent_batches'      => (int) ActionScheduler::runner()->get_allowed_concurrent_batches(),
			'batch_size'              => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ),
			'retention_period'        => (int) round( (int) apply_filters( 'action_scheduler_retention_period', 31 * DAY_IN_SECONDS ) / DAY_IN_SECONDS ),
			'retention_period_failed' => (int) round( (int) apply_filters( 'action_scheduler_retention_period_for_failed', 93 * DAY_IN_SECONDS ) / DAY_IN_SECONDS ),
		);
		// phpcs:enable WooCommerce.Commenting.CommentHooks.MissingHookComment

		if ( $this->get( 'enabled' ) ) {
			$this->add_overrides();
		}

		return $values;
	}

	/**
	 * Override for action_scheduler_queue_runner_concurrent_batches.
	 *
	 * @return int
	 */
	public function filter_concurrent_batches() {
		return $this->get( 'concurrent_batches' );
	}

	/**
	 * Override for action_scheduler_queue_runner_batch_size.
	 *
	 * @return int
	 */
	public function filter_batch_size() {
		return $this->get( 'batch_size' );
	}

	/**
	 * Override for action_scheduler_allow_async_request_runner.
	 *
	 * When disabled, async requests are never allowed. When enabled, we re-evaluate the same conditions the async
	 * runner itself uses, so that another callback which disabled the runner does not win over our setting.
	 *
	 * @return bool
	 */
	public function filter_async_runner() {
		if ( ! $this->get( 'async_runner' ) ) {
			return false;
		}

		return has_action( 'action_scheduler_run_queue' )
			&& ! ActionScheduler::runner()->has_maximum_concurrent_batches()
			&& ActionScheduler::store()->has_pending_actions_due();
	}

	/**
	 * Override for action_scheduler_retention_period.
	 *
	 * @return int
	 */
	public function filter_retention_period() {
		return $this->get( 'retention_period' ) * DAY_IN_SECONDS;
	}

	/**
	 * Override for action_scheduler_retention_period_for_failed.
	 *
	 * @return int
	 */
	public function filter_retention_period_failed() {
		return $this->get( 'retention_period_failed' ) * DAY_IN_SECONDS;
	}
}
