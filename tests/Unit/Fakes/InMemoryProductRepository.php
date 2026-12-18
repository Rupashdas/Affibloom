<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductPage;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;

/**
 * Products kept in memory, numbered from 100, found by their link's key, their ASIN and store, or
 * their search key. Shared by the product and bulk add tests.
 */
final class InMemoryProductRepository implements ProductRepository {
	/** @var list<Product> */
	public array $saved = array();

	private int $next_id = 100;

	/** Thrown by the save of the Nth new product (1-based; 0 = never): a failure the real repository can have. */
	public ?\Throwable $failure = null;
	public int $fail_at         = 0;
	private int $new_saves      = 0;

	public function save( Product $product ): Product {
		if ( null === $product->id && null !== $this->failure && $this->fail_at === ++$this->new_saves ) {
			throw $this->failure;
		}
		if ( null !== $product->id && null !== $this->get( $product->id ) ) {
			// An update, as wp_update_post(): the same product, now the most recently changed (the end of the list).
			$this->saved   = array_values( array_filter( $this->saved, static fn( Product $saved ): bool => $saved->id !== $product->id ) );
			$this->saved[] = $product;
			return $product;
		}
		// IDs never repeat, as a post's: one that was trashed or deleted is not handed out again.
		$stored        = $product->with( array( 'id' => $this->next_id++ ) );
		$this->saved[] = $stored;
		return $stored;
	}

	/** Newest saved first, which is this fake's stand-in for "most recently changed". */
	public function page( SearchTerm $term, LinkKind $link_kind, int $page, int $per_page, int $group = 0, int $post_id = 0, ?\Affibloom\Domain\LinkHealth\AlertListing $alerts = null, \Affibloom\Domain\Product\Placement $placement = \Affibloom\Domain\Product\Placement::Any, \Affibloom\Domain\Product\ListOrder $order = new \Affibloom\Domain\Product\ListOrder(), TableFilter $tables = TableFilter::Any ): ProductPage {
		$all = array_values(
			array_filter(
				array_reverse( $this->saved ),
				static fn( Product $product ): bool => ( LinkKind::All === $link_kind
					|| ( LinkKind::Amazon === $link_kind ) === ( ProductType::Amazon === $product->type ) )
					&& ( 0 === $post_id || $post_id === (int) $product->id )
			)
		);
		if ( ! $term->is_empty() ) {
			$all = array_values(
				array_filter(
					$all,
					static fn( Product $product ): bool => false !== stripos( $product->name, $term->text() )
				)
			);
		}

		return new ProductPage(
			array_values( array_slice( $all, ( max( 1, $page ) - 1 ) * $per_page, $per_page ) ),
			count( $all ),
			max( 1, $page ),
			$per_page
		);
	}

	/** @var list<list<int>> Each prime() call's IDs. */
	public array $primed = array();

	public function prime( array $ids ): void {
		$this->primed[] = $ids;
	}

	public function get( int $id ): ?Product {
		foreach ( $this->saved as $product ) {
			if ( $product->id === $id ) {
				return $product;
			}
		}
		return null;
	}

	/** @var array<int, ProductFields> */
	public array $fields = array();

	public function fields( int $id ): ?ProductFields {
		return null === $this->get( $id ) ? null : ( $this->fields[ $id ] ?? ProductFields::from_array( array() ) );
	}

	public function save_fields( int $id, ProductFields $fields ): void {
		$this->fields[ $id ] = $fields;
	}

	public function count(): int {
		return count( $this->saved );
	}

	public function find_by_plain_key( string $key ): ?Product {
		foreach ( $this->saved as $product ) {
			if ( \Affibloom\Domain\Product\PlainUrlKey::of( $product->url ) === $key ) {
				return $product;
			}
		}
		return null;
	}

	/** @var array<string, bool> The last value set for each link switch, to check what was asked. */
	public array $flags_set = array();

	public function set_flag_for_all( string $field, bool $value ): int {
		if ( ! in_array( $field, array( 'new_tab', 'nofollow', 'sponsored', 'show_disclosure', 'cloak', 'detect_opportunities' ), true ) ) {
			throw new \InvalidArgumentException( 'Not a link switch.' );
		}
		$this->flags_set[ $field ] = $value;
		foreach ( $this->saved as $id => $product ) {
			$this->saved[ $id ] = $product->with( array( $field => $value ) );
		}
		return count( $this->saved );
	}

	public function count_flag_differing( string $field, bool $value ): int {
		if ( ! in_array( $field, array( 'new_tab', 'nofollow', 'sponsored', 'show_disclosure', 'cloak', 'detect_opportunities' ), true ) ) {
			throw new \InvalidArgumentException( 'Not a link switch.' );
		}
		return count( array_filter( $this->saved, static fn( Product $product ): bool => $product->$field !== $value ) );
	}

