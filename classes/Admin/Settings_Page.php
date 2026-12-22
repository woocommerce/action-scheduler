<?php

namespace Action_Scheduler\Admin;

use ActionScheduler;
use ActionScheduler_DBLogger;
use ActionScheduler_DBStore;
use ActionScheduler_HybridStore;
use ActionScheduler_Store;
use WP_Error;

/**
 * Admin screen for the Settings class, plus an optional live visualization of the queue.
 *
 * @since 4.3.0
 *
 * @codeCoverageIgnore
 */
class Settings_Page {

	/**
	 * Menu slug of the settings page.
	 */
	const PAGE_SLUG = 'action-scheduler-settings';

	/**
	 * Settings API option group.
	 */
	const OPTION_GROUP = 'action_scheduler_settings_group';

	/**
	 * AJAX action used by the visualizer.
	 */
	const AJAX_ACTION = 'action_scheduler_visualizer_snapshot';

	/**
	 * Admin files a return URL may point to. The list table is rendered at tools.php (our own page) and, when embedded
	 * by another plugin such as WooCommerce, typically at admin.php.
	 */
	const RETURN_FILES = array( 'tools.php', 'admin.php' );

	/**
	 * Query args a return URL may carry: enough to identify the screen and restore the list table's view, but never
	 * the args that trigger row or bulk actions (row_action, row_id, nonce, _wpnonce, action, action2, ID).
	 */
	const RETURN_ARGS = array( 'page', 'tab', 'status', 's', 'paged', 'orderby', 'order' );

