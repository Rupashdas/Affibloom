<?php
/**
 * The rail's "Layout & spacing" panel: density presets, elements, spacing, typography and image height.
 *
 * Lasso's structure and wording (admin/views/settings/display.php 349-584): the density chips with their hint,
 * then accordions with a summary on the right: Elements, Layout, Spacing, Typography and Image.
 * Every control also works without JavaScript; the script only keeps the chips, steppers and summaries in step.
 *
 * @package Affibloom
 * @var array{config: \Affibloom\Domain\Display\DisplayConfig, type: \Affibloom\Domain\Display\DisplayType, name: string, columns: int, disclosure: bool, mirror: string} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Display\Density;
use Affibloom\Domain\Display\Elements;

$affibloom_density  = $view['config']->density();
$affibloom_elements = $view['config']->elements();
$affibloom_preset   = $affibloom_density->preset_name();

$affibloom_hints          = array(
	'compact'  => __( 'Tighter card spacing.', 'affibloom' ),
	'balanced' => __( 'Balanced is the default spacing preset.', 'affibloom' ),
	'spacious' => __( 'More open card spacing.', 'affibloom' ),
	'custom'   => __( 'Custom spacing — stepper edits will keep this preset.', 'affibloom' ),
);
$affibloom_chips          = array(
	'compact'  => __( 'Compact', 'affibloom' ),
	'balanced' => __( 'Balanced', 'affibloom' ),
	'spacious' => __( 'Spacious', 'affibloom' ),
);
$affibloom_element_labels = array(
	'badge'     => __( 'Badge', 'affibloom' ),
	'image'     => __( 'Image', 'affibloom' ),
	'title'     => __( 'Title', 'affibloom' ),
	'price'     => __( 'Price', 'affibloom' ),
	'prime'     => __( 'Prime badge', 'affibloom' ),
	'desc'      => __( 'Description', 'affibloom' ),
	'proscons'  => __( 'Pros & cons', 'affibloom' ),
	'primary'   => __( 'Primary button', 'affibloom' ),
	'secondary' => __( 'Secondary button', 'affibloom' ),
	'timestamp' => __( 'Timestamp', 'affibloom' ),
);
$affibloom_groups         = array(
	'spacing'    => array(
		'title'    => __( 'Spacing', 'affibloom' ),
		/* translators: 1: gap between cards, 2: card padding, both in pixels. */
		'summary'  => sprintf( __( '%1$d / %2$d px', 'affibloom' ), $affibloom_density->value( 'gap' ), $affibloom_density->value( 'padding' ) ),
		/* translators: 1: gap between cards, 2: card padding, both in pixels. */
		'format'   => __( '%1$d / %2$d px', 'affibloom' ),
		'fields'   => 'gap,padding',
		'controls' => array(
			'gap'          => __( 'Gap between cards', 'affibloom' ),
			'padding'      => __( 'Card padding', 'affibloom' ),
			'spaceBetween' => __( 'Space between elements', 'affibloom' ),
		),
	),
	'typography' => array(
		'title'    => __( 'Typography', 'affibloom' ),
		/* translators: %d: title size in pixels. */
		'summary'  => sprintf( __( '%d px title', 'affibloom' ), $affibloom_density->value( 'titleSize' ) ),
		/* translators: %d: title size in pixels. */
		'format'   => __( '%d px title', 'affibloom' ),
		'fields'   => 'titleSize',
		'controls' => array(
			'titleSize'  => __( 'Title size', 'affibloom' ),
			'titleLines' => __( 'Title lines', 'affibloom' ),
			'descSize'   => __( 'Description size', 'affibloom' ),
			'descLines'  => __( 'Description lines', 'affibloom' ),
			'priceSize'  => __( 'Price size', 'affibloom' ),
			'buttonSize' => __( 'Button size', 'affibloom' ),
		),
	),
	'image'      => array(
		'title'    => __( 'Image', 'affibloom' ),
		/* translators: %d: image height in pixels. */
		'summary'  => sprintf( __( '%d px', 'affibloom' ), $affibloom_density->value( 'imageHeight' ) ),
		/* translators: %d: image height in pixels. */
		'format'   => __( '%d px', 'affibloom' ),
		'fields'   => 'imageHeight',
		'controls' => array(
			'imageHeight' => __( 'Image height', 'affibloom' ),
		),
	),
);
?>
<fieldset class="affibloom-density" data-presets="<?php echo esc_attr( (string) wp_json_encode( Density::PRESETS ) ); ?>"
	data-hints="<?php echo esc_attr( (string) wp_json_encode( $affibloom_hints ) ); ?>">
	<legend class="affibloom-density__label"><?php esc_html_e( 'Density', 'affibloom' ); ?></legend>
	<p class="affibloom-rail-hint"><?php esc_html_e( 'Spacing presets apply to the selected display type (Single, Grid, or List).', 'affibloom' ); ?></p>
	<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>[density][base]" value="<?php echo esc_attr( isset( Density::PRESETS[ $affibloom_preset ] ) ? $affibloom_preset : '' ); ?>" data-density-base>
	<div class="affibloom-chips">
		<?php foreach ( $affibloom_chips as $affibloom_chip_key => $affibloom_chip_label ) : ?>
			<label class="affibloom-chip-option">
				<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>[density][preset]" value="<?php echo esc_attr( $affibloom_chip_key ); ?>" <?php checked( $affibloom_preset, $affibloom_chip_key ); ?>>
				<span class="affibloom-chip-option__bars affibloom-chip-option__bars--<?php echo esc_attr( $affibloom_chip_key ); ?>" aria-hidden="true"><span></span><span></span><span></span></span>
				<span class="affibloom-chip-option__name"><?php echo esc_html( $affibloom_chip_label ); ?></span>
			</label>
		<?php endforeach; ?>
	</div>
	<p class="affibloom-rail-hint affibloom-density__hint" data-density-hint><?php echo esc_html( $affibloom_hints[ $affibloom_preset ] ?? $affibloom_hints['custom'] ); ?></p>
