---
description: Reference guide for the action and filter hooks provided by the Action Scheduler job queue for WordPress.
---
<!-- Generated from the source code: do not edit. To change it, edit the docblocks and run `composer run docs:hooks`. -->
<!-- {% raw %} -->
# Hook Reference

Action Scheduler fires the following action and filter hooks, which can be used to observe or change its behavior.

This page is generated from the source code, and describes the current development version: check the version noted for each hook, where there is one, against the version you are using. Some hooks have not been documented yet. They are listed with the code that fires them, which shows the arguments they pass.

- [Scheduling actions](#scheduling-actions)
- [Initialization](#initialization)
- [Running the queue](#running-the-queue)
- [Timeouts and cleanup](#timeouts-and-cleanup)
- [Storage and logging](#storage-and-logging)
- [Admin screens](#admin-screens)
- [Migration](#migration)
- [Legacy post-based storage](#legacy-post-based-storage)

## Scheduling actions

### `action_scheduler_ensure_recurring_actions`

*Action*

```php
do_action( 'action_scheduler_ensure_recurring_actions' )
```

Fires to allow extensions to verify and ensure their recurring actions are scheduled.

This action is scheduled to trigger once every 24 hrs for the purpose of having 3rd party plugins verify that
any previously scheduled recurring actions are still scheduled. Because recurring actions could stop getting
rescheduled by default due to excessive failures, database issues, or other interruptions, extensions can use
this hook to check for the existence of their recurring actions and reschedule them if necessary.

Example usage:

```php
add_action( 'action_scheduler_ensure_recurring_actions', function() {
    // Check if the recurring action is scheduled, and reschedule if missing.
    if ( ! as_has_scheduled_action( 'my_recurring_action' ) ) {
        as_schedule_recurring_action( time(), HOUR_IN_SECONDS, 'my_recurring_action' );
    }
} );
```

History:

- 3.9.3: Introduced.

Source: [classes/ActionScheduler_RecurringActionScheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_RecurringActionScheduler.php)

### `action_scheduler_stored_action_class`

*Filter*

```php
apply_filters( 'action_scheduler_stored_action_class', $action_class, $status, $hook, $args, $schedule, $group )
```

*Not yet documented.*

Source: [classes/ActionScheduler_ActionFactory.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ActionFactory.php)

### `action_scheduler_stored_action_instance`

*Filter*

```php
apply_filters( 'action_scheduler_stored_action_instance', $action, $hook, $args, $schedule, $group, $priority )
```

Allow 3rd party code to change the instantiated action for a given hook, args, schedule and group.

Parameters:

- `$action` (`ActionScheduler_Action`) The instantiated action.
- `$hook` (`string`) The instantiated action's hook.
- `$args` (`array`) The instantiated action's args.
- `$schedule` (`ActionScheduler_Schedule`) The instantiated action's schedule.
- `$group` (`string`) The instantiated action's group.
- `$priority` (`int`) The action priority.

Source: [classes/ActionScheduler_ActionFactory.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ActionFactory.php)

### `pre_as_enqueue_async_action`

*Filter*

```php
apply_filters( 'pre_as_enqueue_async_action', null, $hook, $args, $group, $priority, $unique )
```

Provides an opportunity to short-circuit the default process for enqueuing async
actions.

Returning a value other than null from the filter will short-circuit the normal
process. The expectation in such a scenario is that callbacks will return an integer
representing the enqueued action ID (enqueued using some alternative process) or else
zero.

Parameters:

- `$pre_option` (`int|null`) The value to return instead of the option value.
- `$hook` (`string`) Action hook.
- `$args` (`array`) Action arguments.
- `$group` (`string`) Action group.
- `$priority` (`int`) Action priority.
- `$unique` (`bool`) Unique action.

Source: [functions.php](https://github.com/woocommerce/action-scheduler/blob/trunk/functions.php)

### `pre_as_schedule_cron_action`

*Filter*

```php
apply_filters( 'pre_as_schedule_cron_action', null, $timestamp, $schedule, $hook, $args, $group, $priority, $unique )
```

Provides an opportunity to short-circuit the default process for enqueuing cron
actions.

Returning a value other than null from the filter will short-circuit the normal
process. The expectation in such a scenario is that callbacks will return an integer
representing the scheduled action ID (scheduled using some alternative process) or else
zero.

Parameters:

- `$pre_option` (`int|null`) The value to return instead of the option value.
- `$timestamp` (`int`) The time from which to calculate when the first instance is due.
- `$schedule` (`string`) Cron-like schedule string.
- `$hook` (`string`) Action hook.
- `$args` (`array`) Action arguments.
- `$group` (`string`) Action group.
- `$priority` (`int`) Action priority.
- `$unique` (`bool`) Unique action.

Source: [functions.php](https://github.com/woocommerce/action-scheduler/blob/trunk/functions.php)

### `pre_as_schedule_recurring_action`

*Filter*

```php
apply_filters( 'pre_as_schedule_recurring_action', null, $timestamp, $interval_in_seconds, $hook, $args, $group, $priority, $unique )
```

Provides an opportunity to short-circuit the default process for enqueuing recurring
actions.

Returning a value other than null from the filter will short-circuit the normal
process. The expectation in such a scenario is that callbacks will return an integer
representing the scheduled action ID (scheduled using some alternative process) or else
zero.

Parameters:

- `$pre_option` (`int|null`) The value to return instead of the option value.
- `$timestamp` (`int`) When the action becomes due to run.
- `$interval_in_seconds` (`int`) How long to wait between runs.
- `$hook` (`string`) Action hook.
- `$args` (`array`) Action arguments.
- `$group` (`string`) Action group.
- `$priority` (`int`) Action priority.
- `$unique` (`bool`) Unique action.

Source: [functions.php](https://github.com/woocommerce/action-scheduler/blob/trunk/functions.php)

### `pre_as_schedule_single_action`

*Filter*

```php
apply_filters( 'pre_as_schedule_single_action', null, $timestamp, $hook, $args, $group, $priority, $unique )
```

Provides an opportunity to short-circuit the default process for enqueuing single
actions.

Returning a value other than null from the filter will short-circuit the normal
process. The expectation in such a scenario is that callbacks will return an integer
representing the scheduled action ID (scheduled using some alternative process) or else
zero.

Parameters:

- `$pre_option` (`int|null`) The value to return instead of the option value.
- `$timestamp` (`int`) When the action becomes due to run.
- `$hook` (`string`) Action hook.
- `$args` (`array`) Action arguments.
- `$group` (`string`) Action group.
- `$priorities` (`int`) Action priority.
- `$unique` (`bool`) Unique action.

Source: [functions.php](https://github.com/woocommerce/action-scheduler/blob/trunk/functions.php)

## Initialization

### `action_scheduler_init`

*Action*

```php
do_action( 'action_scheduler_init' )
```

Fires when Action Scheduler is ready: it is safe to use the procedural API after this point.

History:

- 3.5.5: Introduced.

Source: [classes/abstracts/ActionScheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler.php)

### `action_scheduler_load_deprecated_functions`

*Filter*

```php
apply_filters( 'action_scheduler_load_deprecated_functions', true )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler.php)

### `action_scheduler_pre_init`

*Action*

```php
do_action( 'action_scheduler_pre_init' )
```

Fires in the early stages of Action Scheduler init hook.

Source: [classes/abstracts/ActionScheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler.php)

### `action_scheduler_pre_theme_init`

*Action*

```php
do_action( 'action_scheduler_pre_theme_init' )
```

*Not yet documented.*

Source: [action-scheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/action-scheduler.php)

## Running the queue

### `action_scheduler/progress_tick`

*Action*

```php
do_action( 'action_scheduler/progress_tick', $this->total_ticks )
```

*Not yet documented.*

Source: [classes/WP_CLI/ProgressBar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/WP_CLI/ProgressBar.php)

### `action_scheduler_after_execute`

*Action*

```php
do_action( 'action_scheduler_after_execute', $action_id, $action, $context )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_after_process_queue`

*Action*

```php
do_action( 'action_scheduler_after_process_queue' )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php), [classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php)

### `action_scheduler_allow_async_request_runner`

*Filter*

```php
apply_filters( 'action_scheduler_allow_async_request_runner', $allow )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AsyncRequest_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AsyncRequest_QueueRunner.php), [classes/Admin/Settings.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings.php)

### `action_scheduler_async_request_sleep_seconds`

*Filter*

```php
apply_filters( 'action_scheduler_async_request_sleep_seconds', 5, $this )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AsyncRequest_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AsyncRequest_QueueRunner.php)

### `action_scheduler_before_execute`

*Action*

```php
do_action( 'action_scheduler_before_execute', $action_id, $context )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_before_process_queue`

*Action*

```php
do_action( 'action_scheduler_before_process_queue' )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php), [classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php)

### `action_scheduler_begin_execute`

*Action*

```php
do_action( 'action_scheduler_begin_execute', $action_id, $context )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_canceled_corrupted_action`

*Action*

```php
do_action( 'action_scheduler_canceled_corrupted_action', $action_id )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_execution_ignored`

*Action*

```php
do_action( 'action_scheduler_execution_ignored', $action_id, $context )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_failed_execution`

*Action*

```php
do_action( 'action_scheduler_failed_execution', $action_id, $e, $context )
```

Runs when action execution fails.

Parameters:

- `$action_id` (`int`) Action ID.
- `$e` (`Exception`) Exception instance.
- `$context` (`string`) Execution context.

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_failed_to_schedule_next_instance`

*Action*

```php
do_action( 'action_scheduler_failed_to_schedule_next_instance', $action_id, $e, $action )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_failed_validation`

*Action*

```php
do_action( 'action_scheduler_failed_validation', $action_id, $e, $context )
```

Runs when action validation fails.

Parameters:

- `$action_id` (`int`) Action ID.
- `$e` (`Exception`) Exception instance.
- `$context` (`string`) Execution context.

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_lock_class`

*Filter*

```php
apply_filters( 'action_scheduler_lock_class', 'ActionScheduler_OptionLock' )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Lock.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Lock.php)

### `action_scheduler_lock_duration`

*Filter*

```php
apply_filters( 'action_scheduler_lock_duration', self::$lock_duration, $lock_type )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Lock.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Lock.php)

### `action_scheduler_maximum_execution_time`

*Filter*

```php
apply_filters( 'action_scheduler_maximum_execution_time', $time_limit )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php), [deprecated/ActionScheduler_Abstract_QueueRunner_Deprecated.php](https://github.com/woocommerce/action-scheduler/blob/trunk/deprecated/ActionScheduler_Abstract_QueueRunner_Deprecated.php)

### `action_scheduler_maximum_execution_time_likely_to_be_exceeded`

*Filter*

```php
apply_filters( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', $likely_to_be_exceeded, $this, $processed_actions, $execution_time, $max_execution_time )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_memory_exceeded`

*Filter*

```php
apply_filters( 'action_scheduler_memory_exceeded', $memory_exceeded, $this )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_queue_runner_batch_size`

*Filter*

```php
apply_filters( 'action_scheduler_queue_runner_batch_size', 25 )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php), [classes/Admin/Settings.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings.php), [classes/Admin/Settings_Page.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings_Page.php)

### `action_scheduler_queue_runner_class`

*Filter*

```php
apply_filters( 'action_scheduler_queue_runner_class', 'ActionScheduler_QueueRunner' )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php)

### `action_scheduler_queue_runner_concurrent_batches`

*Filter*

```php
apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 1 )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_queue_runner_flush_cache`

*Filter*

```php
apply_filters( 'action_scheduler_queue_runner_flush_cache', false )
```

When an external object cache is in use, and when wp_cache_flush_runtime() is not available, then
normally the cache will not be flushed after processing a batch of actions (to avoid a performance
penalty for other processes).

This filter makes it possible to override this behavior and always flush the cache, even if an external
object cache is in use.

Parameters:

- `$flush_cache` (`bool`) If the cache should be flushed.

History:

- 1.0: Introduced.

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php)

### `action_scheduler_queue_runner_time_limit`

*Filter*

```php
apply_filters( 'action_scheduler_queue_runner_time_limit', $time_limit )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_recurring_action_failure_threshold`

*Filter*

```php
apply_filters( 'action_scheduler_recurring_action_failure_threshold', 5 )
```

Controls the failure threshold for recurring actions.

Before rescheduling a recurring action, we look at its status. If it failed, we then check if all of the most
recent actions (upto the threshold set by this filter) sharing the same hook have also failed: if they have,
that is considered consistent failure and a new instance of the action will not be scheduled.

Parameters:

- `$failure_threshold` (`int`) Number of actions of the same hook to examine for failure. Defaults to 5.

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_recurring_action_is_consistently_failing`

*Filter*

```php
apply_filters( 'action_scheduler_recurring_action_is_consistently_failing', $first_action_id_with_the_same_hook === $first_failing_action_id, $action )
```

If a recurring action is assessed as consistently failing, it will not be rescheduled. This hook provides a
way to observe and optionally override that assessment.

Parameters:

- `$is_consistently_failing` (`bool`) If the action is considered to be consistently failing.
- `$action` (`ActionScheduler_Action`) The action being assessed.

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_rescheduled_during_execution`

*Action*

```php
do_action( 'action_scheduler_rescheduled_during_execution', $action_id, $rescheduled_action_ids, $context )
```

Fires after an action has been executed, if it scheduled one or more new actions with the same
hook while it ran. It fires once per execution, whether or not the action then failed.

Parameters:

- `$action_id` (`int`) The ID of the action that was executed.
- `$rescheduled_action_ids` (`int[]`) The IDs of the newly scheduled actions, in the order they were scheduled.
- `$context` (`string`) Execution context.

History:

- 4.3.0: Introduced.

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

### `action_scheduler_run_queue`

*Action*

```php
do_action( 'action_scheduler_run_queue', 'Async Request' )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AsyncRequest_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AsyncRequest_QueueRunner.php)

### `action_scheduler_run_schedule`

*Filter*

```php
apply_filters( 'action_scheduler_run_schedule', self::WP_CRON_SCHEDULE )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueRunner.php)

### `action_scheduler_runner_item_processed`

*Action*

```php
do_action( 'action_scheduler_runner_item_processed', $this->total_processed_actions, $context )
```

Fires after each item processed by the WP-CLI queue runner or the migration runner. Does not fire for the
WP-Cron or async queue runners.

Action Scheduler uses this to periodically free memory during WP-CLI runs (see `--free-memory-on`).

Parameters:

- `$total_processed` (`int`) The number of items processed so far by the current runner, across all its batches. Migrations run outside WP-CLI use a new runner for each batch.
- `$context` (`string`) The source: the queue runner's context ('WP CLI' by default), or 'migration'.

History:

- 4.3.0: Introduced.

Source: [classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/WP_CLI/ActionScheduler_WPCLI_QueueRunner.php), [classes/migration/Runner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Runner.php)

### `action_scheduler_unexpected_shutdown`

*Action*

```php
do_action( 'action_scheduler_unexpected_shutdown', $this->action_id, $error )
```

*Not yet documented.*

Source: [classes/ActionScheduler_FatalErrorMonitor.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_FatalErrorMonitor.php)

### `action_scheduler_use_cpu_execution_time`

*Filter*

```php
apply_filters( 'action_scheduler_use_cpu_execution_time', defined( 'PANTHEON_ENVIRONMENT' ) )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_QueueRunner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php)

## Timeouts and cleanup

### `action_scheduler_cleanup_batch_size`

*Filter*

```php
apply_filters( 'action_scheduler_cleanup_batch_size', $this->batch_size )
```

Filter the batch size when cleaning the queue.

Parameters:

- `$batch_size` (`int`) The number of actions to clean in one batch.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_default_cleaner_statuses`

*Filter*

```php
apply_filters( 'action_scheduler_default_cleaner_statuses', $this->default_statuses_to_purge )
```

Filter the statuses when cleaning the queue.

Parameters:

- `$default_statuses_to_purge` (`string[]`) Action statuses to clean.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_enable_failed_action_cleanup`

*Filter*

```php
apply_filters( 'action_scheduler_enable_failed_action_cleanup', true )
```

Filter whether failed actions are purged. Return false to disable failed action cleanup.

Parameters:

- `$enabled` (`bool`) Whether failed actions should be purged. Default true.

History:

- 4.0.0: Introduced.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_failed_action`

*Action*

```php
do_action( 'action_scheduler_failed_action', $action_id, $timeout )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_failed_{$context}_action_deletion`

*Action*

```php
do_action( "action_scheduler_failed_{$context}_action_deletion", $action_id, $e, $lifespan, count( $actions_to_delete ) )
```

Notify 3rd party code of exceptions when deleting a completed action older than the retention period

This hook provides a way for 3rd party code to log or otherwise handle exceptions relating to their
actions.

Parameters:

- `$action_id` (`int`) The scheduled actions ID in the data store
- `$e` (`Exception`) The exception thrown when attempting to delete the action from the data store
- `$lifespan` (`int`) The retention period, in seconds, for old actions
- `$count_of_actions_to_delete` (`int`) The number of old actions being deleted in this batch

History:

- 2.0.0: Introduced.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_failure_period`

*Filter*

```php
apply_filters( 'action_scheduler_failure_period', $time_limit )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_reset_action`

*Action*

```php
do_action( 'action_scheduler_reset_action', $action_id )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

### `action_scheduler_retention_period`

*Filter*

```php
apply_filters( 'action_scheduler_retention_period', $this->month_in_seconds )
```

Filter the minimum scheduled date age for action deletion.

Parameters:

- `$retention_period` (`int`) Minimum scheduled age in seconds of the actions to be deleted.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php), [classes/Admin/Settings.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings.php)

### `action_scheduler_retention_period_for_failed`

*Filter*

```php
apply_filters( 'action_scheduler_retention_period_for_failed', 3 * $this->month_in_seconds )
```

Set the retention period in seconds for actions with a failed status. If the action_scheduler_default_cleaner_statuses filter includes
a failed status, this filter result will be ignored, and the retention period for failed actions will match that of other statuses.

Parameters:

- `$retention_period` (`int`) Retention period in seconds.

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php), [classes/Admin/Settings.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings.php)

### `action_scheduler_timeout_period`

*Filter*

```php
apply_filters( 'action_scheduler_timeout_period', $time_limit )
```

*Not yet documented.*

Source: [classes/ActionScheduler_QueueCleaner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_QueueCleaner.php)

## Storage and logging

### `action_scheduler/created_table`

*Action*

```php
do_action( 'action_scheduler/created_table', $updated_table, $table )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Abstract_Schema.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_Schema.php)

### `action_scheduler_allowed_nested_schedule_classes`

*Filter*

```php
apply_filters( 'action_scheduler_allowed_nested_schedule_classes', self::DEFAULT_NESTED_CLASSES )
```

Filters the list of classes that are permitted as nested properties of a schedule object.

The result of this filter is not memoized: this is deliberate, so that it can be changed
if the context (including the current blog, in a multisite network) alters during the
same request.

Parameters:

- `$default` (`string[]`) List of allowed nested class names.

History:

- 4.1.0: Introduced.

Source: [classes/ActionScheduler_ScheduleDeserializer.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ScheduleDeserializer.php)

### `action_scheduler_before_schema_update`

*Action*

```php
do_action( 'action_scheduler_before_schema_update', $table, $this->db_version )
```

Allow custom processing before updating a table schema.

Parameters:

- `$table` (`string`) Name of table being updated.
- `$db_version` (`string`) Existing version of the table being updated.

Source: [classes/abstracts/ActionScheduler_Abstract_Schema.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_Schema.php)

### `action_scheduler_bulk_cancel_actions`

*Action*

```php
do_action( 'action_scheduler_bulk_cancel_actions', $action_ids )
```

Fires after a batch of actions has been canceled.

Parameters:

- `$action_ids` (`int[]`) IDs of the actions that were canceled.

History:

- 3.0.0: Introduced.
- 4.3.0: Actions that could not be canceled are left out.

Source: [classes/abstracts/ActionScheduler_Store.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Store.php), [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php)

### `action_scheduler_canceled_action`

*Action*

```php
do_action( 'action_scheduler_canceled_action', $action_id )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php), [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_claim_actions_order_by`

*Filter*

```php
apply_filters( 'action_scheduler_claim_actions_order_by', 'ORDER BY priority ASC, attempts ASC, scheduled_date_gmt ASC, action_id ASC', $claim_id, $hooks )
```

Sets the order-by clause used in the action claim query.

Parameters:

- `$order_by_sql` (`string`)
- `$claim_id` (`string`) Claim Id.
- `$hooks` (`array`) Hooks to filter for.

History:

- 3.4.0: Introduced.
- 3.8.3: Made $claim_id and $hooks available.

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php)

### `action_scheduler_completed_action`

*Action*

```php
do_action( 'action_scheduler_completed_action', $action_id )
```

Fires after a scheduled action has been completed.

Parameters:

- `$action_id` (`int`) Action ID.

History:

- 3.4.2: Introduced.

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php), [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_db_supports_skip_locked`

*Filter*

```php
apply_filters( 'action_scheduler_db_supports_skip_locked', $is_supported )
```

Filter whether the database supports the SKIP LOCKED modifier for queries.

Parameters:

- `$is_supported` (`bool`) Whether SKIP LOCKED is supported.

History:

- 3.9.3: Introduced.

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php)

### `action_scheduler_deleted_action`

*Action*

```php
do_action( 'action_scheduler_deleted_action', $action_id )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php), [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_enforce_schedule_allowed_classes`

*Filter*

```php
apply_filters( 'action_scheduler_enforce_schedule_allowed_classes', true )
```

Filters whether Action Scheduler rejects schedule blobs referencing unexpected classes.

Return false to run in "shadow mode": unexpected classes are reported via the
`action_scheduler_unexpected_schedule_class` action but the blob is still deserialized
exactly as it was before this hardening. Useful to confirm the allow-list is complete for
your site before switching enforcement on.

Parameters:

- `$enforced` (`bool`) Whether to reject blobs with unexpected classes. Default true.

History:

- 4.1.0: Introduced.

Source: [classes/ActionScheduler_ScheduleDeserializer.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ScheduleDeserializer.php)

### `action_scheduler_extra_action_counts`

*Filter*

```php
apply_filters( 'action_scheduler_extra_action_counts', $extra_actions )
```

Allows 3rd party code to add extra action counts (used in filters in the list table).

Parameters:

- `$extra_actions` (`array`) Array with format action_count_identifier => action count.

History:

- 3.5.0: Introduced.

Source: [classes/abstracts/ActionScheduler_Store.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Store.php)

### `action_scheduler_failed_fetch_action`

*Action*

```php
do_action( 'action_scheduler_failed_fetch_action', $action_id, $exception )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php), [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_logger_class`

*Filter*

```php
apply_filters( 'action_scheduler_logger_class', 'ActionScheduler_wpCommentLogger' )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Logger.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Logger.php)

### `action_scheduler_schema_tables_exist`

*Filter*

```php
apply_filters( 'action_scheduler_schema_tables_exist', null, $table_names, $this )
```

Short-circuit the existence check for all tables in this schema.

This allows integrations with knowledge of their database routing to
check the tables together without issuing the built-in catalog queries.
Return null when the result is unknown so the default checks can run.

Parameters:

- `$tables_exist` (`bool|null`) Whether all tables exist, or null to use the default checks.
- `$table_names` (`string[]`) Full table names, including the current site's prefix.
- `$schema` (`ActionScheduler_Abstract_Schema`) Schema requesting the existence check.

History:

- 4.3.0: Introduced.

Source: [classes/abstracts/ActionScheduler_Abstract_Schema.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Abstract_Schema.php)

### `action_scheduler_store_class`

*Filter*

```php
apply_filters( 'action_scheduler_store_class', self::DEFAULT_CLASS )
```

*Not yet documented.*

Source: [classes/abstracts/ActionScheduler_Store.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/abstracts/ActionScheduler_Store.php)

### `action_scheduler_stored_action`

*Action*

```php
do_action( 'action_scheduler_stored_action', $action_id, $action )
```

Fires after an action has been saved to the data store.

Parameters:

- `$action_id` (`int`) The ID of the stored action.
- `$action` (`ActionScheduler_Action`) The stored action.

History:

- 1.0: Introduced.
- 4.3.0: Added the `$action` parameter.

Source: [classes/data-stores/ActionScheduler_DBStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_DBStore.php), [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_unexpected_schedule_class`

*Action*

```php
do_action( 'action_scheduler_unexpected_schedule_class', $offending_class, $this->outer_class, $this->potential_offenders, $rejected )
```

Fires when a stored schedule blob references a class Action Scheduler did not expect.

Parameters:

- `$offending_class` (`string`) The class that triggered the rejection.
- `$outer_class` (`string`) The outermost class in the blob.
- `$unexpected_classes` (`string[]`) Every class the blob names that is outside the safe set.
- `$rejected` (`bool`) Whether the blob was rejected (true) or allowed through in shadow mode (false). Always true for a structural rejection (top-level non-schedule or unwalkable graph), which shadow mode cannot relax.

History:

- 4.1.0: Introduced.

Source: [classes/ActionScheduler_ScheduleDeserializer.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ScheduleDeserializer.php)

## Admin screens

### `action_scheduler_admin_notice_html`

*Filter*

```php
apply_filters( 'action_scheduler_admin_notice_html', $action_message_html, $action, $notification )
```

*Not yet documented.*

Source: [classes/ActionScheduler_ListTable.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ListTable.php)

### `action_scheduler_admin_view_class`

*Filter*

```php
apply_filters( 'action_scheduler_admin_view_class', 'ActionScheduler_AdminView' )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_check_pastdue_actions`

*Filter*

```php
apply_filters( 'action_scheduler_check_pastdue_actions', current_user_can( 'manage_options' ) )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_enable_recreate_data_store`

*Filter*

```php
apply_filters( 'action_scheduler_enable_recreate_data_store', true )
```

Filter whether to check for missing custom tables, and attempt to recreate any that are missing, when displaying admin notices.

Parameters:

- `$enable_recreate` (`bool`) Whether to check for and recreate missing tables. Default true.

History:

- 3.1.3: Introduced.

Source: [classes/ActionScheduler_ListTable.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ListTable.php)

### `action_scheduler_enable_settings_screen`

*Filter*

```php
apply_filters( 'action_scheduler_enable_settings_screen', true )
```

Controls whether the settings screen (and the overrides saved through it) are available.

Plugins that bundle Action Scheduler and prefer to keep its configuration under their own control can return
false. The screen, its link and the visualizer are then removed, and any overrides an administrator saved
earlier stop being applied (they are kept, and apply again if the filter later allows it).

This is evaluated as Action Scheduler initializes, so callbacks must be added before then: for instance, from
a plugin's main file rather than from a theme or a later hook.

Parameters:

- `$enabled` (`bool`) Whether the settings feature is enabled. Default true.

History:

- 4.3.0: Introduced.

Source: [classes/Admin/Settings.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/Admin/Settings.php)

### `action_scheduler_list_table_column_args`

*Filter*

```php
apply_filters( 'action_scheduler_list_table_column_args', $row_html, $row )
```

Filters the HTML for the arguments column of the actions list table.

The filtered HTML is collapsed behind an expandable summary if the text it displays is longer than 500
characters.

Parameters:

- `$row_html` (`string`) The HTML listing the action's args, or an empty string if it has none.
- `$row` (`array`) The array representation of the current row of the table.

History:

- 2.0.0: Introduced.

Source: [classes/ActionScheduler_ListTable.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_ListTable.php)

### `action_scheduler_pastdue_actions_check`

*Filter*

```php
apply_filters( 'action_scheduler_pastdue_actions_check', $check, $num_pastdue_actions, $threshold_seconds, $threshold_min )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_pastdue_actions_check_interval`

*Filter*

```php
apply_filters( 'action_scheduler_pastdue_actions_check_interval', round( $threshold_seconds / 4 ), $threshold_seconds )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_pastdue_actions_check_pre`

*Filter*

```php
apply_filters( 'action_scheduler_pastdue_actions_check_pre', null )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_pastdue_actions_extra_notices`

*Action*

```php
do_action( 'action_scheduler_pastdue_actions_extra_notices', $query_args )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_pastdue_actions_min`

*Filter*

```php
apply_filters( 'action_scheduler_pastdue_actions_min', 1 )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

### `action_scheduler_pastdue_actions_seconds`

*Filter*

```php
apply_filters( 'action_scheduler_pastdue_actions_seconds', DAY_IN_SECONDS )
```

*Not yet documented.*

Source: [classes/ActionScheduler_AdminView.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_AdminView.php)

## Migration

### `action_scheduler/migrate_action_dry_run`

*Action*

```php
do_action( 'action_scheduler/migrate_action_dry_run', $source_action_id )
```

*Not yet documented.*

Source: [classes/migration/DryRun_ActionMigrator.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/DryRun_ActionMigrator.php)

### `action_scheduler/migrate_action_failed`

*Action*

```php
do_action( 'action_scheduler/migrate_action_failed', $source_action_id, $this->source, $this->destination )
```

*Not yet documented.*

Source: [classes/migration/ActionMigrator.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/ActionMigrator.php)

### `action_scheduler/migrate_action_incomplete`

*Action*

```php
do_action( 'action_scheduler/migrate_action_incomplete', $source_action_id, $destination_action_id, $this->source, $this->destination )
```

*Not yet documented.*

Source: [classes/migration/ActionMigrator.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/ActionMigrator.php)

### `action_scheduler/migrated_action`

*Action*

```php
do_action( 'action_scheduler/migrated_action', $source_action_id, $destination_action_id, $this->source, $this->destination )
```

*Not yet documented.*

Source: [classes/migration/ActionMigrator.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/ActionMigrator.php)

### `action_scheduler/migration_batch_complete`

*Action*

```php
do_action( 'action_scheduler/migration_batch_complete', $action_ids )
```

*Not yet documented.*

Source: [classes/migration/Runner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Runner.php)

### `action_scheduler/migration_batch_size`

*Filter*

```php
apply_filters( 'action_scheduler/migration_batch_size', 250 )
```

*Not yet documented.*

Source: [classes/migration/Scheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Scheduler.php)

### `action_scheduler/migration_batch_starting`

*Action*

```php
do_action( 'action_scheduler/migration_batch_starting', $action_ids )
```

*Not yet documented.*

Source: [classes/migration/Runner.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Runner.php)

### `action_scheduler/migration_complete`

*Action*

```php
do_action( 'action_scheduler/migration_complete' )
```

*Not yet documented.*

Source: [classes/migration/Scheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Scheduler.php)

### `action_scheduler/migration_config`

*Filter*

```php
apply_filters( 'action_scheduler/migration_config', $config )
```

*Not yet documented.*

Source: [classes/migration/Controller.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Controller.php)

### `action_scheduler/migration_interval`

*Filter*

```php
apply_filters( 'action_scheduler/migration_interval', 0 )
```

*Not yet documented.*

Source: [classes/migration/Scheduler.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Scheduler.php)

### `action_scheduler/no_action_to_migrate`

*Action*

```php
do_action( 'action_scheduler/no_action_to_migrate', $source_action_id, $this->source, $this->destination )
```

*Not yet documented.*

Source: [classes/migration/ActionMigrator.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/ActionMigrator.php)

### `action_scheduler_migrate_data_store`

*Filter*

```php
apply_filters( 'action_scheduler_migrate_data_store', false )
```

*Not yet documented.*

Source: [classes/migration/Controller.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/migration/Controller.php)

### `action_scheduler_migration_dependencies_met`

*Filter*

```php
apply_filters( 'action_scheduler_migration_dependencies_met', true )
```

*Not yet documented.*

Source: [classes/ActionScheduler_DataController.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/ActionScheduler_DataController.php)

## Legacy post-based storage

### `action_scheduler_maximum_args_length`

*Filter*

```php
apply_filters( 'action_scheduler_maximum_args_length', 191 )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore.php)

### `action_scheduler_post_status_args`

*Filter*

```php
apply_filters( 'action_scheduler_post_status_args', $args )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php)

### `action_scheduler_post_status_failed_labels`

*Filter*

```php
apply_filters( 'action_scheduler_post_status_failed_labels', $labels )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php)

### `action_scheduler_post_status_running_labels`

*Filter*

```php
apply_filters( 'action_scheduler_post_status_running_labels', $labels )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore_PostStatusRegistrar.php)

### `action_scheduler_post_type_args`

*Filter*

```php
apply_filters( 'action_scheduler_post_type_args', $args )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore_PostTypeRegistrar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore_PostTypeRegistrar.php)

### `action_scheduler_taxonomy_args`

*Filter*

```php
apply_filters( 'action_scheduler_taxonomy_args', $args )
```

*Not yet documented.*

Source: [classes/data-stores/ActionScheduler_wpPostStore_TaxonomyRegistrar.php](https://github.com/woocommerce/action-scheduler/blob/trunk/classes/data-stores/ActionScheduler_wpPostStore_TaxonomyRegistrar.php)

<!-- {% endraw %} -->
