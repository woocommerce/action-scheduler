<?php

/**
 * Class ActionScheduler_DBLogger
 *
 * Action logs data table data store.
 *
 * @since 3.0.0
 */
class ActionScheduler_DBLogger extends ActionScheduler_Logger {

	/**
	 * Maximum number of log rows deleted by a single query.
	 *
	 * Statements are kept small on purpose: an unbounded DELETE holds locks for
	 * longer and produces one large statement for database replicas to apply.
	 *
	 * @var int
	 */
	private const LOG_CLEANUP_BATCH_SIZE = 4000;

	/**
	 * Whether action logs are currently being cleaned up synchronously.
	 *
	 * When true, {@see self::clear_deleted_action_logs_single_batch()} does not
	 * schedule a follow-up batch: the caller is looping through the remaining
	 * batches itself.
	 *
	 * @var bool
	 */
	private $is_synchronous_log_cleanup = false;

	/**
	 * Add a record to an action log.
	 *
	 * @param int           $action_id Action ID.
	 * @param string        $message Message to be saved in the log entry.
	 * @param DateTime|null $date Timestamp of the log entry.
	 *
	 * @return int     The log entry ID.
	 */
	public function log( $action_id, $message, ?DateTime $date = null ) {
		if ( empty( $date ) ) {
			$date = as_get_datetime_object();
		} else {
			$date = clone $date;
		}

		$date_gmt = $date->format( 'Y-m-d H:i:s' );
		ActionScheduler_TimezoneHelper::set_local_timezone( $date );
		$date_local = $date->format( 'Y-m-d H:i:s' );

		/** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
		global $wpdb;
		$wpdb->insert(
			$wpdb->actionscheduler_logs,
			array(
				'action_id'      => $action_id,
				'message'        => $message,
				'log_date_gmt'   => $date_gmt,
				'log_date_local' => $date_local,
			),
			array( '%d', '%s', '%s', '%s' )
		);

		return $wpdb->insert_id;
	}

	/**
	 * Retrieve an action log entry.
	 *
	 * @param int $entry_id Log entry ID.
	 *
	 * @return ActionScheduler_LogEntry
	 */
	public function get_entry( $entry_id ) {
		/** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
		global $wpdb;
		$entry = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->actionscheduler_logs} WHERE log_id=%d", $entry_id ) );

		return $this->create_entry_from_db_record( $entry );
	}

	/**
	 * Create an action log entry from a database record.
	 *
	 * @param object $record Log entry database record object.
	 *
	 * @return ActionScheduler_LogEntry
	 */
	private function create_entry_from_db_record( $record ) {
		if ( empty( $record ) ) {
			return new ActionScheduler_NullLogEntry();
		}

		if ( is_null( $record->log_date_gmt ) ) {
			$date = as_get_datetime_object( ActionScheduler_StoreSchema::DEFAULT_DATE );
		} else {
			$date = as_get_datetime_object( $record->log_date_gmt );
		}

		return new ActionScheduler_LogEntry( $record->action_id, $record->message, $date );
	}

	/**
	 * Retrieve an action's log entries from the database.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return ActionScheduler_LogEntry[]
	 */
	public function get_logs( $action_id ) {
		/** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
		global $wpdb;

		$records = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->actionscheduler_logs} WHERE action_id=%d", $action_id ) );

		return array_map( array( $this, 'create_entry_from_db_record' ), $records );
	}

	/**
	 * Initialize the data store.
	 *
	 * @codeCoverageIgnore
	 */
	public function init() {
		$table_maker = new ActionScheduler_LoggerSchema();
		$table_maker->init();
		$table_maker->register_tables();

		parent::init();

		add_action( 'action_scheduler_deleted_action', array( $this, 'clear_deleted_action_logs' ), 10, 1 );
		add_action( 'action_scheduler_canceled_corrupted_action', array( $this, 'clear_deleted_action_logs' ), 10, 1 );
		add_action( 'action_scheduler_clear_deleted_action_logs_hook', array( $this, 'clear_deleted_action_logs_single_batch' ), 10, 4 );
	}

	/**
	 * Delete the action logs for an action.
	 *
	 * Logs are always deleted in batches, via
	 * {@see self::clear_deleted_action_logs_single_batch()}, so that every
	 * individual query stays small.
	 *
	 * In a web or background context a single batch is deleted and any remainder
	 * is handled by a follow-up action, to avoid long-running queries triggered
	 * by the action-deletion hook fired in user requests. In a WP-CLI context
	 * (typically `wp action-scheduler clean`), the remaining batches are
	 * processed synchronously instead, so that the logs are gone by the time the
	 * command returns and no cleanup actions are left in the queue. The
	 * synchronous loop relies on the default implementation of
	 * {@see self::clear_deleted_action_logs_single_batch()} returning the number
	 * of rows it deleted, so it is only used when that method has not been
	 * overridden: subclasses keep the previous single-batch behavior.
	 *
	 * @since 3.9.3 the logs will be deleted in batches of 100.
	 * @since 4.3.0 all batches are processed synchronously when running under WP-CLI.
	 * @param int $action_id Action ID.
	 */
	public function clear_deleted_action_logs( $action_id ) {
		$method = new ReflectionMethod( $this, 'clear_deleted_action_logs_single_batch' );

		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) || __CLASS__ !== $method->getDeclaringClass()->getName() ) {
			// Existing single-batch behavior: the synchronous loop below relies on the default
			// implementation returning the number of deleted rows, which existing overrides
			// are not required to do.
			$this->clear_deleted_action_logs_single_batch( $action_id, -1, 1, self::LOG_CLEANUP_BATCH_SIZE );
			return;
		}

		// Resolve the cutoff once, so that logs recorded during the cleanup are retained.
		$cutoff_log_id   = $this->get_log_cleanup_cutoff_log_id( $action_id );
		$batch           = 0;
		$was_synchronous = $this->is_synchronous_log_cleanup;

		$this->is_synchronous_log_cleanup = true;

		try {
			do {
				$deleted = (int) $this->clear_deleted_action_logs_single_batch( $action_id, $cutoff_log_id, ++$batch, self::LOG_CLEANUP_BATCH_SIZE );
			} while ( self::LOG_CLEANUP_BATCH_SIZE === $deleted );
		} finally {
			$this->is_synchronous_log_cleanup = $was_synchronous;
		}
	}

	/**
	 * Delete the action logs batch for an action.
	 *
	 * A follow-up batch is scheduled when the batch is filled, unless the
	 * cleanup is being processed synchronously, in which case the caller is
	 * responsible for looping through the remaining batches.
	 *
	 * @param int  $action_id      Action id.
	 * @param int  $cutoff_log_id  Cutoff log ID. Retain logs generated after the cleanup begins. A value of -1 indicates the start of the cleanup.
	 * @param int  $batch          The batch index is used solely for troubleshooting. Reviewing action arguments provides a clear understanding of progressive deletion.
	 * @param int  $batch_size     Batch size.
	 *
	 * @return int The number of deleted log rows. The default implementation returns the count relied on by the
	 *             synchronous WP-CLI cleanup loop; existing custom overrides are not required to return a value.
	 */
	public function clear_deleted_action_logs_single_batch( $action_id, $cutoff_log_id, $batch, $batch_size ) {
		global $wpdb;

		if ( -1 === $cutoff_log_id ) {
			$cutoff_log_id = $this->get_log_cleanup_cutoff_log_id( $action_id );
		}

		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->actionscheduler_logs} WHERE action_id = %d AND log_id < %d LIMIT %d", $action_id, $cutoff_log_id, $batch_size ) );

		if ( $deleted === $batch_size && ! $this->is_synchronous_log_cleanup ) {
			// Schedule immediately, as this action will not be selected during the current run and will have lower than normal priority.
			as_schedule_single_action( time(), 'action_scheduler_clear_deleted_action_logs_hook', array( $action_id, $cutoff_log_id, ++$batch, $batch_size ), '', false, 20 );
		}

		return $deleted;
	}

