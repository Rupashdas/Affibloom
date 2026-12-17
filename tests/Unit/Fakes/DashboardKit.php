<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\LinkHealth\AmazonProductCheck;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\PublicLinks;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The Dashboard's services built on in-memory parts, for the tests of the controller, the screen's query and the
 * list-products and get-dashboard-summary abilities. The product repository and the opportunity repository are given, so a
 * test can record what each was asked.
 */
final class DashboardKit {

	public InMemoryGroupRepository $groups;
	public InMemoryLinkIssues $issues;
	public InMemoryLinkLocations $locations;
	public InMemorySettingsRepository $settings;
	/** @var array<int, int> Clicks in the window, by product. */
	public array $clicks           = array();
	public int $clicks_total       = 0;
	public bool $amazon_configured = false;
	/** @var list<\Affibloom\Application\Shell\JobStatus> */
	public array $running = array();

	public function __construct( public ProductRepository $products, public OpportunityRepository $opportunities ) {
		$this->groups    = new InMemoryGroupRepository();
		$this->issues    = new InMemoryLinkIssues();
		$this->locations = new InMemoryLinkLocations();
		$this->settings  = new InMemorySettingsRepository();
	}

	public function product_service(): ProductService {
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $this->settings );

		return new ProductService( $this->products, $resolver, $this->settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
	}

	public function group_service(): GroupService {
		return new GroupService( $this->groups, $this->products );
	}

	public function public_links(): PublicLinks {
		return new PublicLinks( $this->settings );
	}

	public function alerts(): LinkIssueQuery {
		$dismissed = new class() implements AlertDismissals {
			public function until( int $product_id, string $bar ): int {
				return 0;
			}
			public function close( int $product_id, string $bar, int $until ): void {}
		};
		$check     = new class( $this ) implements AmazonProductCheck {
			public function __construct( private DashboardKit $kit ) {}
			public function is_configured(): bool {
				return $this->kit->amazon_configured;
			}
			public function status( string $asin, string $country ): CheckResult {
				return CheckResult::not_executed();
			}
		};

		return new LinkIssueQuery( $this->issues, $this->settings, static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 10:00:00', new DateTimeZone( 'UTC' ) ), $this->products, $check, static fn(): int => 0, $dismissed );
	}

	public function location_counts(): LocationCounts {
		$state = new class() implements RebuildStateRepository {
			public function get(): RebuildState {
				return new RebuildState( finished_at: '2026-12-01 00:00:00' );
			}
			public function save( RebuildState $state ): void {}
		};

		return new LocationCounts( $this->locations, $state );
	}

	public function click_report(): ClickReport {
		$kit = $this;

		return new ClickReport(
			new class( $kit ) implements ClickStore {
				public function __construct( private DashboardKit $kit ) {}
				public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}
				public function total_since( string $day ): int {
					return $this->kit->clicks_total;
				}
				public function by_location( string $day, array $location_ids ): array {
					return array();
				}
				public function delete_before( string $day ): void {}
				public function totals_since( string $day, array $product_ids ): array {
					return $this->kit->clicks;
				}
			}
		);
	}

	public function opportunity_service(): OpportunityService {
		return new OpportunityService( $this->opportunities, $this->locations );
	}

	public function job_board(): JobBoard {
		return new JobBoard( $this->running );
	}

	/**
	 * The query the screen, the route and the abilities share.
	 */
	public function query( bool $with_jobs = true ): DashboardQuery {
		return new DashboardQuery( $this->product_service(), $this->group_service(), $this->public_links()->of( ... ), $this->alerts(), $this->location_counts(), $this->click_report(), $this->opportunity_service(), $with_jobs ? $this->job_board() : null );
	}
}
