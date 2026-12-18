<?php
/**
 * The comparison tables as plain data.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Tables;

use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TablePage;
use Closure;

/**
 * What the Tables screen's list, the table builder and the Table Locations dialog show, as plain data (Phase A, Task
 * AG12): the REST routes and the AI agents' abilities both read tables through it. A post the reader may not see keeps
 * its place in Table Locations (so counts and paging stay right) but loses its title and addresses.
 */
final class TableData {

	/**
	 * Builds the reader.
	 *
	 * @param TableService            $tables   The tables.
	 * @param Closure(int): bool|null $can_read Whether the reader may read a post: the one rule HostAccess holds. Null: every post is shown.
	 * @param Closure(int): bool|null $can_edit Whether the reader may edit a post. Null: WordPress decides when it makes the edit link.
	 */
	public function __construct( private TableService $tables, private ?Closure $can_read = null, private ?Closure $can_edit = null ) {}

	/**
	 * One page of the list, oldest first, searched by name.
	 *
	 * @param SearchTerm $term     What was typed.
	 * @param int        $page     The page, from 1.
	 * @param int        $per_page Tables a page.
	 * @return array{items: list<array{id: int, title: string, style: string, theme: string, product_count: int, locations: int}>, total: int, page: int, per_page: int, pages: int}
	 */
	public function list( SearchTerm $term, int $page, int $per_page = TablePage::PER_PAGE ): array {
		$found     = $this->tables->list( $term, $page, $per_page );
		$locations = $this->tables->locations( $found );

		return array(
			'items'    => array_map(
				static fn( Table $table ): array => array(
					'id'            => (int) $table->id,
					'title'         => wp_specialchars_decode( $table->name, ENT_QUOTES ),
					'style'         => $table->style->value,
					'theme'         => $table->theme,
					'product_count' => count( $table->products ),
					'locations'     => $locations[ (int) $table->id ] ?? 0,
				),
				$found->items
			),
			'total'    => $found->total,
			'page'     => $found->current(),
			'per_page' => $found->per_page,
			'pages'    => $found->pages(),
		);
	}

	/**
	 * The tables that show a field, oldest first, each as its id and title: what `delete-field` lists when it refuses.
	 *
	 * @param int $field The field.
	 * @return list<array{id: int, title: string}>
	 */
	public function using_field( int $field ): array {
		$using = array();
		$page  = 1;
		do {
			$found = $this->tables->list( SearchTerm::from_input( '' ), $page, 50 );
			foreach ( $found->items as $table ) {
				if ( in_array( $field, $table->field_ids(), true ) ) {
					$using[] = array(
						'id'    => (int) $table->id,
						'title' => wp_specialchars_decode( $table->name, ENT_QUOTES ),
					);
				}
			}
			++$page;
		} while ( $page <= $found->pages() );

		return $using;
	}

