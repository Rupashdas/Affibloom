<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Icons\IconUpload;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG48: the checks on the media library image an icon is made from, shared by POST /icons and add-icon.
 */
final class IconUploadTest extends TestCase {

	/** @var array<int, array{mime: string, image: bool, url: string, title: string, readable: bool}> */
	private array $media = array();

	/** @var list<string> What esc_url_raw was given. */
	private array $cleaned = array();

	protected function setUp(): void {
		parent::setUp();
		$this->cleaned = array();
		$this->media   = array(
			1 => array(
				'mime'     => 'image/svg+xml',
				'image'    => true,
				'url'      => 'https://site.test/a b.svg',
				'title'    => '  <b>Gold</b> medal ',
				'readable' => true,
			),
			2 => array(
				'mime'     => 'image/png',
				'image'    => true,
				'url'      => 'https://site.test/b.png',
				'title'    => 'B',
				'readable' => true,
			),
			3 => array(
				'mime'     => 'image/webp',
				'image'    => true,
				'url'      => 'https://site.test/c.webp',
				'title'    => 'C',
				'readable' => true,
			),
			4 => array(
				'mime'     => 'image/jpeg',
				'image'    => true,
				'url'      => 'https://site.test/d.jpg',
				'title'    => 'D',
				'readable' => true,
			),
			5 => array(
				'mime'     => 'application/pdf',
				'image'    => false,
				'url'      => 'https://site.test/e.pdf',
				'title'    => 'E',
				'readable' => true,
			),
			6 => array(
				'mime'     => 'image/png',
				'image'    => true,
				'url'      => 'https://site.test/f.png',
				'title'    => 'F',
				'readable' => false,
			),
			7 => array(
				'mime'     => 'image/svg+xml',
				'image'    => false,
				'url'      => 'https://site.test/g.svg',
				'title'    => 'G',
				'readable' => true,
			),
		);
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'esc_url_raw' )->alias(
			function ( string $url ): string {
				$this->cleaned[] = $url;

				return str_replace( ' ', '%20', $url );
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap, int $id = 0 ): bool => 'read_post' === $cap && ( $this->media[ $id ]['readable'] ?? false ) );
		Functions\when( 'wp_attachment_is_image' )->alias( fn( int $id ): bool => $this->media[ $id ]['image'] ?? false );
		Functions\when( 'get_post_mime_type' )->alias( fn( int $id ) => $this->media[ $id ]['mime'] ?? false );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( int $id ) => $this->media[ $id ]['url'] ?? false );
		Functions\when( 'get_post_field' )->alias( fn( string $field, int $id, string $context = 'display' ): string => 'post_title' === $field && 'raw' === $context ? ( $this->media[ $id ]['title'] ?? '' ) : '' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text, $quotes = ENT_NOQUOTES ): string => htmlspecialchars_decode( $text, $quotes ) );
		Functions\expect( 'get_the_title' )->never();
	}

	public function test_an_svg_a_png_and_a_webp_give_their_link_cleaned_as_a_link_is(): void {
		$upload = new IconUpload();

		$this->assertSame( 'https://site.test/a%20b.svg', $upload->url( 1 ) );
		$this->assertSame( 'https://site.test/b.png', $upload->url( 2 ) );
		$this->assertSame( 'https://site.test/c.webp', $upload->url( 3 ) );
		$this->assertSame( array( 'https://site.test/a b.svg', 'https://site.test/b.png', 'https://site.test/c.webp' ), $this->cleaned );
	}

	/** @return array<string, array{int}> */
	public static function refused(): array {
		return array(
			'no item'                       => array( 0 ),
			'a negative number'             => array( -2 ),
			'an item that is not there'     => array( 99 ),
			'an image type that is not allowed' => array( 4 ),
			'a file that is not an image'   => array( 5 ),
			'an item the user may not read' => array( 6 ),
			'an svg WordPress does not see as an image' => array( 7 ),
		);
	}

	/**
	 * @dataProvider refused
	 * @param int $attachment The media item.
	 */
	public function test_an_item_that_may_not_be_an_icon_gives_no_link( int $attachment ): void {
		$this->assertSame( '', ( new IconUpload() )->url( $attachment ) );
	}

	public function test_the_link_of_an_item_the_user_may_not_read_is_never_asked_for(): void {
		Functions\expect( 'wp_get_attachment_url' )->never();
		Functions\expect( 'wp_attachment_is_image' )->never();

		$this->assertSame( '', ( new IconUpload() )->url( 6 ) );
		$this->assertSame( array(), $this->cleaned );
	}

	public function test_readable_is_the_read_post_right_on_that_item(): void {
		$this->assertTrue( IconUpload::readable( 2 ) );
		$this->assertFalse( IconUpload::readable( 6 ) );
		$this->assertFalse( IconUpload::readable( 99 ) );
		$this->assertFalse( IconUpload::readable( 0 ) );
		$this->assertFalse( IconUpload::readable( -1 ) );
	}

	public function test_the_title_is_cleaned_and_cut_to_the_longest_name(): void {
		$upload = new IconUpload();

		$this->assertSame( 'Gold medal', $upload->title( 1 ) );
		$this->assertSame( '', $upload->title( 99 ) );
		$this->media[8] = array(
			'mime'     => 'image/png',
			'image'    => true,
			'url'      => 'https://site.test/h.png',
			'title'    => str_repeat( 'é', 60 ),
			'readable' => true,
		);
		$this->assertSame( 40, mb_strlen( $upload->title( 8 ) ) );
	}

	public function test_the_title_is_the_raw_one_without_display_filters_or_entities(): void {
		$this->media[9] = array(
			'mime'     => 'image/png',
			'image'    => true,
			'url'      => 'https://site.test/i.png',
			'title'    => 'Men&#039;s shoes &amp; socks',
			'readable' => true,
		);

		$this->assertSame( "Men's shoes & socks", ( new IconUpload() )->title( 9 ) );
	}
}
