<?php
/**
 * What the extension API may do with products.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Extension;

use Affibloom\Application\Products\DuplicateLink;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Products\ValidationFailed;
use Affibloom\Domain\Opportunity\BaseDomain;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\Rest\ProductResource;
use Closure;
use InvalidArgumentException;

/**
 * What the extension API may do with products (Tasks 25A, 26A, 26B): check fields, import a product, read its fields,
 * change them, retire or trash it, each through Affibloom's own service and repository, so a helper never writes
 * Affibloom's posts or meta itself. A refusal comes out as an InvalidArgumentException naming the fields.
 */
final class ProductAccess {

	/** What the product page's form does not send back: who it is, where it is shown, which groups hold it. */
	private const NOT_FIELDS = array( 'id', 'public_link', 'groups', 'primary_position', 'slug', 'type', 'asin' );

	/**
	 * Finds a product by its link or slug, as get-product does.
	 *
	 * @var ProductLookup
	 */
	private ProductLookup $lookup;

	/**
	 * Builds the access.
	 *
	 * @param ProductService                                          $service  The product page's rules.
	 * @param ProductRepository                                       $products The library.
	 * @param Closure(int, string, string): void                      $dates    Writes a product's created and changed dates.
	 * @param (Closure(int): (array{0: string, 1: string}|null))|null $stored   Reads them back, null where nothing needs to.
	 */
	public function __construct( private ProductService $service, private ProductRepository $products, private Closure $dates, private ?Closure $stored = null ) {
		$this->lookup = new ProductLookup( $service, $products );
	}

	/**
	 * What Save Changes would refuse.
	 *
	 * @param array<string, mixed> $fields Field => value.
	 * @return array<string, string>
	 */
	public function check( array $fields ): array {
		return $this->service->check( $fields );
	}

	/**
	 * A new published product from the fields, with its dates.
	 *
	 * @param array<string, mixed> $fields   Field => value; `name` and `url` needed.
	 * @param string               $created  "Y-m-d H:i:s" in the site's time, '' for now.
	 * @param string               $modified As $created.
	 * @throws InvalidArgumentException When a field is refused.
	 */
	public function import( array $fields, string $created, string $modified ): int {
		try {
			$id = (int) $this->service->import( $fields )->id;
		} catch ( ValidationFailed $refused ) {
			throw new InvalidArgumentException( esc_html( self::refusals( $refused ) ) );
		}
		if ( '' !== $created && '' !== $modified ) {
			( $this->dates )( $id, $created, $modified );
		}

		return $id;
	}

	/**
	 * Sets a product's base domain (F22 D5), Lasso's form ("usa.mizuno.com"); an empty one changes nothing.
	 *
	 * @param int    $id     The product.
	 * @param string $domain The domain.
	 */
	public function set_domain( int $id, string $domain ): void {
		$domain = BaseDomain::of( 'https://' . trim( $domain ) );
		if ( '' !== $domain && null !== $this->products->get( $id ) ) {
			$this->products->set_domain( $id, $domain );
		}
	}

	/**
	 * A published product's base domain (F22 D5); '' for none or no such product.
	 *
	 * @param int $id The product.
	 */
	public function domain( int $id ): string {
		return null === $this->products->get( $id ) ? '' : $this->products->domain( $id );
	}

	/**
	 * A product's fields as the product page holds them, or null when there is no such product.
	 *
	 * @param int $id The product.
	 * @return array<string, mixed>|null
	 */
	public function fields( int $id ): ?array {
		$product = $this->products->get( $id );

		return null === $product ? null : array_diff_key( ( new ProductResource() )->full( $product ), array_flip( self::NOT_FIELDS ) );
	}

	/**
	 * A product's cloaked address: its slug, the old slugs that still answer (F24 N1), its cloaking switch, and
	 * whether it is retired (its address still answers, F24 D3); null when there is no published or retired product
	 * with this ID (Task 26G; the cutover rehearsal's F2).
	 *
	 * @param int $id The product.
	 * @return array{slug: string, old_slugs: list<string>, cloak: bool, retired: bool}|null
	 */
	public function address( int $id ): ?array {
		$product = $this->products->answering( $id );

		return null === $product ? null : array(
			'slug'      => $product->slug,
			'old_slugs' => $product->old_slugs,
			'cloak'     => $product->cloak,
			'retired'   => null === $this->products->get( $id ),
		);
	}