</fieldset>

<?php $affibloom_total = count( Elements::KEYS ) + ( '' === $view['mirror'] ? 0 : 1 ); // A type without a Disclosure row has a mirror of ''. ?>
<details class="affibloom-accordion" data-accordion="elements">
	<summary class="affibloom-accordion__toggle">
		<span><?php esc_html_e( 'Elements', 'affibloom' ); ?></span>
		<span class="affibloom-accordion__summary" data-elements-summary data-total="<?php echo esc_attr( (string) $affibloom_total ); ?>"
			<?php /* translators: 1: visible element count, 2: total element count. */ ?>
			data-format="<?php echo esc_attr( __( '%1$d of %2$d visible', 'affibloom' ) ); ?>">
			<?php
			/* translators: 1: visible element count, 2: total element count. */
			echo esc_html( sprintf( __( '%1$d of %2$d visible', 'affibloom' ), $affibloom_elements->shown() + ( $view['disclosure'] ? 1 : 0 ), $affibloom_total ) );
			?>
		</span>
	</summary>
	<div class="affibloom-accordion__body">
		<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>[elements_present]" value="1">
		<?php foreach ( Elements::KEYS as $affibloom_element ) : ?>
			<?php $affibloom_element_id = 'affibloom-display-element-' . $affibloom_element; ?>
			<?php if ( 'timestamp' === $affibloom_element && '' !== $view['mirror'] ) : ?>
				<?php
				// Lasso's eleventh row, between Secondary button and Timestamp. It is not an element flag: it shows
				// and changes the disclosure setting of this type, which the Disclosure & behavior toggle posts. The
				// script switches it on and keeps the two in step; without the script it shows the value only.
				?>
				<div class="affibloom-toggle-row">
					<span class="affibloom-toggle">
						<input type="checkbox" class="affibloom-toggle__input" role="switch" id="affibloom-display-element-disclosure"
							data-element data-mirror="<?php echo esc_attr( $view['mirror'] ); ?>" <?php checked( $view['disclosure'] ); ?> disabled>
						<span class="affibloom-toggle__track" aria-hidden="true"></span>
					</span>
					<label class="affibloom-toggle-row__label" for="affibloom-display-element-disclosure"><?php esc_html_e( 'Disclosure', 'affibloom' ); ?></label>
				</div>
			<?php endif; ?>
			<div class="affibloom-toggle-row">
				<span class="affibloom-toggle">
					<input type="checkbox" class="affibloom-toggle__input" role="switch" id="<?php echo esc_attr( $affibloom_element_id ); ?>"
						name="<?php echo esc_attr( $view['name'] ); ?>[elements][<?php echo esc_attr( $affibloom_element ); ?>]" value="1" data-element <?php checked( $affibloom_elements->visible( $affibloom_element ) ); ?>>
					<span class="affibloom-toggle__track" aria-hidden="true"></span>
				</span>
				<label class="affibloom-toggle-row__label" for="<?php echo esc_attr( $affibloom_element_id ); ?>"><?php echo esc_html( $affibloom_element_labels[ $affibloom_element ] ); ?></label>
			</div>
		<?php endforeach; ?>
	</div>
