<?php
/**
 * A saved view built from what a caller sent.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Dashboard;

use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;
use Closure;

/**
 * Turns the values of "Save as" (the REST route and the save-view ability) into a SavedView: the text is cleaned, the
 * filters are the ones the list takes, and a Group filter naming a group that is gone becomes "all groups" (F23 edge
 * case 5). The page size is chosen by the caller, because the screen remembers it for the editor and the ability does not.
 *
 * ViewAccess::save (the Extension API) does not use this: the Migrator saves views as they are.
 */
final class SavedViewInput {

	/**
	 * Builds the input reader.
	 *
	 * @param Closure(int): int $choose_group The Group filter to use for a value: 0, -1, or a group's ID while it exists.
	 */
	public function __construct( private Closure $choose_group ) {}

	/**
	 * The view for what was sent. A key not sent is the filter's default; the name is not checked here (SavedViews does).
	 *
	 * @param array<string, mixed> $input    The values: id, name, s, link_type, group, filter, placements, orderby, order and
	 *                                       comparison_table, as the route names them.
	 * @param int                  $per_page The products per page the view keeps, already chosen.
	 */
	public function view( array $input, int $per_page ): SavedView {
		$text   = static fn( string $key ): string => is_scalar( $input[ $key ] ?? null ) ? (string) $input[ $key ] : '';
		$id     = sanitize_key( $text( 'id' ) );
		$filter = $text( 'filter' );

		return new SavedView(
			'' !== $id ? $id : wp_generate_uuid4(),
			sanitize_text_field( $text( 'name' ) ),
			SearchTerm::from_input( sanitize_text_field( $text( 's' ) ) )->text(),
			LinkKind::from_input( $text( 'link_type' ) ),
			$per_page,
			( $this->choose_group )( (int) $text( 'group' ) ),
			$filter,
			Placement::from_input( $text( 'placements' ) ),
			// F19 R10 (Task O8): a view keeps the opportunity count only with the Opportunities tab.
			ListOrder::from_input( $text( 'orderby' ), $text( 'order' ) )->for_tab( $filter ),
			TableFilter::from_input( $text( 'comparison_table' ) )
		);
	}
}