	/**
	 * The product that answers at a slug, as its slug or an old one; 0 when none (Task 26G).
	 *
	 * @param string $slug The slug.
	 */
	public function holder( string $slug ): int {
		return $this->lookup->find( array( 'slug' => $slug ), true )->id ?? 0;
	}

	/**
	 * The published product whose Primary URL is this link, by the add flow's key (case, a trailing slash and "&amp;"
	 * aside); 0 when there is none or it is not a link. The migrator takes such a product over instead of making a
	 * second one: Auto-Detect can make it from the posts' links before the migration runs (staging 2026-11-30, issue A).
	 *
	 * @param string $url The link.
	 */
	public function with_link( string $url ): int {
		return $this->lookup->find( array( 'url' => $url ), true )->id ?? 0;
	}

	/**
	 * Sets a published or retired product's slug, its old slugs and its cloaking switch (Task 26G); a retired product
	 * stays retired (the cutover rehearsal's F2). Slugs are taken in WordPress's form (sanitize_title(): another
	 * plugin's post slugs, underscores and full length kept); one another product answers at, as its slug or an old
	 * one, is refused, so no address changes hands. Setting the address is no edit: the product keeps its dates, so the
	 * Dashboard, which lists by date changed as Lasso's does, keeps the record's order (staging audit 2026-11-30).
	 *
	 * @param int          $id        The product.
	 * @param string       $slug      Its slug.
	 * @param list<string> $old_slugs The old slugs that keep answering.
	 * @param bool         $cloak     Its cloaking switch.
	 * @throws InvalidArgumentException When there is no such product, or a slug is not one or is another product's.
	 */
	public function set_address( int $id, string $slug, array $old_slugs, bool $cloak ): void {
		$product = $this->products->answering( $id );
		if ( null === $product ) {
			throw new InvalidArgumentException( esc_html( "No product $id." ) );
		}
		$dates = null === $this->stored ? null : ( $this->stored )( $id );
		$slug  = sanitize_title( $slug );
		if ( '' === $slug ) {
			throw new InvalidArgumentException( 'slug: invalid' );
		}
		$old = array();
		foreach ( array_merge( array( $slug ), $old_slugs ) as $index => $typed ) {
			$clean = sanitize_title( (string) $typed );
			$other = '' === $clean ? null : ( $this->products->find_by_slug( $clean ) ?? $this->products->find_by_old_slug( $clean ) );
			if ( null !== $other && $other->id !== $id ) {
				throw new InvalidArgumentException( esc_html( ( 0 === $index ? 'slug' : 'old_slugs' ) . ": taken ($clean, product {$other->id})" ) );
			}
			if ( 0 !== $index && '' !== $clean && $clean !== $slug ) {
				$old[] = $clean;
			}
		}
		$old = array_values( array_unique( $old ) );
		if ( null === $this->products->get( $id ) ) {
			// Retired: save() would publish it, so only its address is written.
			if ( ! $this->products->move_address( $id, $slug, $old, $cloak ) ) {
				throw new InvalidArgumentException( esc_html( "No product $id." ) );
			}
			$saved = $this->products->answering( $id ) ?? $product;
		} else {
			$saved = $this->products->save(
				$product->with(
					array(
						'slug'      => $slug,
						'old_slugs' => $old,
						'cloak'     => $cloak,
					)
				)
			);
		}
		if ( null !== $dates ) {
			( $this->dates )( $id, $dates[0], $dates[1] );
		}
		if ( $saved->slug !== $slug ) {
			throw new InvalidArgumentException( esc_html( "slug: taken ($slug, saved as {$saved->slug})" ) );
		}
	}

