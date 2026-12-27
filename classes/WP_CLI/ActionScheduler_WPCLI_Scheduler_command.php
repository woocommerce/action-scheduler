<?php

/**
 * Commands for Action Scheduler.
 */
class ActionScheduler_WPCLI_Scheduler_command extends WP_CLI_Command {

	/**
	 * When polling, the longest gap (in seconds) between runs, so that routine queue maintenance (unclaiming timed-out
	 * actions, marking dead ones as failed) still happens while no due actions are seen, or while all batch slots are
	 * taken.
	 */
	private const POLL_MAINTENANCE_INTERVAL = 60;

	/**
	 * Force tables schema creation for Action Scheduler
	 *
	 * ## OPTIONS
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Keyed arguments.
	 *
	 * @subcommand fix-schema
	 */
	public function fix_schema( $args, $assoc_args ) {
		$schema_classes = array( ActionScheduler_LoggerSchema::class, ActionScheduler_StoreSchema::class );
		$failed         = false;

		foreach ( $schema_classes as $classname ) {
			if ( is_subclass_of( $classname, ActionScheduler_Abstract_Schema::class ) ) {
				$obj = new $classname();
				$obj->init();

				if ( false === $obj->register_tables( true ) ) {
					WP_CLI::warning(
						sprintf(
							/* translators: %s refers to the schema name. */
							__( 'Could not complete the schema update for %s.', 'action-scheduler' ),
							$classname
						)
					);
					$failed = true;
					continue;
				}

				WP_CLI::success(
					sprintf(
						/* translators: %s refers to the schema name*/
						__( 'Registered schema for %s', 'action-scheduler' ),
						$classname
					)
				);
			}
		}

		if ( $failed ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Run the Action Scheduler
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<size>]
	 * : The maximum number of actions to run. Defaults to 100.
	 *
	 * [--batches=<size>]
	 * : Limit execution to a number of batches. Defaults to 0, meaning batches will continue being executed until all actions are complete.
	 *
	 * [--cleanup-batch-size=<size>]
	 * : The maximum number of actions to clean up. Defaults to the value of --batch-size.
	 *
	 * [--hooks=<hooks>]
	 * : Only run actions with the specified hook. Omitting this option runs actions with any hook. Define multiple hooks as a comma separated string (without spaces), e.g. `--hooks=hook_one,hook_two,hook_three`
	 *
	 * [--group=<group>]
	 * : Only run actions from the specified group. Omitting this option runs actions from all groups.
	 *
	 * [--exclude-groups=<groups>]
	 * : Run actions from all groups except the specified group(s). Define multiple groups as a comma separated string (without spaces), e.g. '--group_a,group_b'. This option is ignored when `--group` is used.
	 *
	 * [--free-memory-on=<count>]
	 * : The number of actions to process between freeing memory. 0 disables freeing memory. Default 50.
	 *
	 * [--pause=<seconds>]
	 * : The number of seconds to pause when freeing memory. Default no pause.
	 *
	 * [--force]
	 * : Whether to force execution despite the maximum number of concurrent processes being exceeded.
	 *
	 * [--force-up-to=<limit>]
	 * : Force execution despite the maximum number of concurrent processes being exceeded, but only while fewer than this number of batches are in progress. It never lowers the normal limit set by the `action_scheduler_queue_runner_concurrent_batches` filter. Takes precedence over --force.
	 *
	 * [--poll-every-ms=<milliseconds>]
	 * : Keep running until stopped, checking for due actions at this interval and processing them in a fresh process each time. All other options are passed on to each run. Stopping the worker also stops any run in progress. Runs have no time limit, just like a standalone run: an action that never returns holds up the worker until that run is killed. On a busy queue, use --batches to cap how long a single run lasts.
	 *
	 * ## EXAMPLES
	 *
	 *     # Work through the emails group, checking for due actions every second.
	 *     $ wp action-scheduler run --poll-every-ms=1000 --group=emails --batches=10
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Keyed arguments.
	 * @throws \WP_CLI\ExitException When an error occurs.
	 *
	 * @subcommand run
	 */
	public function run( $args, $assoc_args ) {
		// Handle passed arguments.
		$batch          = absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'batch-size', 100 ) );
		$batches        = absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'batches', 0 ) );
		$clean          = absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'cleanup-batch-size', $batch ) );
		$hooks          = explode( ',', WP_CLI\Utils\get_flag_value( $assoc_args, 'hooks', '' ) );
		$hooks          = array_filter( array_map( 'trim', $hooks ) );
		$group          = \WP_CLI\Utils\get_flag_value( $assoc_args, 'group', '' );
		$exclude_groups = \WP_CLI\Utils\get_flag_value( $assoc_args, 'exclude-groups', '' );
		$free_on        = \WP_CLI\Utils\get_flag_value( $assoc_args, 'free-memory-on', 50 );
		$sleep          = \WP_CLI\Utils\get_flag_value( $assoc_args, 'pause', 0 );
		$force          = \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$force_up_to    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'force-up-to', null );

		if ( null !== $force_up_to ) {
			$force_up_to = filter_var( $force_up_to, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

			if ( false === $force_up_to ) {
				WP_CLI::error( __( 'The --force-up-to value must be a positive integer.', 'action-scheduler' ) );
			}
		}

		if ( isset( $assoc_args['poll-every-ms'] ) ) {
			$poll_every_ms = filter_var( $assoc_args['poll-every-ms'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

			if ( false === $poll_every_ms ) {
				WP_CLI::error( __( 'The --poll-every-ms value must be a positive integer.', 'action-scheduler' ) );
			}

			unset( $assoc_args['poll-every-ms'] );
			$this->poll( $poll_every_ms, $assoc_args, $hooks, $group, $force, $force_up_to );
			return;
		}

		ActionScheduler_DataController::set_free_ticks( $free_on );
		ActionScheduler_DataController::set_sleep_time( $sleep );

		$batches_completed = 0;
		$actions_completed = 0;
		$unlimited         = 0 === $batches;
		if ( is_callable( array( ActionScheduler::store(), 'set_claim_filter' ) ) ) {
			$exclude_groups = $this->parse_comma_separated_string( $exclude_groups );

			if ( ! empty( $exclude_groups ) ) {
				ActionScheduler::store()->set_claim_filter( 'exclude-groups', $exclude_groups );
			}
		}

		try {
			// Custom queue cleaner instance.
			$cleaner = new ActionScheduler_QueueCleaner( null, $clean );

			// Get the queue runner instance.
			$runner = new ActionScheduler_WPCLI_QueueRunner( null, null, $cleaner );

			// Determine how many tasks will be run in the first batch.
			$total = $runner->setup( $batch, $hooks, $group, $this->should_force_batch( $force, $force_up_to ) );

			// Run actions for as long as possible.
			while ( $total > 0 ) {
				$this->print_total_actions( $total );
				$actions_completed += $runner->run();
				$batches_completed++;

				// Maybe set up tasks for the next batch.
				$total = ( $unlimited || $batches_completed < $batches ) ? $runner->setup( $batch, $hooks, $group, $this->should_force_batch( $force, $force_up_to ) ) : 0;
			}
		} catch ( Exception $e ) {
			$this->print_error( $e );
		}

		$this->print_total_batches( $batches_completed );
		$this->print_success( $actions_completed );
	}

	/**
	 * Determines whether the next batch should run even if the maximum number of concurrent batches has been reached.
	 *
	 * @param bool     $force       Whether the --force flag was supplied.
	 * @param int|null $force_up_to The --force-up-to limit, if supplied.
	 *
	 * @return bool
	 */
	private function should_force_batch( bool $force, ?int $force_up_to ): bool {
		if ( null === $force_up_to ) {
			return $force;
		}

		return ActionScheduler::store()->get_claim_count() < $force_up_to;
	}

	/**
	 * Keeps the queue moving until the process is stopped.
	 *
	 * Each pass checks, from this process, whether matching actions are due and a batch may start. If so, the run
	 * command is launched in a fresh process with the same options, so that it claims and processes the actions exactly
	 * as a standalone run would. Fresh processes keep memory use and state from building up, and a fatal error in an
	 * action callback ends only that run. A run is also launched at least once every POLL_MAINTENANCE_INTERVAL seconds,
	 * because the run command is where timed-out claims are released and dead actions are marked as failed: without
	 * that, a claim left behind by a runner that died could block this loop indefinitely.
	 *
	 * Stopping (Ctrl+C, or SIGTERM sent to the process group by a process manager) also stops a run in progress, which
	 * is the same as stopping a standalone run: an interrupted action is marked as failed once it times out.
	 *
	 * @param int      $interval_ms Milliseconds to wait between checks.
	 * @param array    $assoc_args  Keyed arguments to pass on to each run, without --poll-every-ms.
	 * @param array    $hooks       Hooks to limit the check for due actions to.
	 * @param string   $group       Group to limit the check for due actions to.
	 * @param bool     $force       Whether the --force flag was supplied.
	 * @param int|null $force_up_to The --force-up-to limit, if supplied.
	 */
	private function poll( int $interval_ms, array $assoc_args, array $hooks, $group, bool $force, ?int $force_up_to ): void {
		$command     = 'action-scheduler run' . \WP_CLI\Utils\assoc_args_to_str( $assoc_args );
		$last_run_at = 0;

		WP_CLI::log(
			sprintf(
				/* translators: %d: polling interval in milliseconds */
				__( 'Checking for due actions every %d ms. Press Ctrl+C to stop.', 'action-scheduler' ),
				$interval_ms
			)
		);

		while ( true ) {
			$maintenance_due = time() - $last_run_at >= self::POLL_MAINTENANCE_INTERVAL;

			if ( $maintenance_due || ( $this->has_due_actions( $hooks, (string) $group ) && $this->can_start_batch( $force, $force_up_to ) ) ) {
				WP_CLI::runcommand(
					$command,
					array(
						'launch'     => true,
						'exit_error' => false,
					)
				);

				$last_run_at = time();
			}

			usleep( $interval_ms * 1000 );
		}
	}

	/**
	 * Determines whether any unclaimed actions matching the given hooks and group are due.
	 *
	 * Only a cheap check, made before launching a run: --exclude-groups is not applied, so actions in excluded groups
	 * can still cause a run to be launched, which then finds nothing to do.
	 *
	 * @param array  $hooks Hooks to match. Empty matches any hook.
	 * @param string $group Group to match. Empty matches any group.
	 *
	 * @return bool
	 */
	private function has_due_actions( array $hooks, string $group ): bool {
		$query = array(
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'date'     => as_get_datetime_object(),
			'claimed'  => false,
			'group'    => $group,
			'per_page' => 1,
			'orderby'  => 'none',
		);

		foreach ( empty( $hooks ) ? array( '' ) : $hooks as $hook ) {
			$query['hook'] = $hook;

			if ( ! empty( ActionScheduler::store()->query_actions( $query ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determines whether a run launched now would be able to start a batch, given the concurrency limit.
	 *
	 * @param bool     $force       Whether the --force flag was supplied.
	 * @param int|null $force_up_to The --force-up-to limit, if supplied.
	 *
	 * @return bool
	 */
	private function can_start_batch( bool $force, ?int $force_up_to ): bool {
		return $this->should_force_batch( $force, $force_up_to ) || ! ActionScheduler::runner()->has_maximum_concurrent_batches();
	}

	/**
	 * Converts a string of comma-separated values into an array of those same values.
	 *
	 * @param string $string The string of one or more comma separated values.
	 *
	 * @return array
	 */
	private function parse_comma_separated_string( $string ): array {
		// PHP 8.4+ deprecates omitting $escape.
		return array_filter( str_getcsv( $string, ',', '"', '\\' ) );
	}

	/**
	 * Print WP CLI message about how many actions are about to be processed.
	 *
	 * @param int $total Number of actions found.
	 */
	protected function print_total_actions( $total ) {
		WP_CLI::log(
			sprintf(
				/* translators: %d refers to how many scheduled tasks were found to run */
				_n( 'Found %d scheduled task', 'Found %d scheduled tasks', $total, 'action-scheduler' ),
				$total
			)
		);
	}

	/**
	 * Print WP CLI message about how many batches of actions were processed.
	 *
	 * @param int $batches_completed Number of completed batches.
	 */
	protected function print_total_batches( $batches_completed ) {
		WP_CLI::log(
			sprintf(
				/* translators: %d refers to the total number of batches executed */
				_n( '%d batch executed.', '%d batches executed.', $batches_completed, 'action-scheduler' ),
				$batches_completed
			)
		);
	}

	/**
	 * Convert an exception into a WP CLI error.
	 *
	 * @param Exception $e The error object.
	 *
	 * @throws \WP_CLI\ExitException Under some conditions WP CLI may throw an exception.
	 */
	protected function print_error( Exception $e ) {
		WP_CLI::error(
			sprintf(
				/* translators: %s refers to the exception error message */
				__( 'There was an error running the action scheduler: %s', 'action-scheduler' ),
				$e->getMessage()
			)
		);
	}

	/**
	 * Print a success message with the number of completed actions.
	 *
	 * @param int $actions_completed Number of completed actions.
	 */
	protected function print_success( $actions_completed ) {
		WP_CLI::success(
			sprintf(
				/* translators: %d refers to the total number of tasks completed */
				_n( '%d scheduled task completed.', '%d scheduled tasks completed.', $actions_completed, 'action-scheduler' ),
				$actions_completed
			)
		);
	}
}
