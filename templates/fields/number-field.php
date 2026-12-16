<?php
/**
 * Number field template.
 */

use Jet_Form_Builder\Classes\Tools;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$this->set_value();
$this->add_attribute( 'class', 'jet-form-builder__field text-field' );
$this->add_attribute( 'class', $args['class_name'] );
$this->add_attribute( 'placeholder', $args['placeholder'] );
$this->add_attribute( 'required', $this->block_type->get_required_val( $args ) );
$this->add_attribute( 'min', $args['min'] );
$this->add_attribute( 'max', $args['max'] );
$this->add_attribute( 'step', $args['step'] );
$this->add_attribute( 'name', $this->block_type->get_field_name( $args['name'] ) );
$this->add_attribute( 'data-field-name', $args['name'] );
$field_id = $this->block_type->get_field_id( $args );
$this->add_attribute( 'id', $field_id );
$this->add_attribute( 'data-jfb-sync' );

$prefix    = (string) ( $args['prefix'] ?? '' );
$suffix    = (string) ( $args['suffix'] ?? '' );
$decimal   = in_array( $args['separate_decimals'] ?? '', array( '.', ',' ), true ) ? $args['separate_decimals'] : '';
$thousands = $args['separate_thousands'] ?? '';

if ( ! in_array( $thousands, array( ',', '.', ' ', "'" ), true ) || ( $decimal ?: '.' ) === $thousands ) {
	$thousands = '';
}

$has_format = '' !== $decimal || '' !== $thousands;
if ( $has_format ) {
	$this->add_attribute( 'data-jfb-number-decimal', $decimal ?: '.' );
	$this->add_attribute( 'data-jfb-number-thousands', $thousands );
}

$has_suffix    = '' !== $suffix;
$has_affixes   = '' !== $prefix || $has_suffix;
$has_group     = $has_affixes || $has_format;
$inline_suffix = $has_suffix && 'after_value' === ( $args['suffix_position'] ?? '' );
$native_editor = $inline_suffix && ! $has_format;
$control_class = 'jet-form-builder__number-control jet-form-builder__number-control--group';
$control_class .= $inline_suffix ? ' jet-form-builder__number-control--inline-suffix' : '';

if ( $has_affixes ) {
	$this->add_attribute( 'aria-description', trim( trim( $prefix ) . ' ' . trim( $suffix ) ) );
}
if ( $has_suffix && ! $has_format ) {
	$this->add_attribute( 'data-jfb-number-suffix' );
}
if ( ! $has_group ) {
	$this->add_attribute( 'class', 'jet-form-builder__number-control' );
}
?>
<div class="jet-form-builder__field-wrap">
	<?php do_action( 'jet-form-builder/before-field', $this ); ?>
	<?php if ( $has_group ) : ?>
		<div class="<?php echo esc_attr( $control_class ); ?>">
			<?php if ( '' !== $prefix ) : ?>
				<label class="jet-form-builder__number-affix" for="<?php echo esc_attr( $field_id ); ?>" aria-hidden="true"><?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escape before neutralizing shortcode delimiters.
					echo Tools::neutralize_shortcodes( esc_html( $prefix ) );
				?></label>
			<?php endif; ?>
	<?php endif; ?>
	<?php if ( $native_editor ) : ?>
		<div class="jet-form-builder__number-editor jet-form-builder__number-editor--native">
	<?php endif; ?>
	<input type="number" <?php $this->render_attributes_string(); ?>>
	<?php if ( $native_editor ) : ?>
		</div>
	<?php endif; ?>
	<?php if ( $has_group ) : ?>
			<?php if ( $has_suffix ) : ?>
				<label class="jet-form-builder__number-affix" for="<?php echo esc_attr( $field_id ); ?>" aria-hidden="true"><?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escape before neutralizing shortcode delimiters.
					echo Tools::neutralize_shortcodes( esc_html( $suffix ) );
				?></label>
			<?php endif; ?>
			<?php if ( $inline_suffix ) : ?>
				<label class="jet-form-builder__number-space" for="<?php echo esc_attr( $field_id ); ?>" aria-hidden="true"></label>
			<?php endif; ?>
			<?php if ( $has_format || $has_suffix ) : ?>
				<div class="jet-form-builder__number-stepper" hidden>
					<button type="button" data-jfb-number-step="up" aria-label="<?php esc_attr_e( 'Increase value', 'jet-form-builder' ); ?>" aria-controls="<?php echo esc_attr( $field_id ); ?>"></button>
					<button type="button" data-jfb-number-step="down" aria-label="<?php esc_attr_e( 'Decrease value', 'jet-form-builder' ); ?>" aria-controls="<?php echo esc_attr( $field_id ); ?>"></button>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php do_action( 'jet-form-builder/after-field', $this ); ?>
</div>
<?php
