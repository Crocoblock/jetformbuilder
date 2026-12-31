<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Db_Queries\Execution_Builder;
use Jet_Form_Builder\Exceptions\Query_Builder_Exception;
use Jet_Form_Builder\Gateways\Gateway_Manager;
use JFB_Modules\Form_Record\Models\Record_Action_Result_Model;
use JFB_Modules\Form_Record\Models\Record_Model;
use JFB_Modules\Gateways\Db_Models\Payer_Model;
use JFB_Modules\Gateways\Db_Models\Payer_Shipping_Model;
use JFB_Modules\Gateways\Db_Models\Payment_Model;
use JFB_Modules\Gateways\Db_Models\Payment_To_Payer_Shipping_Model;
use JFB_Modules\Gateways\Db_Models\Payment_To_Record;
use JFB_Modules\Gateways\Module;
use JFB_Modules\Gateways\Paypal\Scenarios_Manager;
use JFB_Modules\Gateways\Query_Views\Payment_With_Record_View;
use JFB_Modules\Post_Type\Meta\Gateways_Meta;

/**
 * A payer can open the PayPal return link any number of times. A finished
 * payment must keep its status, and the form actions of a payment result must
 * run once. PayPal is replaced by an in-memory order at the HTTP level; the
 * visit goes through the same entry point as a real request.
 */
class PaypalReturnLinkTest extends \Codeception\TestCase\WPTestCase {

	const TOKEN = 'ORDER-1';

	/** @var array Answers for the next captures: `real` or array( code, body ); null is no answer. */
	private $captures = array();

	/** @var string Status of the order on the side of PayPal. */
	private $order = 'APPROVED';

	/** @var bool Whether the order can be read. */
	private $order_readable = true;

	/** @var string */
	private $captured_value = '25.00';

	/** @var string|null Status of the money transfer inside the order, null if there is no transfer. */
	private $capture_status = 'COMPLETED';

	/** @var string[] */
	private $requests = array();

	/** @var array Headers of the last capture. */
	private $capture_headers = array();

	/** @var string[] */
	private $actions = array();

	/** @var int How many visits ended with the message about a payment that is not confirmed. */
	private $unconfirmed = 0;

	/** @var callable|null Runs right after PayPal has answered to a capture. */
	private $after_capture;

	/** @var int */
	private $form_id;

	private $previous_builder;
	private $previous_get;
	private $module_installed = false;

	/** @var Gateway_Manager A module is set up once per process, so the same one is put back. */
	private static $module;

	public function setUp(): void {
		parent::setUp();

		$this->previous_builder = Execution_Builder::instance();
		$this->previous_get     = $_GET;

		Execution_Builder::$instance = $this->savepoint_builder();

		$this->reset_tables();

		// Gateways are an opt-in setting, switched off on a fresh site.
		if ( ! jet_form_builder()->has_module( 'gateways' ) ) {
			add_filter( 'jet-form-builder/use-gateways', '__return_true' );
			self::$module = self::$module ?? new Gateway_Manager();
			jet_form_builder()->get_modules()->install( self::$module );
			$this->module_installed = true;
			Module::instance()->register_gateways();
			jet_form_builder()->post_type->get_meta()->rep_install_item_soft( new Gateways_Meta() );
		}

		add_filter( 'pre_http_request', array( $this, 'answer_as_paypal' ), 10, 3 );
		add_filter( 'wp_redirect', array( $this, 'stop_on_redirect' ) );

		foreach ( array( 'success', 'failed' ) as $type ) {
			add_action(
				"jet-form-builder/custom-action/return_link_{$type}",
				function () use ( $type ) {
					$this->actions[] = $type;
				}
			);
		}
	}

	public function tearDown(): void {
		$_GET = $this->previous_get;

		Execution_Builder::$instance = $this->previous_builder;
		Scenarios_Manager::clear();

		if ( $this->module_installed ) {
			jet_form_builder()->get_modules()->rep_remove( self::$module );
			jet_form_builder()->post_type->get_meta()->rep_remove( new Gateways_Meta() );
			$this->module_installed = false;
		}

		foreach ( array_keys( jet_fb_action_handler()->form_actions ) as $key ) {
			jet_fb_action_handler()->unregister_action( $key );
		}
		jet_fb_context()->set_request( array() );

		parent::tearDown();
	}

