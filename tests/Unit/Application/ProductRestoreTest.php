<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\ProductRestore;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG32: restore brings back trashed products only, says why it skipped the rest, and checks no capability.
 */
final class ProductRestoreTest extends TestCase {

	private InMemoryProductRepository $repo;

	protected function setUp(): void {
		parent::setUp();
		$this->repo = new InMemoryProductRepository();
	}

	private function product( string $name ): int {
		return (int) $this->repo->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . $name ), Settings::from_array( array() ) ) )->id;
	}

	public function test_a_trashed_product_is_published_again(): void {
		$id = $this->product( 'boots' );
		$this->repo->trash( $id );
		self::assertNull( $this->repo->get( $id ) );

		$answer = ( new ProductRestore( $this->repo ) )->restore( array( $id ) );

		self::assertSame( array( 'restored' => array( $id ), 'skipped' => array() ), $answer );
		self::assertNotNull( $this->repo->get( $id ) );
	}

	public function test_only_trashed_products_are_restored_and_the_rest_say_why(): void {
		$trashed   = $this->product( 'trashed' );
		$published = $this->product( 'published' );
		$retired   = $this->product( 'retired' );
		$target    = $this->product( 'target' );
		$this->repo->trash( $trashed );
		$this->repo->retire( $this->repo->get( $retired ), $target );

		$answer = ( new ProductRestore( $this->repo ) )->restore( array( $published, $retired, 999, $trashed ) );

		self::assertSame( array( $trashed ), $answer['restored'] );
		self::assertSame(
			array(
				array( 'id' => $published, 'reason' => 'not_trashed' ),
				array( 'id' => $retired, 'reason' => 'not_trashed' ),
				array( 'id' => 999, 'reason' => 'not_a_product' ),
			),
			$answer['skipped']
		);
		self::assertSame( array( $retired => $target ), $this->repo->retired, 'A retired product stays retired.' );
		self::assertSame( array( $trashed ), $this->repo->untrashed );
	}

	public function test_a_deleted_product_is_not_a_product(): void {
		$id = $this->product( 'gone' );
		$this->repo->delete( $id );

		$answer = ( new ProductRestore( $this->repo ) )->restore( array( $id ) );

		self::assertSame( array(), $answer['restored'] );
		self::assertSame( array( array( 'id' => $id, 'reason' => 'not_a_product' ) ), $answer['skipped'] );
	}

	public function test_an_id_given_twice_is_restored_once_and_in_the_order_given(): void {
		$one = $this->product( 'one' );
		$two = $this->product( 'two' );
		$this->repo->trash( $one );
		$this->repo->trash( $two );

		$answer = ( new ProductRestore( $this->repo ) )->restore( array( $two, $one, $two ) );

		self::assertSame( array( $two, $one ), $answer['restored'] );
		self::assertSame( array(), $answer['skipped'] );
	}

	public function test_it_checks_no_capability(): void {
		// No signed-in user and no capability function is stubbed: the service must not ask for either.
		$id = $this->product( 'cron' );
		$this->repo->trash( $id );

		$answer = ( new ProductRestore( $this->repo ) )->restore( array( $id ) );

		self::assertSame( array( $id ), $answer['restored'] );
	}
}