	public function find_by_url_key( string $key ): ?Product {
		foreach ( $this->saved as $product ) {
			if ( $product->url->key() === $key ) {
				return $product;
			}
		}
		return null;
	}

	/** Compared without case, as MySQL's collation does. */
	public function genius_ids( int $before, int $limit ): array {
		$ids = array();
		foreach ( $this->saved as $product ) {
			if ( str_contains( $product->url->value(), 'geni.us' ) && ( 0 === $before || $product->id < $before ) ) {
				$ids[] = (int) $product->id;
			}
		}
		rsort( $ids );

		return array_slice( $ids, 0, $limit );
	}

	public function find_by_search_key( string $key ): ?Product {
		foreach ( $this->saved as $product ) {
			if ( '' !== $product->search_key && 0 === strcasecmp( $product->search_key, $key ) ) {
				return $product;
			}
		}
		return null;
	}

	/** Post meta only, as update_post_meta(): the product keeps its place in the list. */
	public function set_image( Product $product, string $url ): Product {
		foreach ( $this->saved as $index => $saved ) {
			if ( $saved->id === $product->id ) {
				$this->saved[ $index ] = $saved->with( array( 'image_url' => $url, 'image_id' => 0 ) );
				return $this->saved[ $index ];
			}
		}
		return $product;
	}

	public function set_features( Product $product, array $features ): Product {
		foreach ( $this->saved as $index => $saved ) {
			if ( $saved->id === $product->id ) {
				$this->saved[ $index ] = $saved->with( array( 'features' => $features ) );
				return $this->saved[ $index ];
			}
		}
		return $product;
	}

	/**
	 * The base domains set, by product ID.
	 *
	 * @var array<int, string>
	 */
	public array $domains = array();

	public function set_domain( int $id, string $domain ): void {
		$this->domains[ $id ] = $domain;
	}

	public function domain( int $id ): string {
		return $this->domains[ $id ] ?? '';
	}

	/** Re-saving makes a product the most recently changed, as wp_update_post() does: it moves to the end of the list. */
	public function rename( Product $product, string $name ): Product {
		foreach ( $this->saved as $index => $saved ) {
			if ( $saved->id === $product->id ) {
				$renamed = $saved->with( array( 'name' => $name ) );
				unset( $this->saved[ $index ] );
				$this->saved   = array_values( $this->saved );
				$this->saved[] = $renamed;
				return $renamed;
			}
		}
		return $product;
	}

	/** @var array<int, int> Retired product => the product it points to. */
	public array $retired = array();

	/** A retired product leaves the published list, as its status takes it out of every published query. */
	public function retire( Product $product, int $to ): void {
		$this->retired[ (int) $product->id ] = $to;
		$this->gone[ (int) $product->id ]    = $product;
		$this->saved                         = array_values( array_filter( $this->saved, static fn( Product $saved ): bool => $saved->id !== $product->id ) );
	}

	/** A product saved or gone (trashed, retired) exists; a deleted one does not. */
	public function repointed_to( int $id ): ?int {
		if ( isset( $this->gone[ $id ] ) ) {
			return $this->retired[ $id ] ?? 0;
		}

		return null === $this->get( $id ) ? null : 0;
	}

	/** @var array<int, Product> Trashed and retired products, by ID: what find_deleted() can find and revive() brings back. */
	public array $gone = array();

	/** @param list<string> $url_keys */
	public function find_deleted( array $url_keys, string $asin, string $country, string $search_key ): ?Product {
		$newest = $this->gone;
		krsort( $newest );
		foreach ( array( 'url', 'amazon', 'search' ) as $arm ) {
			foreach ( $newest as $product ) {
				$match = match ( $arm ) {
					'url'    => in_array( $product->url->key(), $url_keys, true ),
					'amazon' => '' !== $asin && ProductType::Amazon === $product->type && 0 === strcasecmp( $product->asin, $asin ) && $product->amazon_country === $country,
					'search' => '' !== $search_key && 0 === strcasecmp( $product->search_key, $search_key ),
				};
				if ( $match ) {
					return $product;
				}
			}
		}
		return null;
	}

	/** Published again, the pointer gone, and the most recently changed (the end of the list). */
	public function revive( Product $product ): Product {
		$id = (int) $product->id;
		unset( $this->gone[ $id ], $this->retired[ $id ] );
		$this->saved[] = $product;
		return $product;
	}

	/** @var list<int> Deleted product IDs, in order. */
	public array $deleted = array();

	/** When false, delete() refuses, as wp_delete_post() can. */
	public bool $deletes = true;

	/** A deleted product is gone, as wp_delete_post( id, true ) leaves nothing. */
	public function delete( int $id ): bool {
		if ( ! $this->deletes ) {
			return false;
		}
		$this->deleted[] = $id;
		$this->saved     = array_values( array_filter( $this->saved, static fn( Product $saved ): bool => $saved->id !== $id ) );
		unset( $this->gone[ $id ], $this->retired[ $id ] );
		if ( null !== $this->on_delete ) {
			( $this->on_delete )( $id );
		}
		return true;
	}

