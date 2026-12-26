<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The inline icons as WordPress 7.2's wp_kses() leaves them: it keeps a shape's self-closing slash only inside an
 * <svg>, and a shape without one swallows the shapes after it, so they are not drawn.
 */
final class IconTemplateTest extends TestCase {

	private const TEMPLATE = '/templates/admin/partials/icon.php';

	/**
	 * Every icon the template holds, read from its source.
	 *
	 * @return array<string, array{string, string}> The name and its markup, keyed by name.
	 */
	public function icons(): array {
		preg_match_all( "/^\t'([a-z0-9-]+)'\s*=>\s*'(<[^']*)',\r?$/m", $this->source(), $entries, PREG_SET_ORDER );

		$icons = array();
		foreach ( $entries as $entry ) {
			$icons[ $entry[1] ] = array( $entry[1], $entry[2] );
		}

		return $icons;
	}

	public function test_every_icon_in_the_template_is_read(): void {
		// An entry written another way would otherwise go untested without a word.
		$entries = preg_match_all( "/^\t'[^'\n]+'\s*=>/m", $this->source() );

		self::assertGreaterThan( 0, $entries );
		self::assertCount( $entries, $this->icons() );
	}

	/**
	 * @dataProvider icons
	 */
	public function test_an_icon_keeps_every_shape_whole_and_closed( string $name, string $markup ): void {
		$printed = $this->render( $name );

		// Every element and attribute the source draws is still there: none is missing from the allow-list.
		self::assertSame( $this->shapes( $markup ), $this->shapes( $printed ), $printed );

		preg_match_all( '#<(path|circle)\b[^>]*?(/?)>(\s*</\1>)?#', $printed, $tags, PREG_SET_ORDER );
		foreach ( $tags as $tag ) {
			self::assertTrue( '/' === $tag[2] || isset( $tag[3] ), 'Unclosed shape: ' . $tag[0] );
		}

		self::assertSame( 1, preg_match( '#^\s*(<svg\b[^>]*>).*</svg>\s*$#s', $printed, $svg ), $printed );
		self::assertStringContainsString( ' class="affibloom-icon"', $svg[1] );
		self::assertMatchesRegularExpression( '/ viewBox="0 0 20 20"/i', $svg[1] );
		self::assertStringContainsString( ' aria-hidden="true"', $svg[1] );
		self::assertStringContainsString( ' focusable="false"', $svg[1] );
	}

	public function test_an_unknown_name_prints_nothing(): void {
		self::assertSame( '', $this->render( 'no-such-icon' ) );
	}

	private function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 4 ) . self::TEMPLATE );
	}

	/**
	 * The elements inside an icon's <svg>, each with its attributes, however it is closed.
	 *
	 * @return array<int, string>
	 */
	private function shapes( string $markup ): array {
		preg_match_all( '#<(?!/|svg\b)([^>]*?)\s*/?>#', $markup, $tags );

		return $tags[1];
	}

	private function render( string $name ): string {
		Functions\when( 'wp_kses' )->alias( array( self::class, 'kses' ) );

		$view = array( 'name' => $name );
		ob_start();
		include dirname( __DIR__, 4 ) . self::TEMPLATE;

		return (string) ob_get_clean();
	}

	/**
	 * A stand-in for WordPress 7.2's wp_kses(): elements and attributes missing from the allow-list go, and a
	 * self-closing slash stays only inside an <svg>.
	 *
	 * @param string                             $html    The markup.
	 * @param array<string, array<string, bool>> $allowed Elements and their attributes, in lower case.
	 */
	public static function kses( string $html, array $allowed ): string {
		$depth = 0;

		return (string) preg_replace_callback(
			'#<(/?)([a-zA-Z][^\s/>]*)((?:\s+[^\s=/>]+(?:="[^"]*")?)*)\s*(/?)>#',
			static function ( array $tag ) use ( $allowed, &$depth ): string {
				list( , $closing, $element, $attributes, $slash ) = $tag;

				$key = strtolower( $element );
				if ( ! isset( $allowed[ $key ] ) ) {
					return '';
				}

				if ( '' !== $closing ) {
					$depth -= 'svg' === $key ? 1 : 0;
					return "</$element>";
				}

				$kept = '';
				preg_match_all( '/([^\s=\/>]+)(?:="[^"]*")?/', $attributes, $found, PREG_SET_ORDER );
				foreach ( $found as $attribute ) {
					if ( isset( $allowed[ $key ][ strtolower( $attribute[1] ) ] ) ) {
						$kept .= ' ' . $attribute[0];
					}
				}

				$inside = $depth > 0 || 'svg' === $key;
				$depth += 'svg' === $key && '' === $slash ? 1 : 0;

				return "<$element$kept" . ( $inside && '' !== $slash ? ' /' : '' ) . '>';
			},
			$html
		);
	}
}