	/**
	 * One table as the builder holds it: its settings and revision, its products (name, badge, the live price of an
	 * Amazon product), its rows (the first holds the product header's fields, the rest the table's rows or columns, each
	 * with the fields it shows) and every cell's value by product then field. A button's cell answers its text in
	 * `values` and its text and address in `buttons`.
	 *
	 * @param int $id The table.
	 * @return array{id: int, title: string, style: string, theme: string, show_headers: bool, show_field_name: bool, revision: int, products: list<array{id: int, name: string, badge: string, amazon_price: string}>, rows: list<array{id: string, fields: list<array{id: int, name: string, kind: string}>}>, values: array<int, array<int, string>>, buttons: array<int, array<int, array{button_text: string, url: string}>>}|null
	 */
	public function of( int $id ): ?array {
		$table = $this->tables->get( $id );
		if ( null === $table ) {
			return null;
		}
		$view     = $this->tables->builder( $table );
		$products = array();
		foreach ( $table->products as $product ) {
			$products[] = array(
				'id'           => $product->id,
				'name'         => wp_specialchars_decode( $view['names'][ $product->id ] ?? '', ENT_QUOTES ),
				'badge'        => $product->badge,
				'amazon_price' => $view['amazon'][ $product->id ] ?? '',
			);
		}
		$rows = array();
		foreach ( $table->groups as $group ) {
			$fields = array();
			foreach ( $group['fields'] as $field ) {
				$fields[] = array(
					'id'   => $field,
					'name' => $view['fields'][ $field ]->name ?? '',
					'kind' => isset( $view['fields'][ $field ] ) ? $view['fields'][ $field ]->type->value : '',
				);
			}
			$rows[] = array(
				'id'     => (string) $group['id'],
				'fields' => $fields,
			);
		}
		$values  = array();
		$buttons = array();
		foreach ( $table->values as $product => $cells ) {
			foreach ( $cells as $field => $value ) {
				$value = (string) $value;
				if ( isset( $view['fields'][ $field ] ) && FieldType::Button === $view['fields'][ $field ]->type ) {
					$button                        = self::button( $value );
					$buttons[ $product ][ $field ] = $button;
					$value                         = $button['button_text'];
				}
				$values[ $product ][ $field ] = $value;
			}
		}

		return array(
			'id'              => (int) $table->id,
			'title'           => wp_specialchars_decode( $table->name, ENT_QUOTES ),
			'style'           => $table->style->value,
			'theme'           => $table->theme,
			'show_headers'    => $table->show_headers,
			'show_field_name' => $table->show_field_name,
			'revision'        => $table->revision,
			'products'        => $products,
			'rows'            => $rows,
			'values'          => $values,
			'buttons'         => $buttons,
		);
	}

	/**
	 * One page of the posts a table is used in, six a page; a page past the end answers the last. A post the reader may
	 * not read keeps its row with an empty title and no addresses; the edit address is only for a post they may edit.
	 *
	 * @param int $id   The table.
	 * @param int $page The page, from 1.
	 * @return array{items: list<array{post_id: int, title: string, edit_url: string, url: string}>, total: int, page: int, per_page: int, pages: int}|null Null when the table is gone.
	 */
	public function places( int $id, int $page ): ?array {
		$found = $this->tables->places( $id, $page );
		if ( null === $found ) {
			return null;
		}
		$can_read = $this->can_read;
		$can_edit = $this->can_edit;
		$items    = array();
		foreach ( $found['items'] as $post ) {
			if ( null !== $can_read && ! $can_read( $post['id'] ) ) {
				$items[] = array(
					'post_id'  => $post['id'],
					'title'    => '',
					'edit_url' => '',
					'url'      => '',
				);
				continue;
			}
			$items[] = array(
				'post_id'  => $post['id'],
				'title'    => '' !== $post['title'] ? wp_specialchars_decode( $post['title'], ENT_QUOTES ) : __( '(no title)', 'affibloom' ),
				'edit_url' => null !== $can_edit && ! $can_edit( $post['id'] ) ? '' : (string) get_edit_post_link( $post['id'], 'raw' ),
				'url'      => (string) get_permalink( $post['id'] ),
			);
		}

		return array(
			'items'    => $items,
			'total'    => $found['total'],
			'page'     => $found['page'],
			'per_page' => TableService::PLACES_PER_PAGE,
			'pages'    => $found['pages'],
		);
	}

	/**
	 * A button cell, stored as Lasso's {"button_text", "url"} JSON.
	 *
	 * @param string $stored The cell as stored.
	 * @return array{button_text: string, url: string}
	 */
	private static function button( string $stored ): array {
		$button = json_decode( $stored, true );
		$button = is_array( $button ) ? $button : array();

		return array(
			'button_text' => is_string( $button['button_text'] ?? null ) ? $button['button_text'] : '',
			'url'         => is_string( $button['url'] ?? null ) ? $button['url'] : '',
		);
	}
}
