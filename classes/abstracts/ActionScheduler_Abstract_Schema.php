<?php


/**
 * Class ActionScheduler_Abstract_Schema
 *
 * @package Action_Scheduler
 *
 * @codeCoverageIgnore
 *
 * Utility class for creating/updating custom tables
 */
abstract class ActionScheduler_Abstract_Schema {

	/**
	 * The schemas bundled with Action Scheduler, whose tables are verified after an update.
	 *
	 * @var string[]
	 */
	private const VERIFIED_SCHEMA_CLASSES = array(
		'ActionScheduler_StoreSchema',
		'ActionScheduler_LoggerSchema',
	);

	/**
	 * Increment this value in derived class to trigger a schema update.
	 *
	 * @var int
	 */
	protected $schema_version = 1;

	/**
	 * Schema version stored in database.
	 *
	 * @var string
	 */
	protected $db_version;

	/**
	 * Names of tables that will be registered by this class.
	 *
	 * @var array
	 */
	protected $tables = array();

	/**
	 * Can optionally be used by concrete classes to carry out additional initialization work
	 * as needed.
	 */
	public function init() {}

	/**
	 * Register tables with WordPress, and create them if needed.
	 *
	 * @param bool $force_update Optional. Default false. Use true to always run the schema update.
	 *
	 * @return false|null False if verification of a forced update fails, null otherwise.
	 */
	public function register_tables( $force_update = false ) {
		global $wpdb;

		// make WP aware of our tables.
		foreach ( $this->tables as $table ) {
			$wpdb->tables[] = $table;
			$name           = $this->get_full_table_name( $table );
			$wpdb->$table   = $name;
		}

		// create the tables.
		if ( ( $this->schema_update_required() && $this->claim_schema_update() ) || $force_update ) {
			foreach ( $this->tables as $table ) {
				/**
				 * Allow custom processing before updating a table schema.
				 *
				 * @param string $table Name of table being updated.
				 * @param string $db_version Existing version of the table being updated.
				 */
				do_action( 'action_scheduler_before_schema_update', $table, $this->db_version );
				$this->update_table( $table );
			}

			/*
			 * An upgrade that failed (for instance, an ALTER TABLE that timed out) is left to be retried once the lock
			 * expires. Automatic installs are not verified, as nothing limits how often they would be retried.
			 * A forced repair can report an incomplete update even when the version option was missing.
			 * Schemas other than our own are not verified: lines such as constraints would always be reported as
			 * missing columns by dbDelta(), and the update would never be marked complete.
			 */
			$verify = ( $force_update || ! empty( $this->db_version ) ) && in_array( static::class, self::VERIFIED_SCHEMA_CLASSES, true );

			if ( $verify && ! $this->tables_match_definitions() ) {
				return $force_update ? false : null;
			}

			$this->mark_schema_update_complete();
		}

		return null;
	}

	/**
	 * Get table definition.
	 *
	 * @param string $table The name of the table.
	 *
	 * @return string The CREATE TABLE statement, suitable for passing to dbDelta
	 */
	abstract protected function get_table_definition( $table );

	/**
	 * Determine if the database schema is out of date
	 * by comparing the integer found in $this->schema_version
	 * with the option set in the WordPress options table
	 *
	 * @return bool
	 */
	private function schema_update_required() {
		$option_name      = 'schema-' . static::class;
		$this->db_version = get_option( $option_name, 0 );

		// Check for schema option stored by the Action Scheduler Custom Tables plugin in case site has migrated from that plugin with an older schema.
		if ( 0 === $this->db_version ) {

			$plugin_option_name = 'schema-';

			switch ( static::class ) {
				case 'ActionScheduler_StoreSchema':
					$plugin_option_name .= 'Action_Scheduler\Custom_Tables\DB_Store_Table_Maker';
					break;
				case 'ActionScheduler_LoggerSchema':
					$plugin_option_name .= 'Action_Scheduler\Custom_Tables\DB_Logger_Table_Maker';
					break;
			}

			$this->db_version = get_option( $plugin_option_name, 0 );

			delete_option( $plugin_option_name );
		}

		return version_compare( $this->db_version, $this->schema_version, '<' );
	}

