<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Domain\Display\DisplayType;
use Affibloom\Tests\Unit\Fakes\DisplayPreviewKit;
use Affibloom\Tests\Unit\TestCase;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG23: what POST /display-preview answers, pinned before the drawing moved into DisplayPreviewBuilder.
 */
final class DisplayPreviewControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		DisplayPreviewKit::stub();
	}

	private function preview( DisplayPreviewKit $kit, array $params ): array {
		return $kit->controller()->preview( new WP_REST_Request( $params ) )->get_data();
	}

	public function test_single_grid_and_list_each_preview(): void {
		$kit = new DisplayPreviewKit();

		$single = $this->preview( $kit, array( 'type' => DisplayType::SINGLE ) );
		$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $single ) );
		$this->assertSame( 'BOX Essentialism: The Disciplined Pursuit of Less | $15.99', $single['html'] );
		$this->assertCount( 2, $single['styles'] );
		$this->assertStringContainsString( 'box-layout.css', $single['styles'][1] );
		$this->assertStringContainsString( 'box-layout.js', $single['script'] );
		$this->assertStringContainsString( ':root', $single['root'] );

		$grid = $this->preview( $kit, array( 'type' => DisplayType::GRID ) );
		$this->assertStringStartsWith( 'GRID 3 [none]:BOX Essentialism', $grid['html'] );
		$this->assertStringContainsString( 'BOX Atomic Habits: A Proven Way to Build Good Habits | $10.99;', $grid['html'] );

		$list = $this->preview( $kit, array( 'type' => DisplayType::LIST ) );
		$this->assertSame( 'LIST 3:Essentialism: The Disciplined Pursuit of Less;Atomic Habits: A Proven Way to Build Good Habits;Effortless: Make It Easier to Do What Matters Most;', $list['html'] );
		$this->assertSame( $single['styles'], $list['styles'] );
		$this->assertSame( $single['script'], $grid['script'] );
	}

	public function test_the_forms_unsaved_values_are_drawn_and_nothing_is_kept(): void {
		$kit    = new DisplayPreviewKit();
		$before = $kit->stored->get()->to_array();

		$two = $this->preview(
			$kit,
			array(
				'type'    => DisplayType::GRID,
				'display' => array( DisplayType::GRID => array( 'columns' => 2 ) ),
			)
		);

		$this->assertStringStartsWith( 'GRID 2 [', $two['html'] );
		$this->assertSame( $before, $kit->stored->get()->to_array() );
		$this->assertStringStartsWith( 'GRID 3 [', $this->preview( $kit, array( 'type' => DisplayType::GRID ) )['html'] );
	}

	public function test_unsaved_disclosure_reads_a_missing_switch_as_off(): void {
		$kit = new DisplayPreviewKit( array( 'show_disclosure_grid' => true ) );
		$on  = $this->preview( $kit, array( 'type' => DisplayType::GRID ) );
		$this->assertStringContainsString( 'GRID 3 [We earn', $on['html'] );

		// The form posts the text and no switch: the switch is off, though the saved one is on.
		$off = $this->preview(
			$kit,
			array(
				'type'     => DisplayType::GRID,
				'settings' => array( 'disclosure_text' => 'Our words' ),
			)
		);
		$this->assertStringStartsWith( 'GRID 3 [none]:', $off['html'] );

		$ticked = $this->preview(
			$kit,
			array(
				'type'     => DisplayType::GRID,
				'settings' => array(
					'disclosure_text'      => 'Our words',
					'show_disclosure_grid' => '1',
				),
			)
		);
		$this->assertStringStartsWith( 'GRID 3 [Our words]:', $ticked['html'] );

		// Without the text the posted switch is not read at all.
		$no_text = $this->preview(
			$kit,
			array(
				'type'     => DisplayType::GRID,
				'settings' => array( 'show_disclosure_grid' => '' ),
			)
		);
		$this->assertStringContainsString( 'GRID 3 [We earn', $no_text['html'] );
	}
}
