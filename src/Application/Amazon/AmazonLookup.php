<?php
/**
 * One Amazon item looked up by ASIN: the checks, the call and the stored copy.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Amazon;

use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Amazon\Asin;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Marketplace;

/**
 * One Amazon item looked up by ASIN (Phase A, Task AG43): what `wp affibloom amazon get` checks before it asks the
 * Creators API (the ASIN, the store, whether the credentials are set up and not refused), the call itself (the
 * normalised item, or Amazon's answer as received), and the copy the store already has, which the Extension API's
 * `amazon_product` reads. The command prints and an ability answers; neither repeats the checks.
 */
final class AmazonLookup {

	/**
	 * Builds the lookup.
	 *
	 * @param CredentialsService      $credentials The saved credentials and the Default Tracking ID's store.
	 * @param AmazonCatalog           $catalog     The Creators API.
	 * @param AmazonProductRepository $products    Amazon's data kept per ASIN and store.
	 */
	public function __construct( private CredentialsService $credentials, private AmazonCatalog $catalog, private AmazonProductRepository $products ) {}

	/**
	 * The ASIN, trimmed and upper-cased.
	 *
	 * @param string $input What was given.
	 * @throws LookupRefused INVALID_ASIN when it is not one.
	 */
	public function asin( string $input ): Asin {
		$asin = Asin::from( $input );
		if ( null === $asin ) {
			$failure = new LookupRefused( LookupRefused::INVALID_ASIN, 'InvalidAsin: ASIN is required.' );
			throw $failure;
		}

		return $asin;
	}

	/**
	 * The store to ask: the one named (any case), else the Default Tracking ID's.
	 *
	 * @param string|null $country A store's code, or null for the default.
	 * @throws LookupRefused UNKNOWN_STORE when it is not one of the stores.
	 */
	public function country( ?string $country ): string {
		$country = strtolower( $country ?? $this->credentials->default_country() );
		if ( ! Marketplace::is_country( $country ) ) {
			$failure = new LookupRefused( LookupRefused::UNKNOWN_STORE, sprintf( 'Unknown store "%s". Use one of: %s.', $country, implode( ', ', array_keys( Marketplace::names() ) ) ) );
			throw $failure;
		}

		return $country;
	}

	/**
	 * One item from Amazon.
	 *
	 * @param Asin        $asin    The item.
	 * @param string|null $country A store's code, or null for the default.
	 * @throws LookupRefused UNKNOWN_STORE, NOT_SET_UP or REFUSED_BY_AMAZON, before Amazon is asked.
	 * @throws CatalogError When Amazon does not give the item.
	 */
	public function item( Asin $asin, ?string $country ): CatalogItem {
		$country     = $this->country( $country );
		$credentials = $this->usable();

		return $this->catalog->item( $credentials, $asin, $country );
	}

	/**
	 * Amazon's answer for one item exactly as received, for recording fixtures.
	 *
	 * @param Asin              $asin      The item.
	 * @param string|null       $country   A store's code, or null for the default.
	 * @param list<string>|null $resources The resource paths to ask for; null asks every one Amazon lists.
	 * @return array{status: int, body: string}
	 * @throws LookupRefused UNKNOWN_STORE, NOT_SET_UP or REFUSED_BY_AMAZON, before Amazon is asked.
	 * @throws CatalogError AuthFailed or HttpError.
	 */
	public function raw( Asin $asin, ?string $country, ?array $resources ): array {
		$country     = $this->country( $country );
		$credentials = $this->usable();

		return $this->catalog->raw( $credentials, $asin, $country, $resources );
	}

	/**
	 * The copy the store already has, or null: no Amazon call and no credentials needed (the Extension API's
	 * `amazon_product`).
	 *
	 * @param Asin        $asin    The item.
	 * @param string|null $country A store's code, or null for the default.
	 * @throws LookupRefused UNKNOWN_STORE.
	 */
	public function cached( Asin $asin, ?string $country ): ?AmazonProduct {
		return $this->products->find( $asin->value, $this->country( $country ) );
	}

	/**
	 * Why and when Amazon refused the saved credentials, cleaned as the status card cleans it (no stored value, no secret
	 * look-alike, cut), or null when it has not.
	 *
	 * @return array{reason: string, at: string}|null
	 */
	public function cleaned_refusal(): ?array {
		$refusal = $this->credentials->refusal();
		if ( null === $refusal ) {
			return null;
		}
		$stored = $this->credentials->stored();

		return AmazonStatus::clean_refusal( $refusal, array( $stored->credential_id, $stored->secret ) );
	}

	/**
	 * The credentials Amazon may be asked with.
	 *
	 * @throws LookupRefused NOT_SET_UP, or REFUSED_BY_AMAZON while the saved ones are marked refused.
	 */
	private function usable(): Credentials {
		$credentials = $this->credentials->stored();
		if ( ! $credentials->configured() ) {
			$failure = new LookupRefused( LookupRefused::NOT_SET_UP, 'Not set up: enter the Creators API credentials in Settings → Amazon, Amazon Product Data API.' );
			throw $failure;
		}
		$refusal = $this->credentials->refusal();
		if ( null !== $refusal ) {
			$failure = new LookupRefused( LookupRefused::REFUSED_BY_AMAZON, sprintf( 'Refused by Amazon on %s UTC (%s): check the credentials and Validate them again in Settings → Amazon.', $refusal->at, $refusal->reason ) );
			throw $failure;
		}

		return $credentials;
	}
}
