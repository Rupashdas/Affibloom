<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Opportunity\ContentRow;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\OpportunitiesController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG17: what GET /opportunities/{links,domains,domains/{d}/links,content,posts/{id}/links} answer, pinned
 * before the per-kind choice moved into OpportunityQueryBuilder.
 */
final class OpportunitiesControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
	}

	private function template(): Template {
		$dir = sys_get_temp_dir() . '/affibloom-opportunities-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		foreach ( array( 'links', 'domains', 'domain-links', 'content', 'post-links' ) as $name ) {
			file_put_contents( $dir . '/admin/partials/opportunity-' . $name . '-list.php', '<?php echo "' . $name . ' " . count( $view["list"]->items ) . " [" . $view["query"]->search . "] " . $view["domain"] . " " . $view["url"];' );
		}

		return new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
	}

	private function place( int $id ): ProductLocation {
		return new ProductLocation( $id, DisplayType::TEXT, 'https://shop.test/a', 'anchor' );
	}

	private function controller( OpportunityRepository $repo ): OpportunitiesController {
		$service = new OpportunityService( $repo, new InMemoryLinkLocations() );

		return new OpportunitiesController( $service, new IntroBoxes( new InMemorySettingsRepository() ), $this->template() );
	}

	private function repo(): OpportunityRepository {
		$repo = $this->createStub( OpportunityRepository::class );
		$repo->method( 'links' )->willReturn( new OpportunityPage( array( new Opportunity( $this->place( 1 ), 'shop.test', 7, 'Post', 'https://site.test/p', 5, 'Product' ) ), 25, 2 ) );
		$repo->method( 'domains' )->willReturn( new OpportunityPage( array( new DomainCount( 'shop.test', 3, 'Product' ) ), 1, 1 ) );
		$repo->method( 'domain_links' )->willReturn( new OpportunityPage( array( new DetectedLink( $this->place( 2 ), 7, 'Post', 'https://site.test/p' ) ), 1, 1 ) );
		$repo->method( 'content' )->willReturn( new OpportunityPage( array( new ContentRow( 7, 'Post', 'https://site.test/p', '2026-01-01 00:00:00', 4, 1 ) ), 1, 1 ) );
		$repo->method( 'post_links' )->willReturn( new OpportunityPage( array( new DetectedLink( $this->place( 3 ), 7, 'Post', 'https://site.test/p' ) ), 1, 1 ) );
		$repo->method( 'export_count' )->willReturn( 0 );

		return $repo;
	}

	public function test_each_kind_answers_its_keys(): void {
		$controller = $this->controller( $this->repo() );
		$keys       = array( 'html', 'term', 'page', 'orderby', 'order', 'total', 'url', 'exports' );
		$base       = array(
			'search'       => 'shoes',
			'page'         => 2,
			'orderby'      => '',
			'order'        => '',
			'product'      => 0,
			'context'      => '',
			'domain'       => 'Shop.test',
			'post'         => 7,
			'show'         => '',
			'content_type' => '',
			'category'     => 0,
			'min_clicks'   => 0,
		);

		$expected = array(
			OpportunityQuery::LINKS        => array( 'links 1 [shoes] shop.test ', 25, 2 ),
			OpportunityQuery::DOMAINS      => array( 'domains 1 [shoes] shop.test ', 1, 1 ),
			OpportunityQuery::DOMAIN_LINKS => array( 'domain-links 1 [shoes] shop.test', 1, 1 ),
			OpportunityQuery::CONTENT      => array( 'content 1 [shoes] shop.test ', 1, 1 ),
			OpportunityQuery::POST_LINKS   => array( 'post-links 1 [shoes] shop.test ', 1, 1 ),
		);
		foreach ( $expected as $kind => $want ) {
			$data = $controller->list( $kind, new WP_REST_Request( $base ) )->get_data()['data'];

			$this->assertSame( $keys, array_keys( $data ), $kind );
			$this->assertStringStartsWith( $want[0], $data['html'], $kind );
			$this->assertSame( array( 'shoes', $want[1], $want[2] ), array( $data['term'], $data['total'], $data['page'] ), $kind );
			$this->assertSame( array( '', '' ), array( $data['orderby'], $data['order'] ), $kind );
			$this->assertStringStartsWith( 'https://site.test/wp-admin/admin.php?', $data['url'], $kind );
			$this->assertNull( $data['exports'], $kind );
		}
	}
}
