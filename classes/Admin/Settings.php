<?php

namespace Action_Scheduler\Admin;

use ActionScheduler;

/**
 * Stores administrator-defined overrides for a handful of Action Scheduler's performance, retention and logging
 * settings, and (when overrides are enabled) applies them via the relevant hooks.
 *
 * @since 4.3.0
 */
class Settings {

	/**
	 * Option used to store the settings.
	 */
	const OPTION_NAME = 'action_scheduler_settings';

	/**
	 * Priority at which overrides are applied. Late, so they generally win over other callbacks.
	 */
	const FILTER_PRIORITY = 999;

	/**
	 * Logging modes.
	 */
	const LOGGING_ALL           = 'all';
	const LOGGING_NO_ROUTINE    = 'no_routine';
	const LOGGING_CRITICAL_ONLY = 'critical_only';

	/**
	 * Instance.
	 *
	 * @var null|self
	 */
	private static $instance = null;

	/**
	 * Memoized result of get_all(), alongside the raw option value it was derived from.
	 *
	 * @var null|array
	 */
	private $memo = null;

	/**
	 * Whether the settings feature is available, as decided by init().
	 *
	 * @var bool
	 */
	private $available = false;

	/**
	 * Get instance.
	 *
	 * @return Settings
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
		/**
		 * Controls whether the settings screen (and the overrides saved through it) are available.
		 *
		 * Plugins that bundle Action Scheduler and prefer to keep its configuration under their own control can return
		 * false. The screen, its link and the visualizer are then removed, and any overrides an administrator saved
		 * earlier stop being applied (they are kept, and apply again if the filter later allows it).
		 *
		 * This is evaluated as Action Scheduler initializes, so callbacks must be added before then: for instance, from
		 * a plugin's main file rather than from a theme or a later hook.
		 *
		 * @since 4.3.0
		 *
		 * @param bool $enabled Whether the settings feature is enabled. Default true.
		 */
		$this->available = (bool) apply_filters( 'action_scheduler_enable_settings_screen', true );

		if ( ! $this->available ) {
			return;
		}

		if ( $this->get( 'enabled' ) ) {
			$this->add_overrides();

			// The logger hooks its callbacks during its own init(), which always precedes action_scheduler_init. The
			// migration runner re-hooks log_stored_action after each batch, so we also unhook again at that point.
			if ( self::LOGGING_ALL !== $this->get( 'logging' ) ) {
				add_action( 'action_scheduler_init', array( $this, 'remove_logger_callbacks' ), self::FILTER_PRIORITY );
				add_action( 'action_scheduler/migration_batch_complete', array( $this, 'remove_logger_callbacks' ), self::FILTER_PRIORITY ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Existing hook name.
			}
		}

		if ( is_admin() ) {
			Settings_Page::instance()->init( $this );
		}
	}

	/**
	 * Whether the settings feature is available on this site (see the action_scheduler_enable_settings_screen filter).
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->available;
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
			'logging'                 => self::LOGGING_ALL,
		);
	}

	/**
	 * Get all settings, merged with defaults.
	 *
	 * @return array
	 */
	public function get_all() {
		$raw = get_option( self::OPTION_NAME, false );

		// Filter callbacks call this repeatedly, so only re-sanitize if the stored value has changed.
		if ( null === $this->memo || $this->memo['raw'] !== $raw ) {
			$stored     = is_array( $raw ) ? $raw : array();
			$this->memo = array(
				'raw'      => $raw,
				'settings' => $this->sanitize( array_merge( $this->get_defaults(), $stored ) ),
			);
		}

		return $this->memo['settings'];
	}

