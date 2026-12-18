<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Opportunity\ContentRow;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG17: list-opportunities.
 */
final class OpportunityAbilitiesTest extends TestCase {

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array();

	/** @var list<array{string, OpportunityQuery}> What the repository was asked, by method. */
	private array $asked = array();

	/** @var list<int> The posts the acting user was asked about. */
	private array $checked = array();

	/** @var list<bool> Whether each candidate read was for the published hosts only. */
	private array $asked_candidates = array();

	/** @var list<bool> Whether each type read was for the published hosts only. */
	private array $asked_types = array();

	/** @var list<int> The non-public posts in the link index. */
	private array $candidates = array( 7, 8 );

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, int $post = 0 ): bool {
				if ( 'read_post' === $cap ) {
					$this->checked[] = $post;

					return ! in_array( $post, $this->hidden, true );
				}

				return 'affibloom_products' === $cap;
			}
		);
	}

	private function place( int $id ): ProductLocation {
		return new ProductLocation( $id, DisplayType::TEXT, 'https://shop.test/a', 'the anchor' );
	}

	private function repo(): OpportunityRepository {
		$note = function ( string $method ) {
			return function ( ...$args ) use ( $method ) {
				foreach ( $args as $arg ) {
					if ( $arg instanceof OpportunityQuery ) {
						$this->asked[] = array( $method . ( is_string( $args[0] ) ? ':' . $args[0] : '' ) . ( is_int( $args[0] ) ? ':' . $args[0] : '' ), $arg );
					}
				}
			};
		};
		$repo = $this->createStub( OpportunityRepository::class );
		$repo->method( 'links' )->willReturnCallback(
			function ( OpportunityQuery $q ) use ( $note ): OpportunityPage {
				$note( 'links' )( $q );

				return new OpportunityPage(
					array(
						new Opportunity( $this->place( 1 ), 'shop.test', 7, 'Public post', 'https://site.test/p', 5, 'Product' ),
						new Opportunity( $this->place( 2 ), 'shop.test', 8, 'Secret draft', 'https://site.test/?p=8', 5, 'Product' ),
					),
					25,
					$q->page
				);
			}
		);
		$repo->method( 'domains' )->willReturnCallback(
			function ( OpportunityQuery $q ) use ( $note ): OpportunityPage {
				$note( 'domains' )( $q );

				return new OpportunityPage( array( new DomainCount( 'shop.test', 3, 'Product' ), new DomainCount( 'plain.test', 1, '' ) ), 2, 1 );
			}
		);
		$repo->method( 'domain_links' )->willReturnCallback(
			function ( string $domain, OpportunityQuery $q ): OpportunityPage {
				$this->asked[] = array( 'domain_links:' . $domain, $q );

				return new OpportunityPage( array( new DetectedLink( $this->place( 3 ), 8, 'Secret draft', 'https://site.test/?p=8', true, 'shop.test', 5, 'Product' ) ), 1, 1 );
			}
		);
		$repo->method( 'content' )->willReturnCallback(
			function ( OpportunityQuery $q ): OpportunityPage {
				$this->asked[] = array( 'content', $q );

				return new OpportunityPage( array( new ContentRow( 7, 'Public post', 'https://site.test/p', '2026-01-01 00:00:00', 4, 1 ) ), 1, 1 );
			}
		);
		$repo->method( 'post_links' )->willReturnCallback(
			function ( int $post, OpportunityQuery $q ): OpportunityPage {
				$this->asked[] = array( 'post_links:' . $post, $q );

				return new OpportunityPage( array( new DetectedLink( $this->place( 4 ), $post, 'Public post', 'https://site.test/p' ) ), 1, 1 );
			}
		);

		return $repo;
	}

	private function ability(): Ability {
		$builder = new OpportunityQueryBuilder( new OpportunityService( $this->repo(), new InMemoryLinkLocations() ) );
		$hidden  = new HiddenHosts(
			function ( int $limit, bool $published ): array {
				$this->asked_candidates[] = $published;

				return $this->candidates;
			},
			function ( bool $published ): array {
				$this->asked_types[] = $published;

				return array() === $this->candidates ? array() : array( 'post' => true );
			}
		);
		$all     = ( new ContentAbilities( static fn() => throw new LogicException( 'not built' ), static fn() => $builder, static fn(): int => 1767225600, static fn() => throw new LogicException( 'not built' ), static fn() => $hidden ) )->abilities();

		return $all[1];
	}

	/** @return mixed */
	private function run_ability( ?array $input ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
	}

	private function refused( mixed $result, string $code, int $status ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertSame( 'affibloom/list-opportunities', $ability->name );
		$this->assertSame( Category::Content, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame(
			array(
				'rest:GET /opportunities/links',
				'rest:GET /opportunities/domains',
				'rest:GET /opportunities/domains/(?P<domain>[a-z0-9.-]+)/links',
				'rest:GET /opportunities/content',
				'rest:GET /opportunities/posts/(?P<post>\d+)/links',
				'ext:Api::opportunity_dismissed',
			),
			$ability->covers
		);
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_the_schema_bounds_every_input(): void {
		$schema = $this->ability()->input_schema;
		$props  = $schema['properties'];

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertSame( array( 'links', 'domains', 'domain_links', 'content', 'post_links' ), $props['kind']['enum'] );
		$this->assertSame( 200, $props['search']['maxLength'] );
		$this->assertSame( 253, $props['domain']['maxLength'] );
		$this->assertSame( '^[a-z0-9.-]+$', $props['domain']['pattern'] );
		$this->assertSame( array( 'asc', 'desc' ), $props['order']['enum'] );
		$this->assertSame( array( 'all', 'unmonetized' ), $props['show']['enum'] );
		$this->assertSame( array( 'post', 'page' ), $props['content_type']['enum'] );
		$this->assertSame( 1, $props['page']['minimum'] );
		foreach ( array( 'product', 'post', 'category' ) as $id ) {
			$this->assertSame( 1, $props[ $id ]['minimum'], $id );
		}
		$this->assertArrayNotHasKey( 'per_page', $props );
		$this->assertSame(
			array( 'url', 'post_title', 'suggestion', 'domain', 'count', 'post_modified', 'detection_title', 'detection_slug' ),
			$props['orderby']['enum']
		);
	}

	public function test_it_is_for_product_managers(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );
		$this->assertFalse( ( $this->ability()->permission )( array() ) );

		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
		$this->assertTrue( ( $this->ability()->permission )( array() ) );
	}

	public function test_each_kind_answers_its_rows_and_matches_the_output_schema(): void {
		$cases = array(
			'links'        => array( array(), array( 'row_id', 'post_id', 'post_title', 'url', 'anchor', 'suggested_product' ), 2 ),
			'domains'      => array( array(), array( 'domain', 'count', 'has_opportunities' ), 2 ),
			'domain_links' => array( array( 'domain' => 'shop.test' ), array( 'row_id', 'post_id', 'post_title', 'post_url', 'url', 'anchor', 'type', 'tied', 'monetized_with' ), 1 ),
			'content'      => array( array(), array( 'post_id', 'title', 'url', 'modified', 'links', 'monetized' ), 1 ),
			'post_links'   => array( array( 'post' => 7 ), array( 'row_id', 'post_id', 'post_title', 'post_url', 'url', 'anchor', 'type', 'tied', 'monetized_with' ), 1 ),
		);
		foreach ( $cases as $kind => list( $extra, $keys, $count ) ) {
			$answer = $this->run_ability( array( 'kind' => $kind ) + $extra );

			$this->assertIsArray( $answer, $kind );
			$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ), $kind );
			$this->assertSame( array( 'kind', 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $answer ), $kind );
			$this->assertSame( $kind, $answer['kind'] );
			$this->assertCount( $count, $answer['items'], $kind );
			$this->assertSame( $keys, array_keys( $answer['items'][0] ), $kind );
			$this->assertSame( 10, $answer['per_page'], $kind );
		}
	}

	public function test_no_input_lists_link_opportunities_and_the_page_is_reported(): void {
		$answer = $this->run_ability( null );

		$this->assertIsArray( $answer );
		$this->assertSame( array( 'links', 25, 1, 3 ), array( $answer['kind'], $answer['total'], $answer['page'], $answer['pages'] ) );
		$this->assertSame( OpportunityQuery::LINKS, $this->asked[0][1]->kind );
	}

	public function test_the_service_gets_cleaned_input(): void {
		$this->run_ability(
			array(
				'kind'    => 'links',
				'search'  => '  <b>shoes</b> ',
				'orderby' => 'url',
				'page'    => 3,
				'product' => 5,
			)
		);
		$links = $this->asked[0][1];

		$this->assertSame( array( 'shoes', 'url', 'asc', 3, 5 ), array( $links->search, $links->orderby, $links->order, $links->page, $links->product ) );
	}

	public function test_an_order_asked_for_is_kept_and_the_product_filter_is_for_links_only(): void {
		$this->run_ability(
			array(
				'kind'    => 'domains',
				'orderby' => 'count',
				'order'   => 'asc',
				'product' => 5,
			)
		);
		$domains = $this->asked[0][1];

		$this->assertSame( array( 'count', 'asc', 0 ), array( $domains->orderby, $domains->order, $domains->product ) );
	}

	public function test_content_gets_its_filter_bar(): void {
		$this->run_ability(
			array(
				'kind'       => 'content',
				'show'       => 'unmonetized',
				'min_clicks' => 4,
			)
		);

		$this->assertSame( OpportunityQuery::CONTENT, $this->asked[0][1]->kind );
	}

	public function test_a_domain_is_searched_in_lower_case_and_is_required_for_its_kind(): void {
		$this->run_ability(
			array(
				'kind'   => 'domain_links',
				'domain' => 'Shop.Test',
			)
		);
		$this->assertSame( 'domain_links:shop.test', $this->asked[0][0] );

		$this->refused( $this->run_ability( array( 'kind' => 'domain_links' ) ), 'affibloom_invalid_input', 400 );
		$this->refused(
			$this->run_ability(
				array(
					'kind'   => 'domain_links',
					'domain' => '  ',
				)
			),
			'affibloom_invalid_input',
			400
		);
	}

	public function test_a_posts_links_need_the_post(): void {
		$this->refused( $this->run_ability( array( 'kind' => 'post_links' ) ), 'affibloom_invalid_input', 400 );

		$this->run_ability(
			array(
				'kind' => 'post_links',
				'post' => 7,
			)
		);
		$this->assertSame( 'post_links:7', $this->asked[0][0] );
	}

	public function test_a_sort_the_list_does_not_have_is_refused(): void {
		$this->refused(
			$this->run_ability(
				array(
					'kind'    => 'domains',
					'orderby' => 'url',
				)
			),
			'affibloom_invalid_input',
			400
		);
		$this->assertSame( array(), $this->asked );
	}

	public function test_the_links_of_a_post_the_user_cannot_read_are_refused_and_nothing_is_listed(): void {
		$this->hidden = array( 7 );

		$result = $this->run_ability(
			array(
				'kind' => 'post_links',
				'post' => 7,
			)
		);

		$this->refused( $result, 'rest_forbidden', 403 );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_post_the_user_cannot_read_is_left_out_of_the_query_of_every_list_that_names_posts(): void {
		$this->hidden = array( 8 );

		foreach ( array( array( 'kind' => 'links' ), array( 'kind' => 'domains' ), array(
			'kind'   => 'domain_links',
			'domain' => 'shop.test',
		), array( 'kind' => 'content' ) ) as $input ) {
			$this->asked = array();
			$this->assertIsArray( $this->run_ability( $input ), json_encode( $input ) );
			$this->assertCount( 1, $this->asked, json_encode( $input ) );
			$this->assertSame( array( 8 ), $this->asked[0][1]->hidden, json_encode( $input ) );
		}
	}

	public function test_with_every_post_readable_nothing_is_left_out(): void {
		$this->run_ability( array( 'kind' => 'links' ) );

		$this->assertSame( array(), $this->asked[0][1]->hidden );
	}

	public function test_the_links_of_one_readable_post_ask_only_about_that_post(): void {
		$this->hidden = array( 8 );

		$answer = $this->run_ability(
			array(
				'kind' => 'post_links',
				'post' => 7,
			)
		);

		$this->assertIsArray( $answer );
		$this->assertSame( array( 7 ), array_values( array_unique( $this->checked ) ) );
		$this->assertSame( array(), $this->asked[0][1]->hidden );
	}

	public function test_each_candidate_post_is_asked_about_once_then_the_rows_are_checked(): void {
		$this->run_ability( array( 'kind' => 'links' ) );

		$this->assertSame( array( 7, 8, 7, 8 ), $this->checked );
	}

	public function test_a_published_post_that_fails_read_post_is_blanked_in_every_list(): void {
		$this->hidden     = array( 7, 8 );
		$this->candidates = array();

		$cases = array(
			'links'        => array( array(), 0, array( 'post_title', 'url', 'anchor' ), 'suggested_product' ),
			'domain_links' => array( array( 'domain' => 'shop.test' ), 0, array( 'post_title', 'post_url', 'url', 'anchor' ), 'monetized_with' ),
			'content'      => array( array(), 0, array( 'title', 'url', 'modified' ), '' ),
		);
		foreach ( $cases as $kind => list( $extra, $index, $blank, $named ) ) {
			$answer = $this->run_ability( array( 'kind' => $kind ) + $extra );

			$this->assertIsArray( $answer, $kind );
			$row = $answer['items'][ $index ];
			foreach ( $blank as $key ) {
				$this->assertSame( '', $row[ $key ], $kind . ' ' . $key );
			}
			$this->assertGreaterThan( 0, $row['post_id'], $kind );
		}
		$links = $this->run_ability( array( 'kind' => 'links' ) );
		$this->assertSame( array( 'id' => 5, 'name' => '' ), $links['items'][0]['suggested_product'] );
		$domain = $this->run_ability( array( 'kind' => 'domain_links', 'domain' => 'shop.test' ) );
		$this->assertSame( array( 'id' => 5, 'name' => '' ), $domain['items'][0]['monetized_with'] );
	}

	public function test_a_post_the_user_can_read_keeps_its_row_in_full(): void {
		$this->hidden = array( 8 );

		$answer = $this->run_ability( array( 'kind' => 'links' ) );

		$this->assertSame( array( 'Public post', 'https://shop.test/a', 'the anchor' ), array( $answer['items'][0]['post_title'], $answer['items'][0]['url'], $answer['items'][0]['anchor'] ) );
		$this->assertSame( array( '', '', '' ), array( $answer['items'][1]['post_title'], $answer['items'][1]['url'], $answer['items'][1]['anchor'] ) );
	}

	public function test_content_asks_only_for_the_published_candidates_and_a_post_list_for_none(): void {
		$this->run_ability( array( 'kind' => 'content' ) );
		$this->assertSame( array( true ), $this->asked_types );
		$this->assertSame( array( true ), $this->asked_candidates );

		$this->asked_types      = array();
		$this->asked_candidates = array();
		$this->run_ability( array( 'kind' => 'post_links', 'post' => 7 ) );
		$this->assertSame( array(), $this->asked_types );
		$this->assertSame( array(), $this->asked_candidates );

		$this->run_ability( array( 'kind' => 'links' ) );
		$this->assertSame( array( false ), $this->asked_types );
	}

	public function test_content_with_no_published_candidate_leaves_nothing_out(): void {
		$this->candidates = array();

		$this->run_ability( array( 'kind' => 'content' ) );

		$this->assertSame( array(), $this->asked[0][1]->hidden );
		$this->assertSame( array(), $this->asked_candidates );
	}

	public function test_the_builder_is_built_only_when_called(): void {
		$all = ( new ContentAbilities( static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ), static fn(): int => 0, static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ) ) )->abilities();

		$this->assertSame( 'affibloom/list-opportunities', $all[1]->name );
	}
}
