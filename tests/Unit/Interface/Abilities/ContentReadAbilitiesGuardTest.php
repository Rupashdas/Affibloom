<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Application\Exports\CsvBuilder;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Application\LinkHealth\IssueLinksExport;
use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Application\Opportunities\ContentExport;
use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Uninstall\PostsUsingAffibloom;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Domain\Opportunity\ContentRow;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Definitions\LinkAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Front\ClickScript;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Interface\Front\LinkAttributesFilter;
use Affibloom\Interface\Preview\PostLinkInspector;
use Affibloom\Interface\PublicLinks;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, batch A.6 (AG17 to AG21): what the seven content and report reads share. Who may call each, which inputs the
 * schemas let through, that a post the acting user may not read is never named, and that none of them writes, enqueues,
 * redirects, fetches or logs a click.
 */
final class ContentReadAbilitiesGuardTest extends TestCase {

	private const NAMES = array(
		'affibloom/list-opportunities',
		'affibloom/list-link-issues',
		'affibloom/export-data',
		'affibloom/list-posts-using-affibloom',
		'affibloom/detect-affiliate-network',
		'affibloom/resolve-cloaked-link',
		'affibloom/inspect-post-links',
	);

	/** The strings that name the post the user cannot read, or what is in it. */
	private const SECRETS = array( 'SECRETTITLE', 'SECRETANCHOR', 'secret.example', 'secret-post', '?p=8', 'SecretCat', 'SUGGESTEDSECRET' );

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array( 8 );

	/** @var list<int> The posts the acting user may not edit. */
	private array $uneditable = array();

	/** @var list<array{int, int}> What the posts index was asked: offset, limit. */
	private array $index_asked = array();

	/** @var list<list<int>> The hosts each opportunities query and each posts-index page was told to leave out. */
	private array $left_out = array();

	private InMemoryProductRepository $repo;

	private DashboardKit $kit;