	/**
	 * Whether the settings have ever been saved. Until they have, the settings screen should show the values currently
	 * in effect, rather than Action Scheduler's defaults.
	 *
	 * @return bool
	 */
	public function has_saved_settings() {
		return is_array( get_option( self::OPTION_NAME, false ) );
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
			// A plain list rather than get_logging_modes(), to avoid loading translations this early in the request.
			'logging'                 => isset( $input['logging'] ) && in_array( $input['logging'], array( self::LOGGING_ALL, self::LOGGING_NO_ROUTINE, self::LOGGING_CRITICAL_ONLY ), true )
				? $input['logging']
				: $defaults['logging'],
		);
	}

	/**
	 * Available logging modes (mode => label).
	 *
	 * @return array
	 */
	public function get_logging_modes() {
		return array(
			self::LOGGING_ALL           => __( 'Log everything (default)', 'action-scheduler' ),
			self::LOGGING_NO_ROUTINE    => __( 'Skip routine entries (created, started, complete)', 'action-scheduler' ),
			self::LOGGING_CRITICAL_ONLY => __( 'Disable all non-critical', 'action-scheduler' ),
		);
	}

	/**
	 * Whether the routine lifecycle entries (created, started, complete) are currently being logged.
	 *
	 * @return bool
	 */
	public function is_routine_logging_enabled() {
		return ! $this->get( 'enabled' ) || self::LOGGING_ALL === $this->get( 'logging' );
	}

	/**
	 * Detach the logger's callbacks, according to the logging mode.
	 *
	 * The logger has no filter controlling whether an entry is written, so this works by unhooking the callbacks it
	 * attaches in ActionScheduler_Logger::init(). Critical entries (failures, timeouts, unexpected shutdowns and
	 * problems fetching or rescheduling an action) are kept in every mode, so a failed action still records why it
	 * failed. Entries written by calling the logger directly (rather than via a hook) are also unaffected: within
	 * Action Scheduler these are rare, diagnostic messages, such as an action being found to be corrupt.
	 */
	public function remove_logger_callbacks() {
		$mode = $this->get( 'logging' );

		// Also reached after switch_to_blog() (via migration_batch_complete), so check the current site's settings.
		if ( ! $this->overrides_active() || self::LOGGING_ALL === $mode ) {
			return;
		}

		$logger = ActionScheduler::logger();

		$callbacks = array(
			'action_scheduler_stored_action' => 'log_stored_action',
			'action_scheduler_begin_execute' => 'log_started_action',
			'action_scheduler_after_execute' => 'log_completed_action',
		);

		if ( self::LOGGING_CRITICAL_ONLY === $mode ) {
			$callbacks += array(
				'action_scheduler_canceled_action'     => 'log_canceled_action',
				'action_scheduler_reset_action'        => 'log_reset_action',
				'action_scheduler_execution_ignored'   => 'log_ignored_action',
				'action_scheduler_bulk_cancel_actions' => 'bulk_log_cancel_actions',
			);
		}

		foreach ( $callbacks as $hook => $method ) {
			remove_action( $hook, array( $logger, $method ), 10 );
		}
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
	 * Retention periods are rounded up to whole days, so that adopting them as overrides never shortens retention (for
	 * example, a 6 hour period becomes 1 day rather than 0, which would mean deleting immediately).
	 *
	 * For the async runner, the filter's real input depends on the current state of the queue, so we pass true: the
	 * result says whether site code allows async requests at all.
	 *
	 * @return array
	 */
	public function get_baseline_values() {
		$this->remove_overrides();

		// Third-party callbacks run below, so make sure our overrides are restored even if one of them throws.
		try {
			// The filters below are documented where Action Scheduler itself applies them.
			// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingHookComment
			$values = array(
				'concurrent_batches'      => (int) ActionScheduler::runner()->get_allowed_concurrent_batches(),
				'batch_size'              => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ),
				'async_runner'            => (bool) apply_filters( 'action_scheduler_allow_async_request_runner', true ),
				'retention_period'        => self::retention_seconds_to_days( apply_filters( 'action_scheduler_retention_period', 31 * DAY_IN_SECONDS ), 31 ),
				'retention_period_failed' => self::retention_seconds_to_days( apply_filters( 'action_scheduler_retention_period_for_failed', 93 * DAY_IN_SECONDS ), 93 ),
			);
			// phpcs:enable WooCommerce.Commenting.CommentHooks.MissingHookComment
		} finally {
			if ( $this->get( 'enabled' ) ) {
				$this->add_overrides();
			}
		}

		return $values;
	}

	/**
	 * Convert a retention period returned by a filter into whole days, interpreting it the same way
	 * ActionScheduler_QueueCleaner::delete_old_actions() does: anything non-numeric (such as null, from a callback that
	 * forgot to return a value) means the default, and negative values mean zero. Partial days are rounded up, so that
	 * adopting the result as an override never shortens retention.
	 *
	 * @param mixed $seconds      Value returned by the filter.
	 * @param int   $default_days Days to use if the value is not numeric.
	 * @return int
	 */
	private static function retention_seconds_to_days( $seconds, $default_days ) {
		if ( ! is_numeric( $seconds ) ) {
			return $default_days;
		}

		return (int) ceil( max( 0, (int) $seconds ) / DAY_IN_SECONDS );
	}

	/**
	 * Whether overrides apply right now.
	 *
	 * The callbacks are attached once per request, according to the site that request started on. After
	 * switch_to_blog(), the current site may not have overrides enabled, in which case the callbacks must leave the
	 * value they receive alone.
	 *
	 * @return bool
	 */
	private function overrides_active() {
		return (bool) $this->get( 'enabled' );
	}

	/**
	 * Override for action_scheduler_queue_runner_concurrent_batches.
	 *
	 * @param mixed $value Value from earlier callbacks.
	 * @return mixed
	 */
	public function filter_concurrent_batches( $value = null ) {
		return $this->overrides_active() ? $this->get( 'concurrent_batches' ) : $value;
	}

	/**
	 * Override for action_scheduler_queue_runner_batch_size.
	 *
	 * @param mixed $value Value from earlier callbacks.
	 * @return mixed
	 */
	public function filter_batch_size( $value = null ) {
		return $this->overrides_active() ? $this->get( 'batch_size' ) : $value;
	}

	/**
	 * Override for action_scheduler_allow_async_request_runner.
	 *
	 * When disabled, async requests are never allowed. When enabled, we re-evaluate the same conditions the async
	 * runner itself uses, so that another callback which disabled the runner does not win over our setting.
	 *
	 * @param mixed $value Value from earlier callbacks.
	 * @return mixed
	 */
	public function filter_async_runner( $value = null ) {
		if ( ! $this->overrides_active() ) {
			return $value;
		}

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
	 * @param mixed $value Value from earlier callbacks.
	 * @return mixed
	 */
	public function filter_retention_period( $value = null ) {
		return $this->overrides_active() ? $this->get( 'retention_period' ) * DAY_IN_SECONDS : $value;
	}

	/**
	 * Override for action_scheduler_retention_period_for_failed.
	 *
	 * @param mixed $value Value from earlier callbacks.
	 * @return mixed
	 */
	public function filter_retention_period_failed( $value = null ) {
		return $this->overrides_active() ? $this->get( 'retention_period_failed' ) * DAY_IN_SECONDS : $value;
	}
}
