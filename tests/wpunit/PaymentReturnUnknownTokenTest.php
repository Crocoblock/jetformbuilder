<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Exceptions\Gateway_Exception;
use JFB_Modules\Gateways\Base_Scenario_Gateway;
use JFB_Modules\Gateways\Scenarios_Abstract\Scenario_Logic_Base;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * A payment return link whose token matches no stored payment
 * (stale, mistyped or removed) is ignored, like a link without a token
 * or with an unknown scenario. It must not end in an uncaught
 * Gateway_Exception on `parse_request`, which shows the visitor
 * WordPress's critical error page (HTTP 500).
 */
class PaymentReturnUnknownTokenTest extends \Codeception\TestCase\WPTestCase {

	public function testUnknownPaymentTokenIsIgnored(): void {
		$seen = array();

		// Pay_Now::query_scenario_row() throws this for a token with no payment row.
		$scenario = new class( $seen ) extends Scenario_Logic_Base {
			private $seen;
			public function __construct( &$seen ) { $this->seen = &$seen; }
			public static function scenario_id() { return 'unknown-token'; }
			public function after_actions() {}
			public function process_after() {}
			public function get_failed_statuses() { return array(); }
			protected function query_token() { return 'unknown-token'; }
			protected function query_scenario_row() { throw new Gateway_Exception( 'Empty row.' ); }
			public function init_request() { $this->seen[] = 'init_request'; }
			public function init_actions() { $this->seen[] = 'init_actions'; }
			public function on_catch() { $this->seen[] = 'on_catch'; }
		};

		$gateway = new class( $scenario ) extends Base_Scenario_Gateway {
			private $scenario;
			public function __construct( $scenario ) { $this->scenario = $scenario; }
			public function get_id() { return 'unknown-token'; }
			public function get_name() { return 'Unknown token'; }
			public function query_scenario() { return $this->scenario; }
			public function set_payment_token() { return $this; }
			public function set_form_gateways_meta() { return $this; }
			protected function retrieve_gateway_meta() { return array(); }
		};

		$gateway->try_run_on_catch();

		$this->assertSame( array(), $seen, 'Nothing is replayed for an unknown payment.' );
	}
}