</details>

<?php
$this->render(
	'admin/partials/display-layout-accordion',
	array(
		'layout'  => $view['config']->layout(),
		'type'    => $view['type'],
		'name'    => $view['name'],
		'columns' => $view['columns'],
	)
);
?>

<?php foreach ( $affibloom_groups as $affibloom_group_key => $affibloom_group ) : ?>
	<details class="affibloom-accordion" data-accordion="<?php echo esc_attr( $affibloom_group_key ); ?>">
		<summary class="affibloom-accordion__toggle">
			<span><?php echo esc_html( $affibloom_group['title'] ); ?></span>
			<span class="affibloom-accordion__summary" data-group-summary="<?php echo esc_attr( $affibloom_group['fields'] ); ?>"
				data-format="<?php echo esc_attr( $affibloom_group['format'] ); ?>"><?php echo esc_html( $affibloom_group['summary'] ); ?></span>
		</summary>
		<div class="affibloom-accordion__body">
			<?php
			foreach ( $affibloom_group['controls'] as $affibloom_field => $affibloom_control_label ) :
				$affibloom_value    = $affibloom_density->value( $affibloom_field );
				$affibloom_label_id = 'affibloom-density-' . $affibloom_field . '-label';
				?>
				<?php if ( in_array( $affibloom_field, Density::LINE_KEYS, true ) ) : ?>
					<fieldset class="affibloom-stepper-row">
						<legend class="affibloom-stepper-row__label"><?php echo esc_html( $affibloom_control_label ); ?></legend>
						<div class="affibloom-options">
							<?php foreach ( Density::LINE_OPTIONS as $affibloom_option ) : ?>
								<label class="affibloom-options__option">
									<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>[density][values][<?php echo esc_attr( $affibloom_field ); ?>]" value="<?php echo esc_attr( (string) $affibloom_option ); ?>"
										data-density-field="<?php echo esc_attr( $affibloom_field ); ?>" <?php checked( $affibloom_value, $affibloom_option ); ?>>
									<span><?php echo esc_html( 0 === $affibloom_option ? __( 'All', 'affibloom' ) : (string) $affibloom_option ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
				<?php else : ?>
					<?php $affibloom_limits = Density::LIMITS[ $affibloom_field ]; ?>
					<div class="affibloom-stepper-row">
						<span class="affibloom-stepper-row__label" id="<?php echo esc_attr( $affibloom_label_id ); ?>"><?php echo esc_html( $affibloom_control_label ); ?></span>
						<div class="affibloom-stepper" data-density-field="<?php echo esc_attr( $affibloom_field ); ?>"
							data-min="<?php echo esc_attr( (string) $affibloom_limits['min'] ); ?>" data-max="<?php echo esc_attr( (string) $affibloom_limits['max'] ); ?>" data-step="<?php echo esc_attr( (string) $affibloom_limits['step'] ); ?>">
							<button type="button" class="affibloom-stepper__button" data-step-dir="-1"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: control label. */ __( 'Decrease %s', 'affibloom' ), $affibloom_control_label ) ); ?>">&minus;</button>
							<output class="affibloom-stepper__value" aria-labelledby="<?php echo esc_attr( $affibloom_label_id ); ?>" aria-live="polite"><?php echo esc_html( (string) $affibloom_value ); ?></output>
							<button type="button" class="affibloom-stepper__button" data-step-dir="1"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: control label. */ __( 'Increase %s', 'affibloom' ), $affibloom_control_label ) ); ?>">+</button>
							<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>[density][values][<?php echo esc_attr( $affibloom_field ); ?>]" value="<?php echo esc_attr( (string) $affibloom_value ); ?>">
						</div>
					</div>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
	</details>
<?php endforeach; ?>
