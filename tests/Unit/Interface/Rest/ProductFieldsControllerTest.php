<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Rest\EditorController;
use Affibloom\Interface\Rest\ProductFieldsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG33: what POST, PUT and DELETE /products/{id}/fields and POST /editor/schema/rating answer and store,
 * pinned before set-product-fields was built on the same cleaning (ProductFieldRowsInput). The same tests pass before and
 * after.
 */
final class ProductFieldsControllerTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryFieldRepository $library;

	/** @var string The folder of the tiny rows template the attach and detach answers draw. */
	private string $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->library  = new InMemoryFieldRepository();
		$this->dir      = sys_get_temp_dir() . '/affibloom-fields-' . uniqid();
		mkdir( $this->dir . '/admin/partials', 0777, true );
		file_put_contents( $this->dir . '/admin/partials/product-fields.php', '<?php echo "rows:" . implode( ",", $view["fields"]->ids() );' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( str_replace( array( "\n", "\r" ), ' ', $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
	}

	protected function tearDown(): void {
		@unlink( $this->dir . '/admin/partials/product-fields.php' );
		@rmdir( $this->dir . '/admin/partials' );
		@rmdir( $this->dir . '/admin' );
		@rmdir( $this->dir );
		parent::tearDown();
	}

	private function service(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) );
	}

	private function controller(): ProductFieldsController {
		$template = ( new ReflectionClass( Template::class ) )->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty( Template::class, 'dir' );
		$property->setValue( $template, $this->dir );

		return new ProductFieldsController( $this->service(), $template );
	}

	private function product(): int {
		return (int) $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) ) )->id;
	}

	/** A custom field of this type; its ID is 100 and up. */
	private function field( string $name, string $type ): int {
		return $this->service()->create( $name, $type, '' )->id;
	}

	private function update( int $id, array $rows ): WP_REST_Response|WP_Error {
		return $this->controller()->update( new WP_REST_Request( array( 'id' => $id, 'rows' => $rows ) ) );
	}

	public function test_attach_adds_a_field_once_and_the_rating_starts_at_three_and_a_half(): void {
		$id    = $this->product();
		$notes = $this->field( 'Notes', 'text' );

		$response = $this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => 1 ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'html' => 'rows:' . $notes ), $response->get_data()['data'] );
		$this->assertSame(
			array(
				array( 'field' => 1, 'value' => '3.5', 'visible' => true, 'show_name' => false ),
				array( 'field' => $notes, 'value' => '', 'visible' => true, 'show_name' => false ),
			),
			$this->products->fields( $id )->to_array()
		);
	}

	public function test_attach_refuses_an_unknown_field_and_a_missing_product(): void {
		$id = $this->product();

		$unknown = $this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => 4242 ) ) );
		$this->assertSame( 'affibloom_invalid_field', $unknown->get_error_code() );
		$this->assertSame( 422, $unknown->get_error_data()['status'] );
		$this->assertSame( array( 'field' ), array_keys( $unknown->get_error_data()['fields'] ) );

		$missing = $this->controller()->attach( new WP_REST_Request( array( 'id' => 999, 'field' => 1 ) ) );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
	}

	public function test_update_stores_the_order_values_and_toggles_cleaned_by_kind(): void {
		$id    = $this->product();
		$notes = $this->field( 'Notes', 'text' );
		$pros  = 2;
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $pros ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => 1 ) ) );

		$response = $this->update(
			$id,
			array(
				array( 'field' => $pros, 'value' => "  Light  \n\n  Strong <b>x</b> ", 'visible' => false ),
				array( 'field' => $notes, 'value' => "One\nTwo", 'visible' => true, 'show_name' => true ),
				array( 'field' => 1, 'value' => '9', 'show_name' => true ),
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$rows = $response->get_data()['data']['fields'];
		$this->assertSame( $rows, $this->products->fields( $id )->to_array() );
		$this->assertSame(
			array(
				array( 'field' => 1, 'value' => '5.0', 'visible' => true, 'show_name' => true ),
				array( 'field' => $pros, 'value' => "Light\nStrong x", 'visible' => false, 'show_name' => false ),
				array( 'field' => $notes, 'value' => 'One Two', 'visible' => true, 'show_name' => false ),
			),
			$rows,
			'Primary Rating moves first and is kept as a number up to 5; a text field is one line, a list several; only the rating shows its name.'
		);
	}

	public function test_update_never_adds_a_field_and_drops_rows_it_does_not_name(): void {
		$id    = $this->product();
		$notes = $this->field( 'Notes', 'text' );
		$other = $this->field( 'Other', 'text' );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $other ) ) );

		$response = $this->update( $id, array( array( 'field' => $other, 'value' => 'b' ), array( 'field' => 2, 'value' => 'not attached' ), array( 'field' => $other, 'value' => 'again' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( array( 'field' => $other, 'value' => 'b', 'visible' => true, 'show_name' => false ) ), $response->get_data()['data']['fields'] );
	}

	public function test_a_value_over_a_thousand_characters_is_422_under_its_row_and_nothing_is_stored(): void {
		$id    = $this->product();
		$notes = $this->field( 'Notes', 'text' );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$this->update( $id, array( array( 'field' => $notes, 'value' => 'kept' ) ) );

		$response = $this->update( $id, array( array( 'field' => $notes, 'value' => str_repeat( 'x', 1001 ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
		$this->assertSame( array( 'rows.' . $notes ), array_keys( $response->get_error_data()['fields'] ) );
		$this->assertSame( 'kept', $this->products->fields( $id )->find( $notes )->value );
	}

	public function test_update_and_detach_of_a_missing_product_are_404(): void {
		$update = $this->update( 999, array() );
		$detach = $this->controller()->detach( new WP_REST_Request( array( 'id' => 999, 'field' => 1 ) ) );

		foreach ( array( $update, $detach ) as $response ) {
			$this->assertInstanceOf( WP_Error::class, $response );
			$this->assertSame( 'affibloom_not_found', $response->get_error_code() );
			$this->assertSame( 404, $response->get_error_data()['status'] );
		}
	}

	public function test_detach_removes_one_field_and_answers_the_rows_left(): void {
		$id    = $this->product();
		$notes = $this->field( 'Notes', 'text' );
		$other = $this->field( 'Other', 'text' );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$this->controller()->attach( new WP_REST_Request( array( 'id' => $id, 'field' => $other ) ) );

		$response = $this->controller()->detach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );
		$again    = $this->controller()->detach( new WP_REST_Request( array( 'id' => $id, 'field' => $notes ) ) );

		$this->assertSame( array( 'html' => 'rows:' . $other ), $response->get_data()['data'] );
		$this->assertSame( array( 'html' => 'rows:' . $other ), $again->get_data()['data'], 'Removing a field the product has not changes nothing.' );
		$this->assertSame( array( $other ), $this->products->fields( $id )->ids() );
	}

	public function test_the_rating_route_attaches_the_rating_at_three_and_a_half_and_keeps_one_it_has(): void {
		$id  = $this->product();
		$bar = new EditorController(
			$this->products,
			$this->createStub( AmazonProductRepository::class ),
			$this->service(),
			new GroupService( new InMemoryGroupRepository(), $this->products )
		);

		$first = $bar->rating( new WP_REST_Request( array( 'product' => $id ) ) );
		$this->update( $id, array( array( 'field' => 1, 'value' => '4.2', 'visible' => true ) ) );
		$again = $bar->rating( new WP_REST_Request( array( 'product' => $id ) ) );
		$gone  = $bar->rating( new WP_REST_Request( array( 'product' => 999 ) ) );

		$this->assertSame( array( 'rating' => '3.5' ), $first->get_data()['data'] );
		$this->assertSame( array( 'rating' => '4.2' ), $again->get_data()['data'] );
		$this->assertSame( 'affibloom_not_found', $gone->get_error_code() );
		$this->assertSame( 404, $gone->get_error_data()['status'] );
	}
}
