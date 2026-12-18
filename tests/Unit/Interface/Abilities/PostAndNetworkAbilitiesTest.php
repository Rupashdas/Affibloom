<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Application\Uninstall\PostsUsingAffibloom;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Definitions\LinkAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG19: list-posts-using-affibloom and detect-affiliate-network.
 */
final class PostAndNetworkAbilitiesTest extends TestCase {

	/** @var list<int> The posts the acting user may not read. */
	private array $unreadable = array();

	/** @var list<int> The posts the acting user may not edit. */
	private array $uneditable = array();

	/** @var list<array{int, int}> What the index was asked: offset, limit. */
	private array $asked = array();

	/** @var list<int> The posts the index was last told to leave out. */
	private array $told_out = array();

	/** @var list<int>|null The posts the index calls candidates; null: all it holds. */
	private ?array $candidates = null;

	/** @var list<int> What the index holds, newest first. */
	private array $index = array( 30, 20, 10 );

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, int $post = 0 ): bool {
				return match ( $cap ) {
					'read_post' => ! in_array( $post, $this->unreadable, true ),
					'edit_post' => ! in_array( $post, $this->uneditable, true ),
					default     => 'affibloom_products' === $cap,
				};
			}
		);
		Functions\when( 'get_the_title' )->alias( static fn( int $id ): string => 'Post ' . $id );
		Functions\when( 'get_permalink' )->alias( static fn( int $id ): string => 'https://site.test/?p=' . $id );
		Functions\when( 'get_post_type' )->alias( static fn( int $id ): string => 10 === $id ? 'page' : 'post' );
		Functions\when( 'get_post_status' )->alias( static fn( int $id ): string => 20 === $id ? 'draft' : 'publish' );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id, string $context ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
	}

	private function posts(): PostsUsingAffibloom {
		return new class( $this ) implements PostsUsingAffibloom {
			public function __construct( private PostAndNetworkAbilitiesTest $test ) {}
			public function first( int $limit ): array {
				return $this->page( 0, $limit );
			}
			public function page( int $offset, int $limit, array $hidden = array() ): array {
				$this->test->record( $offset, $limit, $hidden );
				$kept = array_values( array_diff( $this->test->index(), $hidden ) );

				return array(
					'ids'   => array_slice( $kept, $offset, $limit ),
					'total' => count( $kept ),
				);
			}
		};
	}

	/** @param list<int> $hidden The posts the ability told the index to leave out. */
	public function record( int $offset, int $limit, array $hidden = array() ): void {
		$this->asked[]  = array( $offset, $limit );
		$this->told_out = $hidden;
	}

	/** @return list<int> */
	public function index(): array {
		return $this->index;
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$posts   = $this->posts();
		$network = new NetworkDetection( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ) );

		$hidden  = new HiddenHosts( fn( int $limit ): array => $this->candidates ?? $this->index, static fn(): array => array( 'post' => true ) );

		return array_merge(
			( new ContentAbilities( static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ), static fn(): int => 0, static fn() => $posts, static fn() => $hidden ) )->abilities(),
			( new LinkAbilities( static fn() => $network, static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ) ) )->abilities()
		);
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( $name );
	}

	private function run_ability( string $name, ?array $input ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	public function test_the_abilities_and_what_they_cover(): void {
		foreach ( array( 'list-posts-using-affibloom', 'detect-affiliate-network' ) as $name ) {
			$ability = $this->ability( $name );

			$this->assertSame( Category::Content, $ability->category, $name );
			$this->assertSame( Toolset::Main, $ability->toolset, $name );
			$this->assertTrue( $ability->annotations->readonly, $name );
			$this->assertSame( array(), CatalogRules::problems( array( $ability ) ), $name );
		}
	}

	public function test_the_schemas_bound_every_input(): void {
		$list = $this->ability( 'list-posts-using-affibloom' )->input_schema;
		$this->assertFalse( $list['additionalProperties'] );
		$this->assertSame( 1, $list['properties']['page']['minimum'] );
		$this->assertSame( array( 1, 50, 10 ), array( $list['properties']['per_page']['minimum'], $list['properties']['per_page']['maximum'], $list['properties']['per_page']['default'] ) );
		$this->assertArrayNotHasKey( 'required', $list );

		$detect = $this->ability( 'detect-affiliate-network' )->input_schema;
		$this->assertFalse( $detect['additionalProperties'] );
		$this->assertSame( array( 'url' ), $detect['required'] );
		$this->assertSame( 2000, $detect['properties']['url']['maxLength'] );
		$this->assertSame( 1, $detect['properties']['url']['minLength'] );
	}

	public function test_both_are_for_product_managers(): void {
		foreach ( array( 'list-posts-using-affibloom', 'detect-affiliate-network' ) as $name ) {
			Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );
			$this->assertFalse( ( $this->ability( $name )->permission )( array() ), $name );

			Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
			$this->assertTrue( ( $this->ability( $name )->permission )( array() ), $name );
		}
	}

	public function test_the_list_answers_a_page_and_matches_the_output_schema(): void {
		$answer = $this->run_ability( 'list-posts-using-affibloom', null );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-posts-using-affibloom' )->output_schema, $answer ) );
		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $answer ) );
		$this->assertSame( array( 3, 1, 10, 1 ), array( $answer['total'], $answer['page'], $answer['per_page'], $answer['pages'] ) );
		$this->assertSame( array( 'id', 'title', 'type', 'status', 'edit_url', 'url' ), array_keys( $answer['items'][0] ) );
		$this->assertSame(
			array(
				'id'       => 30,
				'title'    => 'Post 30',
				'type'     => 'post',
				'status'   => 'publish',
				'edit_url' => 'https://site.test/wp-admin/post.php?post=30&action=edit',
				'url'      => 'https://site.test/?p=30',
			),
			$answer['items'][0]
		);
		$this->assertSame( array( 'page', 'draft' ), array( $answer['items'][2]['type'], $answer['items'][1]['status'] ) );
	}

	public function test_a_page_is_an_offset_and_a_limit(): void {
		$this->index = range( 100, 1, -1 );

		$answer = $this->run_ability( 'list-posts-using-affibloom', array( 'page' => 3, 'per_page' => 20 ) );

		$this->assertSame( array( array( 40, 20 ) ), $this->asked );
		$this->assertSame( array( 100, 3, 20, 5 ), array( $answer['total'], $answer['page'], $answer['per_page'], $answer['pages'] ) );
		$this->assertSame( 60, $answer['items'][0]['id'] );
	}

	public function test_a_page_past_the_end_is_empty_not_an_error(): void {
		$answer = $this->run_ability( 'list-posts-using-affibloom', array( 'page' => 9 ) );

		$this->assertSame( array(), $answer['items'] );
		$this->assertSame( array( 3, 9, 1 ), array( $answer['total'], $answer['page'], $answer['pages'] ) );
	}

	public function test_a_post_the_user_cannot_read_is_not_listed_counted_or_described(): void {
		$this->unreadable = array( 20 );

		$answer = $this->run_ability( 'list-posts-using-affibloom', null );

		$this->assertSame( array( 30, 10 ), array_column( $answer['items'], 'id' ) );
		$this->assertSame( array( 2, 1 ), array( $answer['total'], $answer['pages'] ) );
		$this->assertSame( array( 20 ), $this->told_out, 'The index is told to leave the post out, so it cannot move the counts or the paging.' );
		$this->assertStringNotContainsString( 'Post 20', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'p=20', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'draft', (string) json_encode( $answer ), 'Not even its status.' );
		$this->assertSame( 'Post 30', $answer['items'][0]['title'] );
	}

	public function test_a_published_post_the_index_did_not_flag_is_blanked_when_the_user_cannot_read_it(): void {
		$this->candidates = array();
		$this->unreadable = array( 20 );

		$answer = $this->run_ability( 'list-posts-using-affibloom', null );

		$this->assertSame( array( 30, 20, 10 ), array_column( $answer['items'], 'id' ), 'The ID stays, so the paging does.' );
		$this->assertSame( array( '', '', '', '' ), array( $answer['items'][1]['title'], $answer['items'][1]['type'], $answer['items'][1]['status'], $answer['items'][1]['url'] ) );
		$this->assertStringNotContainsString( 'Post 20', (string) json_encode( $answer ) );
		$this->assertSame( array( 'Post 30', 'post', 'publish' ), array( $answer['items'][0]['title'], $answer['items'][0]['type'], $answer['items'][0]['status'] ) );
	}

	public function test_nothing_is_left_out_for_a_user_who_may_read_every_post(): void {
		$this->run_ability( 'list-posts-using-affibloom', null );

		$this->assertSame( array(), $this->told_out );
	}

	public function test_the_edit_link_needs_edit_post(): void {
		$this->uneditable = array( 30 );

		$answer = $this->run_ability( 'list-posts-using-affibloom', null );

		$this->assertSame( '', $answer['items'][0]['edit_url'] );
		$this->assertSame( 'Post 30', $answer['items'][0]['title'] );
		$this->assertNotSame( '', $answer['items'][1]['edit_url'] );
	}


	public function test_a_known_network_answers_its_ids_and_matches_the_output_schema(): void {
		$answer = $this->run_ability( 'detect-affiliate-network', array( 'url' => 'https://goto.walmart.com/c/3512787/565706/9383?u=https%3A%2F%2Fwww.walmart.com%2Fip%2F1' ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'detect-affiliate-network' )->output_schema, $answer ) );
		$this->assertTrue( $answer['found'] );
		$this->assertSame( array( 'slug' => 'impact', 'name' => 'Impact' ), $answer['network'] );
		$this->assertSame( array( '3512787', '9383', 'walmart.com' ), array( $answer['affiliate_id'], $answer['advertiser_id'], $answer['domain'] ) );
	}

	public function test_amazon_is_named_but_not_read(): void {
		$answer = $this->run_ability( 'detect-affiliate-network', array( 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=me-20' ) );

		$this->assertTrue( $answer['found'] );
		$this->assertTrue( $answer['is_amazon'] );
		$this->assertFalse( $answer['auto_detected'] );
		$this->assertSame( '', $answer['affiliate_id'] );
	}

	public function test_an_unknown_link_is_a_found_false_answer_not_an_error(): void {
		$answer = $this->run_ability( 'detect-affiliate-network', array( 'url' => 'https://example.com/page' ) );

		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'detect-affiliate-network' )->output_schema, $answer ) );
		$this->assertFalse( $answer['found'] );
		$this->assertNull( $answer['network'] );
		$this->assertSame( '', $answer['affiliate_id'] );
	}

	public function test_a_value_that_is_not_an_http_address_is_a_400(): void {
		foreach ( array( 'not a url', 'javascript:alert(1)', 'ftp://shop.example/x', 'goto.walmart.com/c/1/2/3', '//shop.example/x', 'https://' ) as $url ) {
			$result = $this->run_ability( 'detect-affiliate-network', array( 'url' => $url ) );

			$this->assertInstanceOf( WP_Error::class, $result, $url );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code(), $url );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), $url );
		}
	}

	public function test_the_services_are_built_only_when_called(): void {
		$never     = static fn() => throw new LogicException( 'not built' );
		$abilities = array_merge( ( new ContentAbilities( $never, $never, static fn(): int => 0, $never, $never ) )->abilities(), ( new LinkAbilities( $never, $never, $never ) )->abilities() );

		$this->assertCount( 6, $abilities );
		$this->assertSame( array( 'affibloom/list-posts-using-affibloom', 'affibloom/detect-affiliate-network' ), array( $abilities[2]->name, $abilities[3]->name ) );
	}
}
