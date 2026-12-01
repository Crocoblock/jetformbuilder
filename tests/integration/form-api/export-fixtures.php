<?php
/**
 * Exports golden serialization fixtures produced by the Form API serializer, one minimal
 * and one maximal specimen per block profile, plus the registered attribute schemas.
 *
 * Run: JFB_FORM_API_FIXTURES=/tmp/fixtures.json wp eval-file tests/integration/form-api/export-fixtures.php
 * Then: node tests/integration/form-api/golden-serialization.mjs /tmp/fixtures.json
 *
 * Read-only: nothing is saved.
 */

use JFB_Modules\Form_Api\Changes\Operations;
use JFB_Modules\Form_Api\Serialization\Serializer;
use JFB_Modules\Form_Api\Spec\Model;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$target = getenv( 'JFB_FORM_API_FIXTURES' );
if ( ! $target ) {
	echo "Set JFB_FORM_API_FIXTURES to the output path.\n";
	exit( 1 );
}

$registry   = jet_form_builder()->form_api()->registry();
$serializer = new Serializer( $registry );
$tricky     = 'Quote " amp & back\\slash -- dash ü 你好 😀 \' end';

$sample = function ( array $rule, string $attribute ) use ( $tricky ) {
	switch ( $rule['type'] ) {
		case 'field_name':
			return 'custom_' . str_replace( '-', '_', $attribute );
		case 'plain_text':
			return substr( $tricky, 0, $rule['max'] ?? 200 );
		case 'multiline_text':
			return "Line one {$tricky}\nLine two";
		case 'boolean':
			return true;
		case 'integer':
			return 'maxlength' === $attribute ? 50 : 2;
		case 'number':
			return 'max' === $attribute ? 99.5 : ( 'max_size' === $attribute ? 2.5 : 1 );
		case 'enum':
			return end( $rule['enum'] );
		case 'date':
			return '2026-10-25';
		case 'time':
			return '09:30';
		case 'datetime':
			return '2026-10-25T09:30';
		case 'color':
			return '#1e90ff';
		case 'country':
			return 'ua';
		case 'formula':
			return 'Math.round(%price% * %qty% / 3, ) + 1';
		case 'list':
			return array_slice( $rule['enum'], 0, 2 );
		case 'options':
			return array(
				array( 'value' => 'one', 'label' => 'One "1"' ),
				array( 'value' => 'two & more', 'label' => 'Two -- ü' ),
			);
	}

	return null;
};

$fixtures = array(
	'blocks'  => array(),
	'schemas' => array(),
);

$children_for = array(
	'core/columns' => array(
		array( 'type' => 'core/column', 'children' => array( array( 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'child_a', 'label' => 'A' ) ) ) ),
		array( 'type' => 'core/column', 'children' => array( array( 'type' => 'core/paragraph', 'attrs' => array( 'content' => 'Note & more' ) ) ) ),
	),
);

foreach ( $registry->blocks() as $name => $profile ) {
	if ( ! $profile->allowed_under( 'root' ) ) {
		continue; // covered inside its parent's fixture (core/column inside core/columns).
	}
	$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
	if ( 0 !== strpos( $name, 'core/' ) ) {
		$fixtures['schemas'][ $name ] = $type->attributes;
	}

	$maximal = array();
	foreach ( $profile->attributes() as $attribute => $rule ) {
		$maximal[ $attribute ] = $sample( $rule, $attribute );
	}
	$minimal = $profile->has_name() ? array( 'name' => 'only_name' ) : array();

	foreach ( array( 'minimal' => $minimal, 'maximal' => $maximal ) as $variant => $attrs ) {
		$model    = Model::blank();
		$spec     = array(
			'op'    => 'add_block',
			'type'  => $name,
			'attrs' => $attrs,
		);
		if ( isset( $children_for[ $name ] ) ) {
			$spec['children'] = $children_for[ $name ];
		} elseif ( $profile->is_container() ) {
			$spec['children'] = array(
				array( 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'child_a', 'label' => 'A' ) ),
				array( 'type' => 'jet-forms/number-field', 'attrs' => array( 'name' => 'child_b' ) ),
			);
		}
		$result = ( new Operations( $registry ) )->apply( $model, $spec, 'fixture' );
		if ( is_array( $result ) ) {
			echo "Cannot build {$name} {$variant}: ", wp_json_encode( $result ), "\n";
			exit( 1 );
		}

		$prepared                = $serializer->prepare( $model->blocks[0] );
		$fixtures['blocks'][] = array(
			'name'     => $name,
			'variant'  => $variant,
			'attrs'    => $prepared['attrs'],
			'text'     => $attrs['content'] ?? null,
			'children' => array_map(
				function ( $child ) {
					return array(
						'name'  => $child['blockName'],
						'attrs' => $child['attrs'],
					);
				},
				$prepared['innerBlocks']
			),
			'markup'   => $serializer->content( $model->blocks ),
		);
	}
}

file_put_contents( $target, wp_json_encode( $fixtures, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
echo 'Exported ', count( $fixtures['blocks'] ), " fixtures to {$target}\n";