	/**
	 * Instance.
	 *
	 * @var null|self
	 */
	private static $instance = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Get instance.
	 *
	 * @return Settings_Page
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Setup hooks.
	 *
	 * @param Settings $settings Settings object.
	 */
	public function init( Settings $settings ) {
		$this->settings = $settings;

		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_head', array( $this, 'hide_menu_item' ) );
		add_filter( 'parent_file', array( $this, 'highlight_parent_menu' ) );
		add_filter( 'submenu_file', array( $this, 'highlight_parent_menu_item' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_snapshot' ) );
	}

	/**
	 * URL of the settings page.
	 *
	 * @param string $return_url Optional URL of the screen the user is coming from, used for the "back" link. It is
	 *                           validated (and rebuilt) when the settings page is rendered, see get_return_url().
	 * @return string
	 */
	public static function get_url( $return_url = '' ) {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( '' !== $return_url ) {
			$args['return'] = rawurlencode( $return_url );
		}

		// Although the page is registered under Tools, it is linked via admin.php. WordPress highlights any top-level
		// menu matching the requested file, so linking via tools.php would always highlight Tools, even when the user
		// arrived from (and will return to) a screen elsewhere, such as WooCommerce > Status.
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * URL of the default screen to return to: Tools > Scheduled Actions.
	 *
	 * @return string
	 */
	public static function get_default_return_url() {
		return add_query_arg( 'page', 'action-scheduler', admin_url( 'tools.php' ) );
	}

	/**
	 * URL of the current admin screen, suitable for passing to get_url(). Intended for use while rendering the list
	 * table, wherever it is embedded.
	 *
	 * @return string
	 */
	public static function get_current_screen_url() {
		global $pagenow;

		$file = is_string( $pagenow ) ? $pagenow : '';
		$url  = self::build_return_url( $file, wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized within build_return_url().

		return null === $url ? '' : $url;
	}

	/**
	 * Build a return URL from scratch.
	 *
	 * Rather than trusting a supplied URL, only the admin file and an allowlisted set of query args are taken from
	 * it. Each is sanitized, and the URL is rebuilt against admin_url(). Consequently the result can only ever point
	 * at tools.php or admin.php on this site, and can never carry the args used to trigger list table actions.
	 *
	 * @param string $file  Admin file name, e.g. tools.php.
	 * @param mixed  $query Query args (unslashed).
	 * @return string|null The URL, or null if the input does not describe an acceptable screen.
	 */
	private static function build_return_url( $file, $query ) {
		if ( ! in_array( $file, self::RETURN_FILES, true ) || ! is_array( $query ) ) {
			return null;
		}

		$args = array();
		foreach ( self::RETURN_ARGS as $key ) {
			if ( ! isset( $query[ $key ] ) || ! is_scalar( $query[ $key ] ) ) {
				continue;
			}

			$value = (string) $query[ $key ];

			switch ( $key ) {
				case 'paged':
					$value = absint( $value ) > 1 ? (string) absint( $value ) : '';
					break;
				case 's':
					$value = sanitize_text_field( $value );
					break;
				default:
					$value = sanitize_key( $value );
					break;
			}

			if ( '' !== $value ) {
				$args[ $key ] = rawurlencode( $value );
			}
		}

		// Every screen that renders the list table is a plugin page, so a page arg is required. Returning to the
		// settings page itself would make no sense.
		if ( empty( $args['page'] ) || self::PAGE_SLUG === $args['page'] ) {
			return null;
		}

		return add_query_arg( $args, admin_url( $file ) );
	}

	/**
	 * The validated URL of the screen to return to, taken from the `return` query arg, falling back to Tools >
	 * Scheduled Actions.
	 *
	 * The arg survives saving the settings, because options.php redirects back to the form's referer (which includes
	 * the query string).
	 *
	 * @return string
	 */
	private function get_return_url() {
		$raw = isset( $_GET['return'] ) && is_string( $_GET['return'] ) ? wp_unslash( $_GET['return'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rebuilt and sanitized below.
		$url = null;

		if ( '' !== $raw ) {
			$parts = wp_parse_url( $raw );
			$path  = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '';
			$query = array();

			if ( is_array( $parts ) && isset( $parts['query'] ) ) {
				wp_parse_str( $parts['query'], $query );
			}

			// Only the file name and allowlisted args are used: scheme, host and the rest of the path are discarded.
			$url = self::build_return_url( wp_basename( $path ), $query );
		}

		return null === $url ? self::get_default_return_url() : $url;
	}

	/**
	 * The plugin page slug of the screen we will return to.
	 *
	 * @return string
	 */
	private function get_return_page() {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $this->get_return_url(), PHP_URL_QUERY ), $query );

		return isset( $query['page'] ) && is_string( $query['page'] ) ? $query['page'] : 'action-scheduler';
	}

	/**
	 * Whether the current request is for the settings page.
	 *
	 * @return bool
	 */
	private function is_settings_page() {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return self::PAGE_SLUG === $page;
	}

	/**
	 * Find the top-level menu containing a given submenu page.
	 *
	 * @param string $page Submenu page slug.
	 * @return string|null Parent menu slug, or null if not found.
	 */
	private function find_parent_menu( $page ) {
		global $submenu;

		foreach ( (array) $submenu as $parent => $items ) {
			foreach ( (array) $items as $item ) {
				if ( isset( $item[2] ) && $page === $item[2] ) {
					return $parent;
				}
			}
		}

		return null;
	}

	/**
	 * Register the (hidden) settings page under Tools.
	 */
	public function register_page() {
		add_submenu_page(
			'tools.php',
			__( 'Scheduled Action Settings', 'action-scheduler' ),
			__( 'Scheduled Action Settings', 'action-scheduler' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Remove the page from the Tools submenu. This has to happen after access checks (which depend on the submenu
	 * entry existing), but before the menu is rendered.
	 */
	public function hide_menu_item() {
		remove_submenu_page( 'tools.php', self::PAGE_SLUG );
	}

	/**
	 * While viewing the settings page, highlight the top-level menu of the screen we will return to (Tools, or e.g.
	 * WooCommerce when entered from WooCommerce > Status > Scheduled Actions).
	 *
	 * @param string $parent_file Current parent file.
	 * @return string
	 */
	public function highlight_parent_menu( $parent_file ) {
		if ( ! $this->is_settings_page() ) {
			return $parent_file;
		}

		$parent = $this->find_parent_menu( $this->get_return_page() );
		return null === $parent ? $parent_file : $parent;
	}

	/**
	 * While viewing the settings page, highlight the submenu item of the screen we will return to.
	 *
	 * @param string|null $submenu_file Current submenu file.
	 * @return string|null
	 */
	public function highlight_parent_menu_item( $submenu_file ) {
		if ( ! $this->is_settings_page() ) {
			return $submenu_file;
		}

		$page = $this->get_return_page();
		return null === $this->find_parent_menu( $page ) ? 'action-scheduler' : $page;
	}

	/**
	 * Register the option with the Settings API, so that options.php will save it.
	 */
	public function register_setting() {
		register_setting(
			self::OPTION_GROUP,
			Settings::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->settings->get_all();
		$baseline = $this->settings->get_baseline_values();
		$name     = Settings::OPTION_NAME;

		// Until the settings are first saved, start from the values currently in effect (which may already have been
		// changed by site code), so that enabling the overrides does not silently revert them to Action Scheduler's
		// defaults.
		if ( ! $this->settings->has_saved_settings() ) {
			$settings = array_merge( $settings, $baseline );
		}

		$this->print_styles();
		?>
		<div class="wrap as-settings">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Scheduled Action Settings', 'action-scheduler' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( $this->get_return_url() ); ?>">
				<?php esc_html_e( 'Back to Scheduled Actions', 'action-scheduler' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php settings_errors(); ?>

			<form method="post" action="options.php" id="as-settings-form">
				<?php settings_fields( self::OPTION_GROUP ); ?>

				<p class="as-settings-master">
					<label>
						<input type="checkbox" id="as-settings-enabled" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( $settings['enabled'] ); ?>>
						<strong><?php esc_html_e( 'Apply these overrides', 'action-scheduler' ); ?></strong>
					</label>
					<br>
					<span class="description">
						<?php
						printf(
							/* translators: %d: filter priority. */
							esc_html__( 'When enabled, each value below is enforced via its filter hook at priority %d. When disabled, Action Scheduler behaves as if this screen did not exist.', 'action-scheduler' ),
							(int) Settings::FILTER_PRIORITY
						);
						?>
					</span>
				</p>

				<div class="as-settings-fields">
					<?php
					$this->number_row(
						'concurrent_batches',
						__( 'Concurrent queue runners', 'action-scheduler' ),
						$settings,
						$baseline,
						1,
						50,
						'',
						'action_scheduler_queue_runner_concurrent_batches',
						__( 'Maximum number of batches (claims) that may be processed at the same time.', 'action-scheduler' )
					);
					$this->number_row(
						'batch_size',
						__( 'Batch size', 'action-scheduler' ),
						$settings,
						$baseline,
						1,
						1000,
						__( 'actions', 'action-scheduler' ),
						'action_scheduler_queue_runner_batch_size',
						__( 'Number of actions each queue runner claims at a time.', 'action-scheduler' )
					);
					?>
					<div class="as-setting">
						<div class="as-setting-label"><?php esc_html_e( 'Async request runner', 'action-scheduler' ); ?></div>
						<div class="as-setting-control">
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[async_runner]" value="1" <?php checked( $settings['async_runner'] ); ?>>
								<?php esc_html_e( 'Allow queue runners to be started via loopback (async) requests', 'action-scheduler' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'If disabled, queues are only processed via WP Cron (or WP CLI).', 'action-scheduler' ); ?>
								<code>action_scheduler_allow_async_request_runner</code>
								<br>
								<?php
								printf(
									/* translators: %s: value in effect if overrides are disabled. */
									esc_html__( 'Without overrides: %s', 'action-scheduler' ),
									'<strong>' . ( $baseline['async_runner'] ? esc_html__( 'allowed', 'action-scheduler' ) : esc_html__( 'blocked by site code', 'action-scheduler' ) ) . '</strong>'
								);
								?>
							</p>
						</div>
					</div>
					<?php
					$this->number_row(
						'retention_period',
						__( 'Retention period', 'action-scheduler' ),
						$settings,
						$baseline,
						0,
						3650,
						__( 'days', 'action-scheduler' ),
						'action_scheduler_retention_period',
						__( 'Completed and canceled actions older than this are deleted. 0 deletes them at the next cleanup.', 'action-scheduler' )
					);
					$this->number_row(
						'retention_period_failed',
						__( 'Retention period (failed actions)', 'action-scheduler' ),
						$settings,
						$baseline,
						0,
						3650,
						__( 'days', 'action-scheduler' ),
						'action_scheduler_retention_period_for_failed',
						__( 'Failed actions older than this are deleted. 0 deletes them at the next cleanup.', 'action-scheduler' )
					);
					?>
					<div class="as-setting">
						<div class="as-setting-label"><label for="as-setting-logging"><?php esc_html_e( 'Logging', 'action-scheduler' ); ?></label></div>
						<div class="as-setting-control">
							<select id="as-setting-logging" name="<?php echo esc_attr( $name ); ?>[logging]">
								<?php foreach ( $this->settings->get_logging_modes() as $mode => $mode_label ) : ?>
									<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $settings['logging'], $mode ); ?>><?php echo esc_html( $mode_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'Reduces log writes. Skipping routine entries keeps everything except created, started and complete. Disabling all non-critical entries also drops cancellations, resets and ignored actions. Failures, timeouts and other errors are always logged.', 'action-scheduler' ); ?>
							</p>
						</div>
					</div>
				</div>

				<?php submit_button(); ?>
			</form>

			<?php $this->render_visualizer(); ?>
		</div>
		<?php
		$this->print_script();
	}

	/**
	 * Render a numeric settings row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param array  $settings    Current settings.
	 * @param array  $baseline    Values in effect without our overrides.
	 * @param int    $min         Minimum value.
	 * @param int    $max         Maximum value.
	 * @param string $unit        Unit label.
	 * @param string $hook        Filter hook used to apply the value.
	 * @param string $description Field description.
	 */
	private function number_row( $key, $label, $settings, $baseline, $min, $max, $unit, $hook, $description ) {
		$id    = 'as-setting-' . $key;
		$value = (int) $settings[ $key ];

		// A value seeded from site code can fall outside this field's range, which would stop the form being saved.
		$clamped = max( $min, min( $max, $value ) );
		?>
		<div class="as-setting">
			<div class="as-setting-label"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></div>
			<div class="as-setting-control">
				<input type="number" class="small-text" id="<?php echo esc_attr( $id ); ?>"
					name="<?php echo esc_attr( Settings::OPTION_NAME . '[' . $key . ']' ); ?>"
					value="<?php echo esc_attr( $clamped ); ?>"
					min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" step="1">
				<?php echo esc_html( $unit ); ?>
				<p class="description">
					<?php echo esc_html( $description ); ?>
					<code><?php echo esc_html( $hook ); ?></code>
					<br>
					<?php
					printf(
						/* translators: %s: value in effect if overrides are disabled. */
						esc_html__( 'Without overrides: %s', 'action-scheduler' ),
						'<strong>' . esc_html( $baseline[ $key ] ) . '</strong>'
					);

					if ( $clamped !== $value ) {
						echo '<br>';
						printf(
							/* translators: 1: value currently set by site code, 2: nearest value this field allows. */
							esc_html__( 'The current value (%1$s) is outside the range this field allows, so %2$s is shown instead.', 'action-scheduler' ),
							'<strong>' . esc_html( $value ) . '</strong>',
							'<strong>' . esc_html( $clamped ) . '</strong>'
						);
					}
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the visualizer panel. It is inert until switched on by the user (state is remembered per browser).
	 */
	private function render_visualizer() {
		$supported = self::is_visualizer_supported();
		?>
		<div class="as-vis" id="as-vis" data-state="off">
			<div class="as-vis-head">
				<h2><?php esc_html_e( 'Live queue visualization', 'action-scheduler' ); ?></h2>
				<label class="as-vis-toggle">
					<input type="checkbox" id="as-vis-toggle" <?php disabled( ! $supported ); ?> aria-describedby="<?php echo $supported ? 'as-vis-note' : 'as-vis-unsupported'; ?>">
					<?php esc_html_e( 'Enable', 'action-scheduler' ); ?>
					<span class="screen-reader-text"><?php esc_html_e( 'live queue visualization', 'action-scheduler' ); ?></span>
				</label>
				<?php // Routine poll timings go here; only changes of state are announced, via the live region below. ?>
				<span class="as-vis-status" id="as-vis-status"></span>
				<span class="screen-reader-text" id="as-vis-announce" aria-live="polite"></span>
			</div>
			<?php if ( $supported ) : ?>
				<p class="description as-vis-off-note" id="as-vis-note">
					<?php esc_html_e( 'Off by default: when enabled, this panel queries the database every few seconds (never more often than every 2 seconds, and less often if responses are slow).', 'action-scheduler' ); ?>
				</p>
			<?php else : ?>
				<div class="description as-vis-off-note" id="as-vis-unsupported">
					<p>
						<?php
						printf(
							/* translators: 1: required data store class, 2: data store class currently in use. */
							esc_html__( 'The live visualization is only available when Action Scheduler stores actions in its own database tables (%1$s). This site is currently using %2$s.', 'action-scheduler' ),
							'<code>ActionScheduler_DBStore</code>',
							'<code>' . esc_html( get_class( ActionScheduler::store() ) ) . '</code>'
						);
						?>
					</p>
					<?php if ( ActionScheduler::store() instanceof ActionScheduler_HybridStore ) : ?>
						<p>
							<?php esc_html_e( 'This is normally temporary: the hybrid store is used while existing actions are migrated to the custom tables, which usually finishes fairly soon. Please check back later, when the migration has completed.', 'action-scheduler' ); ?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="as-vis-body" id="as-vis-body" hidden>
				<div class="as-vis-stats" id="as-vis-stats"></div>
				<div class="as-vis-flow">
					<section class="as-vis-pool as-vis-future">
						<h3><?php esc_html_e( 'Future', 'action-scheduler' ); ?> <span class="as-vis-count" data-k="future"></span></h3>
						<p class="as-vis-sub"><?php esc_html_e( 'Pending, not yet due', 'action-scheduler' ); ?></p>
						<ol class="as-vis-buckets" id="as-vis-buckets"></ol>
					</section>
					<div class="as-vis-arrow" aria-hidden="true">&rarr;</div>
					<section class="as-vis-pool as-vis-due">
						<h3><?php esc_html_e( 'Needs processing', 'action-scheduler' ); ?> <span class="as-vis-count" data-k="due"></span></h3>
						<p class="as-vis-sub"><?php esc_html_e( 'Due, waiting to be claimed', 'action-scheduler' ); ?></p>
						<div class="as-vis-dots" id="as-vis-due-dots"></div>
						<p class="as-vis-sub" id="as-vis-oldest"></p>
					</section>
					<div class="as-vis-arrow" aria-hidden="true">&rarr;</div>
					<section class="as-vis-runners">
						<h3><?php esc_html_e( 'Queue runners', 'action-scheduler' ); ?> <span class="as-vis-count" id="as-vis-runner-count"></span></h3>
						<p class="as-vis-sub"><?php esc_html_e( 'One lane per allowed concurrent batch; each active lane is a claim', 'action-scheduler' ); ?></p>
						<div id="as-vis-lanes"></div>
						<ul class="as-vis-legend">
							<li><i class="seg-complete"></i><?php esc_html_e( 'Complete', 'action-scheduler' ); ?></li>
							<li><i class="seg-failed"></i><?php esc_html_e( 'Failed', 'action-scheduler' ); ?></li>
							<li><i class="seg-canceled"></i><?php esc_html_e( 'Canceled', 'action-scheduler' ); ?></li>
							<li><i class="seg-running"></i><?php esc_html_e( 'Running', 'action-scheduler' ); ?></li>
							<li><i class="seg-pending"></i><?php esc_html_e( 'Claimed, waiting', 'action-scheduler' ); ?></li>
						</ul>
					</section>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Whether the visualizer can be used. Its queries read the custom tables directly, so it requires the DB store (or
	 * a subclass of it). The hybrid store, used during migration, is excluded because actions not yet migrated would
	 * not be counted.
	 *
	 * @return bool
	 */
	private static function is_visualizer_supported() {
		return ActionScheduler::store() instanceof ActionScheduler_DBStore;
	}

	/**
	 * AJAX: return a snapshot of the queue.
	 */
	public function ajax_snapshot() {
		check_ajax_referer( self::AJAX_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'action-scheduler' ) ), 403 );
		}

		if ( ! self::is_visualizer_supported() ) {
			wp_send_json_error(
				array(
					'message'  => __( 'The visualizer requires the custom tables data store.', 'action-scheduler' ),
					'terminal' => true,
				)
			);
		}

		$start    = microtime( true );
		$snapshot = $this->get_snapshot();

		if ( is_wp_error( $snapshot ) ) {
			wp_send_json_error( array( 'message' => $snapshot->get_error_message() ), 500 );
		}

		$snapshot['query_ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );
		wp_send_json_success( $snapshot );
	}

	/**
	 * Build a snapshot of the queue: the pools of unclaimed pending actions, and the state of each active claim.
	 *
	 * @return array|WP_Error The snapshot, or an error if any of the queries failed.
	 */
	private function get_snapshot() {
		global $wpdb;

		$now     = time();
		$fmt     = 'Y-m-d H:i:s';
		$now_sql = gmdate( $fmt, $now );

		// Unclaimed pending actions: due vs future, with the future split into buckets by how soon they are due.
		$buckets = array(
			'1m'  => MINUTE_IN_SECONDS,
			'10m' => 10 * MINUTE_IN_SECONDS,
			'1h'  => HOUR_IN_SECONDS,
			'1d'  => DAY_IN_SECONDS,
			'7d'  => WEEK_IN_SECONDS,
		);

		$select = array(
			'SUM( scheduled_date_gmt <= %s ) AS due',
			'MIN( CASE WHEN scheduled_date_gmt <= %s THEN scheduled_date_gmt END ) AS oldest_due',
			'SUM( scheduled_date_gmt > %s ) AS future',
		);
		$params = array( $now_sql, $now_sql, $now_sql );
		$lower  = $now_sql;
		foreach ( $buckets as $key => $seconds ) {
			$upper    = gmdate( $fmt, $now + $seconds );
			$select[] = "SUM( scheduled_date_gmt > %s AND scheduled_date_gmt <= %s ) AS b_{$key}";
			$params[] = $lower;
			$params[] = $upper;
			$lower    = $upper;
		}
		$select[] = 'SUM( scheduled_date_gmt > %s ) AS b_later';
		$params[] = $lower;
		$params[] = ActionScheduler_Store::STATUS_PENDING;

		$sql  = 'SELECT ' . implode( ', ', $select ) . " FROM {$wpdb->actionscheduler_actions} WHERE claim_id = 0 AND status = %s";
		$pool = $wpdb->get_row( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $pool ) || $wpdb->last_error ) {
			return $this->query_error();
		}

		$future_buckets = array();
		foreach ( array_merge( array_keys( $buckets ), array( 'later' ) ) as $key ) {
			$future_buckets[] = array(
				'key'   => $key,
				'count' => isset( $pool[ 'b_' . $key ] ) ? (int) $pool[ 'b_' . $key ] : 0,
			);
		}

		// Active claims: those still holding pending or in-progress actions.
		$claim_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT claim_id FROM {$wpdb->actionscheduler_actions} WHERE claim_id != 0 AND status IN ( %s, %s ) ORDER BY claim_id",
				ActionScheduler_Store::STATUS_PENDING,
				ActionScheduler_Store::STATUS_RUNNING
			)
		);
		if ( $wpdb->last_error ) {
			return $this->query_error();
		}
		$claim_ids = array_map( 'intval', $claim_ids );
		$claims    = array();

		if ( ! empty( $claim_ids ) ) {
			$id_list = implode( ',', $claim_ids ); // Integers only, safe to interpolate.

			foreach ( $claim_ids as $id ) {
				$claims[ $id ] = array(
					'id'      => $id,
					'age'     => null,
					'counts'  => array(
						'complete' => 0,
						'failed'   => 0,
						'running'  => 0,
						'pending'  => 0,
						'canceled' => 0,
					),
					'running' => array(),
					'context' => null,
				);
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			// Each query resets $wpdb->last_error, so it must be checked after every one of them.
			$created = $wpdb->get_results( "SELECT claim_id, date_created_gmt FROM {$wpdb->actionscheduler_claims} WHERE claim_id IN ( {$id_list} )", ARRAY_A );
			if ( $wpdb->last_error ) {
				return $this->query_error();
			}
			$counts = $wpdb->get_results( "SELECT claim_id, status, COUNT(*) AS n FROM {$wpdb->actionscheduler_actions} WHERE claim_id IN ( {$id_list} ) GROUP BY claim_id, status", ARRAY_A );
			if ( $wpdb->last_error ) {
				return $this->query_error();
			}
			$running = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT claim_id, action_id, hook FROM {$wpdb->actionscheduler_actions} WHERE claim_id IN ( {$id_list} ) AND status = %s",
					ActionScheduler_Store::STATUS_RUNNING
				),
				ARRAY_A
			);
			// phpcs:enable

			if ( $wpdb->last_error ) {
				return $this->query_error();
			}

			$status_map = array(
				ActionScheduler_Store::STATUS_COMPLETE => 'complete',
				ActionScheduler_Store::STATUS_FAILED   => 'failed',
				ActionScheduler_Store::STATUS_RUNNING  => 'running',
				ActionScheduler_Store::STATUS_PENDING  => 'pending',
				ActionScheduler_Store::STATUS_CANCELED => 'canceled',
			);

			foreach ( (array) $created as $row ) {
				$id = (int) $row['claim_id'];
				if ( isset( $claims[ $id ] ) ) {
					$ts                   = strtotime( $row['date_created_gmt'] . ' UTC' );
					$claims[ $id ]['age'] = false === $ts ? null : max( 0, $now - $ts );
				}
			}

			foreach ( (array) $counts as $row ) {
				$id = (int) $row['claim_id'];
				if ( isset( $claims[ $id ], $status_map[ $row['status'] ] ) ) {
					$claims[ $id ]['counts'][ $status_map[ $row['status'] ] ] = (int) $row['n'];
				}
			}

			foreach ( (array) $running as $row ) {
				$id = (int) $row['claim_id'];
				if ( isset( $claims[ $id ] ) ) {
					$claims[ $id ]['running'][] = array(
						'action_id' => (int) $row['action_id'],
						'hook'      => $row['hook'],
					);
				}
			}

			$contexts = $this->get_claim_contexts( $id_list );
			if ( is_wp_error( $contexts ) ) {
				return $contexts;
			}

			foreach ( $contexts as $id => $context ) {
				if ( isset( $claims[ $id ] ) ) {
					$claims[ $id ]['context'] = $context;
				}
			}

			// Claims were fetched oldest first (by ID), so lanes are reasonably stable between polls.
		}

		$oldest_due_age = null;
		if ( ! empty( $pool['oldest_due'] ) ) {
			$ts             = strtotime( $pool['oldest_due'] . ' UTC' );
			$oldest_due_age = false === $ts ? null : max( 0, $now - $ts );
		}

		$runner = ActionScheduler::runner();

		return array(
			'settings' => array(
				'overrides'          => (bool) $this->settings->get( 'enabled' ),
				'concurrent_batches' => (int) $runner->get_allowed_concurrent_batches(),
				'batch_size'         => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ), // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented where Action Scheduler applies it.
				'async_runner'       => $this->settings->get( 'enabled' ) ? (bool) $this->settings->get( 'async_runner' ) : null,
				'routine_logging'    => $this->settings->is_routine_logging_enabled(),
			),
			'pool'     => array(
				'due'            => isset( $pool['due'] ) ? (int) $pool['due'] : 0,
				'future'         => isset( $pool['future'] ) ? (int) $pool['future'] : 0,
				'oldest_due_age' => $oldest_due_age,
				'future_buckets' => $future_buckets,
			),
			'claims'   => array_values( $claims ),
		);
	}

	/**
	 * The "action started via %s" log message, as translated into the site locale.
	 *
	 * Switching locale reloads text domains and fires change_locale, which is too much work to repeat on every poll,
	 * so the result is cached for a day per locale.
	 *
	 * @return string
	 */
	private function get_site_locale_started_format() {
		$locale    = get_locale();
		$transient = 'as_vis_started_fmt_' . md5( $locale );
		$format    = get_transient( $transient );

		if ( ! is_string( $format ) ) {
			$format = '';
			if ( switch_to_locale( $locale ) ) {
				/* translators: %s: context */
				$format = __( 'action started via %s', 'action-scheduler' );
				restore_previous_locale();
			}
			set_transient( $transient, $format, DAY_IN_SECONDS );
		}

		return $format;
	}

	/**
	 * An error for a failed snapshot query. The database error itself is not exposed to the browser (wpdb already
	 * writes it to the PHP error log, unless errors have been suppressed).
	 *
	 * @return WP_Error
	 */
	private function query_error() {
		return new WP_Error( 'action_scheduler_visualizer_query', __( 'A database query failed while building the snapshot.', 'action-scheduler' ) );
	}

	/**
	 * Determine the context (WP Cron, WP CLI, Async Request, etc) in which each claim is being processed.
	 *
	 * This is taken from the most recent "action started via %s" log entry among the claim's actions that have
	 * already been started. Pending actions are ignored, because they may have been released by an earlier claim.
	 * Claims that have not yet started an action have no context.
	 *
	 * @param string $id_list Comma-separated list of claim IDs (integers only).
	 * @return array|WP_Error Claim ID => context string, or an error if the query failed.
	 */
	private function get_claim_contexts( $id_list ) {
		global $wpdb;

		if ( ! ( ActionScheduler::logger() instanceof ActionScheduler_DBLogger ) ) {
			return array();
		}

		// The message is translatable, so match the viewer's locale, the site locale (used by cron and CLI runners) and
		// English.
		$formats = array(
			/* translators: %s: context */
			__( 'action started via %s', 'action-scheduler' ),
			'action started via %s',
		);
		if ( get_user_locale() !== get_locale() ) {
			$formats[] = $this->get_site_locale_started_format();
		}
		$formats = array_unique( array_filter( $formats ) );

		$likes  = array();
		$params = array( ActionScheduler_Store::STATUS_PENDING );
		foreach ( $formats as $format ) {
			$likes[]  = 'l.message LIKE %s';
			$params[] = implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '%s', $format ) ) );
		}

		$sql = "SELECT a.claim_id, l.message
			FROM {$wpdb->actionscheduler_logs} l
			INNER JOIN {$wpdb->actionscheduler_actions} a ON a.action_id = l.action_id
			WHERE a.claim_id IN ( {$id_list} ) AND a.status != %s AND ( " . implode( ' OR ', $likes ) . ' )
			ORDER BY l.log_id DESC';

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->last_error ) {
			return $this->query_error();
		}

		$contexts = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row['claim_id'];
			if ( isset( $contexts[ $id ] ) ) {
				continue;
			}

			foreach ( $formats as $format ) {
				list( $prefix, $suffix ) = array_pad( explode( '%s', $format, 2 ), 2, '' );
				if (
					0 === strpos( $row['message'], $prefix )
					&& ( '' === $suffix || substr( $row['message'], -strlen( $suffix ) ) === $suffix )
				) {
					$contexts[ $id ] = substr( $row['message'], strlen( $prefix ), strlen( $row['message'] ) - strlen( $prefix ) - strlen( $suffix ) );
					break;
				}
			}
		}

