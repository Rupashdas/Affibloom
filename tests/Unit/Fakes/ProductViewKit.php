<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\LinkHealth\AmazonProductCheck;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Variant\SlugTaken;
use Affibloom\Interface\Products\ProductView;
use Affibloom\Interface\PublicLinks;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A ProductView built on in-memory parts, for the tests of the view and of get-product. The pieces stay public so a
 * test can fill them.
 */
final class ProductViewKit {

	public InMemoryProductRepository $products;
	public InMemoryAmazonProducts $amazon_rows;
	public InMemoryLinkIssues $issues;
	public InMemoryVariantRepository $variants;
	public InMemoryLinkLocations $locations;
	public InMemorySettingsRepository $settings;
	public InMemoryGroupRepository $groups;
	public InMemoryFieldRepository $library;
	/** @var array<string, int> Closed bars: "id:bar" => until. */
	public array $closed = array();
	/** @var array<int, int> Clicks in the window, by product. */
	public array $clicks = array();
	/** @var list<string> What the stores were asked, so a test can see nothing else was. */
	public array $touched          = array();
	public bool $amazon_configured = false;

	public function __construct( array $settings = array() ) {
		$this->products    = new InMemoryProductRepository();
		$this->amazon_rows = new InMemoryAmazonProducts();
		$this->issues      = new InMemoryLinkIssues();
		$this->variants    = new InMemoryVariantRepository();
		$this->locations   = new InMemoryLinkLocations();
		$this->settings    = new InMemorySettingsRepository( $settings );
		$this->groups      = new InMemoryGroupRepository();
		$this->library     = new InMemoryFieldRepository();
	}

	public function view(): ProductView {
		$kit       = $this;
		$dismissed = new class( $this ) implements AlertDismissals {
			public function __construct( private ProductViewKit $kit ) {}
			public function until( int $product_id, string $bar ): int {
				return $this->kit->closed[ "$product_id:$bar" ] ?? 0;
			}
			public function close( int $product_id, string $bar, int $until ): void {
				$this->kit->closed[ "$product_id:$bar" ] = $until;
			}
		};
		$check     = new class( $this ) implements AmazonProductCheck {
			public function __construct( private ProductViewKit $kit ) {}
			public function is_configured(): bool {
				return $this->kit->amazon_configured;
			}
			public function status( string $asin, string $country ): CheckResult {
				$this->kit->touched[] = 'amazon-asked';
				return CheckResult::not_executed();
			}
		};
		$store     = new class( $this ) implements ClickStore {
			public function __construct( private ProductViewKit $kit ) {}
			public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}
			public function total_since( string $day ): int {
				return 0;
			}
			public function by_location( string $day, array $location_ids ): array {
				return array();
			}
			public function delete_before( string $day ): void {}
			public function totals_since( string $day, array $product_ids ): array {
				return $this->kit->clicks;
			}
		};
		$state     = new class() implements RebuildStateRepository {
			public function get(): RebuildState {
				return new RebuildState( finished_at: '2026-12-01 00:00:00' );
			}
			public function save( RebuildState $state ): void {}
		};
		$taken     = new class() implements SlugTaken {
			public function by_other_variant( string $key, int $product_id ): bool {
				return false;
			}
			public function by_post( string $key ): bool {
				return false;
			}
			public function by_other_product( string $key, int $product_id ): bool {
				return false;
			}
		};
		$data      = new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->amazon_rows, $this->products );
		$issues    = new LinkIssueQuery( $this->issues, $this->settings, static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 10:00:00', new DateTimeZone( 'UTC' ) ), $this->products, $check, static fn(): int => 0, $dismissed );

		return new ProductView(
			new PublicLinks( $this->settings ),
			new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) ),
			new GroupService( $this->groups, $this->products ),
			new VariantService( $this->variants, $taken ),
			$issues,
			$data,
			new ClickReport( $store ),
			new LocationCounts( $this->locations, $state ),
			$this->settings,
			$this->issues,
			$this->products
		);
	}
}
