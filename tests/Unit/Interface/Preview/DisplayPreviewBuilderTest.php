<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Domain\Display\DisplayType;
use Affibloom\Tests\Unit\Fakes\DisplayPreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG23: the Display preview's builder, the second caller of what the REST route drew.
 */
final class DisplayPreviewBuilderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		DisplayPreviewKit::stub();
	}

	public function test_it_answers_html_styles_script_and_root_for_each_type(): void {
		$builder = ( new DisplayPreviewKit() )->builder();

		foreach ( array( DisplayType::single(), DisplayType::grid(), DisplayType::list() ) as $type ) {
			$answer = $builder->build( $type, array(), array(), true );

			$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $answer ), $type->key() );
			$this->assertMatchesRegularExpression( '#^https://site\.test/assets/front/box\.css\?ver=\d+$#', $answer['styles'][0] );
			$this->assertStringContainsString( 'box-layout.js', $answer['script'] );
			$this->assertStringContainsString( ':root', $answer['root'] );
		}
	}

	public function test_a_missing_switch_is_off_in_one_mode_and_kept_in_the_other(): void {
		$kit     = new DisplayPreviewKit(
			array(
				'show_disclosure_grid' => true,
				'disclosure_text'      => 'Saved words',
			)
		);
		$builder = $kit->builder();
		$text    = array( 'disclosure_text' => 'New words' );

		$this->assertStringContainsString( '[none]', $builder->build( DisplayType::grid(), array(), $text, true )['html'] );
		$this->assertStringContainsString( '[New words]', $builder->build( DisplayType::grid(), array(), $text, false )['html'] );
		// Nothing about the disclosure sent: the saved one both ways.
		$this->assertStringContainsString( '[Saved words]', $builder->build( DisplayType::grid(), array(), array(), true )['html'] );
		$this->assertStringContainsString( '[Saved words]', $builder->build( DisplayType::grid(), array(), array(), false )['html'] );
		// A switch sent alone changes only the switch, in keep mode.
		$this->assertStringContainsString( '[none]', $builder->build( DisplayType::grid(), array(), array( 'show_disclosure_grid' => false ), false )['html'] );
		$this->assertStringContainsString( '[Saved words]', $builder->build( DisplayType::grid(), array(), array( 'show_disclosure_grid' => false ), true )['html'] );
	}

	public function test_elements_are_read_as_the_form_sends_them_and_as_an_agent_names_them(): void {
		$builder = ( new DisplayPreviewKit() )->builder();
		$title   = array( 'elements' => array( 'title' => true ) );

		// The form marks `elements_present`: what it does not tick is hidden. Without the mark the elements are not read.
		$this->assertStringNotContainsString( 'HIDE:badge', $builder->build( DisplayType::grid(), $title, array(), true )['html'] );
		$off = $builder->build( DisplayType::grid(), $title + array( 'elements_present' => '1' ), array(), true )['html'];
		$this->assertStringContainsString( 'HIDE:badge,image', $off );
		// An agent names one: only that one changes.
		$kept = $builder->build( DisplayType::grid(), array( 'elements' => array( 'badge' => false ) ), array(), false )['html'];
		$this->assertStringContainsString( 'HIDE:badge', $kept );
		$this->assertStringNotContainsString( 'image', $kept );
	}

	public function test_nothing_is_saved_or_left_swapped_in(): void {
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'set_transient' )->never();
		$kit     = new DisplayPreviewKit();
		$display = $kit->stored->stored;
		$site    = $kit->settings->stored;

		foreach ( array( true, false ) as $off ) {
			foreach ( array( DisplayType::single(), DisplayType::grid(), DisplayType::list() ) as $type ) {
				$kit->builder()->build(
					$type,
					array(
						'theme'   => 'Geek',
						'columns' => 1,
					),
					array(
						'disclosure_text'      => 'Unsaved',
						'show_disclosure_grid' => true,
					),
					$off
				);
			}
		}

		$this->assertSame( $display, $kit->stored->stored );
		$this->assertSame( $site, $kit->settings->stored );
		$this->assertSame( 3, $kit->display->current()->columns() );
		$this->assertSame( 'Cactus', $kit->display->config( DisplayType::grid() )->theme()->name() );
		$this->assertNotSame( 'Unsaved', $kit->settings->get()->string( 'disclosure_text' ) );
	}

	public function test_a_phone_layout_replaces_the_saved_one_only_when_given_in_keep_mode(): void {
		$kit  = new DisplayPreviewKit();
		$grid = $kit->stored->get()->config( DisplayType::grid() );
		$kit->stored->save( $kit->stored->get()->with_config( DisplayType::grid(), $grid->with_layout( $grid->layout()->with_phone( 'align', 'right' ) ) ) );
		$build = static fn( array $layout, bool $off ): string => $kit->builder()->build( DisplayType::grid(), array( 'layout' => $layout ), array(), $off )['html'];
		$phone = array( 'phone' => array( 'imageFit' => 'cover' ) );

		// Only the desktop is changed: the saved phone override stays.
		$this->assertStringContainsString( ' M:right/', $build( array( 'desktop' => array( 'align' => 'right' ) ), false ) );
		// A phone layout is given: it replaces the saved one.
		$replaced = $build( $phone, false );
		$this->assertStringContainsString( '/cover', $replaced );
		$this->assertStringNotContainsString( ' M:right/', $replaced );
		// The form sends `phone_present` to say it carried the phone layout; without it the phone is not read.
		$this->assertStringContainsString( ' M:right/', $build( $phone, true ) );
		$this->assertStringNotContainsString( ' M:right/', $build( $phone + array( 'phone_present' => '1' ), true ) );
	}
}