	/**
	 * @dataProvider protectionProvider
	 */
	public function testRepeatedVisitKeepsCompletedPayment( bool $protect ): void {
		$this->create_payment( 'CREATED', $protect );

		$this->assertStringContainsString( 'dsuccess|PAID 25', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );

		$requests = $this->requests;

		$this->assertStringContainsString( 'dsuccess|PAID 25', $this->visit() );
		$this->assertStringContainsString( 'dsuccess|PAID 25', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
		$this->assertSame( $requests, $this->requests, 'A finished payment is not sent to PayPal again.' );
		$this->assertSame( 1, $this->payer_links() );
	}

	public function testArgumentsOfTheLinkDoNotAffectCompletedPayment(): void {
		$this->create_payment( 'COMPLETED' );

		$location = $this->visit(
			self::TOKEN,
			array(
				'status'  => 'cancel',
				'PayerID' => 'ANOTHER',
				'extra'   => '1',
			)
		);

		$this->assertStringContainsString( 'dsuccess|PAID', $location );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->actions );
	}

	public function testBeforeSendHookRunsOnlyForTheVisitThatProcessedThePayment(): void {
		$calls = array();

		add_action(
			'jet-form-builder/gateways/before-send',
			function ( $status, $action_error, $scenario ) use ( &$calls ) {
				$calls[] = array( $status, $action_error, $scenario->get_scenario_row( 'status' ) );
			},
			10,
			3
		);

		$this->create_payment();
		$this->visit();
		$this->visit();

		$this->assertSame( array( array( 'success', false, 'COMPLETED' ) ), $calls );
	}

	public function protectionProvider(): array {
		return array(
			'without amount check' => array( false ),
			'with amount check'    => array( true ),
		);
	}

	public function testCancelThenApprovalOfTheSameOrder(): void {
		$this->order = 'CREATED';
		$this->create_payment();

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'VOIDED', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );

