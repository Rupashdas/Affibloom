<?php
/**
 * One row of the Tables list (F25 R7; Task T1; Lasso's table-row.php): the name (bold) to the builder; each product's
 * name to its page, in table order (a product no longer published is left out, D15), or "No products in this table
 * yet."; the theme; Horizontal (Row) or Vertical (Column); the Locations count (T10); Clone (T11).
 *
 * @package Affibloom
 * @var array{table: \Affibloom\Domain\Table\Table, locations: int} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Admin\ProductScreen;
use Affibloom\Interface\Admin\TablesScreen;

$affibloom_table    = $view['table'];
$affibloom_products = array_values( array_filter( $affibloom_table->product_ids(), static fn( int $id ): bool => 'publish' === get_post_status( $id ) ) );
/* translators: %s: the table's name. */
$affibloom_clone_label = sprintf( __( 'Clone %s', 'affibloom' ), $affibloom_table->name );
?>
<tr data-table-id="<?php echo esc_attr( (string) $affibloom_table->id ); ?>">
	<td class="affibloom-col-name">
		<a class="affibloom-row__name" href="<?php echo esc_url( TablesScreen::table_url( (int) $affibloom_table->id ) ); ?>" title="<?php echo esc_attr( $affibloom_table->name ); ?>"><?php echo esc_html( $affibloom_table->name ); ?></a>
	</td>
	<td class="affibloom-col-products">
		<?php if ( array() === $affibloom_products ) : ?>
			<span class="affibloom-table-products__none" title="<?php esc_attr_e( 'Click the table to add a product', 'affibloom' ); ?>"><?php esc_html_e( 'No products in this table yet.', 'affibloom' ); ?></span>
		<?php else : ?>
			<ul class="affibloom-table-products">
				<?php foreach ( $affibloom_products as $affibloom_product_id ) : ?>
					<li><a href="<?php echo esc_url( ProductScreen::url( $affibloom_product_id ) ); ?>"><?php echo esc_html( wp_specialchars_decode( get_the_title( $affibloom_product_id ), ENT_QUOTES ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</td>
	<td class="affibloom-col-theme"><?php echo esc_html( $affibloom_table->theme ); ?></td>
	<td class="affibloom-col-style"><?php echo esc_html( TableStyle::Row === $affibloom_table->style ? __( 'Horizontal', 'affibloom' ) : __( 'Vertical', 'affibloom' ) ); ?></td>
	<td class="affibloom-col-locations">
		<?php if ( $view['locations'] > 0 ) : ?>
			<?php // R40 (Task T10): a count above 0 opens "Table Locations". ?>
			<?php /* translators: %s: the table's name. */ ?>
			<button type="button" class="affibloom-link-button" data-table-locations="<?php echo esc_attr( (string) $affibloom_table->id ); ?>" aria-haspopup="dialog" aria-label="<?php echo esc_attr( sprintf( __( 'Locations of %s', 'affibloom' ), $affibloom_table->name ) ); ?>"><?php echo esc_html( number_format_i18n( $view['locations'] ) ); ?></button>
		<?php else : ?>
			<?php echo esc_html( number_format_i18n( $view['locations'] ) ); ?>
		<?php endif; ?>
	</td>
	<td class="affibloom-col-clone">
		<?php // R10 (Task T11): Lasso's question, then the copy. ?>
		<button type="button" class="affibloom-icon-button" data-table-clone="<?php echo esc_attr( (string) $affibloom_table->id ); ?>" data-table-name="<?php echo esc_attr( $affibloom_table->name ); ?>" aria-haspopup="dialog" aria-label="<?php echo esc_attr( $affibloom_clone_label ); ?>" title="<?php esc_attr_e( 'Clone', 'affibloom' ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'copy' ) ); ?>
		</button>
	</td>
</tr>
