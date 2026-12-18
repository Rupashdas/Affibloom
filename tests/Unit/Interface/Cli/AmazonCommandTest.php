<?php
namespace Affibloom\Tests\Unit\Interface\Cli;

use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Interface\Cli\AmazonCommand;
use Affibloom\Tests\Unit\Domain\Amazon\CatalogItemTest;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/Fakes/WpCliRecorder.php';

/**
 * wp affibloom amazon get (C1B, AC9): what it prints for an item, and (Phase A, Task AG43) what it answers to each wrong
 * input, pinned before the checks moved into AmazonLookup.
 */
final class AmazonCommandTest extends TestCase {
	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines    = array();
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' ) );
	}

	private function command(): AmazonCommand {
		return new AmazonCommand( new AmazonLookup( new CredentialsService( $this->credentials, $this->catalog, new InMemorySettingsRepository( array( 'default_country' => 'gb' ) ) ), $this->catalog, new InMemoryAmazonProducts() ) );
	}

	/**
	 * What the command printed, then the error it stopped with as "error: <message>".
	 *
	 * @param list<string>               $args       The arguments.
	 * @param array<string, string|bool> $assoc_args The flags.
	 */
	private function run_command( array $args, array $assoc_args = array() ): string {
		\WP_CLI::$lines = array();
		try {
			$this->command()( $args, $assoc_args );
		} catch ( RuntimeException $stopped ) {
			return implode( "\n", array_merge( \WP_CLI::$lines, array( 'error: ' . $stopped->getMessage() ) ) );
		}

		return implode( "\n", \WP_CLI::$lines );
	}

	public function test_an_item_in_stock_prints_every_field(): void {
		self::assertSame(
			array(
				'ASIN: B0STUBITEM',
				'Title: Mikasa V200W Official Game Volleyball',
				'Image: https://m.media-amazon.com/images/I/71stubLarge.jpg',
				'Price: $69.95',
				'Savings: $10.04 (13%) off $79.99',
				'Availability: In stock (IN_STOCK: In Stock)',
				'URL: https://www.amazon.com/dp/B0STUBITEM?tag=vbvault-20&linkCode=ogi',
				'List price: $79.99 (LIST_PRICE)',
				'Seller: —',
				'Deal: —',
				'Brand: —',
				'Manufacturer: —',
				'Model: —',
				'Warranty: —',
				'Colour: —',
				'Size: —',
				'Dimensions: —',
				'EAN: —',
				'UPC: —',
				'Category: —',
				'Parent ASIN: B0PARENT01',
				'Images: 1',
				'Features:',
				'- FIVB approved for international play',
				'- Double-layer design for a soft touch',
			),
			AmazonCommand::lines( CatalogItem::from_creators( CatalogItemTest::recorded( 'getItems-ok.json' ) ) )
		);
	}

	public function test_the_full_data_of_a_real_answer_is_printed(): void {
		$lines = AmazonCommand::lines( CatalogItem::from_creators( CatalogItemTest::recorded( 'live-B000IXRCTQ-all.json' ) ) );
		foreach ( array(
			'List price: $42.99 (LIST_PRICE)',
			'Seller: Amazon.com (New, buy box)',
			'Deal: —',
			'Brand: Tachikara',
			'Manufacturer: Tachikara',
			'Model: SVMNC.GDW (part SVMNC.GDW)',
			'Warranty: 365-day Warranty, 1 time replacement',
			'Colour: Gold/White',
			'Size: Official',
			'Dimensions: height 3 inches, length 8 inches, weight 0.45 pounds, width 6 inches',
			'EAN: 0793917111029',
			'UPC: 793917111029',
			'Category: Indoor Volleyballs (#4); #1401 overall',
			'Parent ASIN: B000IXRDWW',
			'Images: 8',
		) as $line ) {
			self::assertContains( $line, $lines );
		}
	}

	public function test_empty_fields_print_a_dash(): void {
		$lines = AmazonCommand::lines( CatalogItem::from_creators( array( 'asin' => 'B0EMPTY001' ) ) );
		self::assertContains( 'Title: —', $lines );
		self::assertContains( 'Price: —', $lines );
		self::assertContains( 'Savings: —', $lines );
		self::assertContains( 'Availability: Out of stock', $lines );
		self::assertContains( 'Features: —', $lines );
	}

	public function test_an_item_is_printed_for_the_default_store(): void {
		$this->catalog->items['B0STUBITEM'] = CatalogItem::from_creators( CatalogItemTest::recorded( 'getItems-ok.json' ) );

		$printed = $this->run_command( array( ' b0stubitem ' ) );

		self::assertStringStartsWith( "ASIN: B0STUBITEM\nTitle: Mikasa V200W Official Game Volleyball", $printed );
		self::assertSame( 1, $this->catalog->asked );
	}

	public function test_an_asin_that_is_not_one_is_refused(): void {
		self::assertSame( 'error: InvalidAsin: ASIN is required.', $this->run_command( array() ) );
		self::assertSame( 'error: InvalidAsin: ASIN is required.', $this->run_command( array( 'not an asin!' ) ) );
		self::assertSame( 0, $this->catalog->asked );
	}

	public function test_all_and_resources_need_raw(): void {
		self::assertSame( 'error: --all and --resources need --raw.', $this->run_command( array( 'B0STUBITEM' ), array( 'all' => true ) ) );
		self::assertSame( 'error: --all and --resources need --raw.', $this->run_command( array( 'B0STUBITEM' ), array( 'resources' => 'itemInfo.title' ) ) );
	}

	public function test_an_unknown_store_is_refused_with_the_list(): void {
		$printed = $this->run_command( array( 'B0STUBITEM' ), array( 'country' => 'zz' ) );

		self::assertSame( 'error: Unknown store "zz". Use one of: us, au, br, ca, cn, fr, de, in, it, jp, mx, nl, se, sg, es, tr, ae, gb.', $printed );
	}

	public function test_without_credentials_it_says_not_set_up(): void {
		$this->credentials->stored = new Credentials();

		self::assertSame( 'error: Not set up: enter the Creators API credentials in Settings → Amazon, Amazon Product Data API.', $this->run_command( array( 'B0STUBITEM' ) ) );
		self::assertSame( 0, $this->catalog->asked );
	}

	public function test_credentials_amazon_refused_are_not_used(): void {
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );

		self::assertSame( 'error: Refused by Amazon on 2026-12-19 10:00:00 UTC (HTTP 401, invalid_client): check the credentials and Validate them again in Settings → Amazon.', $this->run_command( array( 'B0STUBITEM' ) ) );
		self::assertSame( 0, $this->catalog->asked );
	}

	public function test_an_amazon_error_is_printed_with_its_kind(): void {
		self::assertSame( 'error: NotFound: Product not found.', $this->run_command( array( 'B0MISSING1' ) ) );

		$this->catalog->failing = true;
		self::assertSame( 'error: HttpError: down', $this->run_command( array( 'B0MISSING1' ) ) );
	}

	public function test_raw_prints_the_body_and_asks_for_every_resource_by_default(): void {
		$this->catalog->raw_answer = array(
			'status' => 200,
			'body'   => '{"itemsResult":{}}',
		);

		self::assertSame( '{"itemsResult":{}}', $this->run_command( array( 'B0STUBITEM' ), array( 'raw' => true ) ) );
		self::assertSame(
			'{"itemsResult":{}}',
			$this->run_command(
				array( 'B0STUBITEM' ),
				array(
					'raw'       => true,
					'all'       => true,
					'resources' => 'itemInfo.title',
				)
			)
		);
		self::assertSame( array( null, null ), $this->catalog->raw );
		self::assertSame( array( 'gb', 'gb' ), $this->catalog->raw_countries );
	}

	public function test_raw_resources_are_split_and_trimmed(): void {
		$this->run_command(
			array( 'B0STUBITEM' ),
			array(
				'raw'       => true,
				'resources' => ' itemInfo.title, ,images.primary.large ',
				'country'   => 'DE',
			)
		);

		self::assertSame( array( array( 'itemInfo.title', 'images.primary.large' ) ), $this->catalog->raw );
		self::assertSame( array( 'de' ), $this->catalog->raw_countries );
	}

	public function test_a_raw_error_answer_is_printed_then_reported_with_its_status(): void {
		$this->catalog->raw_answer = array(
			'status' => 404,
			'body'   => '{"error":"x"}',
		);

		self::assertSame( "{\"error\":\"x\"}\nerror: HTTP 404", $this->run_command( array( 'B0STUBITEM' ), array( 'raw' => true ) ) );
	}
}
