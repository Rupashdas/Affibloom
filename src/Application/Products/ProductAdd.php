<?php
/**
 * "Add A New Link": one link, or the Amazon tab's selected results.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Logs\LogType;
use RuntimeException;

/**
 * Add A New Link, as the Dashboard's dialog and the create-products ability use it (Task AG31). It adds each link as a
 * pasted one would be (ProductService::create_from_url); a link the site already has makes no product. Adding the
 * selected search results is not atomic: each one is added on its own, so an earlier add stays when a later one fails.
 */
final class ProductAdd {

	/**
	 * Builds the service.
	 *
	 * @param ProductService      $products What adds one link.
	 * @param AmazonSearchService $search   The person's last search results.
	 * @param Logger|null         $log      Where the message of a product that cannot be stored is kept (the SQL Errors log); null keeps none.
	 */
	public function __construct( private ProductService $products, private AmazonSearchService $search, private ?Logger $log = null ) {}

	/**
	 * Adds one link or bare ASIN.
	 *
	 * @param string $url_or_asin What was pasted.
	 * @return array{id: int, duplicate: bool} The product, and whether the site already had the link.
	 * @throws InvalidField      When the input is empty, or neither a link nor a bare ASIN.
	 * @throws RuntimeException When the product cannot be stored.
	 */
	public function from_url( string $url_or_asin ): array {
		$added = $this->link( $url_or_asin );

		return array(
			'id'        => (int) $added->product->id,
			'duplicate' => $added->already_existed,
		);
	}

	/**
	 * Adds one link or bare ASIN and answers the whole product, for a caller that shows it (the REST route).
	 *
	 * @param string $url_or_asin What was pasted.
	 * @throws InvalidField      When the input is empty, or neither a link nor a bare ASIN.
	 * @throws RuntimeException When the product cannot be stored.
	 */
	public function link( string $url_or_asin ): AddedLink {
		return $this->products->create_from_url( $url_or_asin );
	}

	/**
	 * Adds the selected results of the person's last Amazon search, one by one. A link that is refused is listed in
	 * `failed` and, unless `$stop_at_first_failure` is set, the next one is still tried; what was added before stays added. SearchRefused is thrown, with nothing added, when an ASIN is not one of the person's results.
	 *
	 * @param int          $user                  The person's user ID.
	 * @param list<string> $asins                 The selected ASINs.
	 * @param bool         $stop_at_first_failure True for the REST route, which answers the first refusal and adds no more.
	 * @return array{ids: list<int>, failed: list<array{asin: string, reason: string}>} `reason` is a reason code (such as "invalid_url", or "not_stored").
	 * @throws RuntimeException With `$stop_at_first_failure`, when a product cannot be stored (otherwise it is listed in `failed`).
	 */
	public function from_selections( int $user, array $asins, bool $stop_at_first_failure = false ): array {
		$urls   = $this->search->selected( $user, $asins );
		$ids    = array();
		$failed = array();
		foreach ( $urls as $i => $url ) {
			$asin = $asins[ $i ] ?? '';
			try {
				$ids[] = (int) $this->products->create_from_url( $url )->product->id;
			} catch ( InvalidField $refused ) {
				$failed[] = array(
					'asin'   => $asin,
					'reason' => $refused->reason,
				);
				if ( $stop_at_first_failure ) {
					break;
				}
			} catch ( RuntimeException $unstored ) {
				if ( $stop_at_first_failure ) {
					throw $unstored;
				}
				// The answer carries only the reason code; the message stays where an admin can read it.
				$this->log?->write( LogType::SqlErrors, sprintf( 'Adding %s from the selected search results failed: %s', $asin, $unstored->getMessage() ), true );
				$failed[] = array(
					'asin'   => $asin,
					'reason' => 'not_stored',
				);
			}
		}

		return array(
			'ids'    => $ids,
			'failed' => $failed,
		);
	}
}
