<?php
/**
 * A comparison table's phone cards (F25 R47, R53; Task T14; Lasso's displays/table-mobile.php): `div.table-vertical
 * .table-vertical-mobile.tb-vt.tb-vt-mb.template-1`, a `div.mobile-box` per product (its badge first when it has one),
 * then a `div.mobile-item-child.mb-i-chl.field` per field in the layout's order. table.css shows the cards and hides
 * the desktop table at 767px and narrower.
 *
 * @package Affibloom
 * @var \Affibloom\Application\Shortcode\TableReaderView $table
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="table-vertical table-vertical-mobile tb-vt tb-vt-mb template-1" style="box-shadow: none !important;">
	<?php foreach ( $table->rows as $affibloom_mobile_row ) : ?>
		<div class="mobile-box<?php echo '' !== $affibloom_mobile_row['badge'] ? ' has-badge-mobile has-bm' : ''; ?>">
			<?php if ( '' !== $affibloom_mobile_row['badge'] ) : ?>
				<div class="badge"><?php echo wp_kses_post( $affibloom_mobile_row['badge'] ); ?></div>
			<?php endif; ?>
			<div class="mobile-item-wrapper mb-i-wp">
				<?php foreach ( $affibloom_mobile_row['cells'] as $affibloom_mobile_cells ) : ?>
					<?php foreach ( $affibloom_mobile_cells as $affibloom_cell ) : ?>
						<div class="mobile-item-child mb-i-chl field">
							<?php require __DIR__ . '/partials/table-field.php'; ?>
						</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endforeach; ?>
</div>