		return $contexts;
	}

	/**
	 * Print page styles.
	 */
	private function print_styles() {
		$css = file_get_contents( ActionScheduler::plugin_path( 'assets/settings-visualizer.css' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false !== $css ) {
			echo '<style id="action-scheduler-settings-css">' . wp_strip_all_tags( $css ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Print page script.
	 *
	 * Printed inline rather than registered, as registering a script handle would create a new public contract.
	 */
	private function print_script() {
		$js = file_get_contents( ActionScheduler::plugin_path( 'assets/settings-visualizer.js' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $js ) {
			return;
		}

		$config = array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'action'     => self::AJAX_ACTION,
			'nonce'      => wp_create_nonce( self::AJAX_ACTION ),
			'minPoll'    => 2000,
			'stallAfter' => 20000,
			'i18n'       => array(
				/* translators: 1: poll interval in seconds, 2: response time in ms, 3: query time in ms. */
				'polling'    => __( 'Polling every %1$ss · last response %2$sms (query %3$sms)', 'action-scheduler' ),
				/* translators: 1: error message, 2: retry delay in seconds. */
				'error'      => __( 'Error: %1$s · retrying in %2$ss', 'action-scheduler' ),
				'paused'     => __( 'Paused while tab is hidden', 'action-scheduler' ),
				'stalled'    => __( 'Server not responding (try again later by refreshing this view and re-enabling)', 'action-scheduler' ),
				'idle'       => __( 'Idle slot', 'action-scheduler' ),
				'starting'   => __( 'Starting', 'action-scheduler' ),
				'noCtx'      => __( 'n/a', 'action-scheduler' ),
				'noCtxWhy'   => __( 'Context unknown: routine logging is disabled', 'action-scheduler' ),
				'overLimit'  => __( 'Over limit', 'action-scheduler' ),
				/* translators: %s: claim ID. */
				'claim'      => __( 'Claim #%s', 'action-scheduler' ),
				/* translators: %s: human readable duration. */
				'oldest'     => __( 'Oldest has been waiting %s', 'action-scheduler' ),
				'none'       => __( 'Nothing waiting', 'action-scheduler' ),
				/* translators: 1: active runner count, 2: allowed runner count. */
				'runners'    => __( '%1$s active / %2$s allowed', 'action-scheduler' ),
				'statAllow'  => __( 'Allowed runners', 'action-scheduler' ),
				'statAct'    => __( 'Active runners', 'action-scheduler' ),
				'statBatch'  => __( 'Batch size', 'action-scheduler' ),
				'statAsync'  => __( 'Async runner', 'action-scheduler' ),
				'statOver'   => __( 'Overrides', 'action-scheduler' ),
				'on'         => __( 'On', 'action-scheduler' ),
				'off'        => __( 'Off', 'action-scheduler' ),
				'default'    => __( 'Default', 'action-scheduler' ),
				'unexpected' => __( 'Unexpected response', 'action-scheduler' ),
				/* translators: %s: reason polling stopped. */
				'stopped'    => __( 'Stopped: %s (reload the page to try again)', 'action-scheduler' ),
				'buckets'    => array(
					'1m'    => __( '≤ 1 min', 'action-scheduler' ),
					'10m'   => __( '≤ 10 min', 'action-scheduler' ),
					'1h'    => __( '≤ 1 hour', 'action-scheduler' ),
					'1d'    => __( '≤ 1 day', 'action-scheduler' ),
					'7d'    => __( '≤ 7 days', 'action-scheduler' ),
					'later' => __( 'Later', 'action-scheduler' ),
				),
				'segments'   => array(
					'complete' => __( 'Complete', 'action-scheduler' ),
					'failed'   => __( 'Failed', 'action-scheduler' ),
					'canceled' => __( 'Canceled', 'action-scheduler' ),
					'running'  => __( 'Running', 'action-scheduler' ),
					'pending'  => __( 'Claimed, waiting', 'action-scheduler' ),
				),
			),
		);

		wp_print_inline_script_tag(
			'window.asSettingsVisualizer = ' . wp_json_encode( $config ) . ";\n" . $js,
			array( 'id' => 'action-scheduler-settings-js' )
		);
	}
}
