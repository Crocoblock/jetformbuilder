<?php


namespace JFB_Modules\Gateways\Paypal\Scenarios_Logic;

use JFB_Modules\Form_Record\Action_Types\Save_Record;
use JFB_Modules\Form_Record\Models\Record_Action_Result_Model;
use Jet_Form_Builder\Actions\Events\Gateway_Success\Gateway_Success_Event;
use Jet_Form_Builder\Db_Queries\Exceptions\Sql_Exception;
use Jet_Form_Builder\Db_Queries\Execution_Builder;
use Jet_Form_Builder\Exceptions\Action_Exception;
use Jet_Form_Builder\Exceptions\Gateway_Exception;
use Jet_Form_Builder\Exceptions\Query_Builder_Exception;
use Jet_Form_Builder\Exceptions\Repository_Exception;
use Jet_Form_Builder\Form_Messages\Manager;
use JFB_Modules\Gateways\Base_Gateway;
use JFB_Modules\Gateways\Db_Models\Payer_Model;
use JFB_Modules\Gateways\Db_Models\Payer_Shipping_Model;
use JFB_Modules\Gateways\Db_Models\Payment_Model;
use JFB_Modules\Gateways\Db_Models\Payment_To_Payer_Shipping_Model;
use JFB_Modules\Gateways\Db_Models\Payment_To_Record;
use JFB_Modules\Gateways\Paypal;
use JFB_Modules\Gateways\Paypal\Api_Actions;
use JFB_Modules\Gateways\Paypal\Exceptions\Return_Handled_Exception;
use JFB_Modules\Gateways\Paypal\Scenarios_Connectors;
use JFB_Modules\Gateways\Query_Views\Payment_With_Record_View;
use JFB_Modules\Gateways\Scenarios_Abstract\Scenario_Logic_Base;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Pay_Now extends Scenario_Logic_Base implements With_Resource_It {

	use Scenarios_Connectors\Pay_Now;

	/**
	 * Statuses of a payment that may still be captured. Any other status is
	 * final for the return link. VOIDED is open: the payer may cancel, go back
	 * to PayPal and approve the same order.
	 */
	const OPEN_STATUSES = array(
		'',
		'CREATED',
		'SAVED',
		'APPROVED',
		'PAYER_ACTION_REQUIRED',
		'VOIDED',
	);

	/**
	 * HTTP codes of a clear refusal. Other errors (401, 409, 429, 5xx, no
	 * answer) do not tell whether the payment was captured.
	 */
	const REFUSAL_CODES = array( 400, 403, 404, 422 );

	/**
	 * Issues of a capture that are not a refusal: the money is already taken,
	 * or it is being taken at this moment.
	 */
	const NOT_REFUSED_ISSUES = array(
		'ORDER_ALREADY_CAPTURED',
		'ORDER_COMPLETION_IN_PROGRESS',
		'PREVIOUS_REQUEST_IN_PROGRESS',
	);

	protected function query_token() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
	}

	public function get_failed_statuses() {
		return array( 'VOIDED', 'AMOUNT_MISMATCH' );
	}

	/**
	 * @return void
	 * @throws Gateway_Exception
	 * @throws Repository_Exception
	 */
	public function after_actions() {
		$this->set_gateway_data();

		/**
		 * Create payment by /v2/checkout/orders
		 */
		$payment = $this->create_resource();

		/**
		 * By default save payment id & form data to inserted post meta
		 */
		$this->add_context(
			array(
				'payment_id' => $this->save_resource( $payment ),
			)
		);

		/**
		 * Redirect to Paypal checkout for approve payment
		 */
		$this->add_redirect( $payment['links'] ?? array() );

		add_action(
			'jet-form-builder/form-handler/after-send',
			array( $this, 'attach_record_id' )
		);
	}

	/**
	 * @throws Repository_Exception|Gateway_Exception
	 */
	public function create_resource() {
		$units = array(
			array(
				'currency_code' => jet_fb_gateway_current()->current_gateway( 'currency' ),
				'value'         => jet_fb_gateway_current()->get_price_var(),
			),
		);

		$action = ( new Api_Actions\Pay_Now_Action() )
			->set_bearer_auth( jet_fb_gateway_current()->get_current_token() )
			->set_app_context(
				array(
					'return_url' => $this->get_referrer_url( Base_Gateway::SUCCESS_TYPE ),
					'cancel_url' => $this->get_referrer_url( Base_Gateway::FAILED_TYPE ),
				)
			)
			->set_units( $units );

		do_action( 'jet-form-builder/gateways/before-create', $action );

		$payment = $action->send_request();

		if ( empty( $payment['id'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Gateway_Exception( esc_html( $payment['message'] ), $payment );
		}

		do_action( 'jet-form-builder/gateways/after-create', $action, $payment );

		return $payment;
	}

	/**
	 * @throws Sql_Exception
	 * @throws Repository_Exception
	 */
	public function attach_record_id() {
		$record_id  = jet_fb_action_handler()->get_context( Save_Record::ID, 'id' );
		$payment_id = $this->get_context( 'payment_id' );

		if ( ! $record_id || ! $payment_id ) {
			return;
		}

		( new Payment_To_Record() )->insert(
			array(
				'record_id'  => $record_id,
				'payment_id' => $payment_id,
			)
		);
	}

	/**
	 * @param $payment
	 *
	 * @return array|int
	 * @throws Gateway_Exception
	 */
	public function save_resource( $payment ) {
		try {
			return ( new Payment_Model() )->insert(
				array(
					'transaction_id'         => $payment['id'],
					'initial_transaction_id' => $payment['id'],
					'form_id'                => jet_fb_handler()->form_id,
					'user_id'                => get_current_user_id(),
					'gateway_id'             => jet_fb_gateway_current()->get_id(),
					'scenario'               => self::scenario_id(),
					'amount_value'           => $this->retrieve_amount( $payment, 'value' ),
					'amount_code'            => $this->retrieve_amount( $payment, 'currency_code' ),
					'type'                   => Paypal\Controller::PAYMENT_TYPE_INITIAL,
					'status'                 => $payment['status'],
				)
			);

		} catch ( Sql_Exception $exception ) {
			throw new Gateway_Exception( esc_html( $exception->getMessage() ) );
		}
	}

	private function retrieve_amount( $payment, $key ) {
		$unit = $payment['purchase_units'][0] ?? array();

		return $unit['amount'][ $key ] ?? '';
	}

	/**
	 * Runs after saving the script token,
	 * when receiving form metadata.
	 *
	 * Stores the result in `queried_row`
	 *
	 * @return mixed
	 * @throws Gateway_Exception
	 */
	public function query_scenario_row() {
		global $wpdb;

		$token = (string) $this->get_queried_token();

		try {
			$row = Payment_With_Record_View::findOne(
				array(
					'transaction_id' => $token,
					'gateway_id'     => Paypal\Controller::ID,
					'scenario'       => self::scenario_id(),
				)
			)->query()->query_one();

		} catch ( Query_Builder_Exception $exception ) {
			if ( $wpdb->last_error ) {
				// The payment may exist. Its form is not known, so there is no page to return to.
				wp_die( esc_html( $this->get_unconfirmed_message() ), '', array( 'response' => 503 ) );
			}

			throw new Gateway_Exception( esc_html( $exception->getMessage() ) );
		}

		// The database ignores the letter case and trailing spaces.
		if ( $token !== $row['transaction_id'] ) {
			throw new Gateway_Exception( 'There is no payment with this token.' );
		}

		return $row;
	}

	private function get_unconfirmed_message(): string {
		return __( 'Your payment has not been confirmed yet. Please do not pay again and contact the site administrator.', 'jet-form-builder' );
	}

	/**
	 * The return link can be opened any number of times (history, a shared
	 * link, a double request). A payment with a final status is not sent to
	 * PayPal again: only the message of the stored result is shown.
	 */
	public function on_catch() {
		try {
			$this->assert_open_status( $this->get_scenario_row( 'status' ) );

			parent::on_catch();
		} catch ( Return_Handled_Exception $exception ) {
			jet_fb_gateway_current()->send_response(
				array(
					'status' => $exception->getMessage(),
				)
			);
		}
	}

	/**
	 * @throws Gateway_Exception|Return_Handled_Exception
	 */
	public function process_after() {
		$verify_amount = jet_fb_gateway_current()->is_price_field_protection_enabled();

		list( $payment, $code ) = $this->capture_payment();

		if ( $this->is_declined( $payment ) ) {
			$this->on_error( $payment );
		}

		if ( $this->is_captured( $payment, $verify_amount ) ) {
			$this->process_captured_payment( $payment, $verify_amount );

			return;
		}

		if ( $this->is_refused( $payment, $code ) ) {
			$this->on_error( $payment );
		}

		// Already captured, or no clear answer: only the order itself tells whether it is paid.
		$order = $this->get_order();

		if ( $this->is_declined( $order ) ) {
			$this->on_error( $order );
		}

		if ( ! $this->is_captured( $order, $verify_amount ) || ! $this->has_received_money( $order ) ) {
			$this->assert_not_finished();
			$this->on_unconfirmed();
		}

		// PayPal completes an order once: if this visit has done it, no other one could finish the payment before.
		if ( ! $this->is_captured( $payment, false ) ) {
			$this->restore_finished_payment( $order, $verify_amount );
		}

		$this->process_captured_payment( $order, $verify_amount );
	}

	/**
	 * @return array Decoded answer of PayPal (empty if there is none) and its HTTP code.
	 */
	private function capture_payment(): array {
		$payment = array();
		$code    = 0;

		// A stored access token can be revoked before it expires: such a capture was not processed, repeat it once.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$action = new Api_Actions\Capture_Payment_Action();

			$payment = $this->request_order( $action );
			$code    = (int) $action->get_response_code();

			if ( 401 !== $code ) {
				break;
			}

			jet_fb_gateway_current()->forget_current_token();
		}

		return array( $payment, $code );
	}

	private function get_order(): array {
		return $this->request_order( new Api_Actions\Get_Order_Action() );
	}

	/**
	 * @param Api_Actions\Capture_Payment_Action|Api_Actions\Get_Order_Action $action
	 *
	 * @return array Empty if there is no readable answer.
	 */
	private function request_order( Api_Actions\Base_Action $action ): array {
		try {
			$response = $action
				->set_order_id( $this->get_scenario_row( 'transaction_id' ) )
				->set_bearer_auth( jet_fb_gateway_current()->get_current_token() )
				->send_request();
		} catch ( Gateway_Exception $exception ) {
			return array();
		}

		return is_array( $response ) ? $response : array();
	}

	private function is_captured( array $payment, bool $verify_amount ): bool {
		if ( isset( $payment['message'] ) || 'COMPLETED' !== ( $payment['status'] ?? '' ) ) {
			return false;
		}

		if ( ! $verify_amount ) {
			return true;
		}

		try {
			$this->get_captured_amount( $payment );
		} catch ( Gateway_Exception $exception ) {
			return false;
		}

		return true;
	}

	/**
	 * A completed order can hold a pending, declined or refunded capture.
	 * Only for an order that has been read: the answer to a capture may
	 * consist of the order status alone, and a pending capture there completes
	 * the payment, because the plugin gets no notice when the money arrives.
	 */
	private function has_received_money( array $order ): bool {
		return 'COMPLETED' === $this->get_capture_status( $order );
	}

	private function is_declined( array $payment ): bool {
		return in_array( $this->get_capture_status( $payment ), array( 'DECLINED', 'FAILED' ), true );
	}

	private function get_capture_status( array $payment ): string {
		$status = $payment['purchase_units'][0]['payments']['captures'][0]['status'] ?? '';

		return is_string( $status ) ? $status : '';
	}

	private function is_refused( array $payment, int $code ): bool {
		if ( ! isset( $payment['message'] ) || ! in_array( $code, self::REFUSAL_CODES, true ) ) {
			return false;
		}

		$details = is_array( $payment['details'] ?? null ) ? $payment['details'] : array();

		return ! array_intersect( self::NOT_REFUSED_ISSUES, array_column( $details, 'issue' ) );
	}

	/**
	 * @param mixed $status
	 *
	 * @throws Return_Handled_Exception
	 */
	private function assert_open_status( $status ) {
		if ( in_array( (string) $status, self::OPEN_STATUSES, true ) ) {
			return;
		}

		$this->show_stored_result();
	}

	/**
	 * Another visit may have finished the payment while this one was waiting
	 * for PayPal. Nothing is changed after it, so the payment is not locked.
	 *
	 * @throws Return_Handled_Exception
	 */
	private function assert_not_finished() {
		$row = $this->query_stored_status();

		if ( ! $row ) {
			return;
		}

		$this->scenario_row( array( 'status' => $row['status'] ) );
		$this->assert_open_status( $row['status'] );
	}

	/**
	 * @param bool $lock Lock the payment until the end of the transaction.
	 *
	 * @return array|null Null if the payment cannot be read.
	 */
	private function query_stored_status( bool $lock = false ) {
		global $wpdb;

		$table  = Payment_Model::table();
		$suffix = $lock ? ' FOR UPDATE' : '';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT `status` FROM `{$table}` WHERE `id` = %d{$suffix}",
				$this->get_scenario_row( 'id' )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @throws Return_Handled_Exception
	 */
	private function show_stored_result() {
		$status = (string) $this->get_scenario_row( 'status' );

		if ( 'COMPLETED' === $status || 'failed' === $this->get_status_type( $status ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Return_Handled_Exception( $this->get_result_message( $status ) );
		}

		// A status stored by the site itself: it is not known whether it means a paid order.
		throw new Return_Handled_Exception(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			Manager::dynamic_error(
				__( 'This payment is already being processed. If you have any questions, please contact the site administrator.', 'jet-form-builder' )
			)
		);
	}

	/**
	 * Starts a transaction and locks the payment, so of several visits at the
	 * same moment only one changes its status and runs the form actions.
	 *
	 * @return string Status stored at this moment.
	 * @throws Return_Handled_Exception Another visit has already finished the payment, or it cannot be locked.
	 */
	private function lock_open_payment(): string {
		// Only false is an error: a successful query of this kind returns 0.
		if ( false === Execution_Builder::instance()->transaction_start() ) {
			$this->on_unconfirmed();
		}

		$row = $this->query_stored_status( true );

		if ( ! $row ) {
			// Not locked: nothing may be changed, another visit could be saving its result.
			Execution_Builder::instance()->transaction_rollback();
			$this->on_unconfirmed();
		}

		$status   = (string) $row['status'];
		$previous = $this->get_scenario_row( 'status' );

		try {
			$this->scenario_row( array( 'status' => $status ) );
			$this->assert_open_status( $status );
		} catch ( Return_Handled_Exception $exception ) {
			Execution_Builder::instance()->transaction_rollback();

			throw $exception;
		}

		$this->scenario_row( array( 'status' => $previous ) );

		return $status;
	}

	/**
	 * In earlier versions of the plugin a repeated visit could replace the
	 * status of a completed payment with VOIDED or remove it. The form actions
	 * of such a payment have been run, so only the status is restored.
	 *
	 * @param array $order
	 * @param bool  $verify_amount
	 *
	 * @throws Return_Handled_Exception
	 */
	private function restore_finished_payment( array $order, bool $verify_amount ) {
		if (
			! in_array( (string) $this->get_scenario_row( 'status' ), array( '', 'VOIDED' ), true ) ||
			! $this->was_completed()
		) {
			return;
		}

		$status = $order['status'];

		if ( $verify_amount ) {
			try {
				$this->assert_captured_amount( $order );
			} catch ( Gateway_Exception $exception ) {
				$status = 'AMOUNT_MISMATCH';
			}
		}

		$this->lock_open_payment();
		$this->store_status( $status );
		$this->show_stored_result();
	}

	/**
	 * A payer is linked in the same transaction that completes the payment, and
	 * it can be empty. Earlier versions also linked one after a 401 answer,
	 * without the actions for a successful payment. These cases look the same,
	 * and the actions are not repeated if it is not clear whether they were run.
	 *
	 * @return bool
	 * @throws Return_Handled_Exception It cannot be read, so the actions could be repeated.
	 */
	private function was_completed(): bool {
		global $wpdb;

		$actions = ( new Record_Action_Result_Model() )->create()::table();
		$links   = Payment_To_Payer_Shipping_Model::table();
		$record  = $this->get_scenario_row( 'record' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$traces = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT (
					SELECT COUNT(*) FROM `{$actions}` WHERE `record_id` = %d AND `on_event` = %s
				) + (
					SELECT COUNT(*) FROM `{$links}` WHERE `payment_id` = %d
				)",
				$record['id'] ?? 0,
				( new Gateway_Success_Event() )->get_id(),
				$this->get_scenario_row( 'id' )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		if ( null === $traces ) {
			$this->on_unconfirmed();
		}

		return $traces > 0;
	}

	/**
	 * Stores the status of a locked payment and ends the transaction. Form
	 * actions may run only after it, otherwise the next visit repeats them.
	 *
	 * @param string $status
	 *
	 * @throws Return_Handled_Exception The status is not stored.
	 */
	private function store_status( string $status ) {
		try {
			( new Payment_Model() )->update(
				array(
					'status' => $status,
				),
				array(
					'id' => $this->get_scenario_row( 'id' ),
				)
			);
		} catch ( Sql_Exception $exception ) {
			$this->on_not_stored();
		}

		$this->commit();

		$this->scenario_row( array( 'status' => $status ) );
	}

	/**
	 * @throws Return_Handled_Exception
	 */
	private function commit() {
		if ( false === Execution_Builder::instance()->transaction_commit() ) {
			$this->on_not_stored();
		}
	}

	/**
	 * @throws Return_Handled_Exception
	 */
	private function on_not_stored() {
		Execution_Builder::instance()->transaction_rollback();
		$this->on_unconfirmed();
	}

	/**
	 * It is not known whether the payment was captured, or its result cannot be
	 * stored: no form actions are run, a later visit of the link checks it again.
	 *
	 * @throws Return_Handled_Exception
	 */
	private function on_unconfirmed() {
		throw new Return_Handled_Exception(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			Manager::dynamic_error( $this->get_unconfirmed_message() )
		);
	}

	/**
	 * @throws Gateway_Exception The payment has failed. Return_Handled_Exception: another visit has finished it.
	 * @throws \Throwable Any other error, after the rollback.
	 */
	private function process_captured_payment( array $payment, bool $verify_amount ) {
		$this->lock_open_payment();

		try {
			if ( $verify_amount ) {
				$this->assert_captured_amount( $payment );
			}

			$this->save_payment( $payment );

		} catch ( Gateway_Exception $exception ) {
			Execution_Builder::instance()->transaction_rollback();

			if ( 'AMOUNT_MISMATCH' === $this->get_scenario_row( 'status' ) ) {
				$this->lock_open_payment();
				$this->store_status( 'AMOUNT_MISMATCH' );
			}

			throw $exception;

		} catch ( Sql_Exception $exception ) {
			// The money is taken, so it is not a failed payment. The next visit saves it from the order.
			$this->on_not_stored();

		} catch ( \Throwable $exception ) {
			Execution_Builder::instance()->transaction_rollback();

			throw $exception;
		}

		$this->commit();
	}

	/**
	 * @throws Gateway_Exception
	 */
	private function assert_captured_amount( array $payment ) {
		$captured = $this->get_captured_amount( $payment );
		$expected = array(
			'value'         => (string) $this->get_scenario_row( 'amount_value', '' ),
			'currency_code' => (string) $this->get_scenario_row( 'amount_code', '' ),
		);

		if (
			$captured['currency_code'] !== $expected['currency_code'] ||
			round( (float) $captured['value'], 2 ) !== round( (float) $expected['value'], 2 )
		) {
			$this->scenario_row(
				array(
					'status' => 'AMOUNT_MISMATCH',
				)
			);

			throw new Gateway_Exception( 'Captured payment amount does not match the expected amount.' );
		}
	}

	/**
	 * @throws Gateway_Exception
	 */
	private function get_captured_amount( array $payment ): array {
		$capture = $payment['purchase_units'][0]['payments']['captures'][0]['amount'] ?? array();

		if ( empty( $capture['value'] ) || empty( $capture['currency_code'] ) ) {
			throw new Gateway_Exception( 'Unable to verify captured payment amount.' );
		}

		return $capture;
	}

	/**
	 * @param array $payment
	 *
	 * @throws Gateway_Exception The payment has failed. Return_Handled_Exception: another visit has finished it.
	 */
	private function on_error( array $payment ) {
		$stored = $this->lock_open_payment();

		if ( 'VOIDED' === $stored ) {
			// The actions for a failed payment were run when it was voided.
			Execution_Builder::instance()->transaction_rollback();
			$this->scenario_row( array( 'status' => $stored ) );
			$this->show_stored_result();
		}

		$this->store_status( 'VOIDED' );

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new Gateway_Exception( 'Payment was voided', $payment );
	}

	/**
	 * @param array $payment
	 *
	 * @throws Sql_Exception
	 */
	protected function save_payment( array $payment ) {
		( new Payment_Model() )->update(
			array(
				'status' => $payment['status'],
			),
			array(
				'id' => $this->get_scenario_row( 'id' ),
			)
		);

		/**
		 * We save the current status of the payment,
		 * so that we can then determine which actions
		 * to execute and which message to show to the user
		 */
		$this->scenario_row(
			array(
				'status' => $payment['status'],
			)
		);

		$shipping = $payment['purchase_units'][0]['shipping'] ?? array();

		/**
		 * Payer and shipping data come from the PayPal account of the payer,
		 * i.e. from outside the site. Stored as plain text (second layer: the
		 * admin tables escape on output as well, see Column_Base).
		 */
		$payer_id = Payer_Model::insert_or_update(
			array(
				'user_id'    => $this->get_scenario_row( 'user_id' ),
				'payer_id'   => self::clean( $payment['payer']['payer_id'] ?? '' ),
				'first_name' => self::clean( $payment['payer']['name']['given_name'] ?? '' ),
				'last_name'  => self::clean( $payment['payer']['name']['surname'] ?? '' ),
				'email'      => self::clean( $payment['payer']['email_address'] ?? '' ),
			)
		);

		$payer_ship_id = ( new Payer_Shipping_Model() )->insert(
			array(
				'payer_id'       => $payer_id,
				'full_name'      => self::clean( $shipping['name']['full_name'] ?? '' ),
				'address_line_1' => self::clean( $shipping['address']['address_line_1'] ?? '' ),
				'address_line_2' => self::clean( $shipping['address']['address_line_2'] ?? '' ),
				'admin_area_2'   => self::clean( $shipping['address']['admin_area_2'] ?? '' ),
				'admin_area_1'   => self::clean( $shipping['address']['admin_area_1'] ?? '' ),
				'postal_code'    => self::clean( $shipping['address']['postal_code'] ?? '' ),
				'country_code'   => self::clean( $shipping['address']['country_code'] ?? '' ),
			)
		);

		( new Payment_To_Payer_Shipping_Model() )->insert(
			array(
				'payment_id'        => $this->get_scenario_row( 'id' ),
				'payer_shipping_id' => $payer_ship_id,
			)
		);
	}

	/**
	 * @param mixed $value
	 *
	 * @return string
	 */
	private static function clean( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * @throws Gateway_Exception|Repository_Exception
	 */
	public function set_gateway_data() {
		jet_fb_gateway_current()->set_price_field();
		jet_fb_gateway_current()->set_price_from_filed();
	}
}
