<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Interface\Preview\PreviewFrame;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;

/**
 * The one frame every preview answers with: stylesheets, phone script and `:root` block.
 */
final class PreviewFrameTest extends TestCase {

	private TablePreviewKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TablePreviewKit( new TableKit() );
		TablePreviewKit::stub();
		$this->kit->preview();
	}

	public function test_the_frame_is_the_box_s_styles_script_and_root_with_the_icons(): void {
		$frame = PreviewFrame::of( $this->kit->assets, $this->kit->icons, false );

		$this->assertSame( array( 'styles', 'script', 'root' ), array_keys( $frame ) );
		$this->assertSame( $this->kit->assets->stylesheets( false ), $frame['styles'] );
		$this->assertSame( $this->kit->assets->phone_script(), $frame['script'] );
		$this->assertSame( $this->kit->assets->head_css() . "\n" . $this->kit->icons->preview_css(), $frame['root'] );
	}

	public function test_advanced_rendering_adds_its_stylesheet_and_a_table_adds_its_own(): void {
		$this->assertSame( $this->kit->assets->stylesheets( true ), PreviewFrame::of( $this->kit->assets, $this->kit->icons, true )['styles'] );
		$this->assertCount( 2, $this->kit->assets->stylesheets( true ) );
		$this->assertSame(
			array_merge( $this->kit->assets->stylesheets( false ), array( $this->kit->assets->table_stylesheet() ) ),
			PreviewFrame::of( $this->kit->assets, $this->kit->icons, false, true )['styles']
		);
	}
}
