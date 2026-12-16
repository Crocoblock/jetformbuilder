<?php

namespace JFB_Modules\Validation\Messages;

use Jet_Form_Builder\Blocks\Types\Number_Field;

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Is_Not_Valid_Number_Format extends Base_Message {

	public function get_id(): string {
		return 'number_format';
	}

	public function get_label(): string {
		return __( 'Invalid number format', 'jet-form-builder' );
	}

	public function get_initial(): string {
		return __(
			'Please enter a valid number, for example %this(format_example)%.',
			'jet-form-builder'
		);
	}

	public function supported_blocks(): array {
		return array( Number_Field::class );
	}

}