	/**
	 * Claims the right to perform a pending schema update, so that concurrent requests do not each attempt it.
	 *
	 * Some updates rebuild a whole table, which can take a while on large sites. Requests that do not obtain the claim
	 * skip the update and continue using the existing tables. A new install is always performed, as the tables are
	 * needed before the request can continue.
	 *
	 * @return bool
	 */
	private function claim_schema_update() {
		if ( empty( $this->db_version ) ) {
			return true;
		}

		return (bool) ActionScheduler::lock()->set( 'schema_update_' . static::class );
	}

	/**
	 * Update the option in WordPress to indicate that
	 * our schema is now up to date
	 *
	 * @return void
	 */
	private function mark_schema_update_complete() {
		$option_name = 'schema-' . static::class;

		// work around race conditions and ensure that our option updates.
		$value_to_save = (string) $this->schema_version . '.0.' . time();

		update_option( $option_name, $value_to_save );
	}

	/**
	 * Update the schema for the given table
	 *
	 * @param string $table The name of the table to update.
	 *
	 * @return void
	 */
	private function update_table( $table ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$definition = $this->get_table_definition( $table );
		if ( $definition ) {
			$updated = dbDelta( $definition );
			foreach ( $updated as $updated_table => $update_description ) {
				if ( strpos( $update_description, 'Created table' ) === 0 ) {
					do_action( 'action_scheduler/created_table', $updated_table, $table ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				}
			}
		}
	}

	/**
	 * Confirms that each table, and each column in its definition, now exists.
	 *
	 * Indexes and column types are not checked, as site operators may tune those deliberately.
	 *
	 * @return bool
	 */
	private function tables_match_definitions(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( $this->tables as $table ) {
			$definition = $this->get_table_definition( $table );
			if ( ! $definition ) {
				continue;
			}

			// With $execute set to false, dbDelta() only reports the changes it would make.
			foreach ( dbDelta( $definition, false ) as $pending_change ) {
				if ( 0 === strpos( $pending_change, 'Created table' ) || 0 === strpos( $pending_change, 'Added column' ) ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( 'Action Scheduler: the schema update for %1$s did not complete (%2$s).', $table, $pending_change ) );
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Get full table name.
	 *
	 * @param string $table Table name.
	 *
	 * @return string The full name of the table, including the
	 *                table prefix for the current blog
	 */
	protected function get_full_table_name( $table ) {
		return $GLOBALS['wpdb']->prefix . $table;
	}

	/**
	 * Confirms that all of the tables registered by this schema class have been created.
	 *
	 * @return bool
	 */
	public function tables_exist() {
		global $wpdb;

		$table_names = array();
		foreach ( $this->tables as $table_name ) {
			$table_names[] = $wpdb->prefix . $table_name;
		}

		/**
		 * Short-circuit the existence check for all tables in this schema.
		 *
		 * This allows integrations with knowledge of their database routing to
		 * check the tables together without issuing the built-in catalog queries.
		 * Return null when the result is unknown so the default checks can run.
		 *
		 * @since 4.3.0
		 *
		 * @param bool|null                       $tables_exist Whether all tables exist, or null to use the default checks.
		 * @param string[]                        $table_names  Full table names, including the current site's prefix.
		 * @param ActionScheduler_Abstract_Schema $schema       Schema requesting the existence check.
		 */
		$tables_exist = apply_filters( 'action_scheduler_schema_tables_exist', null, $table_names, $this );

		if ( is_bool( $tables_exist ) ) {
			return $tables_exist;
		}

		$tables_exist = true;

		foreach ( $table_names as $table_name ) {
			$pattern        = str_replace( '_', '\\_', $table_name );
			$existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );

			if ( $existing_table !== $table_name ) {
				$tables_exist = false;
				break;
			}
		}

		return $tables_exist;
	}
}
