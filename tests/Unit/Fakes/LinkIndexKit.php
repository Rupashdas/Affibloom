<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Application\LinkIndex\DisplayResolver;
use Affibloom\Application\LinkIndex\Hosts;
use Affibloom\Application\LinkIndex\LinkIndexer;
use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Application\LinkIndex\LinkScanner;
use Affibloom\Application\LinkIndex\ProductResolver;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Domain\LinkIndex\HostContent;
use Affibloom\Domain\LinkIndex\LinkCandidate;
use Affibloom\Domain\LinkIndex\LinkClassifier;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;

/**
 * The link index's rebuild over fakes, with what it did recorded (Phase A, Task AG49). Post 7 holds three links
 * (shop.test/a twice and shop.test/b); post 8 is not indexed; posts 7 and 9 are the indexed ones the rebuild walks.
 */
final class LinkIndexKit {

	/** The index, which records every write ("replace 7", "delete 8"). */
	public InMemoryLinkLocations $rows;

	public InMemoryProductRepository $products;

	/** @var list<int> The hosts `affibloom_link_index_indexed` was told of. */
	public array $indexed = array();

	/** @var list<string> What the scanner was asked to read, by post. */
	public array $scanned = array();

	/** The background rebuild's state. */
	public RebuildState $state;

	/** How many times a batch was queued. */
	public int $dispatched = 0;

	/** @var list<int> The posts the rebuild walks. */
	public array $host_ids = array( 7, 9 );

	public function __construct() {
		$this->rows     = new InMemoryLinkLocations();
		$this->products = new InMemoryProductRepository();
		$this->state    = new RebuildState();
	}

	/**
	 * The indexer, which tells `$indexed` of each host it writes (as the plugin's does with the action).
	 */
	public function indexer(): LinkIndexer {
		$kit     = $this;
		$content = new class() implements ContentSource {
			public function read( int $host_id ): ?HostContent {
				return in_array( $host_id, array( 7, 9 ), true ) ? new HostContent( $host_id, 'https://site.test/p/', array( 'content' => 'a b a' ) ) : null;
			}
		};
		$scanner = new class( $kit ) implements LinkScanner {
			public function __construct( private LinkIndexKit $kit ) {}

			public function scan( string $html ): array {
				$this->kit->scanned[] = $html;

				return array_map( static fn( string $name ): LinkCandidate => new LinkCandidate( 'https://shop.test/' . $name ), explode( ' ', $html ) );
			}

			public function displays( string $html ): array {
				return array();
			}
		};
		$links   = new ProductResolver( $this->products );

		return new LinkIndexer(
			$content,
			$scanner,
			$links,
			new DisplayResolver( $this->products, new InMemoryGroupRepository(), $links ),
			new LinkClassifier( 'https://site.test' ),
			$this->rows,
			function ( int $host ): void {
				$this->indexed[] = $host;
			}
		);
	}

	/**
	 * The rebuild over the indexer above.
	 */
	public function rebuild(): LinkIndexRebuild {
		$kit   = $this;
		$hosts = new class( $kit ) implements Hosts {
			public function __construct( private LinkIndexKit $kit ) {}

			public function ids(): array {
				return $this->kit->host_ids;
			}

			public function changed_since( string $gmt ): array {
				return array();
			}
		};
		$state = new class( $kit ) implements RebuildStateRepository {
			public function __construct( private LinkIndexKit $kit ) {}

			public function get(): RebuildState {
				return $this->kit->state;
			}

			public function save( RebuildState $state ): void {
				$this->kit->state = $state;
			}
		};
		$job   = new class( $kit ) implements BackgroundJob {
			public function __construct( private LinkIndexKit $kit ) {}

			public function dispatch( int $delay = 0 ): void {
				++$this->kit->dispatched;
			}
		};

		return new LinkIndexRebuild( $hosts, $this->indexer(), $state, $job, $this->rows );
	}
}
