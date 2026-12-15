<?php
/**
 * A product's custom field rows (F1, Task 14C), in display order: Primary Rating first. Printed by the product page
 * and drawn again by the field routes after an add or a remove.
 *
 * @package Affibloom
 * @var array{product: int, fields: \Affibloom\Domain\Fields\ProductFields, library: \Affibloom\Domain\Fields\FieldLibrary} $view
 */

defined( 'ABSPATH' ) || exit;

foreach ( $view['fields']->all() as $affibloom_row ) {
	$affibloom_field = $view['library']->find( $affibloom_row->field_id );
	if ( null === $affibloom_field ) {
		continue; // A field whose definition is gone (the Fields area can delete one) is not shown.
	}
	$this->render(
		'admin/partials/field-row',
		array(
			'field' => $affibloom_field,
			'row'   => $affibloom_row,
		)
	);
}