	/** What WordPress's `deleted_post` hooks do once a post is gone: called with the ID, after the delete. */
	public ?\Closure $on_delete = null;

	/** A product has any status but auto-draft: published, trashed or retired, not deleted or never saved. */
	public function is_product( int $id ): bool {
		return null !== $this->get( $id ) || isset( $this->gone[ $id ] );
	}

	/** Trashed products come back published, as untrash() does; a retired or published one is not in the trash. */
	public function untrash( int $id ): bool {
		if ( ! isset( $this->gone[ $id ] ) || isset( $this->retired[ $id ] ) ) {
			return false;
		}
		$this->saved[] = $this->gone[ $id ];
		unset( $this->gone[ $id ] );
		$this->untrashed[] = $id;
		return true;
	}

	/** @var list<int> Restored product IDs, in order. */
	public array $untrashed = array();

	/** Trashed or retired products, newest first, as the real repository lists them. */
	public function removed( \Affibloom\Domain\Product\RemovedStatus $status, int $page, int $per_page ): ProductPage {
		$all = array();
		foreach ( $this->gone as $id => $product ) {
			if ( ( \Affibloom\Domain\Product\RemovedStatus::Retired === $status ) === isset( $this->retired[ $id ] ) ) {
				$all[ $id ] = $product;
			}
		}
		krsort( $all );
		$all = array_values( $all );

		return new ProductPage( array_values( array_slice( $all, ( max( 1, $page ) - 1 ) * $per_page, $per_page ) ), count( $all ), max( 1, $page ), $per_page );
	}

	/** @var list<int> Trashed product IDs, in order. */
	public array $trashed = array();

	/** A trashed product leaves the published list, as the trash takes it out of every query; refused as delete() is. */
	public function trash( int $id ): bool {
		$product = $this->get( $id );
		if ( ! $this->deletes || null === $product ) {
			return false;
		}
		$this->trashed[]   = $id;
		$this->gone[ $id ] = $product;
		$this->saved       = array_values( array_filter( $this->saved, static fn( Product $saved ): bool => $saved->id !== $id ) );
		return true;
	}

	/** Every saved product counts as published; the ASIN is compared without case, as MySQL's collation does. */
	public function find_amazon( string $asin, string $country ): ?Product {
		foreach ( $this->saved as $product ) {
			if ( ProductType::Amazon === $product->type && 0 === strcasecmp( $product->asin, $asin ) && $product->amazon_country === $country ) {
				return $product;
			}
		}
		return null;
	}

	/** Published or retired, as the real repository's statuses. */
	public function answering( int $id ): ?Product {
		return $this->get( $id ) ?? ( isset( $this->retired[ $id ] ) ? ( $this->gone[ $id ] ?? null ) : null );
	}

	/** The address only: a retired product stays retired. */
	public function move_address( int $id, string $slug, array $old_slugs, bool $cloak ): bool {
		$product = $this->answering( $id );
		if ( null === $product ) {
			return false;
		}
		$moved = $product->with(
			array(
				'slug'      => $slug,
				'old_slugs' => $old_slugs,
				'cloak'     => $cloak,
			)
		);
		if ( isset( $this->retired[ $id ] ) ) {
			$this->gone[ $id ] = $moved;
		} else {
			$this->saved = array_map( static fn( Product $saved ): Product => $saved->id === $id ? $moved : $saved, $this->saved );
		}

		return true;
	}

	/** The saved products, then the retired ones: both answer at their slugs, as in WordPress. @return list<Product> */
	private function answering_all(): array {
		return array_merge( $this->saved, array_values( array_intersect_key( $this->gone, $this->retired ) ) );
	}

	/** Every saved product counts as published; retired ones answer too. */
	public function find_by_slug( string $slug ): ?Product {
		foreach ( $this->answering_all() as $product ) {
			if ( '' !== $slug && $slug === $product->slug ) {
				return $product;
			}
		}
		return null;
	}

	public function find_by_old_slug( string $slug ): ?Product {
		foreach ( array_reverse( $this->answering_all() ) as $product ) {
			if ( in_array( $slug, $product->old_slugs, true ) ) {
				return $product;
			}
		}
		return null;
	}

	public function id_by_slug( string $slug ): ?int {
		foreach ( $this->saved as $product ) {
			if ( $slug === $product->slug ) {
				return $product->id;
			}
		}

		return null;
	}

	public function is_retired_asin( string $asin, string $country ): bool {
		foreach ( $this->retired as $id => $to ) {
			$product = $this->gone[ $id ] ?? null;
			if ( null !== $product && $product->asin === $asin && $product->amazon_country === $country ) {
				return true;
			}
		}
		return false;
	}
}