	private OpportunityRepository $opportunities;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$includes = affibloom_test_wp_includes();
		if ( null === $includes ) {
			self::markTestSkipped( 'WordPress\'s HTML parser is read from the install the plugin sits in, or from WP_ROOT.' );
		}
		if ( ! class_exists( \WP_HTML_Tag_Processor::class, false ) ) {
			require_once $includes . 'class-wp-token-map.php';
			foreach ( array( 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $file ) {
				require_once $includes . 'html-api/' . $file . '.php';
			}
		}
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ): string => (string) json_encode( $value ) );
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '<p><a href="https://other.test/x">x</a></p>' );
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'get_post' )->alias( static fn( int $id ) => $id > 0 && $id < 100 ? (object) array( 'ID' => $id ) : null );
		Functions\when( 'get_the_title' )->alias( fn( int $id ): string => in_array( $id, $this->hidden, true ) ? 'SECRETTITLE' : 'Post ' . $id );
		Functions\when( 'get_permalink' )->alias( fn( int $id ): string => in_array( $id, $this->hidden, true ) ? 'https://site.test/?p=' . $id : 'https://site.test/post-' . $id . '/' );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				$post = $args[0] ?? 0;
				$post = is_object( $post ) ? $post->ID : (int) $post;
				return match ( $cap ) {
					'read_post' => ! in_array( $post, $this->hidden, true ),
					'edit_post' => ! in_array( $post, $this->uneditable, true ),
					default     => in_array( $cap, $this->caps, true ),
				};
			}
		);
		$this->repo          = new InMemoryProductRepository();
		$this->opportunities = $this->createMock( OpportunityRepository::class );
		$this->kit           = new DashboardKit( $this->repo, $this->opportunities );
		$this->fill_repository();
	}

	private function place( int $id, string $url = 'https://secret.example/x', string $anchor = 'SECRETANCHOR' ): ProductLocation {
		return new ProductLocation( $id, DisplayType::TEXT, $url, $anchor );
	}

	/** Every list answers a row in the post the user may not read (8), and one in a post they may (7). */
	private function fill_repository(): void {
		$repo = $this->opportunities;
		$repo->method( 'links' )->willReturnCallback(
			function ( OpportunityQuery $q ): OpportunityPage {
				$this->left_out[] = $q->hidden;
				$rows             = array_values(
					array_filter(
						array(
							new Opportunity( $this->place( 1, 'https://shop.test/a', 'Public anchor' ), 'shop.test', 7, 'Public post', 'https://site.test/p', 5, 'Product' ),
							new Opportunity( $this->place( 2 ), 'secret.example', 8, 'SECRETTITLE', 'https://site.test/?p=8', 5, 'Product' ),
						),
						static fn( Opportunity $row ): bool => ! in_array( $row->host_id, $q->hidden, true )
					)
				);

				return new OpportunityPage( $rows, count( $rows ), $q->page );
			}
		);
		$repo->method( 'domains' )->willReturnCallback(
			function ( OpportunityQuery $q ): OpportunityPage {
				$this->left_out[] = $q->hidden;

				return new OpportunityPage( array( new DomainCount( 'shop.test', 3, 'Product' ) ), 1, 1 );
			}
		);
		$repo->method( 'domain_links' )->willReturnCallback(
			function ( string $domain, OpportunityQuery $q ): OpportunityPage {
				$this->left_out[] = $q->hidden;
				$rows             = in_array( 8, $q->hidden, true ) ? array() : array( new DetectedLink( $this->place( 3 ), 8, 'SECRETTITLE', 'https://site.test/?p=8', true, 'secret.example', 5, 'Product' ) );

				return new OpportunityPage( $rows, count( $rows ), 1 );
			}
		);
		$repo->method( 'content' )->willReturnCallback(
			function ( OpportunityQuery $q ): OpportunityPage {
				$this->left_out[] = $q->hidden;
				$rows             = array_values(
					array_filter(
						array( new ContentRow( 8, 'SECRETTITLE', 'https://site.test/?p=8', '2026-01-01 00:00:00', 4, 1 ), new ContentRow( 7, 'Public post', 'https://site.test/p', '2026-01-01 00:00:00', 4, 1 ) ),
						static fn( ContentRow $row ): bool => ! in_array( $row->host_id, $q->hidden, true )
					)
				);

				return new OpportunityPage( $rows, count( $rows ), 1 );
			}
		);
		// A post's links are only ever the readable post asked for (the unreadable one is a 403 before this is read).
		$repo->method( 'post_links' )->willReturnCallback( fn( int $post, OpportunityQuery $q ): OpportunityPage => new OpportunityPage( array( new DetectedLink( $this->place( 4, 'https://shop.test/p', 'Public anchor' ), $post, 'Public post', 'https://site.test/p' ) ), 1, 1 ) );

		$post = static fn( string $id, string $title, string $url ): array => array(
			'host_id'       => $id,
			'post_title'    => $title,
			'host_url'      => $url,
			'post_type'     => 'post',
			'post_modified' => '2026-12-01 10:00:00',
			'clicks'        => '2',
			'unmonetized'   => '1',
		);
		$link = static fn( string $row, string $host, string $url, string $anchor ): array => array(
			'id'           => $row,
			'host_id'      => $host,
			'anchor_text'  => $anchor,
			'url'          => $url,
			'domain'       => parse_url( $url, PHP_URL_HOST ),
			'link_type'    => 'text',
			'display_type' => 'text',
			'source'       => 'content',
			'occurrence'   => '0',
		);
		$repo->method( 'export_posts' )->willReturn( array( $post( '7', 'Open', 'https://site.test/open' ), $post( '8', 'SECRETTITLE', 'https://site.test/secret-post' ) ) );
		$repo->method( 'export_links' )->willReturn( array( $link( '11', '7', 'https://shop.example/a', 'Buy' ), $link( '12', '8', 'https://secret.example/b', 'SECRETANCHOR' ) ) );
		$repo->method( 'categories' )->willReturn(
			array(
				7 => 'News',
				8 => 'SecretCat',
			)
		);
		$repo->method( 'suggestions' )->willReturn(
			array(
				'secret.example' => array(
					'id'    => 5,
					'title' => 'SUGGESTEDSECRET',
				),
			)
		);
		$repo->method( 'export_count' )->willReturn( 2 );
	}

	/** @return array<string, Ability> */
	private function all(): array {
		$products = $this->kit->products;
		$issues   = new IssueLinksExport(
			$products,
			$this->kit->issues,
			new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) ),
			static fn( array $ids ): array => array(),
			static fn( array $ids ): array => array(),
			$this->kit->alerts()
		);
		$content  = new ContentExport( $this->opportunities, $this->createMock( ContentSource::class ), static fn( int $id ): string => 'https://site.test/edit/' . $id );
		$csv      = new CsvBuilder( $this->kit->product_service(), $this->kit->group_service(), ( new ProductResource() )->full( ... ) );
		$never    = static fn() => throw new LogicException( 'Not used by these abilities.' );

		$builder  = new OpportunityQueryBuilder( new OpportunityService( $this->opportunities, new InMemoryLinkLocations() ) );
		$test     = $this;
		$index    = new class( $test ) implements PostsUsingAffibloom {
			public function __construct( private ContentReadAbilitiesGuardTest $test ) {}
			public function first( int $limit ): array {
				return $this->page( 0, $limit );
			}
			public function page( int $offset, int $limit, array $hidden = array() ): array {
				$this->test->index_asked( $offset, $limit, $hidden );
				$kept = array_values( array_diff( array( 8, 7, 6 ), $hidden ) );

				return array(
					'ids'   => array_slice( $kept, $offset, $limit ),
					'total' => count( $kept ),
				);
			}
		};
		$network  = new NetworkDetection( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ) );
		$sub_ids  = new class() implements NetworkSubIds {
			public function first_for( string $url ): ?string {
				return null;
			}
		};
		$settings = new InMemorySettingsRepository( array( 'link_prefix' => 'go' ) );
		$cloak    = new CloakTargetPreview( new CloakResolver( $this->repo, new InMemoryVariantRepository() ), $settings, new WpPostSlugGuard(), $sub_ids );
		$rendered = new RenderedLinks( new InMemoryLinkLocations(), new InMemoryProductRepository() );
		$public   = new PublicLinks( $settings );
		$inspect  = new PostLinkInspector( new LinkAttributesFilter( $rendered, $public ), new DisplayRenderFilter( $rendered, $settings ), new ClickScript( 'https://site.test/p/', '1', $settings ), new BoxDetector(), $public, $settings );

		$abilities = array_merge(
			( new ContentAbilities( $never, static fn() => $builder, static fn(): int => 1797588000, static fn() => $index, static fn() => new HiddenHosts( static fn( int $limit ): array => array( 6, 7, 8 ), static fn(): array => array( 'post' => true ) ) ) )->abilities(),
			( new LinkAbilities( static fn() => $network, static fn() => $cloak, static fn() => $inspect ) )->abilities(),
			( new ReportAbilities( fn() => $this->kit->query(), static fn(): int => 1797588000, $never, $never, $never, $never, static fn(): IssueLinksExport => $issues, static fn(): ContentExport => $content, static fn(): CsvBuilder => $csv, static fn() => new HiddenHosts( static fn( int $limit ): array => array(), static fn(): array => array() ) ) )->abilities()
		);
		$named     = array();
		foreach ( $abilities as $ability ) {
			if ( in_array( $ability->name, self::NAMES, true ) ) {
				$named[ $ability->name ] = $ability;
			}
		}

		return $named;
	}

	/**
	 * Called by the fake posts index.
	 *
	 * @param list<int> $hidden The hosts the ability told it to leave out.
	 */
	public function index_asked( int $offset, int $limit, array $hidden = array() ): void {
		$this->index_asked[] = array( $offset, $limit );
		$this->left_out[]    = $hidden;
	}

	private function ability( string $name ): Ability {
		return $this->all()[ $name ];
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/** The smallest input each ability accepts. */
	private static function minimal( string $name ): array {
		return match ( $name ) {
			'affibloom/list-link-issues'         => array( 'filter' => 'broken' ),
			'affibloom/export-data'              => array( 'dataset' => 'products' ),
			'affibloom/detect-affiliate-network' => array( 'url' => 'https://example.com/offer' ),
			'affibloom/resolve-cloaked-link'     => array( 'slug' => 'shoe' ),
			'affibloom/inspect-post-links'       => array( 'post' => 5 ),
			default                              => array(),
		};
	}

	private function refused( mixed $result, string $code, int $status, string $label = '' ): void {
		$this->assertInstanceOf( WP_Error::class, $result, $label );
		$this->assertSame( $code, $result->get_error_code(), $label );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data(), $label );
	}

	/**
	 * A small JSON Schema check for the keywords these input schemas use.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @param mixed                $value  The value.
	 * @return list<string> What is wrong; empty when the value is accepted.
	 */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$out   = array();
		$types = (array) ( $schema['type'] ?? array() );
		if ( array() !== $types ) {
			$fits = false;
			foreach ( $types as $type ) {
				$fits = $fits || match ( $type ) {
					'integer' => is_int( $value ),
					'string'  => is_string( $value ),
					'boolean' => is_bool( $value ),
					'null'    => null === $value,
					'array'   => is_array( $value ) && array_is_list( $value ),
					'object'  => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
					default   => true,
				};
			}
			if ( ! $fits ) {
				return array( "$at: wrong type" );
			}
		}
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$out[] = "$at: not in enum";
		}
		if ( is_int( $value ) && isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$out[] = "$at: below minimum";
		}
		if ( is_int( $value ) && isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
			$out[] = "$at: above maximum";
		}
		if ( is_string( $value ) && isset( $schema['maxLength'] ) && strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( is_string( $value ) && isset( $schema['minLength'] ) && strlen( $value ) < $schema['minLength'] ) {
			$out[] = "$at: too short";
		}
		if ( is_string( $value ) && isset( $schema['pattern'] ) && 1 !== preg_match( '/' . str_replace( '/', '\/', $schema['pattern'] ) . '/', $value ) ) {
			$out[] = "$at: pattern";
		}
		if ( is_array( $value ) && ! array_is_list( $value ) ) {
			if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
				$out[] = "$at: too many properties";
			}
			foreach ( $schema['required'] ?? array() as $key ) {
				if ( ! array_key_exists( $key, $value ) ) {
					$out[] = "$at.$key: missing";
				}
			}
			foreach ( $value as $name => $item ) {
				if ( isset( $schema['properties'][ $name ] ) ) {
					$out = array_merge( $out, self::problems( $schema['properties'][ $name ], $item, "$at.$name" ) );
				} elseif ( is_array( $schema['additionalProperties'] ?? null ) ) {
					$out = array_merge( $out, self::problems( $schema['additionalProperties'], $item, "$at.$name" ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$out[] = "$at.$name: unknown key";
				}
			}
		} elseif ( array() === $value && array() !== ( $schema['required'] ?? array() ) ) {
			foreach ( $schema['required'] as $key ) {
				$out[] = "$at.$key: missing";
			}
		}

		return $out;
	}

	private function accepts( string $name, array $input ): bool {
		return array() === self::problems( $this->ability( $name )->input_schema, $input );
	}

	/**
	 * Every string property of a schema that is not an enum: where it sits, and the schema.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @return array<string, array<string, mixed>>
	 */
	private static function free_text( array $schema, string $at = '' ): array {
		$found = array();
		foreach ( $schema['properties'] ?? array() as $name => $property ) {
			$here = '' === $at ? $name : "$at.$name";
			if ( 'string' === ( $property['type'] ?? null ) && ! isset( $property['enum'] ) ) {
				$found[ $here ] = $property;
			}
			if ( is_array( $property['additionalProperties'] ?? null ) && 'string' === ( $property['additionalProperties']['type'] ?? null ) ) {
				$found[ $here . '.*' ] = $property['additionalProperties'];
			}
		}

		return $found;
	}

	public function test_the_seven_are_read_only_and_refuse_what_they_do_not_define(): void {
		$all = $this->all();
		$this->assertEqualsCanonicalizing( self::NAMES, array_keys( $all ) );
		foreach ( $all as $name => $ability ) {
			$this->assertTrue( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->input_schema['additionalProperties'], $name );
			$this->assertFalse( $this->accepts( $name, self::minimal( $name ) + array( 'nonsense' => 1 ) ), "$name takes an unknown key." );
			$this->assertTrue( $this->accepts( $name, self::minimal( $name ) ), "$name refuses its own minimal input." );
		}
	}

	public function test_an_author_is_refused_all_seven_and_whoever_manages_products_is_not(): void {
		foreach ( $this->all() as $name => $ability ) {
			$permit = ( new Runner(
				new class() implements AgentSwitch {
					public function on(): bool {
						return true;
					}
				},
				AgentLogTest::silent()
			) )->permit( $ability );

			$this->caps = array( 'read', 'edit_posts', 'publish_posts', 'upload_files', 'edit_published_posts' );
			$this->assertFalse( $permit( self::minimal( $name ) ), "$name: an Author." );
			$this->caps = array( 'read' );
			$this->assertFalse( $permit( self::minimal( $name ) ), "$name: a Subscriber." );
			$this->caps = array( 'affibloom_settings', 'manage_options' );
			$this->assertFalse( $permit( self::minimal( $name ) ), "$name: settings alone are not products." );
			$this->caps = array( 'affibloom_products' );
			$this->assertTrue( $permit( self::minimal( $name ) ), "$name: whoever manages products." );
		}
	}

	public function test_an_author_gets_nothing_from_an_ability_even_called_directly(): void {
		// The Runner's permit gate is what stands before execute(); both read the same callback.
		$this->caps = array( 'edit_posts' );
		foreach ( $this->all() as $name => $ability ) {
			$this->assertFalse( ( $ability->permission )( self::minimal( $name ) ), $name );
		}
	}

	public function test_a_post_the_manager_may_not_edit_is_a_403_and_one_they_may_is_inspected(): void {
		$this->uneditable = array( 5 );

		$this->refused( $this->run_ability( 'affibloom/inspect-post-links', array( 'post' => 5 ) ), 'rest_forbidden', 403 );
		$this->assertIsArray( $this->run_ability( 'affibloom/inspect-post-links', array( 'post' => 6 ) ) );
		$this->refused( $this->run_ability( 'affibloom/inspect-post-links', array( 'post' => 500 ) ), 'affibloom_not_found', 404 );
	}

	public function test_a_post_that_cannot_be_read_is_never_named_by_list_opportunities_in_any_kind(): void {
		$inputs = array(
			array(),
			array( 'kind' => 'links' ),
			array( 'kind' => 'domains' ),
			array(
				'kind'   => 'domain_links',
				'domain' => 'secret.example',
			),
			array( 'kind' => 'content' ),
			array(
				'kind' => 'post_links',
				'post' => 7,
			),
		);
		foreach ( $inputs as $input ) {
			$answer = $this->run_ability( 'affibloom/list-opportunities', $input );
			$this->assertIsArray( $answer, json_encode( $input ) );
			$json = (string) json_encode( $answer );
			foreach ( self::SECRETS as $secret ) {
				if ( 'domains' === ( $input['kind'] ?? '' ) || 'secret.example' === $secret && 'domain_links' === ( $input['kind'] ?? '' ) ) {
					continue; // A domain count names no post; the domain asked for is the caller's own input.
				}
				$this->assertStringNotContainsString( $secret, $json, json_encode( $input ) . ' leaks ' . $secret );
			}
			$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/list-opportunities' )->output_schema, $answer ), json_encode( $input ) );
		}
		$content = $this->run_ability( 'affibloom/list-opportunities', array( 'kind' => 'content' ) );
		$this->assertSame( array( 7 ), array_column( $content['items'], 'post_id' ), 'A post the user cannot read is not listed.' );
		$this->assertSame( 1, $content['total'], 'Nor counted.' );
		$links = $this->run_ability( 'affibloom/list-opportunities', array() );
		$this->assertSame( array( 7 ), array_column( $links['items'], 'post_id' ) );
		$this->assertSame( 1, $links['total'] );
	}

	public function test_the_hosts_a_user_cannot_read_are_taken_out_of_the_query_for_every_kind_that_lists_posts(): void {
		foreach ( array( array(), array( 'kind' => 'domains' ), array( 'kind' => 'domain_links', 'domain' => 'shop.test' ), array( 'kind' => 'content', 'search' => 'SECRETTITLE' ) ) as $input ) {
			$this->left_out = array();
			$this->assertIsArray( $this->run_ability( 'affibloom/list-opportunities', $input ), json_encode( $input ) );
			$this->assertSame( array( array( 8 ) ), $this->left_out, json_encode( $input ) . ' reads the index once, without post 8.' );
		}
	}

	public function test_a_user_who_may_read_every_post_leaves_none_out(): void {
		$this->hidden   = array();
		$this->left_out = array();

		$answer = $this->run_ability( 'affibloom/list-opportunities', array() );

		$this->assertSame( array( array() ), $this->left_out );
		$this->assertSame( array( 7, 8 ), array_column( $answer['items'], 'post_id' ) );
	}

	public function test_a_post_that_cannot_be_read_is_never_named_by_the_content_export_in_json_or_csv(): void {
		foreach ( array( 'json', 'csv' ) as $format ) {
			$answer = $this->run_ability(
				'affibloom/export-data',
				array(
					'dataset' => 'content-opportunities',
					'format'  => $format,
				)
			);
			$this->assertIsArray( $answer );
			$this->assertSame( 2, $answer['total'], $format );
			$json = (string) json_encode( $answer );
			foreach ( self::SECRETS as $secret ) {
				$this->assertStringNotContainsString( $secret, $json, "$format leaks $secret" );
			}
			$this->assertStringContainsString( 'Open', $json );
		}
	}

	public function test_the_content_export_blanks_everything_but_the_ids_of_a_post_that_cannot_be_read(): void {
		$answer = $this->run_ability(
			'affibloom/export-data',
			array(
				'dataset' => 'content-opportunities',
				'format'  => 'json',
			)
		);

		$this->assertIsArray( $answer );
		$rows = array_column( $answer['items'], null, 'post_id' );
		foreach ( array( 'post_title', 'post_url', 'post_categories', 'post_modified', 'content_link_clicks', 'anchor_text', 'anchor_context', 'destination_url', 'link_domain', 'link_type', 'suggested_product_title' ) as $column ) {
			$this->assertSame( '', $rows['8'][ $column ], "$column of a post the user cannot read" );
		}
		foreach ( array( 'post_title', 'post_url', 'post_categories', 'post_modified', 'content_link_clicks', 'anchor_text', 'destination_url', 'link_domain', 'link_type' ) as $column ) {
			$this->assertNotSame( '', $rows['7'][ $column ], "$column of a readable post is kept" );
		}
		$this->assertSame( '8', $rows['8']['post_id'] );
		$this->assertSame( '12', $rows['8']['link_location_id'], 'The ids stay.' );
	}

	public function test_a_post_that_cannot_be_read_is_never_named_by_the_posts_that_use_affibloom(): void {
		$answer = $this->run_ability( 'affibloom/list-posts-using-affibloom', array() );

		$this->assertSame( array( 7, 6 ), array_column( $answer['items'], 'id' ), 'A post the user cannot read is not listed.' );
		$this->assertSame( 2, $answer['total'], 'Nor counted.' );
		$json = (string) json_encode( $answer );
		foreach ( self::SECRETS as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, $secret );
		}
		$this->assertSame( array( 'Post 7', 'Post 6' ), array_column( $answer['items'], 'title' ) );
		$this->assertSame( array( 'https://site.test/post-7/', 'https://site.test/post-6/' ), array_column( $answer['items'], 'url' ) );
		$this->assertSame( array( array( 8 ) ), $this->left_out );
	}

	public function test_the_links_of_a_post_that_cannot_be_read_are_refused_not_listed(): void {
		$this->refused(
			$this->run_ability(
				'affibloom/list-opportunities',
				array(
					'kind' => 'post_links',
					'post' => 8,
				)
			),
			'rest_forbidden',
			403
		);
	}

	/**
	 * Every function that would store something, send a reader somewhere, load an asset or ask another server.
	 */
	private function expect_no_side_effects(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'set_transient', 'wp_insert_post', 'wp_update_post', 'wp_enqueue_script', 'wp_enqueue_style', 'wp_add_inline_script', 'wp_register_script', 'wp_redirect', 'wp_safe_redirect', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_schedule_single_event', 'spawn_cron', 'do_shortcode', 'add_filter', 'remove_filter' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
	}

	public function test_none_of_the_seven_has_a_side_effect(): void {
		$this->expect_no_side_effects();
		$this->repo->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://shop.example/shoe' ), Settings::from_array( array() ) )->with( array( 'slug' => 'shoe' ) ) );

		$inputs = array(
			'affibloom/list-opportunities'         => array(
				array(),
				array( 'kind' => 'domains' ),
				array( 'kind' => 'content' ),
				array(
					'kind'   => 'domain_links',
					'domain' => 'shop.test',
				),
				array(
					'kind' => 'post_links',
					'post' => 7,
				),
			),
			'affibloom/list-link-issues'           => array( array( 'filter' => 'broken' ), array( 'filter' => 'out_of_stock' ) ),
			'affibloom/export-data'                => array(
				array( 'dataset' => 'products' ),
				array(
					'dataset' => 'broken-links',
					'format'  => 'csv',
				),
				array( 'dataset' => 'out-of-stock' ),
				array(
					'dataset' => 'content-opportunities',
					'format'  => 'csv',
				),
			),
			'affibloom/list-posts-using-affibloom' => array( array(), array( 'per_page' => 50 ) ),
			'affibloom/detect-affiliate-network'   => array( array( 'url' => 'https://goto.walmart.com/c/3512787/565706/9383?u=https%3A%2F%2Fwww.walmart.com%2Fip%2F1' ), array( 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=me-20' ) ),
			'affibloom/resolve-cloaked-link'       => array(
				array( 'slug' => 'shoe' ),
				array(
					'url'     => '/go/shoe/?a=1',
					'query'   => array( 'b' => '2' ),
					'referer' => 'https://blog.test/',
				),
			),
			'affibloom/inspect-post-links'         => array( array( 'post' => 5 ) ),
		);
		$this->assertEqualsCanonicalizing( self::NAMES, array_keys( $inputs ) );
		foreach ( $inputs as $name => $list ) {
			foreach ( $list as $input ) {
				$answer = $this->run_ability( $name, $input );
				$this->assertIsArray( $answer, $name . ' ' . json_encode( $input ) );
			}
		}
	}

	public function test_resolving_a_cloaked_link_records_no_click_and_changes_no_product(): void {
		$this->expect_no_side_effects();
		Functions\expect( 'do_action' )->never();
		$shoe   = $this->repo->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://shop.example/shoe' ), Settings::from_array( array() ) )->with( array( 'slug' => 'shoe' ) ) );
		$before = serialize( $this->repo->get( (int) $shoe->id ) );

		$answer = $this->run_ability( 'affibloom/resolve-cloaked-link', array( 'slug' => 'shoe' ) );

		$this->assertSame( 302, $answer['status'] );
		$this->assertSame( $before, serialize( $this->repo->get( (int) $shoe->id ) ) );
	}

	public function test_a_paged_list_takes_one_to_fifty_a_page_and_clamps_what_reaches_it(): void {
		foreach ( array( 'affibloom/list-link-issues', 'affibloom/export-data', 'affibloom/list-posts-using-affibloom' ) as $name ) {
			$base = self::minimal( $name );
			foreach ( array( 1, 10, 50 ) as $size ) {
				$this->assertTrue( $this->accepts( $name, $base + array( 'per_page' => $size ) ), "$name per_page $size" );
			}
			foreach ( array( 0, -1, 51, 1000 ) as $size ) {
				$this->assertFalse( $this->accepts( $name, $base + array( 'per_page' => $size ) ), "$name per_page $size" );
			}
			$this->assertFalse( $this->accepts( $name, $base + array( 'per_page' => '10' ) ), "$name per_page as text" );
			$this->assertFalse( $this->accepts( $name, $base + array( 'page' => 0 ) ), "$name page 0" );
		}

		// Whatever got past the schema is held to the same bounds.
		$this->assertSame(
			50,
			$this->run_ability(
				'affibloom/export-data',
				array(
					'dataset'  => 'products',
					'per_page' => 51,
				)
			)['per_page']
		);
		$this->assertSame(
			1,
			$this->run_ability(
				'affibloom/export-data',
				array(
					'dataset'  => 'products',
					'per_page' => 0,
				)
			)['per_page']
		);
		$this->assertSame( 50, $this->run_ability( 'affibloom/list-posts-using-affibloom', array( 'per_page' => 500 ) )['per_page'] );
		$this->assertSame( 1, $this->run_ability( 'affibloom/list-posts-using-affibloom', array( 'per_page' => 0 ) )['per_page'] );
		$this->assertSame( array( array( 0, 50 ), array( 0, 1 ) ), $this->index_asked );
		$this->assertSame(
			50,
			$this->run_ability(
				'affibloom/list-link-issues',
				array(
					'filter'   => 'broken',
					'per_page' => 51,
				)
			)['per_page']
		);
		$this->assertSame(
			1,
			$this->run_ability(
				'affibloom/list-link-issues',
				array(
					'filter'   => 'broken',
					'per_page' => 0,
				)
			)['per_page']
		);
	}

	public function test_every_free_text_input_has_a_ceiling_and_it_holds(): void {
		$seen = 0;
		foreach ( $this->all() as $name => $ability ) {
			foreach ( self::free_text( $ability->input_schema ) as $where => $property ) {
				++$seen;
				$this->assertArrayHasKey( 'maxLength', $property, "$name.$where has no maxLength." );
				$max = $property['maxLength'];
				$this->assertLessThanOrEqual( 2000, $max, "$name.$where" );
				[ $key ] = explode( '.', $where );
				$put     = static fn( string $text ): array => str_ends_with( $where, '.*' ) ? array( $key => array( 'a' => $text ) ) : array( $key => $text );
				$base    = self::minimal( $name );
				unset( $base[ $key ] );
				// A pattern or a url shape may reject the filler, so the text is made to fit before it is made too long.
				$fill = 'a';
				$this->assertSame( array(), array_filter( self::problems( $ability->input_schema, $base + $put( str_repeat( $fill, $max ) ) ), static fn( string $p ): bool => str_contains( $p, 'too long' ) ), "$name.$where at its ceiling" );
				$this->assertNotSame( array(), array_filter( self::problems( $ability->input_schema, $base + $put( str_repeat( $fill, $max + 1 ) ) ), static fn( string $p ): bool => str_contains( $p, 'too long' ) ), "$name.$where over its ceiling" );
			}
		}
		$this->assertGreaterThanOrEqual( 8, $seen, 'The seven abilities take at least eight free-text inputs between them.' );
	}

	public function test_a_query_of_more_than_fifty_parameters_is_over_the_schema(): void {
		$name  = 'affibloom/resolve-cloaked-link';
		$fifty = array_combine( array_map( static fn( int $i ): string => 'p' . $i, range( 1, 50 ) ), array_fill( 0, 50, 'x' ) );

		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'slug'  => 'shoe',
					'query' => $fifty,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'slug'  => 'shoe',
					'query' => $fifty + array( 'p51' => 'x' ),
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'slug'  => 'shoe',
					'query' => array( 'a' => array( 'nested' ) ),
				)
			),
			'A value is text.'
		);
	}

	public function test_what_each_ability_needs_is_required_by_its_schema(): void {
		$this->assertFalse( $this->accepts( 'affibloom/list-link-issues', array() ), 'filter' );
		$this->assertFalse( $this->accepts( 'affibloom/export-data', array() ), 'dataset' );
		$this->assertFalse( $this->accepts( 'affibloom/detect-affiliate-network', array() ), 'url' );
		$this->assertFalse( $this->accepts( 'affibloom/detect-affiliate-network', array( 'url' => '' ) ), 'an empty url' );
		$this->assertFalse( $this->accepts( 'affibloom/inspect-post-links', array() ), 'post' );
		$this->assertFalse( $this->accepts( 'affibloom/inspect-post-links', array( 'post' => 0 ) ), 'post 0' );
		$this->assertFalse( $this->accepts( 'affibloom/inspect-post-links', array( 'post' => '5' ) ), 'post as text' );
		$this->assertFalse( $this->accepts( 'affibloom/list-opportunities', array( 'kind' => 'everything' ) ), 'kind outside its list' );
		$this->assertFalse( $this->accepts( 'affibloom/list-opportunities', array( 'domain' => 'Not A Domain' ) ), 'domain pattern' );
		$this->assertFalse( $this->accepts( 'affibloom/list-opportunities', array( 'domain' => '' ) ), 'empty domain' );
		$this->assertFalse( $this->accepts( 'affibloom/list-opportunities', array( 'post' => 0 ) ), 'post 0' );
		$this->assertFalse( $this->accepts( 'affibloom/export-data', array( 'dataset' => 'users' ) ), 'dataset outside its list' );
		$this->assertFalse( $this->accepts( 'affibloom/resolve-cloaked-link', array( 'slug' => 'a/b' ) ), 'a slug with a slash' );
	}

	public function test_the_inputs_the_schema_cannot_make_required_are_answered_as_a_400(): void {
		foreach ( array(
			array( 'kind' => 'domain_links' ),
			array(
				'kind'   => 'domain_links',
				'domain' => '',
			),
			array( 'kind' => 'post_links' ),
			array(
				'kind' => 'post_links',
				'post' => 0,
			),
		) as $input ) {
			$this->refused( $this->run_ability( 'affibloom/list-opportunities', $input ), 'affibloom_invalid_input', 400, json_encode( $input ) );
		}
		foreach ( array(
			array(),
			array( 'query' => array( 'a' => '1' ) ),
			array(
				'url'  => '/go/shoe/',
				'slug' => 'shoe',
			),
			array(
				'url'  => '',
				'slug' => '',
			),
		) as $input ) {
			$this->refused( $this->run_ability( 'affibloom/resolve-cloaked-link', $input ), 'affibloom_invalid_input', 400, json_encode( $input ) );
		}
		foreach ( array( 'example.com/offer', 'ftp://example.com/x', 'javascript:alert(1)', '//example.com/x', 'https://' ) as $url ) {
			$this->refused( $this->run_ability( 'affibloom/detect-affiliate-network', array( 'url' => $url ) ), 'affibloom_invalid_input', 400, $url );
		}
	}

	public function test_a_sort_the_list_does_not_have_is_a_400_in_every_list(): void {
		$this->refused( $this->run_ability( 'affibloom/list-opportunities', array( 'orderby' => 'count' ) ), 'affibloom_invalid_input', 400 );
		$this->refused(
			$this->run_ability(
				'affibloom/list-opportunities',
				array(
					'kind'    => 'post_links',
					'post'    => 7,
					'orderby' => 'url',
				)
			),
			'affibloom_invalid_input',
			400
		);
		$this->assertFalse(
			$this->accepts(
				'affibloom/export-data',
				array(
					'dataset' => 'products',
					'orderby' => 'name',
				)
			),
			'A product sort outside the schema\'s list.'
		);
		$this->refused(
			$this->run_ability(
				'affibloom/export-data',
				array(
					'dataset' => 'content-opportunities',
					'orderby' => 'url',
				)
			),
			'affibloom_invalid_input',
			400
		);
	}
}
