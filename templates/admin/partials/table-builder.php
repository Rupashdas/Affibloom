<?php
/**
 * The table builder's canvas (F25 R16, R21, R25, R33, R34, D5; Tasks T3-T9; Lasso's table-comparision.php; deviation
 * 151). Every write answers with this partial, so the canvas never drifts from the store.
 *
 * A grid whose every cell is placed by row and column (inline `grid-row` / `grid-column`), so table-builder-drag.js
 * can move a whole product or a whole row (column) under the pointer by placing its cells again:
 * - Vertical: a gutter column of row handles, then a column per product; the first row holds the products' header
 *   cells, then a row per field group.
 * - Horizontal: a row of column handles, then a row per product; the first column holds the header cells, then a
 *   column per field group.
 * A header cell holds the product's grip, its name (which selects it), Add field and Remove, its badge (drawn with its
 * icon) and the heading group's fields; a cell holds its group's field cards (table-cell.php) or, in an empty group,
 * "Click to add a Field". Without products, Lasso's empty state with its two ways to start.
 *
 * @package Affibloom
 * @var array{table: \Affibloom\Domain\Table\Table, fields: array<int, \Affibloom\Domain\Fields\Field>, names: array<int, string>, amazon: array<int, string>, icons?: array<string, string>} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Icons\IconText;
use Affibloom\Domain\Table\TableStyle;

$affibloom_table      = $view['table'];
$affibloom_horizontal = TableStyle::Row === $affibloom_table->style;
$affibloom_icons      = $view['icons'] ?? array();
$affibloom_groups     = $affibloom_table->groups;
$affibloom_body       = array_slice( $affibloom_groups, 1 );
$affibloom_count      = count( $affibloom_table->products );
$affibloom_tracks     = $affibloom_horizontal ? count( $affibloom_body ) : $affibloom_count;
$affibloom_names_of   = static function ( array $affibloom_group ) use ( $view ): string {
	$named = array();
	foreach ( $affibloom_group['fields'] as $field_id ) {
		if ( isset( $view['fields'][ $field_id ] ) ) {
			$named[] = $view['fields'][ $field_id ]->name;
		}
	}
	return implode( ', ', $named );
};
// A cell's place: Vertical puts products across and groups down, after the gutter; Horizontal the other way.
$affibloom_place = static function ( int $affibloom_product_at, int $affibloom_group_at ) use ( $affibloom_horizontal ): string {
	$row    = $affibloom_horizontal ? $affibloom_product_at + 2 : $affibloom_group_at + 1;
	$column = $affibloom_horizontal ? $affibloom_group_at + 1 : $affibloom_product_at + 2;
	return 'grid-row: ' . $row . '; grid-column: ' . $column . ';';
};
?>
<div class="affibloom-table-builder affibloom-table-builder--<?php echo esc_attr( $affibloom_table->style->value ); ?> affibloom-table-theme--<?php echo esc_attr( strtolower( $affibloom_table->theme ) ); ?>"
	data-table-style="<?php echo esc_attr( $affibloom_table->style->value ); ?>">
	<?php if ( 0 === $affibloom_count ) : ?>
		<div class="affibloom-card affibloom-empty affibloom-table-empty">
			<span class="affibloom-chip"><?php $this->render( 'admin/partials/icon', array( 'name' => $affibloom_horizontal ? 'table-rows' : 'table-columns' ) ); ?></span>
			<p class="affibloom-empty__message"><?php esc_html_e( 'Add a Product or Group to get started.', 'affibloom' ); ?></p>
			<?php if ( null !== $affibloom_table->id ) : ?>
				<p class="affibloom-table-empty__actions">
					<button type="button" class="affibloom-button affibloom-button--primary" data-table-action="add-product" aria-haspopup="dialog">
						<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
						<span><?php esc_html_e( 'Add Product', 'affibloom' ); ?></span>
					</button>
					<button type="button" class="affibloom-button affibloom-button--secondary" data-table-action="add-group" aria-haspopup="dialog">
						<?php $this->render( 'admin/partials/icon', array( 'name' => 'layers' ) ); ?>
						<span><?php esc_html_e( 'Add Group', 'affibloom' ); ?></span>
					</button>
				</p>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<div class="affibloom-table-grid-scroll" data-table-scroll>
			<div class="affibloom-table-grid affibloom-table-grid--<?php echo esc_attr( $affibloom_table->style->value ); ?><?php echo $affibloom_tracks > 5 ? ' affibloom-table-grid--wide' : ''; ?>" data-table-grid
				style="--affibloom-table-tracks: <?php echo (int) max( 1, $affibloom_tracks ); ?>;">
				<div class="affibloom-table-cell affibloom-table-cell--corner" style="grid-row: 1; grid-column: 1;" aria-hidden="true"></div>
				<?php foreach ( $affibloom_body as $affibloom_at => $affibloom_group ) : ?>
					<?php
					$affibloom_group_at = $affibloom_at + 1;
					$affibloom_fields   = $affibloom_names_of( $affibloom_group );
					/* translators: %s: the fields of the row or column, e.g. "Product name, Price". */
					$affibloom_line = $affibloom_horizontal ? __( 'Column: %s', 'affibloom' ) : __( 'Row: %s', 'affibloom' );
					$affibloom_what = sprintf( $affibloom_line, '' !== $affibloom_fields ? $affibloom_fields : __( 'empty', 'affibloom' ) );
					?>
					<div class="affibloom-table-cell affibloom-table-cell--gutter" data-table-kind="gutter" data-table-group="<?php echo esc_attr( (string) $affibloom_group['id'] ); ?>"
						data-group-at="<?php echo (int) $affibloom_group_at; ?>" data-line-name="<?php echo esc_attr( $affibloom_what ); ?>"
						style="<?php echo esc_attr( $affibloom_horizontal ? 'grid-row: 1; grid-column: ' . ( $affibloom_group_at + 1 ) . ';' : 'grid-row: ' . ( $affibloom_group_at + 1 ) . '; grid-column: 1;' ); ?>">
						<button type="button" id="affibloom-grip-group-<?php echo esc_attr( (string) $affibloom_group['id'] ); ?>" class="affibloom-table-grip" data-table-drag="group"
							<?php /* translators: %s: the row or column, e.g. "Row: Price". */ ?>
							aria-label="<?php echo esc_attr( sprintf( __( 'Move %s', 'affibloom' ), $affibloom_what ) ); ?>" aria-describedby="affibloom-table-drag-help">
							<?php $this->render( 'admin/partials/icon', array( 'name' => 'grip' ) ); ?>
						</button>
						<button type="button" class="affibloom-table-gutter__remove" data-table-remove-row
							<?php /* translators: %s: the row or column. */ ?>
							aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s', 'affibloom' ), $affibloom_what ) ); ?>" title="<?php echo esc_attr( $affibloom_horizontal ? __( 'Remove this column', 'affibloom' ) : __( 'Remove this row', 'affibloom' ) ); ?>">
							<?php $this->render( 'admin/partials/icon', array( 'name' => 'trash' ) ); ?>
						</button>
					</div>
				<?php endforeach; ?>
				<?php foreach ( $affibloom_table->products as $affibloom_product_at => $affibloom_product ) : ?>
					<?php
					$affibloom_name  = $view['names'][ $affibloom_product->id ] ?? '';
					$affibloom_badge = IconText::split( $affibloom_product->badge );
					$affibloom_cell  = array(
						'fields'  => $view['fields'],
						'values'  => $affibloom_table->values[ $affibloom_product->id ] ?? array(),
						'product' => $affibloom_product->id,
						'amazon'  => $view['amazon'][ $affibloom_product->id ] ?? null,
						'icons'   => $affibloom_icons,
					);
					?>
					<div class="affibloom-table-cell affibloom-table-cell--head" data-table-kind="head" data-table-product="<?php echo esc_attr( (string) $affibloom_product->id ); ?>"
						data-product-at="<?php echo (int) $affibloom_product_at; ?>" data-table-group="<?php echo esc_attr( (string) ( $affibloom_groups[0]['id'] ?? '' ) ); ?>" data-group-at="0"
						data-product-name="<?php echo esc_attr( $affibloom_name ); ?>" data-badge="<?php echo esc_attr( $affibloom_product->badge ); ?>" style="<?php echo esc_attr( $affibloom_place( $affibloom_product_at, 0 ) ); ?>">
						<div class="affibloom-table-cell__bar">
							<button type="button" id="affibloom-grip-product-<?php echo esc_attr( (string) $affibloom_product->id ); ?>" class="affibloom-table-grip" data-table-drag="product"
								<?php /* translators: %s: the product's name. */ ?>
								aria-label="<?php echo esc_attr( sprintf( __( 'Move %s', 'affibloom' ), $affibloom_name ) ); ?>" aria-describedby="affibloom-table-drag-help">
								<?php $this->render( 'admin/partials/icon', array( 'name' => 'grip' ) ); ?>
							</button>
							<button type="button" class="affibloom-table-cell__name" data-table-select="product" title="<?php echo esc_attr( $affibloom_name ); ?>"><?php echo esc_html( $affibloom_name ); ?></button>
							<button type="button" class="affibloom-icon-button" data-table-add-field aria-haspopup="dialog" title="<?php esc_attr_e( 'Add field', 'affibloom' ); ?>" aria-label="<?php esc_attr_e( 'Add field', 'affibloom' ); ?>">
								<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
							</button>
							<button type="button" class="affibloom-icon-button affibloom-icon-button--danger" data-table-remove title="<?php esc_attr_e( 'Remove this product', 'affibloom' ); ?>"
								<?php /* translators: %s: the product's name. */ ?>
								aria-label="<?php echo esc_attr( sprintf( __( 'Remove "%s"', 'affibloom' ), $affibloom_name ) ); ?>">
								<?php $this->render( 'admin/partials/icon', array( 'name' => 'trash' ) ); ?>
							</button>
						</div>
						<?php // R21: the badge, drawn as readers see it; it opens the inspector's badge editor (icon and words). ?>
						<button type="button" id="affibloom-badge-<?php echo esc_attr( (string) $affibloom_product->id ); ?>" class="affibloom-table-badge<?php echo '' === $affibloom_product->badge ? ' affibloom-table-badge--none' : ''; ?>" data-table-badge-edit
							<?php /* translators: %s: the product's name. */ ?>
							aria-label="<?php echo esc_attr( sprintf( __( 'Badge of %s', 'affibloom' ), $affibloom_name ) ); ?>">
							<?php if ( '' === $affibloom_product->badge ) : ?>
								<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
								<span><?php esc_html_e( 'Badge', 'affibloom' ); ?></span>
							<?php else : ?>
								<?php
								$this->render(
									'admin/partials/table-icon-text',
									array(
										'text'  => $affibloom_badge,
										'raw'   => $affibloom_product->badge,
										'icons' => $affibloom_icons,
									)
								);
								?>
							<?php endif; ?>
						</button>
						<div class="affibloom-table-cell__fields" data-table-fields>
							<?php $this->render( 'admin/partials/table-cell', $affibloom_cell + array( 'order' => $affibloom_groups[0]['fields'] ?? array() ) ); ?>
						</div>
					</div>
					<?php foreach ( $affibloom_body as $affibloom_at => $affibloom_group ) : ?>
						<div class="affibloom-table-cell" data-table-kind="cell" data-table-product="<?php echo esc_attr( (string) $affibloom_product->id ); ?>" data-product-at="<?php echo (int) $affibloom_product_at; ?>"
							data-table-group="<?php echo esc_attr( (string) $affibloom_group['id'] ); ?>" data-group-at="<?php echo (int) ( $affibloom_at + 1 ); ?>" style="<?php echo esc_attr( $affibloom_place( $affibloom_product_at, $affibloom_at + 1 ) ); ?>">
							<div class="affibloom-table-cell__fields" data-table-fields>
								<?php if ( array() === $affibloom_group['fields'] ) : ?>
									<?php // R25: an empty row or column, every cell offering its first field. ?>
									<button type="button" class="affibloom-table-cell__empty" data-table-add-field aria-haspopup="dialog"><?php esc_html_e( 'Click to add a Field', 'affibloom' ); ?></button>
								<?php else : ?>
									<?php $this->render( 'admin/partials/table-cell', $affibloom_cell + array( 'order' => $affibloom_group['fields'] ) ); ?>
								<?php endif; ?>
							</div>
							<?php if ( array() !== $affibloom_group['fields'] ) : ?>
								<button type="button" class="affibloom-table-cell__add" data-table-add-field aria-haspopup="dialog">
									<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
									<span><?php esc_html_e( 'Field', 'affibloom' ); ?></span>
								</button>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>
</div>
