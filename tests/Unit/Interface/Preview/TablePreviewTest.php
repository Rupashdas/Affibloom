<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Preview\TablePreview;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG13: a table's preview frame (the REST route and preview-table both call it).
 */
final class TablePreviewTest extends TestCase {

	private TableKit $kit;
	private TablePreviewKit $frame;

	protected function setUp(): void {
		parent::setUp();
		$this->kit   = new TableKit();
		$this->frame = new TablePreviewKit( $this->kit );
		TablePreviewKit::stub();
	}

	private function preview(): TablePreview {
		return $this->frame->preview();
	}

	public function test_a_table_previews_with_its_frame(): void {
		$id = (int) $this->kit->service()->create( 'Shoes', TableStyle::Column )->id;

		$answer = $this->preview()->of( $id );

		$this->assertIsArray( $answer );
		$this->assertSame( array( 'html', 'styles', 'root', 'script' ), array_keys( $answer ) );
		$this->assertStringStartsWith( 'TABLE affibloom-display-table ls-dp affibloom-table-', $answer['html'] );
		$this->assertSame( array( $this->frame->assets->stylesheets( false )[0], $this->frame->assets->table_stylesheet() ), $answer['styles'] );
		$this->assertMatchesRegularExpression( '#^https://site.test/assets/front/box.css\\?ver=\\d+$#', $answer['styles'][0] );
		$this->assertMatchesRegularExpression( '#^https://site.test/assets/front/table.css\\?ver=\\d+$#', $answer['styles'][1] );
		$this->assertSame( $this->frame->assets->head_css() . "\n" . $this->frame->icons->preview_css(), $answer['root'] );
		$this->assertMatchesRegularExpression( '#^https://site.test/assets/front/box-layout.js\?ver=\d+$#', $answer['script'] );
	}

	public function test_a_gone_table_is_null(): void {
		$this->assertNull( $this->preview()->of( 999 ) );
	}
}
