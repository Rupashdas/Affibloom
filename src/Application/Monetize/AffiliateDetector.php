<?php
/**
 * Recording a post's affiliate network links.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LinkType;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Monetize\DetectedLinkRepository;
use Affibloom\Domain\Monetize\NetworkExtractor;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Closure;
use RuntimeException;

/**
 * Affiliate link detection during the scan (F35 R10, R12, D3; Task C2B), on the rows the link index has just written for a
 * post: each text or image link of one of the 32 detected networks (Amazon is the Amazon import's, the four of R8 are
 * never detected) is recorded once per URL, tied to its product when the link already is one. Nothing in the post
 * changes.
 */
final class AffiliateDetector {

	/**
	 * Builds the detector.
	 *
	 * @param NetworkRegistry        $networks The affiliate networks.
	 * @param DetectedLinkRepository $detected Where the links are kept.
	 * @param ProductService|null    $products The add path, which makes their products (Task C2C).
	 * @param FailedLinks|null       $failures The record of links that failed lately, which a run leaves for later (item 8).
	 * @param RunCursor|null         $cursor   Where the last run got to, so the next goes on from there.
	 */
	public function __construct( private NetworkRegistry $networks, private DetectedLinkRepository $detected, private ?ProductService $products = null, private ?FailedLinks $failures = null, private ?RunCursor $cursor = null ) {}

	/**
	 * Makes products for detected links without one (F35 R13, R14, D5; C2 AC1, AC2, AC8; Task C2C): through the add path,
	 * so a link that already is a product is reused (a trashed one is published again), a new one is named as a pasted
	 * link and takes the link defaults with Link Cloaking off, and its Primary URL is the link as written (D7). A link
	 * the add path refuses is skipped, and left alone for a while (FailedLinks) so newer links get their turn; the run
	 * stops when the setting is switched off, or when $still_on says so.
	 *
	 * A run goes on from the link after the last one the previous run reached (the cursor) and, when that leaves the
	 * batch short, wraps round to the start, so every link gets its turn however many others keep failing.
	 *
	 * @param int     $limit    At most this many (100).
	 * @param Closure $still_on Whether Auto-Detect is still on: fn(): bool, asked before each link.
	 * @return int How many products were recorded.
	 */
	public function create_products( int $limit, Closure $still_on ): int {
		if ( null === $this->products ) {
			return 0;
		}
		$limit  = max( 1, $limit );
		$lists  = $this->failures?->snapshot() ?? array(
			'skip' => array(),
			'due'  => array(),
		);
		$cursor = $this->cursor?->get() ?? 0;
		$found  = $this->detected->without_product( $limit, $lists['skip'], $cursor );
		if ( null === $found ) {
			return 0;
		}
		// The ID ranges the queries covered to the end; only a remembered link inside one of them and not returned is gone.
		$covered = array( array( $cursor, count( $found ) < $limit ? PHP_INT_MAX : max( array_keys( $found ) ) ) );
		if ( count( $found ) < $limit && $cursor > 0 ) {
			$room    = $limit - count( $found );
			$wrapped = $this->detected->without_product( $room, $lists['skip'], 0, $cursor );
			if ( null !== $wrapped ) {
				$found    += $wrapped;
				$covered[] = array( 0, count( $wrapped ) < $room ? $cursor : max( array_keys( $wrapped ) ) );
			}
		}
		$this->forget_gone( $lists['due'], $found, $covered );

		$made = 0;
		$last = 0;
		foreach ( $found as $id => $url ) {
			if ( ! $still_on() ) {
				break;
			}
			$last = $id;
			try {
				$added = $this->products->create_from_url( $url, true );
			} catch ( InvalidField | RuntimeException ) {
				$this->failures?->failed( $id );
				continue;
			}
			$this->detected->set_product( $id, (int) $added->product->id );
			$this->failures?->forget( array( $id ) );
			++$made;
		}
		if ( $last > 0 ) {
			$this->cursor?->save( $last );
		}

		return $made;
	}

	/**
	 * Forgets the remembered links that are proven gone: inside a range the queries covered to its end, yet not returned.
	 *
	 * @param list<int>                $due     The remembered links out of back-off.
	 * @param array<int, string>       $found   The links the queries returned.
	 * @param list<array{0:int,1:int}> $covered The ID ranges (above the first, up to the second) covered to the end.
	 */
	private function forget_gone( array $due, array $found, array $covered ): void {
		if ( null === $this->failures ) {
			return;
		}
		$gone = array();
		foreach ( $due as $id ) {
			if ( isset( $found[ $id ] ) ) {
				continue;
			}
			foreach ( $covered as list( $above, $to ) ) {
				if ( $id > $above && $id <= $to ) {
					$gone[] = $id;
					break;
				}
			}
		}
		$this->failures->forget( $gone );
	}

	/**
	 * Records a post's network links.
	 *
	 * @param list<LinkLocation> $rows The post's index rows.
	 * @return int How many of them have no product yet (C2C makes them).
	 */
	public function detect( array $rows ): int {
		$seen    = array();
		$pending = 0;
		foreach ( $rows as $row ) {
			if ( isset( $seen[ $row->url ] ) || ! in_array( $row->link_type, array( LinkType::External->value, LinkType::Product->value ), true )
				|| ( new ProductLocation( 0, $row->display_type, $row->url ) )->is_display() ) {
				continue;
			}
			$seen[ $row->url ] = true;
			$network           = $this->networks->match( $row->url, false );
			if ( null === $network || ! $network->is_detected() ) {
				continue;
			}
			$product = $row->assigned_product_id > 0 ? $row->assigned_product_id : $row->product_id;
			$this->detected->record( $row->url, NetworkExtractor::read( $network, $row->url ), $product );
			$pending += 0 === $product ? 1 : 0;
		}

		return $pending;
	}
}
