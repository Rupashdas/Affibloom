<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Variants\VariantInput;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG33: the cleaning the Variants tab, the Extension API and set-product-variants share.
 */
final class VariantInputTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<b><i>' ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	public function test_a_permalink_key_becomes_a_slug_and_the_name_keeps_its_allowed_markup(): void {
		$rows = VariantInput::clean(
			array(
				array(
					'name' => '  <b>Blue</b><script>x</script> ',
					'key'  => ' Ball Blue! ',
				),
			),
			VariantKind::Permalink
		);

		$this->assertSame(
			array(
				array(
					'name' => '<b>Blue</b>x',
					'key'  => 'ball-blue',
				),
			),
			$rows
		);
	}

	public function test_an_amazon_tracking_id_is_kept_as_text(): void {
		$rows = VariantInput::clean(
			array(
				array(
					'name' => 'Mine',
					'key'  => ' My-Tag-20 ',
				),
			),
			VariantKind::AmazonTag
		);

		$this->assertSame( 'My-Tag-20', $rows[0]['key'] );
	}

	public function test_a_missing_name_or_key_is_empty_and_the_order_and_count_are_kept(): void {
		$rows = VariantInput::clean(
			array(
				array( 'name' => 'Only a name' ),
				array( 'key' => 'only-a-key' ),
				array(),
			),
			VariantKind::Permalink
		);

		$this->assertSame(
			array(
				array(
					'name' => 'Only a name',
					'key'  => '',
				),
				array(
					'name' => '',
					'key'  => 'only-a-key',
				),
				array(
					'name' => '',
					'key'  => '',
				),
			),
			$rows
		);
		$this->assertSame( array(), VariantInput::clean( array(), VariantKind::Permalink ) );
	}
}