	/**
	 * Changes a published product's fields, as Save Changes does, keeping its dates: an extension's change is no edit.
	 *
	 * @param int                  $id     The product.
	 * @param array<string, mixed> $fields Field => value.
	 * @throws InvalidArgumentException When a field is refused, the link is another product's, or there is no such
	 *                                  published product.
	 */
	public function update( int $id, array $fields ): void {
		$dates = null === $this->stored ? null : ( $this->stored )( $id );
		try {
			$this->service->update( $id, $fields );
		} catch ( ValidationFailed $refused ) {
			throw new InvalidArgumentException( esc_html( self::refusals( $refused ) ) );
		} catch ( ProductNotFound ) {
			throw new InvalidArgumentException( esc_html( "No published product $id." ) );
		} catch ( DuplicateLink ) {
			throw new InvalidArgumentException( 'url: already_exists' );
		}
		// An extension's change is no editor's edit: the product keeps its dates (staging audit 2026-11-30).
		if ( null !== $dates ) {
			( $this->dates )( $id, $dates[0], $dates[1] );
		}
	}

	/**
	 * Retires a product, pointing at the product it was merged into (0 for none). A pointer must be an Affibloom product
	 * of any status and not the product itself (Task AG53); it was written as given before.
	 *
	 * @param int $id The product.
	 * @param int $to The product it points at; 0 for none.
	 * @throws InvalidArgumentException When there is no such product, or the pointer is the product itself or no product.
	 */
	public function retire( int $id, int $to ): void {
		$this->products->retire( $this->retirable( $id, $to ), $to );
	}

	/**
	 * What retire() would refuse, with nothing written: the product must be a published one, and the pointer 0, or
	 * another Affibloom product of any status (Task AG53). The migration ability asks it before it writes anything else.
	 *
	 * @param int $id The product.
	 * @param int $to The product it points at; 0 for none.
	 * @throws InvalidArgumentException When there is no such published product, or the pointer is the product itself or no product.
	 */
	public function check_retire( int $id, int $to ): void {
		$this->retirable( $id, $to );
	}

	/**
	 * The published product to retire, once its pointer is accepted.
	 *
	 * @param int $id The product.
	 * @param int $to The product it points at; 0 for none.
	 * @throws InvalidArgumentException When there is no such published product, or the pointer is the product itself or no product.
	 */
	private function retirable( int $id, int $to ): Product {
		$product = $this->products->get( $id );
		if ( null === $product ) {
			throw new InvalidArgumentException( esc_html( "No product $id." ) );
		}
		if ( 0 !== $to && $to === $id ) {
			throw new InvalidArgumentException( 'to: same_product' );
		}
		if ( 0 !== $to && ! $this->products->is_product( $to ) ) {
			throw new InvalidArgumentException( 'to: not_a_product' );
		}

		return $product;
	}

	/**
	 * Writes a product's created and changed dates, as given (after a status change, which stamps "now"). The product may
	 * be in any status but auto-draft (trashed and retired ones are dated too); a post that is no product is refused
	 * (Task AG53): the row of any ID was written before.
	 *
	 * @param int    $id       The product.
	 * @param string $created  "Y-m-d H:i:s" in the site's time.
	 * @param string $modified As $created.
	 * @throws InvalidArgumentException When it is not an Affibloom product.
	 */
	public function date( int $id, string $created, string $modified ): void {
		if ( ! $this->products->is_product( $id ) ) {
			throw new InvalidArgumentException( esc_html( "No product $id." ) );
		}
		( $this->dates )( $id, $created, $modified );
	}

	/**
	 * Moves a product to the trash. A post that is not an Affibloom product is refused (Task AG32): the repository
	 * trashes any post it is given.
	 *
	 * @param int $id The product.
	 * @throws InvalidArgumentException When it is not a product, or could not be trashed.
	 */
	public function trash( int $id ): void {
		if ( ! $this->products->is_product( $id ) || ! $this->products->trash( $id ) ) {
			throw new InvalidArgumentException( esc_html( "Could not trash product $id." ) );
		}
	}

	/**
	 * The refused fields as one line, "url: invalid_url; name: required".
	 *
	 * @param ValidationFailed $refused The refusal.
	 */
	private static function refusals( ValidationFailed $refused ): string {
		$parts = array();
		foreach ( $refused->errors as $field => $reason ) {
			$parts[] = $field . ': ' . $reason;
		}

		return implode( '; ', $parts );
	}
}
