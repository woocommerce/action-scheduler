<?php

use Action_Scheduler\WP_CLI\Action\List_Command;

/**
 * @group wp-cli
 */
class ActionScheduler_WPCLI_List_Command_Test extends ActionScheduler_UnitTestCase {

	/**
	 * Load the command and WP-CLI dependencies used by the test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		$root = dirname( __DIR__, 3 );
		$cli  = $root . '/vendor/wp-cli/wp-cli/php';
		require_once $cli . '/class-wp-cli.php';
		require_once $cli . '/class-wp-cli-command.php';
		require_once $cli . '/utils.php';
		require_once $cli . '/WP_CLI/Formatter.php';
		require_once $root . '/classes/WP_CLI/Action/List_Command.php';
	}

	/**
	 * The boolean flags select opposite sets, while a claim ID selects a specific claim.
	 */
	public function test_claimed_filter() {
		$store     = new ActionScheduler_DBStore();
		$claimed   = as_schedule_single_action( time() - 10, 'claim_example' );
		$claim     = $store->stake_claim( 1, null, array( 'claim_example' ) );
		$unclaimed = as_schedule_single_action( time(), 'claim_example' );

		try {
			$this->assertSame( (string) $claimed, $this->list_ids( 'true' ) );
			$this->assertSame( (string) $unclaimed, $this->list_ids( 'FALSE' ) );
			$this->assertSame( (string) $claimed, $this->list_ids( (string) $claim->get_id() ) );
			$this->assertSame( '', $this->list_ids( (string) ( $claim->get_id() + 1 ) ) );
		} finally {
			$store->release_claim( $claim );
		}
	}

	/**
	 * Run the list command with a raw CLI option.
	 *
	 * @param string $claimed Option value.
	 * @return string
	 */
	private function list_ids( $claimed ) {
		$command = new class( $claimed ) extends List_Command {
			/**
			 * Supply arguments without starting a WP-CLI process.
			 *
			 * @param string $claimed Option value.
			 */
			public function __construct( $claimed ) {
				$this->assoc_args = array(
					'hook'    => 'claim_example',
					'format'  => 'ids',
					'claimed' => $claimed,
				);
			}
		};

		ob_start();
		try {
			$command->execute();
		} finally {
			$output = ob_get_clean();
		}

		return $output;
	}
}
