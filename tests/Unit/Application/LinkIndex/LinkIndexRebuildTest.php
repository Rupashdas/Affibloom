<?php
namespace Affibloom\Tests\Unit\Application\LinkIndex;

use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Tests\Unit\Fakes\LinkIndexKit;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG49: the read half of the rebuild an agent previews with.
 */
final class LinkIndexRebuildTest extends TestCase {

	public function test_preview_post_writes_nothing(): void {
		$kit = new LinkIndexKit();
		$kit->products->save( new Product( null, 'P', AffiliateUrl::from_string( 'https://shop.test/a/' ), ProductType::Other, true, true, false, true ) );

		$stats = $kit->rebuild()->preview_post( 7 );
		$none  = $kit->rebuild()->preview_post( 8 );

		$this->assertSame( array( 1, 3, 2, 1, array( 'product' => 2, 'external' => 1 ) ), array( $stats->hosts, $stats->links, $stats->tied, $stats->products, $stats->by_type ) );
		$this->assertSame( array( 0, 0 ), array( $none->hosts, $none->links ), 'A post that is not indexed has no links' );
		$this->assertSame( array(), $kit->rows->calls, 'No replace and no delete, not even for the post that is not indexed' );
		$this->assertSame( array(), $kit->rows->rows );
		$this->assertSame( array(), $kit->indexed, 'No affibloom_link_index_indexed action' );
		$this->assertSame( 0, $kit->dispatched );
		$this->assertSame( 'idle', $kit->state->status, 'No rebuild was started' );
	}

	public function test_preview_post_gives_the_figures_the_inline_dry_run_gives(): void {
		$kit = new LinkIndexKit();

		$this->assertEquals( $kit->rebuild()->run_inline( 7, true ), $kit->rebuild()->preview_post( 7 ) );
		$this->assertEquals( $kit->rebuild()->run_inline( 8, true ), $kit->rebuild()->preview_post( 8 ) );
	}

	public function test_preview_post_reads_through_scan_only(): void {
		$kit = new LinkIndexKit();

		$kit->rebuild()->preview_post( 7 );

		$this->assertSame( array( 'a b a' ), $kit->scanned, 'The post was read once' );
	}
}
