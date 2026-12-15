<?php
/**
 * The rail's Layout accordion: Lasso's rows, their visibility rules and the phone layout.
 *
 * Lasso's structure and wording (admin/views/settings/display.php 415-498, settings.js 1405-1430): open by
 * default; Columns only for Grid; Card layout hidden for Grid (always stacked); Image position offers the pair
 * that belongs to the orientation; Mobile overflow only for List while phones are being edited. The radios post
 * the desktop layout, so the form works without JavaScript; the script switches the rows to the phone layout
 * when the toolbar's device toggle says Mobile, and writes the phone overrides into the hidden fields below.
 *
 * @package Affibloom
 * @var array{layout: \Affibloom\Domain\Display\Layout, type: \Affibloom\Domain\Display\DisplayType, name: string, columns: int} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Display\Layout;

$affibloom_layout  = $view['layout'];
$affibloom_is_grid = $view['type']->is( DisplayType::grid() );
$affibloom_is_list = $view['type']->is( DisplayType::list() );
$affibloom_phone   = $affibloom_layout->phone();

$affibloom_rows = array(
	'orientation'    => array(
		'label'   => __( 'Card layout', 'affibloom' ),
		'options' => array(
			'stacked'      => __( 'Stacked', 'affibloom' ),
			'side-by-side' => __( 'Side by side', 'affibloom' ),
		),
	),
	'imagePosition'  => array(
		'label'   => __( 'Image position', 'affibloom' ),
		'options' => array(
			'left'   => __( 'Left', 'affibloom' ),
			'right'  => __( 'Right', 'affibloom' ),
			'top'    => __( 'Top', 'affibloom' ),
			'bottom' => __( 'Bottom', 'affibloom' ),
		),
	),
	'align'          => array(
		'label'   => __( 'Text alignment', 'affibloom' ),
		'options' => array(
			'left'   => __( 'Left', 'affibloom' ),
			'center' => __( 'Center', 'affibloom' ),
			'right'  => __( 'Right', 'affibloom' ),
		),
	),
	'buttonAlign'    => array(
		'label'   => __( 'Button alignment', 'affibloom' ),
		'options' => array(
			'spread' => __( 'Spread', 'affibloom' ),
			'left'   => __( 'Left', 'affibloom' ),
			'center' => __( 'Center', 'affibloom' ),
			'right'  => __( 'Right', 'affibloom' ),
		),
	),
	'ctaWidth'       => array(
		'label'   => __( 'Button width', 'affibloom' ),
		'options' => array(
			'hug'  => __( 'Hug', 'affibloom' ),
			'full' => __( 'Full width', 'affibloom' ),
		),
	),
	'mobileOverflow' => array(
		'label'   => __( 'Mobile overflow', 'affibloom' ),
		'options' => array(
			'stack' => __( 'Stack', 'affibloom' ),
			'swipe' => __( 'Swipe row', 'affibloom' ),
		),
	),
	'imageFit'       => array(
		'label'   => __( 'Image fit', 'affibloom' ),
		'options' => array(
			'contain' => __( 'Contain', 'affibloom' ),
			'cover'   => __( 'Fill', 'affibloom' ),
		),
	),
);

// Lasso's summary: "3 col · side by side · image left" (the columns part on Grid only).
$affibloom_summary_parts   = $affibloom_is_grid ? array( sprintf( /* translators: %d: grid columns. */ __( '%d col', 'affibloom' ), $view['columns'] ) ) : array();
$affibloom_summary_parts[] = 'side-by-side' === $affibloom_layout->value( 'orientation' ) ? __( 'side by side', 'affibloom' ) : __( 'stacked', 'affibloom' );
/* translators: %s: image position (left, right, top or bottom). */
$affibloom_summary_parts[] = sprintf( __( 'image %s', 'affibloom' ), $affibloom_layout->value( 'imagePosition' ) );
?>
<details class="affibloom-accordion" data-accordion="layout" open>
	<summary class="affibloom-accordion__toggle">
		<span><?php esc_html_e( 'Layout', 'affibloom' ); ?></span>
		<span class="affibloom-accordion__summary" data-layout-summary
			data-columns-format="<?php echo esc_attr( /* translators: %d: grid columns. */ __( '%d col', 'affibloom' ) ); ?>"
			data-side="<?php esc_attr_e( 'side by side', 'affibloom' ); ?>" data-stacked="<?php esc_attr_e( 'stacked', 'affibloom' ); ?>"
			data-image-format="<?php echo esc_attr( /* translators: %s: image position. */ __( 'image %s', 'affibloom' ) ); ?>">
			<?php echo esc_html( implode( ' · ', $affibloom_summary_parts ) ); ?>
		</span>
	</summary>
	<div class="affibloom-accordion__body" data-layout data-grid="<?php echo $affibloom_is_grid ? '1' : '0'; ?>" data-list="<?php echo $affibloom_is_list ? '1' : '0'; ?>"
		data-desktop-orientation="<?php echo esc_attr( $affibloom_layout->value( 'orientation' ) ); ?>">
		<div class="affibloom-layout-note" data-phone-note hidden>
			<span class="affibloom-layout-note__text" data-phone-note-text
				data-inherit="<?php esc_attr_e( 'Same as desktop', 'affibloom' ); ?>" data-custom="<?php esc_attr_e( 'Custom mobile layout', 'affibloom' ); ?>"></span>
			<?php
			$this->render(
				'admin/partials/help',
				array(
					'id'    => 'affibloom-layout-phone-help',
					'text'  => __( "Changes here apply to phones only and desktop edits won't change them. Settings you haven't changed here follow desktop.", 'affibloom' ),
					'label' => __( 'Mobile layout', 'affibloom' ),
				)
			);
			?>
			<button type="button" class="affibloom-layout-note__reset" data-phone-reset hidden><?php esc_html_e( 'Use desktop layout', 'affibloom' ); ?></button>
		</div>

		<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>[layout][phone_present]" value="1">
		<?php foreach ( Layout::PHONE_KEYS as $affibloom_phone_key ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>[layout][phone][<?php echo esc_attr( $affibloom_phone_key ); ?>]" data-phone-field="<?php echo esc_attr( $affibloom_phone_key ); ?>"
				value="<?php echo esc_attr( $affibloom_phone[ $affibloom_phone_key ] ?? '' ); ?>" <?php disabled( ! isset( $affibloom_phone[ $affibloom_phone_key ] ) ); ?>>
		<?php endforeach; ?>

		<?php if ( $affibloom_is_grid ) : ?>
			<fieldset class="affibloom-stepper-row" data-layout-row="columns">
				<legend class="affibloom-stepper-row__label"><?php esc_html_e( 'Columns', 'affibloom' ); ?></legend>
				<div class="affibloom-options">
					<?php for ( $affibloom_column = 1; $affibloom_column <= 3; $affibloom_column++ ) : ?>
						<label class="affibloom-options__option">
							<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>[columns]" value="<?php echo esc_attr( (string) $affibloom_column ); ?>" data-columns <?php checked( $view['columns'], $affibloom_column ); ?>>
							<span><?php echo esc_html( (string) $affibloom_column ); ?></span>
						</label>
					<?php endfor; ?>
				</div>
			</fieldset>
		<?php endif; ?>

		<?php
		foreach ( $affibloom_rows as $affibloom_key => $affibloom_row ) :
			// A grid card is always stacked, and only List has a mobile overflow (settings.js 1412-1418).
			if ( ( 'orientation' === $affibloom_key && $affibloom_is_grid ) || ( 'mobileOverflow' === $affibloom_key && ! $affibloom_is_list ) ) {
				continue;
			}
			?>
			<fieldset class="affibloom-stepper-row" data-layout-row="<?php echo esc_attr( $affibloom_key ); ?>" <?php echo 'mobileOverflow' === $affibloom_key ? 'hidden' : ''; ?>>
				<legend class="affibloom-stepper-row__label"><?php echo esc_html( $affibloom_row['label'] ); ?></legend>
				<div class="affibloom-options">
					<?php foreach ( $affibloom_row['options'] as $affibloom_value => $affibloom_option_label ) : ?>
						<?php
						// Image position offers the pair that belongs to the orientation; the script swaps the pair.
						$affibloom_pair   = in_array( $affibloom_value, array( 'left', 'right' ), true ) ? 'side-by-side' : 'stacked';
						$affibloom_hidden = 'imagePosition' === $affibloom_key && $affibloom_pair !== $affibloom_layout->value( 'orientation' );
						?>
						<label class="affibloom-options__option" <?php echo 'imagePosition' === $affibloom_key ? 'data-orientation="' . esc_attr( $affibloom_pair ) . '"' : ''; ?> <?php echo $affibloom_hidden ? 'hidden' : ''; ?>>
							<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>[layout][desktop][<?php echo esc_attr( $affibloom_key ); ?>]" value="<?php echo esc_attr( $affibloom_value ); ?>"
								data-layout-field="<?php echo esc_attr( $affibloom_key ); ?>" <?php checked( $affibloom_layout->value( $affibloom_key ), $affibloom_value ); ?>>
							<span><?php echo esc_html( $affibloom_option_label ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
		<?php endforeach; ?>
	</div>
</details>
