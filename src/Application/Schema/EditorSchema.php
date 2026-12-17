<?php
/**
 * What a product's review schema says.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Schema;

use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Box\SchemaBuilder;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Amazon\ShownPrice;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\ProductType;
use Closure;
use DateTimeImmutable;

/**
 * The numbers the editor's Schema & Structured Data panel shows (F4 R43) and the Product JSON-LD the front end prints in
 * the head (F5 R90-R92), as one service: the panel's REST route, the head's printer and the `get-schema-preview` ability
 * all read them here (Phase A, Task AG16). Both read only the stored product, its fields, its stored Amazon data and the
 * post's author named by ID; neither reads a global post, so the head, a REST call and an agent get the same answer. Nothing
 * is written and nothing asks the network.
 */
final class EditorSchema {

	/**
	 * Builds the service.
	 *
	 * @param ProductRepository        $products The products and their fields.
	 * @param AmazonProductRepository  $amazon   The stored Amazon data, for the price and currency.
	 * @param RepointResolver          $resolver Which product a box draws, after any repoint.
	 * @param Closure(Product): string $picture  The product's picture address, as a box draws it.
	 */
	public function __construct(
		private readonly ProductRepository $products,
		private readonly AmazonProductRepository $amazon,
		private readonly RepointResolver $resolver,
		private readonly Closure $picture,
	) {}

	/**
	 * What a Single display's schema would say: the review's author (the post's; '' for no post), the price with two
	 * decimals ('' when the product shows none), the currency (Amazon's for an Amazon product with stored data, else USD),
	 * the Primary Rating, and the Pros and Cons lines (blank lines left out).
	 *
	 * @param int               $product The product's ID.
	 * @param int               $post    The post the display sits in; 0 for none.
	 * @param DateTimeImmutable $now     The moment, for how old Amazon's stored price may be (UTC).
	 * @return array{author: string, price: string, currency: string, rating: string, pros: list<string>, cons: list<string>}|null Null for a product that is not published.
	 */
	public function fields( int $product, int $post, DateTimeImmutable $now ): ?array {
		$found = $this->products->get( $product );
		if ( null === $found ) {
			return null;
		}
		$fields = $this->products->fields( (int) $found->id ) ?? ProductFields::from_array( array() );
		$stored = ProductType::Amazon === $found->type && '' !== $found->asin ? $this->amazon->find( $found->asin, $found->amazon_country ) : null;
		$price  = null !== $stored ? ShownPrice::of( $stored, $now )->price : wp_strip_all_tags( $found->price );
		$number = preg_match( '/\d[\d,]*(?:\.\d+)?/', $price, $match ) ? (float) str_replace( ',', '', $match[0] ) : null;
		$lines  = static fn( int $id ): array => array_values( array_filter( array_map( 'trim', $fields->lines( $id ) ), static fn( string $line ): bool => '' !== $line ) );

		return array(
			'author'   => $this->author( $post ),
			'price'    => null === $number ? '' : number_format( $number, 2, '.', '' ),
			'currency' => null !== $stored && '' !== $stored->currency ? $stored->currency : 'USD',
			'rating'   => $fields->shown_rating(),
			'pros'     => $lines( ProductFields::PROS_ID ),
			'cons'     => $lines( ProductFields::CONS_ID ),
		);
	}

	/**
	 * The `<script type="application/ld+json">` body of a box that asks for schema: the product the box draws, its stored
	 * name, picture, price, rating and notes, with the box's own price and currency when it gives them. The JSON escapes
	 * `<`, `>`, `&`, `'` and `"` as unicode, so no value can close the tag (the review of 2026-11-28).
	 *
	 * @param int                                                                   $product The ID the box names.
	 * @param int                                                                   $post    The post the box sits in, for the author's name; 0 for none.
	 * @param array{review: bool, pros_cons: bool, price: string, currency: string} $flags   Which schemas the box enables, and its price and currency ('' the product's).
	 * @param DateTimeImmutable                                                     $now     The moment; the JSON-LD reads the stored price, so it is not read today.
	 * @return string|null Null when the box draws no product.
	 */
	public function jsonld( int $product, int $post, array $flags, DateTimeImmutable $now ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the clock is part of the service's contract beside fields().
		$found = $this->resolver->product( $product );
		if ( null === $found ) {
			return null;
		}
		$fields   = $this->products->fields( (int) $found->id ) ?? ProductFields::from_array( array() );
		$stored   = ProductType::Amazon === $found->type && '' !== $found->asin ? $this->amazon->find( $found->asin, $found->amazon_country ) : null;
		$currency = '' !== $flags['currency'] ? $flags['currency'] : ( $stored->currency ?? 'USD' );
		$price    = '' !== $flags['price'] ? $flags['price'] : $found->price;

		$schema = SchemaBuilder::build(
			$found->name,
			( $this->picture )( $found ),
			$price,
			$currency,
			$fields->shown_rating(),
			$fields->lines( ProductFields::PROS_ID ),
			$fields->lines( ProductFields::CONS_ID ),
			$this->author( $post ),
			$flags['review'],
			$flags['pros_cons']
		);

		return (string) wp_json_encode( $schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	}

	/**
	 * The display name of a post's author; '' for no post.
	 *
	 * @param int $post The post's ID; 0 for none.
	 */
	private function author( int $post ): string {
		$found = $post > 0 ? get_post( $post ) : null;

		return null === $found ? '' : (string) get_the_author_meta( 'display_name', (int) $found->post_author );
	}
}
