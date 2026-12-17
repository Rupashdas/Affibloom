<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Interface\Rest\EditorController;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionMethod;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG14: what POST /editor/shortcode answers, and how the block's display is written as text, pinned before
 * both moved into the shortcode codec.
 */
final class EditorControllerTest extends TestCase {

	private GroupService $groups;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		// WordPress's parser keeps quoted values and bare words; enough for these texts.
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		$products     = new InMemoryProductRepository();
		$this->groups = new GroupService( new InMemoryGroupRepository(), $products );
	}

	private function controller(): EditorController {
		$products = new InMemoryProductRepository();

		return new EditorController(
			$products,
			$this->createStub( AmazonProductRepository::class ),
			new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) ),
			$this->groups
		);
	}

	private function read( string $text ): mixed {
		return $this->controller()->shortcode( new WP_REST_Request( array( 'text' => $text ) ) );
	}

	public function test_shortcode_text_reads_as_the_block(): void {
		$answer = $this->read( '  [affibloom id="7" badge="Best" rating="hide" title_type="h3"]  ' );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'type', 'productId', 'groupId', 'tableId', 'overrides' ), array_keys( $answer->get_data()['data'] ) );
		$this->assertSame( 'single', $answer->get_data()['data']['type'] );
		$this->assertSame( 7, $answer->get_data()['data']['productId'] );
		$this->assertSame( 0, $answer->get_data()['data']['groupId'] );
		$this->assertSame( 0, $answer->get_data()['data']['tableId'] );
		$this->assertEquals(
			(object) array(
				'title_type' => 'h3',
				'badge'      => 'Best',
				'rating'     => 'hide',
			),
			$answer->get_data()['data']['overrides']
		);
		$this->assertIsObject( $answer->get_data()['data']['overrides'] );

		$table = $this->read( '[affibloom type="table" id="9"]' )->get_data()['data'];
		$this->assertSame( array( 'table', 0, 0, 9 ), array( $table['type'], $table['productId'], $table['groupId'], $table['tableId'] ) );

		$group = $this->groups->create( 'Best shoes', '' );
		$grid  = $this->read( '[affibloom type="list" group="' . $group->slug . '" bullets="square"]' )->get_data()['data'];
		$this->assertSame( array( 'list', 0, $group->id ), array( $grid['type'], $grid['productId'], $grid['groupId'] ) );
		$this->assertEquals( (object) array( 'bullets' => 'square' ), $grid['overrides'] );
	}

	public function test_bad_text_is_400(): void {
		foreach ( array( '', 'just words', '[other id="7"]', '[affibloom id="7"] and more', '[affibloom badge="x"]', '[affibloom type="link" id="7"]', '[affibloom id="x"]' ) as $text ) {
			$answer = $this->read( $text );

			$this->assertInstanceOf( WP_Error::class, $answer, $text );
			$this->assertSame( 'affibloom_invalid_display', $answer->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $answer->get_error_data() );
		}
	}

	public function test_an_unknown_group_slug_is_400(): void {
		$answer = $this->read( '[affibloom type="grid" group="no-such-group"]' );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_display', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
	}

	public function test_a_block_is_written_as_shortcode_text(): void {
		$group = $this->groups->create( 'Best shoes', '' );
		$write = new ReflectionMethod( EditorController::class, 'shortcode_text' );
		$text  = fn( array $attributes ): string => $write->invoke( $this->controller(), $attributes );

		$this->assertSame( '[affibloom id="7"]', $text( array( 'productId' => 7 ) ) );
		$this->assertSame( '[affibloom id="7" type="button" theme="Lab"]', $text( array( 'type' => 'button', 'productId' => 7, 'overrides' => array( 'theme' => 'Lab', 'title' => 'ignored' ) ) ) );
		$this->assertSame( '[affibloom type="grid" group="' . $group->slug . '" columns="3"]', $text( array( 'type' => 'grid', 'groupId' => $group->id, 'overrides' => array( 'columns' => '3' ) ) ) );
		$this->assertSame( '[affibloom type="table" id="9"]', $text( array( 'type' => 'table', 'tableId' => 9, 'overrides' => array( 'anchor_id' => 'x' ) ) ) );
		$this->assertSame( '', $text( array( 'type' => 'grid', 'groupId' => 999 ) ) );
		$this->assertSame( '', $text( array() ) );
	}
}
