<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Infrastructure\WordPress\TermGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/Stubs/WP_Term.php';

/**
 * A group's name and description keep their backslashes. wp_insert_term() and wp_update_term() run wp_unslash() on what
 * they are given, as every core call expects slashed input, so the repository slashes first; a stand-in for the two
 * calls does what core does, so a missing wp_slash() shows as a lost backslash.
 */
final class TermGroupRepositoryTest extends TestCase {

	/** @var array<int, array{name: string, description: string}> What the stand-in "database" holds. */
	private array $terms = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_slash' )->alias( static fn( string $value ): string => addslashes( $value ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'wp_insert_term' )->alias(
			function ( string $name, string $taxonomy, array $args ): array {
				$id               = count( $this->terms ) + 1;
				$this->terms[ $id ] = array(
					'name'        => stripslashes( $name ),
					'description' => stripslashes( $args['description'] ?? '' ),
				);

				return array( 'term_id' => $id );
			}
		);
		Functions\when( 'wp_update_term' )->alias(
			function ( int $id, string $taxonomy, array $args ): array {
				$this->terms[ $id ] = array(
					'name'        => stripslashes( $args['name'] ),
					'description' => stripslashes( $args['description'] ),
				);

				return array( 'term_id' => $id );
			}
		);
		Functions\when( 'get_term' )->alias(
			fn( int $id ): \WP_Term => new \WP_Term(
				array(
					'term_id'     => $id,
					'name'        => $this->terms[ $id ]['name'],
					'slug'        => 'slug',
					'description' => $this->terms[ $id ]['description'],
				)
			)
		);
	}

	public function test_a_backslash_survives_create_and_update(): void {
		$repository = new TermGroupRepository();

		$made = $repository->create( 'C:\\tools', 'Path \\n here' );
		self::assertSame( 'C:\\tools', $made?->name );
		self::assertSame( 'Path \\n here', $made?->description );

		$changed = $repository->update( $made->id, 'D:\\data', 'Back\\slash' );
		self::assertSame( 'D:\\data', $changed?->name );
		self::assertSame( 'Back\\slash', $changed?->description );
	}

	public function test_a_partial_update_keeps_the_backslashes_of_the_key_not_sent(): void {
		$repository = new TermGroupRepository();
		$service    = new GroupService( $repository, new InMemoryProductRepository() );
		$made       = $service->create( 'C:\\tools', 'Path \\n here' );

		$described = $service->change( $made->id, array( 'description' => 'New \\text' ) );
		self::assertSame( 'C:\\tools', $described->name, 'The name was not sent and is kept as it was.' );
		self::assertSame( 'New \\text', $described->description );

		$renamed = $service->change( $made->id, array( 'name' => 'E:\\more' ) );
		self::assertSame( 'E:\\more', $renamed->name );
		self::assertSame( 'New \\text', $renamed->description, 'The description was not sent and is kept as it was.' );
	}
}
