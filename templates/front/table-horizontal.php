<?php
/**
 * A Horizontal comparison table (F25 R46; Task T12; Lasso's displays/table-horizontal.php): `div.row-style.template-1
 * .horizontal-table` > `table.affibloom-table[.hide-column-headers]`; with Show Headers a header row of field names; a
 * row per product, a `td.td-template-1 > div.cell` per field group, the badge in the first, then `ul.field-group` with
 * a `li` per field; then the phone cards (T14).
 *
 * @package Affibloom
 * @var \Affibloom\Application\Shortcode\TableReaderView $table
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="row-style template-1 horizontal-table">
	<table class="affibloom-table<?php echo $table->show_headers ? '' : ' hide-column-headers'; ?>">
		<?php if ( $table->show_headers ) : ?>
			<thead>
				<tr>
					<?php foreach ( $table->headers as $affibloom_header ) : ?>
						<th scope="col"><span><?php echo esc_html( $affibloom_header ); ?></span></th>
					<?php endforeach; ?>
				</tr>
			</thead>
		<?php endif; ?>
		<tbody>
			<?php foreach ( $table->rows as $affibloom_row ) : ?>
				<tr>
					<?php foreach ( $affibloom_row['cells'] as $affibloom_at => $affibloom_cells ) : ?>
						<td class="td-template-1">
							<div class="cell">
								<?php if ( 0 === $affibloom_at && '' !== $affibloom_row['badge'] ) : ?>
									<div class="badge-text-wrapper">
										<span class="badge-text"><?php echo wp_kses_post( $affibloom_row['badge'] ); ?></span>
									</div>
								<?php endif; ?>
								<ul class="field-group">
									<?php foreach ( $affibloom_cells as $affibloom_cell ) : ?>
										<li><?php require __DIR__ . '/partials/table-field.php'; ?></li>
									<?php endforeach; ?>
								</ul>
							</div>
						</td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
<?php require __DIR__ . '/table-mobile.php'; ?>
