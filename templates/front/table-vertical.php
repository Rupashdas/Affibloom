<?php
/**
 * A Vertical comparison table (F25 R45; Task T13; Lasso's displays/table-vertical.php): `div.table-vertical
 * .table-vertical-desktop.template-1[.include-badge][.table-vertical-scroll]` > `table.affibloom-table.table-borderless
 * .table-title`; a row per field, a `td.text-center.field.field-group-detail` per product, `100/n %` wide up to four
 * products (past four no width, and the row scrolls); the first row's cells start with the badge (or a space); a cell
 * after a badged one has no left border; then the phone cards (T14).
 *
 * @package Affibloom
 * @var \Affibloom\Application\Shortcode\TableReaderView $table
 */

defined( 'ABSPATH' ) || exit;

$affibloom_vertical_count  = count( $table->rows );
$affibloom_vertical_scroll = $affibloom_vertical_count > 4;
$affibloom_vertical_width  = $affibloom_vertical_scroll ? '' : (string) round( 100 / max( 1, $affibloom_vertical_count ), 2 );
$affibloom_vertical_badged = array() !== array_filter( array_column( $table->rows, 'badge' ), static fn( string $badge ): bool => '' !== $badge );
$affibloom_vertical_lines  = count( $table->rows[0]['cells'] ?? array() );
?>
<div class="table-vertical table-vertical-desktop template-1<?php echo $affibloom_vertical_badged ? ' include-badge' : ''; ?><?php echo $affibloom_vertical_scroll ? ' table-vertical-scroll' : ''; ?>">
	<table class="affibloom-table table-borderless table-title">
		<tbody>
			<?php for ( $affibloom_vertical_line = 0; $affibloom_vertical_line < $affibloom_vertical_lines; $affibloom_vertical_line++ ) : ?>
				<tr>
					<?php $affibloom_vertical_after_badge = false; ?>
					<?php foreach ( $table->rows as $affibloom_row ) : ?>
						<td class="text-center field field-group-detail"<?php if ( '' !== $affibloom_vertical_width ) : ?> style="width: <?php echo esc_attr( $affibloom_vertical_width ); ?>%"<?php endif; ?>>
							<div class="cell<?php echo '' !== $affibloom_row['badge'] ? ' has-badge-text' : ''; ?><?php echo $affibloom_vertical_after_badge ? ' no-border-left' : ''; ?>">
								<?php if ( 0 === $affibloom_vertical_line ) : ?>
									<div class="badge-text-wrapper">
										<span class="badge-text"><?php echo '' === $affibloom_row['badge'] ? '&nbsp;' : wp_kses_post( $affibloom_row['badge'] ); ?></span>
									</div>
								<?php endif; ?>
								<div class="cell-content">
									<?php
									foreach ( $affibloom_row['cells'][ $affibloom_vertical_line ] ?? array() as $affibloom_cell ) {
										require __DIR__ . '/partials/table-field.php';
									}
									?>
								</div>
							</div>
						</td>
						<?php $affibloom_vertical_after_badge = '' !== $affibloom_row['badge']; ?>
					<?php endforeach; ?>
				</tr>
			<?php endfor; ?>
		</tbody>
	</table>
</div>
<?php require __DIR__ . '/table-mobile.php'; ?>
