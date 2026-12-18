<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG31: the read-only count behind start-bulk-add's dry run.
 */
final class BulkAddPreviewTest extends TestCase {

	private InMemoryProductRepository $products;

	private FakePageFetcher $fetcher;

	/** @var list<string> What the stores were asked to do. */
	private array $writes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->fetcher  = new FakePageFetcher();
	}

	private function service( array $settings_values = array() ): BulkAddService {
		$test     = $this;
		$runs     = new class( $test ) implements BulkRunRepository {
			public function __construct( private BulkAddPreviewTest $test ) {}
			public function get(): ?BulkRun {
				return null;
			}
			public function save( BulkRun $run ): void {
				$this->test->wrote( 'save run' );
			}
		};
		$job      = new class( $test ) implements BackgroundJob {
			public function __construct( private BulkAddPreviewTest $test ) {}
			public function dispatch( int $delay = 0 ): void {
				$this->test->wrote( 'dispatch' );
			}
		};
		$settings = new InMemorySettingsRepository( array_merge( array( 'default_country' => 'us' ), $settings_values ) );
		$resolver = new LinkResolver( $this->fetcher );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return new BulkAddService( $service, $runs, $job, static fn(): float => 1_800_000_000.0 );
	}

	public function wrote( string $what ): void {
		$this->writes[] = $what;
	}

	public function test_it_counts_the_links_and_the_amazon_ones_among_them(): void {
		$preview = $this->service()->preview( array( 'https://www.amazon.com/dp/B0AAAAAAA1', 'https://example.com/boots', 'b0bbbbbbb2', 'https://www.amazon.co.uk/dp/B0CCCCCCC3' ) );

		$this->assertSame(
			array(
				'total'        => 4,
				'amazon_links' => 3,
			),
			$preview
		);
	}

	public function test_blank_lines_and_the_tenth_link_cap_count_as_a_run_would(): void {
		$lines = array( '', '  ' );
		for ( $i = 1; $i <= 12; ++$i ) {
			$lines[] = 'https://www.amazon.com/dp/B0AAAAAA' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT );
		}

		$this->assertSame(
			array(
				'total'        => 10,
				'amazon_links' => 10,
			),
			$this->service()->preview( $lines )
		);
	}

	public function test_a_line_that_is_not_a_link_counts_in_the_total_but_is_not_amazon(): void {
		$this->assertSame(
			array(
				'total'        => 2,
				'amazon_links' => 0,
			),
			$this->service()->preview( array( 'not a link ??', 'https://example.com/a' ) )
		);
	}

	public function test_it_stores_nothing_and_starts_nothing(): void {
		$this->service()->preview( array( 'https://www.amazon.com/dp/B0AAAAAAA1', 'https://example.com/boots' ) );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_a_geni_us_link_counts_when_geni_us_formatting_is_not_kept(): void {
		$preview = $this->service( array( 'keep_genius_formatting' => false ) )->preview( array( 'https://geni.us/abc', 'https://example.com/boots' ) );

		$this->assertSame( 1, $preview['amazon_links'] );
		$this->assertSame( array(), $this->fetcher->asked, 'A dry run makes no request.' );
	}

	public function test_a_geni_us_link_does_not_count_when_geni_us_formatting_is_kept(): void {
		$preview = $this->service( array( 'keep_genius_formatting' => true ) )->preview( array( 'https://geni.us/abc' ) );

		$this->assertSame( 0, $preview['amazon_links'] );
		$this->assertSame( array(), $this->fetcher->asked );
	}
}
