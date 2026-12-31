<?php


namespace JFB_Modules\Gateways\Paypal\Api_Actions;

use Jet_Form_Builder\Exceptions\Gateway_Exception;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Get_Order_Action extends Base_Action {

	const SLUG = 'GET_ORDER';

	/**
	 * It may follow a capture that has already run into its own timeout,
	 * while the payer is waiting for the page.
	 */
	const TIMEOUT = 15;

	protected $method = 'GET';
	protected $order_id;

	public function action_slug() {
		return self::SLUG;
	}

	public function action_endpoint() {
		return "v2/checkout/orders/{$this->order_id}";
	}

	public function action_headers() {
		return array(
			'Content-Type' => 'application/json',
		);
	}

	public function set_order_id( $order_id ) {
		$this->order_id = $order_id;

		return $this;
	}

	public function get_request_args(): array {
		return array_merge( parent::get_request_args(), array( 'timeout' => self::TIMEOUT ) );
	}

	/**
	 * @throws Gateway_Exception
	 */
	public function before_make_request() {
		if ( empty( $this->order_id ) ) {
			throw new Gateway_Exception( 'order_id is not set.' );
		}
	}
}
