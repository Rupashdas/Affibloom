<?php
/**
 * Which affiliate network a link belongs to.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

use Affibloom\Domain\Monetize\NetworkExtractor;
use Affibloom\Domain\Monetize\NetworkRegistry;

/**
 * Which affiliate network a link belongs to and what it carries (F35 R2-R9; Task C2A): `wp affibloom links detect` and the
 * detect-affiliate-network ability. It reads the text of the link only, with Lasso's patterns: it follows no redirect,
 * resolves no short link and writes nothing, so nothing is learned or saved.
 */
final class NetworkDetection {

	/**
	 * Builds the detection.
	 *
	 * @param NetworkRegistry $networks Lasso's affiliate networks.
	 */
	public function __construct( private NetworkRegistry $networks ) {}

	/**
	 * The network of a link and what it carries, or null when it is no network's link.
	 *
	 * Amazon is named but not read (R5: it is the Amazon import's), and the four networks Lasso never auto-detects (R8) are
	 * named without IDs.
	 *
	 * @param string $url The link.
	 * @return array{network: array{slug: string, name: string}, is_amazon: bool, auto_detected: bool, affiliate_id: string, advertiser_id: string, deep_link: string, domain: string}|null
	 */
	public function detect( string $url ): ?array {
		$network = $this->networks->match( $url );
		if ( null === $network ) {
			return null;
		}
		$found = array(
			'network'       => array(
				'slug' => $network->slug,
				'name' => $network->name,
			),
			'is_amazon'     => $network->is_amazon(),
			'auto_detected' => ! $network->is_amazon() && $network->is_detected(),
			'affiliate_id'  => '',
			'advertiser_id' => '',
			'deep_link'     => '',
			'domain'        => '',
		);
		if ( $found['auto_detected'] ) {
			$link                   = NetworkExtractor::read( $network, $url );
			$found['affiliate_id']  = $link->affiliate_id;
			$found['advertiser_id'] = $link->advertiser_id;
			$found['deep_link']     = $link->deep_link;
			$found['domain']        = $link->domain;
		}

		return $found;
	}
}
