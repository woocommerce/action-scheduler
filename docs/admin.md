---
description: Learn how to administer background jobs with the Action Scheduler job queue for WordPress.
---
# Scheduled Actions Administration Screen

Action Scheduler has a built in administration screen for monitoring, debugging and manually triggering scheduled actions.

The administration interface is accessible through both:

1. **Tools > Scheduled Actions**
1. **WooCommerce > Status > Scheduled Actions**, when WooCommerce is installed.

Among other tasks, from the admin screen you can:

* Run a pending action.
* View the scheduled actions with a specific status, like all actions which have failed or are in-progress [(screenshot)](https://cldup.com/NNTwE88Xl8.png).
* View the log entries for a specific action to find out why it failed.
* Sort scheduled actions by hook name, scheduled date, group, claim ID or status.
* Search for actions by hook, args, action ID or claim ID.

Long arguments (more than 500 characters, as displayed) are collapsed by default, so that they do not stretch the table. To expand them, select the summary shown in their place in the **Arguments** column, which states their length.

Still have questions? Check out the [FAQ](/faq).

![](https://cldup.com/5BA2BNB1sw.png)

## Settings and Live Queue Visualization

_The settings screen is expected to be available as of Action Scheduler 4.3.0._

Several of Action Scheduler's settings have long been adjustable through [filters](/perf), which means writing code. The settings screen lets administrators change the most common ones from the dashboard instead, and see what the queue is doing while they do so. To open it, click the gear icon beside the **Scheduled Actions** heading. Only users with the `manage_options` capability can see the icon or open the screen.

![Scheduled action settings, with the live queue visualization below](https://github.com/user-attachments/assets/f273567e-2a6b-4e41-9429-d60611521062)

The screen covers:

* **Concurrent batches** and **batch size**: how many queue runners may run at once, and how many actions each one claims.
* **Async request runner**: whether loopback requests may start the queue. When this is off, the queue runs only from WP Cron or WP CLI.
* **Retention periods**: how many days completed and canceled actions, and separately failed actions, are kept before cleanup deletes them.
* **Logging**: log everything, skip the routine entries (created, started and complete), or log critical entries only. Failures, timeouts and other errors are always logged.

Nothing changes until **Apply these overrides** is ticked and the settings are saved. Until then, each field shows the value currently in effect on the site, including any changes made through filters. Once enabled, the overrides are applied through the usual filters at priority `999`, so they generally take precedence over other callbacks. Code that must have the final say can use a later priority.

Below the settings, an optional **Live queue visualization** shows pending actions that are not yet due, actions waiting to be claimed, and what each queue runner is working on. It is off by default. While it is switched on, it queries the database every few seconds, but never more often than every 2 seconds. It requires Action Scheduler's custom database tables, so it is unavailable on sites that are still using, or migrating from, the older post-based storage.

### Disabling the settings screen

Plugins that bundle Action Scheduler and prefer to keep its configuration under their own control can turn the feature off:

```php
add_filter( 'action_scheduler_enable_settings_screen', '__return_false' );
```

This removes the screen, its link and the visualization. It also stops any overrides an administrator saved earlier from being applied. They are kept, and apply again if the filter later allows it. The filter is evaluated as Action Scheduler initializes, so add it early, for example from your plugin's main file rather than from a theme.
