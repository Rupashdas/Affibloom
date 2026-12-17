<?php
namespace Affibloom\Tests\Unit\Application\Shortcode;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Display\OverrideCatalog;
use Affibloom\Domain\Display\ShortcodeFormat;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Phase A, Task AG14: shortcode text read as a display, and a display written back as shortcode text and block markup.
 */
final class ShortcodeCodecTest extends TestCase {

	private GroupService $groups;
	private string $slug;
	private int $group_id;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		// WordPress's parser keeps quoted values; enough for these texts.
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		$this->groups   = new GroupService( new InMemoryGroupRepository(), new InMemoryProductRepository() );
		$group          = $this->groups->create( 'Best shoes', '' );
		$this->slug     = $group->slug;
		$this->group_id = $group->id;
	}

	private function codec(): ShortcodeCodec {
		return new ShortcodeCodec( $this->groups );
	}

	/** A value each override takes, and the block keeps. */
	private static function sample( string $field ): string {
		return match ( OverrideCatalog::kind( $field ) ) {
			'toggle'   => OverrideCatalog::stored_value( $field ),
			'select'   => OverrideCatalog::choices( $field )[0],
			'number'   => '3',
			'url'      => 'https://example.test/a',
			default    => 'anchor_id' === $field ? 'my-anchor' : 'Sample text',
		};
	}

	/** The spec that gives every override of a type. */
	private function spec( string $type ): array {
		$target = ShortcodeSpec::target( $type );
		$spec   = array(
			'kind'       => $type,
			'attributes' => array(),
		);
		if ( 'group' === $target ) {
			$spec['group'] = $this->slug;
		} elseif ( 'table' === $target ) {
			$spec['table'] = 9;
		} else {
			$spec['product'] = 7;
		}
		foreach ( OverrideCatalog::fields( $type ) as $field ) {
			$spec['attributes'][ $field ] = self::sample( $field );
		}

		return $spec;
	}

	public function test_read_is_what_the_editor_and_the_extension_api_always_read(): void {
		$read = $this->codec()->read( ' [affibloom id="7" badge="Best" rating="4.5" schema_review="enable" schema_price="9.99"] ' );

		$this->assertSame(
			array(
				'type'      => 'single',
				'product'   => 7,
				'group_id'  => 0,
				'table'     => 0,
				'overrides' => array( 'badge' => 'Best' ),
				'schema'    => array(
					'schemaReview' => true,
					'schemaPrice'  => '9.99',
				),
				'lost'      => array( 'rating' ),
			),
			$read
		);
		$this->assertSame( $this->group_id, $this->codec()->read( '[affibloom type="gallery" group="' . $this->slug . '"]' )['group_id'] );
		foreach ( array( 'words', '[other id="1"]', '[affibloom id="1"] x', '[affibloom type="link" id="1"]', '[affibloom type="grid" group="none"]' ) as $text ) {
			$this->assertNull( $this->codec()->read( $text ), $text );
		}
	}

	public function test_inspect_names_the_kind_the_attributes_and_the_block_display_when_there_is_one(): void {
		$link = $this->codec()->inspect( '[affibloom type="link" id="7" label="Buy it"]' );

		$this->assertSame( 'link', $link['kind'] );
		$this->assertSame(
			array(
				'type'  => 'link',
				'id'    => '7',
				'label' => 'Buy it',
			),
			$link['attributes']
		);
		$this->assertNull( $link['block'] );
		$this->assertSame( 'single', $this->codec()->inspect( '[affibloom id="7"]' )['kind'] );
		$this->assertSame( 7, $this->codec()->inspect( '[affibloom id="7"]' )['block']['product'] );
		$this->assertSame( 'ai-text', $this->codec()->inspect( '[affibloom prompt="Best shoes?"]' )['kind'] );
		$this->assertNull( $this->codec()->inspect( 'plain' ) );
	}

	public function test_build_then_read_gives_the_same_display(): void {
		foreach ( array_keys( OverrideCatalog::all() ) as $type ) {
			$spec     = $this->spec( $type );
			$built    = $this->codec()->build( $spec );
			$expected = 'table' === $type ? array() : OverrideCatalog::overrides( $type, $spec['attributes'] );

			$read = $this->codec()->read( $built['shortcode'] );

			$this->assertNotNull( $read, $type . ': ' . $built['shortcode'] );
			$this->assertSame( $type, $read['type'], $type );
			$this->assertSame( $expected, $read['overrides'], $type );
			$this->assertSame( 'group' === ShortcodeSpec::target( $type ) ? $this->group_id : 0, $read['group_id'], $type );
			$this->assertSame( 'single' === $type || 'button' === $type || 'image' === $type ? 7 : 0, $read['product'], $type );
			$this->assertSame( 'table' === $type ? 9 : 0, $read['table'], $type );
			if ( 'table' === $type ) {
				// A table keeps its id only: the block would lose both overrides, so the shortcode is what holds them.
				$this->assertSame( 'shortcode', $built['form'], $type );
				$this->assertSame( array( 'anchor_id', 'data_nosnippet' ), $read['lost'], $type );
				$this->assertStringContainsString( 'anchor_id, data_nosnippet', $built['reason'] );
				continue;
			}
			// Every override an editor offers is one the block holds, so the block is what an agent should insert.
			$this->assertSame( 'block', $built['form'], $type );
			$this->assertSame( '', $built['reason'], $type );
			$this->assertSame( array(), $built['dropped'], $type );
			$this->assertSame( array(), $read['lost'], $type );
			$this->assertSame( count( OverrideCatalog::fields( $type ) ), count( $expected ), $type . ': every override survived' );
		}
	}

	public function test_the_text_is_what_the_editor_writes(): void {
		foreach ( array( 'single', 'button', 'image', 'grid', 'list', 'gallery', 'table' ) as $type ) {
			$spec = $this->spec( $type );
			if ( 'table' === $type ) {
				$spec['attributes'] = array();
			}
			$target = ShortcodeSpec::target( $type );

			$this->assertSame(
				ShortcodeFormat::format( $type, 'product' === $target ? 7 : 0, 'group' === $target ? $this->slug : '', $spec['attributes'], 'table' === $target ? 9 : 0 ),
				$this->codec()->build( $spec )['shortcode'],
				$type
			);
		}
	}

	public function test_block_markup_is_the_block_comment_of_what_read_gives(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array(
					'badge'         => 'Best',
					'schema_review' => 'enable',
				),
			)
		);

		$this->assertSame( '[affibloom id="7" badge="Best" schema_review="enable"]', $built['shortcode'] );
		$this->assertSame( '<!-- wp:affibloom/product-box {"type":"single","productId":7,"overrides":{"badge":"Best"},"schemaReview":true} /-->', $built['block_markup'] );
		$this->assertSame( 'block', $built['form'] );
	}

	public function test_the_block_comment_is_escaped_as_core_escapes_it(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array( 'badge' => 'a--b <i> & c' ),
			)
		);

		$this->assertSame( 'block', $built['form'] );
		$this->assertStringContainsString( '{"type":"single","productId":7,"overrides":{"badge":"a\\u002d\\u002db \\u003ci\\u003e \\u0026 c"}}', $built['block_markup'] );
		$this->assertStringNotContainsString( '--b', $built['block_markup'] );
	}

	public function test_a_link_kind_falls_back_to_a_shortcode_block_with_its_reason(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'link',
				'product'    => 7,
				'attributes' => array( 'label' => 'Buy it' ),
			)
		);

		$this->assertSame( '[affibloom id="7" type="link" label="Buy it"]', $built['shortcode'] );
		$this->assertSame( "<!-- wp:shortcode -->\n[affibloom id=\"7\" type=\"link\" label=\"Buy it\"]\n<!-- /wp:shortcode -->", $built['block_markup'] );
		$this->assertSame( 'shortcode', $built['form'] );
		$this->assertSame( 'The Product box block cannot draw a link display, so it is added as a Shortcode block.', $built['reason'] );
		$this->assertSame( array(), $built['dropped'] );
		foreach ( array(
			'field'   => array( 'value' => 'price' ),
			'ai-text' => array( 'prompt' => 'Best shoes?' ),
		) as $kind => $attributes ) {
			$built = $this->codec()->build(
				array(
					'kind'       => $kind,
					'product'    => 'field' === $kind ? 7 : null,
					'attributes' => $attributes,
				)
			);

			$this->assertSame( 'shortcode', $built['form'], $kind );
			$this->assertStringContainsString( $kind, $built['reason'] );
			$this->assertSame( $kind, $this->codec()->inspect( $built['shortcode'] )['kind'] );
		}
	}

	public function test_what_the_block_would_lose_keeps_the_display_a_shortcode_and_says_what(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array(
					'badge'       => 'Best',
					'tracking_id' => 'tag-20',
					'rating'      => '4.5',
				),
			)
		);

		$this->assertSame( 'shortcode', $built['form'] );
		$this->assertStringContainsString( 'rating, tracking_id', $built['reason'] );
		$this->assertStringContainsString( 'tracking_id="tag-20"', $built['shortcode'] );
	}

	public function test_a_product_named_by_slug_cannot_go_in_the_block(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'single',
				'attributes' => array( 'slug' => 'blue-shoe' ),
			)
		);

		$this->assertSame( '[affibloom slug="blue-shoe"]', $built['shortcode'] );
		$this->assertSame( 'shortcode', $built['form'] );
		$this->assertStringContainsString( 'by its id only', $built['reason'] );
	}

	public function test_attributes_that_do_not_apply_to_the_kind_are_left_out_and_named(): void {
		$built = $this->codec()->build(
			array(
				'kind'       => 'button',
				'product'    => 7,
				'attributes' => array(
					'theme'   => 'Lab',
					'columns' => '3',
					'limit'   => '4',
				),
			)
		);

		$this->assertSame( '[affibloom id="7" type="button" theme="Lab"]', $built['shortcode'] );
		$this->assertSame( array( 'columns', 'limit' ), $built['dropped'] );
		$this->assertSame( 'block', $built['form'] );
	}

	public function test_unknown_names_are_refused_by_name(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Unknown attributes: colour, size.' );

		$this->codec()->build(
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array(
					'badge'  => 'x',
					'colour' => 'red',
					'size'   => 'big',
				),
			)
		);
	}

	public function test_a_value_with_a_quote_or_a_bracket_is_refused_not_escaped(): void {
		foreach ( array( 'say "hi"', 'a]b', 'x --> y', '<!-- x' ) as $value ) {
			try {
				$this->codec()->build(
					array(
						'kind'       => 'single',
						'product'    => 7,
						'attributes' => array( 'badge' => $value ),
					)
				);
				$this->fail( "Accepted $value" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'badge', $e->getMessage(), $value );
			}
		}
		// Refused even where the kind would leave the attribute out.
		$this->expectException( InvalidArgumentException::class );
		$this->codec()->build(
			array(
				'kind'       => 'button',
				'product'    => 7,
				'attributes' => array( 'badge' => 'a"b' ),
			)
		);
	}

	public function test_values_are_checked_against_what_the_attribute_takes(): void {
		$bad = array(
			array( 'theme', 'Neon' ),
			array( 'title_type', 'h9' ),
			array( 'columns', '9' ),
			array( 'limit', 'ten' ),
		);
		foreach ( $bad as list( $name, $value ) ) {
			try {
				$this->codec()->build(
					array(
						'kind'       => 'grid',
						'group'      => $this->slug,
						'attributes' => array( $name => $value ),
					)
				);
				$this->fail( "Accepted $name $value" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( $name, $e->getMessage() );
			}
		}
		// The renderer reads a theme in any case, and a number may arrive as a number.
		$built = $this->codec()->build(
			array(
				'kind'       => 'grid',
				'group'      => $this->slug,
				'attributes' => array(
					'theme' => 'lab',
					'limit' => 3,
				),
			)
		);
		$this->assertSame( '[affibloom type="grid" group="' . $this->slug . '" limit="3" theme="lab"]', $built['shortcode'] );
	}

	public function test_the_target_is_checked(): void {
		$cases = array(
			'no product'             => array( 'kind' => 'single' ),
			'no table'               => array( 'kind' => 'table' ),
			'a group that is not'    => array(
				'kind'  => 'grid',
				'group' => 'none',
			),
			'no group'               => array( 'kind' => 'list' ),
			'a product for a group'  => array(
				'kind'    => 'grid',
				'group'   => 'x',
				'product' => 1,
			),
			'a table for a product'  => array(
				'kind'  => 'single',
				'table' => 1,
			),
			'ai text with no prompt' => array( 'kind' => 'ai-text' ),
			'a kind that is not'     => array( 'kind' => 'carousel' ),
			'a target as attribute'  => array(
				'kind'       => 'single',
				'product'    => 1,
				'attributes' => array( 'id' => '2' ),
			),
			'an object as value'     => array(
				'kind'       => 'single',
				'product'    => 1,
				'attributes' => array( 'badge' => array( 'x' ) ),
			),
		);
		foreach ( $cases as $name => $spec ) {
			try {
				$this->codec()->build( $spec );
				$this->fail( "Accepted: $name" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage(), $name );
			}
		}
	}

	public function test_attributes_that_change_the_kind_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'draw a image display, not a single one' );

		$this->codec()->build(
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array( 'style' => 'image' ),
			)
		);
	}

	public function test_a_block_is_written_back_as_text_by_group_slug(): void {
		$this->assertSame(
			'[affibloom type="grid" group="' . $this->slug . '" columns="3"]',
			$this->codec()->text(
				array(
					'type'      => 'grid',
					'groupId'   => $this->group_id,
					'overrides' => array( 'columns' => '3' ),
				)
			)
		);
		$this->assertSame( '', $this->codec()->text( array() ) );
	}

	public function test_the_attributes_the_renderer_reads_for_a_kind_are_kept_not_dropped(): void {
		$cases = array(
			array( 'button', array( 'tracking_id' => 'me-20' ) ),
			array( 'button', array( 'primary_url' => 'https://example.test/a' ) ),
			array(
				'link',
				array(
					'title'       => 'Boots',
					'primary_url' => 'https://example.test/a',
				),
			),
			array( 'image', array( 'image_alt' => 'A boot' ) ),
			array( 'field', array( 'tracking_id' => 'me-20' ) ),
		);
		foreach ( $cases as list( $kind, $attributes ) ) {
			$built = $this->codec()->build(
				array(
					'kind'       => $kind,
					'product'    => 7,
					'attributes' => $attributes,
				)
			);

			$this->assertSame( array(), $built['dropped'], $kind );
			foreach ( $attributes as $name => $value ) {
				$this->assertStringContainsString( $name . '="' . $value . '"', $built['shortcode'], $kind );
			}
		}
	}

	public function test_a_value_with_a_backslash_is_refused_because_the_parser_would_eat_it(): void {
		try {
			$this->codec()->build(
				array(
					'kind'       => 'single',
					'product'    => 7,
					'attributes' => array( 'title' => 'C:\\temp' ),
				)
			);
			$this->fail( 'Accepted a backslash.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'title', $e->getMessage() );
		}
	}
}