		$this->order = 'APPROVED';

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'failed', 'success' ), $this->actions );
	}

	public function testDeclinedPaymentIsVoided(): void {
		$this->captures = array( $this->error( 422, 'INSTRUMENT_DECLINED' ) );
		$this->create_payment();

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'VOIDED', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	/**
	 * @dataProvider unclearAnswerProvider
	 */
	public function testUnclearAnswerLeavesPaymentForTheNextVisit( $answer ): void {
		// The same answer again: a rejected token is asked for twice.
		$this->captures = array( $answer, $answer );
		$this->create_payment();

		$this->assertStringContainsString( 'derror|', $this->visit() );
		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );
		$this->assertSame( 0, $this->payer_links() );

		$this->captures = array();

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	public function unclearAnswerProvider(): array {
		return array(
			'timeout'              => array( null ),
			'server error'         => array( $this->error( 500, '' ) ),
			'too many requests'    => array( $this->error( 429, '' ) ),
			'conflict'             => array( $this->error( 409, '' ) ),
			'html page'            => array( array( 503, '<html></html>' ) ),
			'rejected token'       => array( array( 401, '{"error":"invalid_token"}' ) ),
			'order is not paid'    => array( array( 200, '{"id":"ORDER-1","status":"PAYER_ACTION_REQUIRED"}' ) ),
			'answer with no state' => array( array( 200, '{"id":"ORDER-1"}' ) ),
		);
	}

	public function testRejectedTokenIsReplacedDuringTheSameVisit(): void {
		$this->captures = array( array( 401, '{"error":"invalid_token"}' ) );
		$this->create_payment();

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( array( 'token', 'capture', 'token', 'capture' ), $this->requests );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	/**
	 * @dataProvider protectionProvider
	 */
	public function testCaptureWithLostAnswerIsConfirmedByTheOrder( bool $protect ): void {
		$this->captures = array( null );
		$this->order    = 'COMPLETED';
		$this->create_payment( 'CREATED', $protect );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
		$this->assertSame( 1, $this->payer_links() );
	}

	public function testAlreadyCapturedOrderIsNotVoidedWhenItCannotBeRead(): void {
		$this->order          = 'COMPLETED';
		$this->order_readable = false;
		$this->create_payment();

		$this->visit();

		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );
	}

	public function testAmountMismatchIsFinal(): void {
		$this->captured_value = '15.00';
		$this->create_payment( 'CREATED', true );

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'AMOUNT_MISMATCH', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	public function testAmountOfAnAlreadyCapturedOrderIsChecked(): void {
		$this->captured_value = '15.00';
		$this->order          = 'COMPLETED';
		$this->create_payment( 'CREATED', true );

		$this->visit();

		$this->assertSame( 'AMOUNT_MISMATCH', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	/**
	 * @dataProvider concurrentResultProvider
	 */
	public function testVisitThatLosesTheRaceOnlyShowsTheStoredResult( $answer ): void {
		$this->captures = array( $answer );
		$payment_id     = $this->create_payment();

		$this->after_capture = function () use ( $payment_id ) {
			global $wpdb;

			$wpdb->update( Payment_Model::table(), array( 'status' => 'COMPLETED' ), array( 'id' => $payment_id ) );
		};

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 0, $this->payer_links() );
	}

	public function concurrentResultProvider(): array {
		return array(
			'captured' => array( 'real' ),
			'refused'  => array( $this->error( 422, 'ORDER_NOT_APPROVED' ) ),
		);
	}

	/**
	 * @dataProvider brokenQueryProvider
	 */
	public function testDatabaseErrorAfterCaptureLeavesPaymentForTheNextVisit( string $pattern ): void {
		$this->create_payment();

		$this->assertStringContainsString( 'derror|', $this->visit_with_broken_query( $pattern ) );
		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
		$this->assertSame( 1, $this->payer_links() );
	}

	public function brokenQueryProvider(): array {
		return array(
			'payment is not locked' => array( '/FOR UPDATE/' ),
			'status is not saved'   => array( '/^UPDATE .*COMPLETED/' ),
			'payer is not saved'    => array( '/^INSERT INTO `\S*payers_shipping`/' ),
			'transaction not begun' => array( '/^SAVEPOINT/' ),
			'result not committed'  => array( '/^RELEASE/' ),
		);
	}

	/**
	 * @dataProvider unpaidCaptureProvider
	 */
	public function testCompletedOrderWithoutReceivedMoneyIsNotConfirmed( $capture_status, bool $protect, string $status ): void {
		$this->order          = 'COMPLETED';
		$this->capture_status = $capture_status;
		$payment_id           = $this->create_payment( $status, $protect );

		if ( 'VOIDED' === $status ) {
			$this->add_payer_link( $payment_id );
		}

		$this->assertStringContainsString( 'derror|', $this->visit() );
		$this->assertSame( $status, $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );
	}

	public function unpaidCaptureProvider(): array {
		return array(
			'pending'                   => array( 'PENDING', false, 'CREATED' ),
			'pending with amount check' => array( 'PENDING', true, 'CREATED' ),
			'refunded'                  => array( 'REFUNDED', false, 'CREATED' ),
			'no transfer'               => array( null, false, 'CREATED' ),
			'refunded, voided before'   => array( 'REFUNDED', false, 'VOIDED' ),
		);
	}

	/**
	 * @dataProvider declinedCaptureProvider
	 */
	public function testDeclinedTransferOfACompletedOrderIsAFailedPayment( string $capture_status, string $order, bool $protect ): void {
		$this->order          = $order;
		$this->capture_status = $capture_status;
		$this->create_payment( 'CREATED', $protect );

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'VOIDED', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
		$this->assertSame( 0, $this->unconfirmed );
		$this->assertSame( 0, $this->payer_links() );
	}

	public function declinedCaptureProvider(): array {
		return array(
			'declined in the answer to the capture' => array( 'DECLINED', 'APPROVED', false ),
			'the same with amount check'            => array( 'DECLINED', 'APPROVED', true ),
			'failed in the answer to the capture'   => array( 'FAILED', 'APPROVED', false ),
			'declined in the order'                 => array( 'DECLINED', 'COMPLETED', false ),
		);
	}

	/**
	 * Pending transfers are usual for some merchants (eCheck, another
	 * currency), and the plugin gets no notice when the money arrives.
	 */
	public function testPendingTransferInTheAnswerToTheCaptureCompletesThePayment(): void {
		$this->capture_status = 'PENDING';
		$this->create_payment();

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	public function testUnclearAnswerShowsTheResultStoredByAnotherVisit(): void {
		$this->captures       = array( null );
		$this->order_readable = false;
		$this->create_payment();

		$this->after_capture = function () {
			$this->set_status( 'COMPLETED' );
		};

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 0, $this->unconfirmed );
	}

	/**
	 * @dataProvider lostAnswerProvider
	 */
	public function testLostAnswerIsNotConfirmedWithoutTheReceivedMoney( bool $readable ): void {
		$this->captures       = array( null );
		$this->order          = 'COMPLETED';
		$this->order_readable = $readable;
		$this->capture_status = 'PENDING';
		$this->create_payment();
		$this->visit();

		$this->assertSame( 1, $this->unconfirmed );
		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
	}

	public function lostAnswerProvider(): array {
		return array(
			'order with a pending transfer' => array( true ),
			'order cannot be read'          => array( false ),
		);
	}

	public function testPendingTransferIsCompletedByALaterVisit(): void {
		$this->order          = 'COMPLETED';
		$this->capture_status = 'PENDING';
		$this->create_payment();
		$this->visit();

		$this->capture_status = 'COMPLETED';

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	/**
	 * PayPal may answer to a capture with the state of the order only.
	 */
	public function testShortAnswerToTheCaptureCompletesThePayment(): void {
		$this->captures = array( array( 201, '{"id":"ORDER-1","status":"COMPLETED"}' ) );
		$this->create_payment();

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
		$this->assertSame( array( 'token', 'capture' ), $this->requests );
	}

	public function testFailedPaymentIsNotProcessedUntilItsStatusIsStored(): void {
		$this->captures = array( $this->error( 422, 'INSTRUMENT_DECLINED' ), $this->error( 422, 'INSTRUMENT_DECLINED' ) );
		$this->create_payment();

		$this->visit_with_broken_query( '/^UPDATE .*VOIDED/' );

		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'VOIDED', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	public function testAmountMismatchIsNotProcessedUntilItsStatusIsStored(): void {
		$this->captured_value = '15.00';
		$this->create_payment( 'CREATED', true );

		$this->visit_with_broken_query( '/^UPDATE .*AMOUNT_MISMATCH/' );

		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'AMOUNT_MISMATCH', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	public function testRestoredPaymentWithAnotherAmountIsAMismatch(): void {
		$this->captured_value = '15.00';
		$this->order          = 'COMPLETED';
		$this->add_payer_link( $this->create_payment( 'VOIDED', true ) );

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'AMOUNT_MISMATCH', $this->status() );
		$this->assertSame( array(), $this->actions );
	}

	public function testPaymentVoidedAfterCompletionIsRestoredWithoutActions(): void {
		$this->create_payment();
		$this->visit();
		$this->set_status( 'VOIDED' );
		$this->actions = array();

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->payer_links() );
	}

	/**
	 * Earlier versions could replace the status of a completed payment with
	 * NULL or VOIDED. Either trace shows that its actions have been run. The
	 * payer can be empty: PayPal may answer with the state of the order only.
	 *
	 * @dataProvider lostStatusProvider
	 */
	public function testLostStatusIsRestoredWithoutActionsIfTheyHaveBeenRun( $status, bool $journal, array $payers ): void {
		$this->order = 'COMPLETED';
		$payment_id  = $this->create_payment( 'CREATED' );
		$this->set_status( $status );

		if ( $journal ) {
			$this->add_executed_event( 'GATEWAY.SUCCESS' );
		}
		foreach ( $payers as $payer ) {
			$this->add_payer_link( $payment_id, $payer );
		}
		$hooks = did_action( 'jet-form-builder/gateways/on-payment-success' );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( $hooks, did_action( 'jet-form-builder/gateways/on-payment-success' ) );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->actions );
	}

	public function lostStatusProvider(): array {
		return array(
			'no status, journal'     => array( null, true, array() ),
			'no status, payer'       => array( null, false, array( 'P1', '' ) ),
			'no status, empty payer' => array( null, false, array( '' ) ),
			'voided, journal'        => array( 'VOIDED', true, array() ),
			'voided, payer'          => array( 'VOIDED', false, array( 'P1' ) ),
			'voided, empty payer'    => array( 'VOIDED', false, array( '' ) ),
		);
	}

	/**
	 * Earlier versions linked an empty payer to a payment that PayPal had not
	 * processed. If the money is taken only now, it is not a lost status.
	 */
	public function testActionsRunForAPaymentCapturedNowEvenIfItHasAnEmptyPayer(): void {
		$this->add_payer_link( $this->create_payment( 'CREATED' ), '' );
		$this->add_executed_event( 'GATEWAY.FAILED' );
		$this->set_status( null );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	/**
	 * The order is read only to check the amount: the money is taken by this
	 * visit, so the actions have not been run before.
	 *
	 * @dataProvider freshCaptureProvider
	 */
	public function testActionsRunForAFreshCaptureWithoutAnAmount( $status, string $value, string $stored, string $action ): void {
		$this->captures       = array( array( 201, '{"id":"ORDER-1","status":"COMPLETED"}' ) );
		$this->order          = 'COMPLETED';
		$this->captured_value = $value;
		$this->add_payer_link( $this->create_payment( 'CREATED', true ), '' );
		$this->set_status( $status );

		$this->visit();
		$this->visit();

		$this->assertSame( $stored, $this->status() );
		$this->assertSame( array( $action ), $this->actions );
	}

	public function freshCaptureProvider(): array {
		return array(
			'no status'            => array( null, '25.00', 'COMPLETED', 'success' ),
			'voided'               => array( 'VOIDED', '25.00', 'COMPLETED', 'success' ),
			'voided, wrong amount' => array( 'VOIDED', '15.00', 'AMOUNT_MISMATCH', 'failed' ),
		);
	}

	/**
	 * @dataProvider mismatchNotLockedProvider
	 */
	public function testAmountMismatchThatCannotBeLockedIsNotConfirmed( string $status, bool $payer, string $pattern, int $skip ): void {
		$this->captured_value = '15.00';
		$payment_id           = $this->create_payment( $status, true );

		if ( $payer ) {
			$this->order = 'COMPLETED';
			$this->add_payer_link( $payment_id );
		}

		$this->visit_with_broken_query( $pattern, $skip );

		$this->assertSame( 1, $this->unconfirmed );
		$this->assertSame( $status, $this->status() );
		$this->assertSame( array(), $this->actions );
	}

	public function mismatchNotLockedProvider(): array {
		return array(
			'new payment, second start' => array( 'CREATED', false, '/^SAVEPOINT/', 1 ),
			'new payment, second lock'  => array( 'CREATED', false, '/FOR UPDATE/', 1 ),
			'restored payment, start'   => array( 'VOIDED', true, '/^SAVEPOINT/', 0 ),
			'restored payment, lock'    => array( 'VOIDED', true, '/FOR UPDATE/', 0 ),
		);
	}

	/**
	 * @dataProvider captureInProgressProvider
	 */
	public function testCaptureInProgressIsNotAFailedPayment( int $code, string $issue ): void {
		$this->captures = array( $this->error( $code, $issue ) );
		$this->create_payment();

		$this->assertStringNotContainsString( 'PAID', $this->visit() );
		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array( 'success' ), $this->actions );
	}

	public function captureInProgressProvider(): array {
		return array(
			'previous request'               => array( 409, 'PREVIOUS_REQUEST_IN_PROGRESS' ),
			'previous request, another code' => array( 422, 'PREVIOUS_REQUEST_IN_PROGRESS' ),
			'completion of the order'        => array( 422, 'ORDER_COMPLETION_IN_PROGRESS' ),
		);
	}

	public function testUnknownRefusalIsAFailedPayment(): void {
		$this->captures = array( $this->error( 422, 'SOME_NEW_ISSUE' ) );
		$this->create_payment();

		$this->assertStringContainsString( 'derror|NOT PAID', $this->visit() );
		$this->assertSame( 'VOIDED', $this->status() );
		$this->assertSame( array( 'failed' ), $this->actions );
	}

	public function testPaymentIsNotProcessedIfItsPastActionsCannotBeRead(): void {
		$this->order = 'COMPLETED';
		$this->create_payment();
		$this->set_status( null );
		$this->add_executed_event( 'GATEWAY.SUCCESS' );

		$this->visit_with_broken_query( '/^\s*SELECT.*records_actions/s' );

		$this->assertNull( $this->status() );
		$this->assertSame( array(), $this->actions );
		$this->assertSame( 1, $this->unconfirmed );
	}

	public function testStatusStoredByTheSiteIsFinal(): void {
		$this->create_payment( 'PROCESSING' );

		$location = $this->visit();

		$this->assertStringContainsString( 'status=derror|', $location );
		$this->assertStringNotContainsString( 'PAID', $location );
		$this->assertSame( 'PROCESSING', $this->status() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->actions );
	}

	public function testPaymentOfAnotherGatewayIsNotTouched(): void {
		$this->create_payment( 'COMPLETED', false, 'stripe' );

		$this->assertNull( $this->visit() );
		$this->assertSame( 'COMPLETED', $this->status() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->actions );
	}

	public function testUnknownTokenLeavesThePageAsIs(): void {
		$this->assertNull( $this->visit( 'NO-SUCH-ORDER' ) );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * MySQL compares a string with a number by the leading digits of the string.
	 *
	 * @dataProvider similarTokenProvider
	 */
	public function testOnlyTheExactTokenOpensAPayment( string $id, string $token, string $status ): void {
		global $wpdb;

		$this->create_payment( $status );
		$wpdb->update( Payment_Model::table(), array( 'transaction_id' => $id ), array( 'transaction_id' => self::TOKEN ) );

		$this->assertNull( $this->visit( $token ) );
		$this->assertSame( $status, $this->status() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->actions );
	}

	public function similarTokenProvider(): array {
		return array(
			'zero, completed'        => array( 'ORDER-1', '00', 'COMPLETED' ),
			'zero, not paid yet'     => array( 'ORDER-1', '00', 'CREATED' ),
			'zero as a fraction'     => array( 'ORDER-1', '0.0', 'COMPLETED' ),
			'zero with an exponent'  => array( 'ORDER-1', '0e1', 'COMPLETED' ),
			'leading digits'         => array( '5O190127TN364715T', '5', 'COMPLETED' ),
			'another letter case'    => array( 'ORDER-1', 'order-1', 'COMPLETED' ),
			'part of the same token' => array( 'ORDER-1', 'ORDER-', 'COMPLETED' ),
		);
	}

	public function testPaymentWithANumericTokenIsFound(): void {
		global $wpdb;

		$this->create_payment( 'COMPLETED' );
		$wpdb->update( Payment_Model::table(), array( 'transaction_id' => '12345678901234567' ), array( 'transaction_id' => self::TOKEN ) );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit( '12345678901234567' ) );
	}

	/**
	 * Other gateways look up their payments in the same view.
	 */
	public function testPaymentViewComparesTransactionIdAsAString(): void {
		$this->create_payment( 'COMPLETED', false, 'stripe' );

		$row = Payment_With_Record_View::findOne( array( 'transaction_id' => self::TOKEN ) )->query()->query_one();
		$this->assertSame( self::TOKEN, $row['transaction_id'] );

		$this->expectException( Query_Builder_Exception::class );
		Payment_With_Record_View::findOne( array( 'transaction_id' => '00' ) )->query()->query_one();
	}

	public function testCaptureAsksForTheWholeOrder(): void {
		$this->create_payment();
		$this->visit();

		$this->assertSame( 'return=representation', $this->capture_headers['Prefer'] ?? '' );
	}

	public function testPaymentThatCannotBeReadIsNotShownAsAnUnknownOne(): void {
		$this->create_payment();
		$message = '';

		try {
			$this->visit_with_broken_query( '/SELECT.*payments_to_records.*WHERE.*transaction_id/s' );
		} catch ( \WPDieException $exception ) {
			$message = $exception->getMessage();
		}

		$this->assertStringContainsString( 'has not been confirmed yet', $message );
		$this->assertSame( 'CREATED', $this->status() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->actions );

		$this->assertStringContainsString( 'dsuccess|PAID', $this->visit() );
	}

	private function add_executed_event( string $event ): void {
		global $wpdb;

		( new Record_Action_Result_Model() )->insert(
			array(
				'record_id'   => $wpdb->get_var( 'SELECT `record_id` FROM `' . Payment_To_Record::table() . '`' ),
				'action_slug' => 'call_hook',
				'action_id'   => 1,
				'on_event'    => $event,
				'status'      => 'success',
			)
		);
	}

	private function add_payer_link( int $payment_id, string $payer = 'P1' ): void {
		$payer_id = Payer_Model::insert_or_update( array( 'payer_id' => $payer ) );

		( new Payment_To_Payer_Shipping_Model() )->insert(
			array(
				'payment_id'        => $payment_id,
				'payer_shipping_id' => ( new Payer_Shipping_Model() )->insert( array( 'payer_id' => $payer_id ) ),
			)
		);
	}

	/**
	 * @param string $pattern
	 * @param int    $skip    How many matching queries still work.
	 *
	 * @return string|null
	 */
	private function visit_with_broken_query( string $pattern, int $skip = 0 ) {
		global $wpdb;

		$break = function ( $query ) use ( $pattern, &$skip ) {
			return preg_match( $pattern, $query ) && --$skip < 0 ? 'SELECT broken' : $query;
		};
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $break );

		try {
			return $this->visit();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * @return string|null Location of the redirect, null if there is none.
	 */
	private function visit( string $token = self::TOKEN, array $args = array() ) {
		Scenarios_Manager::clear();
		jet_fb_context()->set_request( array() );
		jet_fb_action_handler()->response_data = array();

		foreach ( array_keys( jet_fb_action_handler()->form_actions ) as $key ) {
			jet_fb_action_handler()->unregister_action( $key );
		}
		// Each real visit is a new process; the handler skips a form it already has.
		jet_fb_action_handler()->form_id = null;

		$_GET = array(
			Module::PAYMENT_TYPE_PARAM   => 'paypal',
			Scenarios_Manager::QUERY_VAR => 'PAY_NOW',
			'token'                      => $token,
		) + $args;

		Module::instance()->catch_payment_result();

		try {
			Module::instance()->on_has_gateway_request();
		} catch ( \OutOfBoundsException $redirect ) {
			$location = rawurldecode( $redirect->getMessage() );

			if ( false !== strpos( $location, 'has not been confirmed yet' ) ) {
				++$this->unconfirmed;
			}

			return $location;
		} finally {
			remove_action( 'parse_request', array( Module::instance(), 'on_has_gateway_request' ) );
		}

		return null;
	}

	public function stop_on_redirect( $location ) {
		throw new \OutOfBoundsException( $location );
	}

	public function answer_as_paypal( $pre, $args, $url ) {
		if ( false !== strpos( $url, 'oauth2/token' ) ) {
			$this->requests[] = 'token';

			return $this->response( 200, '{"access_token":"T","expires_in":32400}' );
		}

		if ( false === strpos( $url, '/capture' ) ) {
			$this->requests[] = 'order';

			return $this->order_readable
				? $this->response( 200, $this->order_body() )
				: new \WP_Error( 'http_request_failed', 'timeout' );
		}

		$this->requests[]      = 'capture';
		$this->capture_headers = $args['headers'];

		$answer = $this->captures ? array_shift( $this->captures ) : 'real';
		$result = 'real' === $answer ? $this->capture() : $answer;

		if ( $this->after_capture ) {
			call_user_func( $this->after_capture );
		}

		return $result
			? $this->response( $result[0], $result[1] )
			: new \WP_Error( 'http_request_failed', 'timeout' );
	}

	private function capture(): array {
		if ( 'APPROVED' !== $this->order ) {
			return $this->error(
				422,
				'COMPLETED' === $this->order ? 'ORDER_ALREADY_CAPTURED' : 'ORDER_NOT_APPROVED'
			);
		}

		$this->order = 'COMPLETED';

		return array( 201, $this->order_body() );
	}

	private function order_body(): string {
		$unit = array(
			'shipping' => array( 'name' => array( 'full_name' => 'A B' ) ),
		);

		if ( 'COMPLETED' === $this->order && $this->capture_status ) {
			$unit['payments']['captures'][] = array(
				'status' => $this->capture_status,
				'amount' => array(
					'value'         => $this->captured_value,
					'currency_code' => 'USD',
				),
			);
		}

		return wp_json_encode(
			array(
				'id'             => self::TOKEN,
				'status'         => $this->order,
				'payer'          => array( 'payer_id' => 'P1' ),
				'purchase_units' => array( $unit ),
			)
		);
	}

	private function error( int $code, string $issue ): array {
		return array(
			$code,
			json_encode(
				array(
					'name'    => 'ERROR',
					'message' => 'The request was not processed.',
					'details' => $issue ? array( array( 'issue' => $issue ) ) : array(),
				)
			),
		);
	}

	private function response( int $code, string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function create_payment( string $status = 'CREATED', bool $protect = false, string $gateway = 'paypal' ): int {
		$this->form_id = self::factory()->post->create( array( 'post_type' => 'jet-form-builder' ) );

		$actions = array();
		foreach ( array( 'success', 'failed' ) as $index => $type ) {
			$actions[] = array(
				'id'         => $index + 1,
				'type'       => 'call_hook',
				'is_execute' => true,
				'settings'   => array( 'call_hook' => array( 'hook_name' => "return_link_{$type}" ) ),
				'conditions' => array(),
				'events'     => array( 'GATEWAY.' . strtoupper( $type ) ),
			);
		}
		update_post_meta( $this->form_id, '_jf_actions', wp_slash( wp_json_encode( $actions ) ) );
		update_post_meta(
			$this->form_id,
			'_jf_gateways',
			wp_slash(
				wp_json_encode(
					array(
						'gateway'             => 'paypal',
						'price_field'         => 'price',
						'protect_price_field' => $protect,
						'messages'            => array(
							'success' => 'PAID %gateway_amount%',
							'failed'  => 'NOT PAID',
						),
						'paypal'              => array(
							'client_id'   => uniqid( 'client' ),
							'secret'      => 'test',
							'currency'    => 'USD',
							'price_field' => 'price',
							'scenario'    => array( 'id' => 'PAY_NOW' ),
						),
					)
				)
			)
		);

		$record_id = ( new Record_Model() )->insert(
			array(
				'form_id'  => $this->form_id,
				'user_id'  => 0,
				'referrer' => 'http://example.org/form/',
				'status'   => 'success',
			)
		);

		$payment_id = ( new Payment_Model() )->insert(
			array(
				'transaction_id'         => self::TOKEN,
				'initial_transaction_id' => self::TOKEN,
				'form_id'                => $this->form_id,
				'user_id'                => 0,
				'gateway_id'             => $gateway,
				'scenario'               => 'PAY_NOW',
				'amount_value'           => '25.00',
				'amount_code'            => 'USD',
				'type'                   => 'initial',
				'status'                 => $status,
			)
		);

		( new Payment_To_Record() )->insert(
			array(
				'record_id'  => $record_id,
				'payment_id' => $payment_id,
			)
		);

		return $payment_id;
	}

	private function status() {
		global $wpdb;

		return $wpdb->get_var( 'SELECT `status` FROM `' . Payment_Model::table() . '`' );
	}

	private function set_status( $status ): void {
		global $wpdb;

		$wpdb->update( Payment_Model::table(), array( 'status' => $status ), array( 'transaction_id' => self::TOKEN ) );
	}

	private function payer_links(): int {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Payment_To_Payer_Shipping_Model::table() . '`' );
	}

	private function reset_tables(): void {
		global $wpdb;

		$models = array(
			new Payer_Model(),
			new Payer_Shipping_Model(),
			new Payment_Model(),
			new Payment_To_Payer_Shipping_Model(),
			new Payment_To_Record(),
			new Record_Action_Result_Model(),
		);

		// The test tables are temporary and cannot have foreign keys.
		$suppress = $wpdb->suppress_errors();

		foreach ( array_reverse( $models ) as $model ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $model::table() . '`' );
			unset( Execution_Builder::instance()->existed_tables[ $model::table() ] );
		}

		Record_Tables::reset();

		foreach ( $models as $model ) {
			$model->create();
		}

		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Each test already runs inside a transaction of the test case; a nested
	 * START TRANSACTION would commit it.
	 */
	private function savepoint_builder(): Execution_Builder {
		return new class() extends Execution_Builder {

			public function transaction_start() {
				return $GLOBALS['wpdb']->query( 'SAVEPOINT return_link' );
			}

			public function transaction_commit() {
				return $GLOBALS['wpdb']->query( 'RELEASE SAVEPOINT return_link' );
			}

			public function transaction_rollback() {
				return $GLOBALS['wpdb']->query( 'ROLLBACK TO SAVEPOINT return_link' );
			}
		};
	}
}
