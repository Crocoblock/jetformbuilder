<?php


namespace JFB_Modules\Gateways\Paypal\Exceptions;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * The visit of the return link has no outcome of its own to process: the
 * payer only sees a message, the form actions are not run.
 *
 * The exception message is the form status to send. It is not a
 * Gateway_Exception on purpose: those are handled as a failed payment.
 */
class Return_Handled_Exception extends \Exception {

}
