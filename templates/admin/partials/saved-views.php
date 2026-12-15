<?php
/**
 * Lasso's saved-view bar (dashboard.php, lasso-dashboard-views-bar): "Saved view", the "All links" pill and one
 * pill per saved view with its ×. Each pill is a real link to the list it names, so it works without JavaScript;
 * the script loads it in place. The pill showing the current list is marked (aria-current), as Lasso marks the
 * active view.
 *
 * @package Affibloom
 * @var array{views: \Affibloom\Domain\Dashboard\SavedViews, term: string, link_kind: \Affibloom\Domain\Product\LinkKind, per_page: int, group: int, filter?: string, placement?: \Affibloom\Domain\Product\Placement, order?: \Affibloom\Domain\Product\ListOrder, group_ids: list<int>} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\TableFilter;
use Affibloom\Interface\Admin\DashboardUrl;

$affibloom_saved_active = null;
$affibloom_placement    = $view['placement'] ?? Placement::Any;
$affibloom_list_order   = $view['order'] ?? new ListOrder();
$affibloom_in_tables    = $view['tables'] ?? TableFilter::Any;
foreach ( $view['views']->all() as $affibloom_saved ) {
	if ( $affibloom_saved->shows( $view['term'], $view['link_kind'], $view['per_page'], $view['group'], $view['filter'] ?? '', $affibloom_placement, $affibloom_list_order, $affibloom_in_tables ) ) {
		$affibloom_saved_active = $affibloom_saved->id;
		break;
	}
}
$affibloom_all_active = null === $affibloom_saved_active && '' === $view['term'] && LinkKind::All === $view['link_kind'] && 0 === $view['group'] && Placement::Any === $affibloom_placement && TableFilter::Any === $affibloom_in_tables && $affibloom_list_order->is_default();
// A view whose group has been deleted shows all groups (F23 edge case 5).
$affibloom_view_group = static fn( int $group ): int => ( $group <= 0 || in_array( $group, $view['group_ids'], true ) ) ? $group : 0;
?>
<div class="affibloom-views" data-views>
	<span class="affibloom-views__label" id="affibloom-views-label"><?php esc_html_e( 'Saved view', 'affibloom' ); ?></span>
	<ul class="affibloom-views__list" aria-labelledby="affibloom-views-label">
		<li class="affibloom-views__item">
			<a class="affibloom-pill" href="<?php echo esc_url( DashboardUrl::to( '', LinkKind::All, 1, ProductService::PER_PAGE_DEFAULT ) ); ?>"
				data-view-s="" data-view-link-type="" data-view-per-page="0" data-view-group="0" data-view-filter="" data-view-placements="" data-view-comparison-table="" data-view-orderby="" data-view-order=""
				<?php echo $affibloom_all_active ? 'aria-current="true"' : ''; ?>><?php esc_html_e( 'All links', 'affibloom' ); ?></a>
		</li>
		<?php
		foreach ( $view['views']->all() as $affibloom_saved ) :
			/* translators: %s: the saved view's name. */
			$affibloom_remove_label = sprintf( __( 'Delete saved view %s', 'affibloom' ), $affibloom_saved->name );
			?>
			<li class="affibloom-views__item">
				<?php $affibloom_pill_url = DashboardUrl::to( $affibloom_saved->term, $affibloom_saved->link_kind, 1, $affibloom_saved->per_page, $affibloom_view_group( $affibloom_saved->group ), 0, null, $affibloom_saved->placement, $affibloom_saved->order, $affibloom_saved->tables ); ?>
				<a class="affibloom-pill" href="<?php echo esc_url( '' === $affibloom_saved->filter ? $affibloom_pill_url : add_query_arg( 'filter', $affibloom_saved->filter, $affibloom_pill_url ) ); ?>"
					data-view-s="<?php echo esc_attr( $affibloom_saved->term ); ?>"
					data-view-link-type="<?php echo esc_attr( $affibloom_saved->link_kind->value ); ?>"
					data-view-per-page="<?php echo esc_attr( (string) $affibloom_saved->per_page ); ?>"
					data-view-group="<?php echo esc_attr( (string) $affibloom_view_group( $affibloom_saved->group ) ); ?>"
					data-view-filter="<?php echo esc_attr( $affibloom_saved->filter ); ?>"
					data-view-placements="<?php echo esc_attr( $affibloom_saved->placement->value ); ?>"
					data-view-comparison-table="<?php echo esc_attr( $affibloom_saved->tables->value ); ?>"
					data-view-orderby="<?php echo esc_attr( $affibloom_saved->order->column ); ?>" data-view-order="<?php echo esc_attr( $affibloom_saved->order->direction ); ?>"
					title="<?php echo esc_attr( $affibloom_saved->name ); ?>"
					<?php echo $affibloom_saved_active === $affibloom_saved->id ? 'aria-current="true"' : ''; ?>><span class="affibloom-pill__text"><?php echo esc_html( $affibloom_saved->name ); ?></span></a>
				<button type="button" class="affibloom-pill__remove" data-affibloom-open="affibloom-view-delete"
					data-view-id="<?php echo esc_attr( $affibloom_saved->id ); ?>" data-view-name="<?php echo esc_attr( $affibloom_saved->name ); ?>"
					aria-haspopup="dialog" aria-label="<?php echo esc_attr( $affibloom_remove_label ); ?>">
					<?php $this->render( 'admin/partials/icon', array( 'name' => 'close' ) ); ?>
				</button>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
