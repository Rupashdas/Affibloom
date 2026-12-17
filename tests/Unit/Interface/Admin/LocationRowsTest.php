<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\LinkIndex\LocationHost;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The Locations tab's rows with the real partials: a post the user cannot read has no title, no link, no edit link
 * and no preview, and says so; a readable one is drawn as before.
 */
final class LocationRowsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html_e' )->alias(
			static function ( string $text ): void {
				echo $text;
			}
		);
		Functions\when( 'esc_attr_e' )->alias(
			static function ( string $text ): void {
				echo $text;
			}
		);
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $n ): string => 1 === $n ? $one : $many );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'get_post_status_object' )->justReturn( null );
	}

	private function template(): Template {
		return new Template( dirname( __DIR__, 4 ) . '/templates', new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
	}

	private static function host( bool $readable ): LocationHost {
		$host = new LocationHost( 7, 'Secret draft', 'draft', 'https://site.test/?p=7', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy now' ), new ProductLocation( 32, 'Image', 'https://www.example.com/boots' ) ) );

		return $readable ? $host : $host->hidden();
	}

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function rows(): array {
		return array(
			'single row' => array(
				'admin/partials/location-row',
				array(
					'nested' => false,
					'clicks' => 3,
				),
			),
			'group row'  => array( 'admin/partials/location-group-row', array( 'clicks' => 3 ) ),
		);
	}

	/**
	 * @dataProvider rows
	 * @param array<string, mixed> $extra The rest of the partial's view.
	 */
	public function test_a_readable_post_is_drawn_with_its_title_links_and_preview( string $partial, array $extra ): void {
		$view = array( 'host' => self::host( true ) ) + $extra;
		if ( 'admin/partials/location-row' === $partial ) {
			$view['place'] = self::host( true )->places[0];
		}

		$html = $this->template()->fetch( $partial, $view );

		self::assertStringContainsString( 'Secret draft', $html );
		self::assertStringContainsString( 'post.php?post=7&action=edit', $html );
		self::assertStringContainsString( 'https://site.test/?p=7', $html );
		if ( 'admin/partials/location-row' === $partial ) {
			self::assertStringContainsString( 'data-location-preview="31"', $html );
		}
	}

	/**
	 * @dataProvider rows
	 * @param array<string, mixed> $extra The rest of the partial's view.
	 */
	public function test_a_post_the_user_cannot_read_has_no_title_link_or_preview_but_keeps_its_row( string $partial, array $extra ): void {
		$view = array( 'host' => self::host( false ) ) + $extra;
		if ( 'admin/partials/location-row' === $partial ) {
			$view['place'] = self::host( false )->places[0];
		}

		$html = $this->template()->fetch( $partial, $view );

		self::assertStringContainsString( 'A post you cannot view', $html );
		self::assertStringNotContainsString( 'Secret draft', $html );
		self::assertStringNotContainsString( 'post.php', $html );
		self::assertStringNotContainsString( 'site.test/?p=7', $html );
		self::assertStringNotContainsString( 'buy now', $html );
		self::assertStringNotContainsString( 'data-location-preview', $html );
		self::assertStringContainsString( '3', $html );
	}
}
