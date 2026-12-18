<?php
// phpcs:disable PEAR.Files.IncludingFile.UseRequireOnce

$GLOBALS['wp_tests_options']['template']         = 'twentyseventeen';
$GLOBALS['wp_tests_options']['stylesheet']       = 'twentyseventeen';
$GLOBALS['wp_tests_options']['active_plugins'][] = basename( dirname( __DIR__ ) ) . '/action-scheduler.php';

// Check for select constants defined as environment variables.
foreach ( array( 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'WP_PLUGIN_DIR', 'WP_PLUGIN_URL', 'WPMU_PLUGIN_DIR' ) as $env_constant ) {
	if ( false !== getenv( $env_constant ) && ! defined( $env_constant ) ) {
		define( $env_constant, getenv( $env_constant ) );
	}
}

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', dirname( dirname( dirname( __FILE__ ) ) ) );
}

// PHPUnit polyfills as required by the core WP test framework.
require_once __DIR__ . '/../vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

// Tests using @runInSeparateProcess load this file again, in a child process. There, reuse the existing WordPress install
// and do not log PHP errors: they would go to stderr, where PHPUnit treats any output as a failure. Large amounts (such as
// deprecations from an older WordPress version under a newer PHP version) also cause a deadlock.
if ( getenv( 'ACTION_SCHEDULER_TESTS_CHILD_PROCESS' ) ) {
	putenv( 'WP_TESTS_SKIP_INSTALL=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	ini_set( 'log_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.log_errors_Disallowed
}

$wordpress_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : sys_get_temp_dir() . '/wordpress-tests-lib';
require_once $wordpress_tests_dir . '/includes/functions.php';

/**
 * Stops deprecations being reported when testing WordPress 7.0 under PHP 8.6.
 *
 * WordPress 7.0 calls spl_object_hash() (deprecated in PHP 8.6) each time a hook is added or removed, which floods the
 * output with notices. WordPress 7.1+ does not, so deprecations are still reported there. This can be removed once our
 * minimum supported WordPress version is 7.1 or later.
 */
function action_scheduler_tests_silence_core_deprecations() {
	if ( PHP_VERSION_ID >= 80600 && version_compare( $GLOBALS['wp_version'], '7.1', '<' ) ) {
		error_reporting( error_reporting() & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions
	}
}

// WordPress resets the error reporting level as it loads, so this has to wait for a hook that fires after that.
tests_add_filter( 'muplugins_loaded', 'action_scheduler_tests_silence_core_deprecations', 0 );

require $wordpress_tests_dir . '/includes/bootstrap.php';

require_once dirname( dirname( __FILE__ ) ) . '/action-scheduler.php';

if ( class_exists( 'PHPUnit\Framework\TestResult' ) ) { // PHPUnit 6.0 or newer.
	include_once 'ActionScheduler_UnitTestCase.php';
} else {
	include_once 'phpunit/deprecated/ActionScheduler_UnitTestCase.php';
}

include_once 'phpunit/helpers/ActionScheduler_Callbacks.php';
include_once 'phpunit/helpers/ActionScheduler_Test_Evil_Gadget.php';
include_once 'phpunit/helpers/ActionScheduler_Test_Custom_Schedule.php';
include_once 'phpunit/helpers/ActionScheduler_Test_Schedule_Helper.php';
include_once 'phpunit/helpers/ActionScheduler_Test_Custom_Schedule_With_Property.php';
include_once 'phpunit/ActionScheduler_Mocker.php';
include_once 'phpunit/ActionScheduler_Mock_Async_Request_QueueRunner.php';
include_once 'phpunit/jobstore/AbstractStoreTest.php';