	/**
	 * Resolve the log ID cutoff for an action's log cleanup.
	 *
	 * Logs at or above the cutoff are retained, so that entries recorded after
	 * the cleanup began are not removed by it.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return int
	 */
	private function get_log_cleanup_cutoff_log_id( $action_id ) {
		global $wpdb;

		return 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(log_id) FROM {$wpdb->actionscheduler_logs} WHERE action_id = %d", $action_id ) );
	}

	/**
	 * Bulk add cancel action log entries.
	 *
	 * @param array $action_ids List of action ID.
	 */
	public function bulk_log_cancel_actions( $action_ids ) {
		if ( empty( $action_ids ) ) {
			return;
		}

		/** @var \wpdb $wpdb */ //phpcs:ignore Generic.Commenting.DocComment.MissingShort
		global $wpdb;
		$date     = as_get_datetime_object();
		$date_gmt = $date->format( 'Y-m-d H:i:s' );
		ActionScheduler_TimezoneHelper::set_local_timezone( $date );
		$date_local = $date->format( 'Y-m-d H:i:s' );
		$message    = __( 'action canceled', 'action-scheduler' );
		$format     = '(%d, ' . $wpdb->prepare( '%s, %s, %s', $message, $date_gmt, $date_local ) . ')';
		$sql_query  = "INSERT {$wpdb->actionscheduler_logs} (action_id, message, log_date_gmt, log_date_local) VALUES ";
		$value_rows = array();

		foreach ( $action_ids as $action_id ) {
			$value_rows[] = $wpdb->prepare( $format, $action_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$sql_query .= implode( ',', $value_rows );

		$wpdb->query( $sql_query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
