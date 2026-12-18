<?php
namespace Affibloom\Tests\Unit\Application\Amazon;

use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\AmazonResults;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\LookupRefused;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\Asin;
use Affibloom\Domain\Amazon\Availability;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG43: the checks of `wp affibloom amazon get`, now in AmazonLookup, and the lookup's answers in AmazonResults.
 */
final class AmazonLookupTest extends TestCase {

	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	private InMemoryAmazonProducts $products;

	protected function setUp(): void {
		parent::setUp();
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' ) );
		$this->products    = new InMemoryAmazonProducts();
	}

	private function lookup( string $default_country = 'gb' ): AmazonLookup {
		return new AmazonLookup( new CredentialsService( $this->credentials, $this->catalog, new InMemorySettingsRepository( array( 'default_country' => $default_country ) ) ), $this->catalog, $this->products );
	}

	private function refusal_of( callable $call ): LookupRefused {
		try {
			$call();
		} catch ( LookupRefused $refused ) {
			return $refused;
		}
		$this->fail( 'Nothing was refused' );
	}

	private static function stored( string $asin = 'B0CACHED01', string $country = 'us' ): AmazonProduct {
		return new AmazonProduct( $asin, $country, 'Kettle', '$19.99', 'USD', 'https://www.amazon.com/dp/' . $asin, 'https://www.amazon.com/dp/' . $asin . '?tag=x-20', 'https://m.media-amazon.com/1.jpg', false, '$5.00', 20, '$24.99', array( 'Fast' ), 'creators', '2026-12-18 10:00:00', true );
	}

	public function test_the_asin_is_trimmed_and_upper_cased_or_refused(): void {
		$lookup = $this->lookup();

		$this->assertSame( 'B0STUBITEM', $lookup->asin( ' b0stubitem ' )->value );
		foreach ( array( '', '   ', 'not an asin', 'B0-ITEM', str_repeat( 'A', 21 ) ) as $bad ) {
			$refused = $this->refusal_of( fn() => $lookup->asin( $bad ) );
			$this->assertSame( LookupRefused::INVALID_ASIN, $refused->reason );
			$this->assertSame( 'InvalidAsin: ASIN is required.', $refused->getMessage() );
		}
	}

	public function test_the_store_is_the_one_named_in_any_case_or_the_default(): void {
		$lookup = $this->lookup( 'gb' );

		$this->assertSame( 'gb', $lookup->country( null ) );
		$this->assertSame( 'de', $lookup->country( 'DE' ) );
		$refused = $this->refusal_of( fn() => $lookup->country( 'zz' ) );
		$this->assertSame( LookupRefused::UNKNOWN_STORE, $refused->reason );
		$this->assertStringStartsWith( 'Unknown store "zz". Use one of: us, au,', $refused->getMessage() );
		$this->assertSame( LookupRefused::UNKNOWN_STORE, $this->refusal_of( fn() => $this->lookup( '' )->country( null ) )->reason, 'An empty default store is not one' );
	}

	public function test_an_item_is_asked_with_the_saved_credentials_in_the_chosen_store(): void {
		$this->catalog->items['B0STUBITEM'] = new CatalogItem( 'B0STUBITEM', 'Kettle', '', '$9', 'USD', '', 0, '', Availability::none(), array(), '' );

		$item = $this->lookup()->item( Asin::from( 'B0STUBITEM' ), null );

		$this->assertSame( 'Kettle', $item->title );
		$this->assertSame( 1, $this->catalog->asked );
	}

	public function test_nothing_is_asked_without_credentials_or_with_refused_ones(): void {
		$asin = Asin::from( 'B0STUBITEM' );
		$this->credentials->stored = new Credentials();
		$refused = $this->refusal_of( fn() => $this->lookup()->item( $asin, null ) );
		$this->assertSame( LookupRefused::NOT_SET_UP, $refused->reason );
		$this->assertSame( LookupRefused::NOT_SET_UP, $this->refusal_of( fn() => $this->lookup()->raw( $asin, null, null ) )->reason );

		$this->credentials->stored  = new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' );
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		$refused                    = $this->refusal_of( fn() => $this->lookup()->item( $asin, null ) );
		$this->assertSame( LookupRefused::REFUSED_BY_AMAZON, $refused->reason );
		$this->assertStringNotContainsString( 'test-secret', $refused->getMessage() );
		$this->assertStringNotContainsString( 'test-id', $refused->getMessage() );
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( array(), $this->catalog->raw );
	}

	public function test_the_store_is_checked_before_the_credentials(): void {
		$this->credentials->stored = new Credentials();

		$this->assertSame( LookupRefused::UNKNOWN_STORE, $this->refusal_of( fn() => $this->lookup()->item( Asin::from( 'B0STUBITEM' ), 'zz' ) )->reason );
	}

	public function test_amazons_errors_pass_through_untouched(): void {
		try {
			$this->lookup()->item( Asin::from( 'B0MISSING1' ), 'us' );
			$this->fail( 'Amazon had no such item' );
		} catch ( CatalogError $error ) {
			$this->assertSame( CatalogError::NOT_FOUND, $error->kind );
		}
	}

	public function test_raw_is_asked_for_the_resources_and_store_given(): void {
		$this->catalog->raw_answer = array(
			'status' => 200,
			'body'   => '{"x":1}',
		);

		$answer = $this->lookup()->raw( Asin::from( 'B0STUBITEM' ), 'FR', array( 'itemInfo.title' ) );

		$this->assertSame( array( 'status' => 200, 'body' => '{"x":1}' ), $answer );
		$this->assertSame( array( array( 'itemInfo.title' ) ), $this->catalog->raw );
		$this->assertSame( array( 'fr' ), $this->catalog->raw_countries );
	}

	public function test_the_stored_copy_needs_no_credentials_and_no_amazon_call(): void {
		$this->credentials->stored = new Credentials();
		$this->products->save( self::stored() );

		$found = $this->lookup( 'us' )->cached( Asin::from( 'b0cached01' ), null );

		$this->assertSame( 'Kettle', $found?->name );
		$this->assertNull( $this->lookup( 'us' )->cached( Asin::from( 'B0CACHED01' ), 'de' ), 'Another store has no copy' );
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( array(), $this->catalog->raw );
	}

	public function test_a_live_item_and_a_stored_one_are_answered_in_the_same_words(): void {
		$live   = AmazonResults::live( new CatalogItem( 'b0cached01', 'Kettle', 'https://i/1.jpg', '$19.99', 'USD', '$5.00', 20, '$24.99', Availability::none(), array( 'Fast' ), 'https://www.amazon.com/dp/B0CACHED01' ), 'us' );
		$stored = AmazonResults::stored( self::stored() );

		$this->assertSame( array_keys( $live ), array_slice( array_keys( $stored ), 0, count( $live ) ) );
		$this->assertSame( 'B0CACHED01', $live['asin'] );
		$this->assertFalse( $live['in_stock'] );
		$this->assertTrue( $stored['in_stock'] );
		$this->assertSame( array( 'last_updated' => '2026-12-18 10:00:00', 'stored_source' => 'creators', 'monetized_url' => 'https://www.amazon.com/dp/B0CACHED01?tag=x-20', 'is_prime' => true ), array_slice( $stored, -4, null, true ) );
	}
}
