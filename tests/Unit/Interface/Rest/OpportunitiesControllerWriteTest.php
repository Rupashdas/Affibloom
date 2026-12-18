<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\OpportunitiesController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG41, step 1: what the Opportunities write routes answer today (Dismiss and its Undo, Monetize and its
 * Undo, and who may call them), written and passing before the abilities were built on the same service. A route's
 * code, status, message and data are pinned here; this file is not edited when the abilities are added.
 */
final class OpportunitiesControllerWriteTest extends TestCase {

	private const URL = 'https://shop.example/boots';

	private InMemoryLinkLocations $locations;

	private InMemoryProductRepository $products;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products', 'edit_post' );

	/** @var list<int> The posts the acting user may edit; empty means every post. */
	private array $editable = array();

	/** @var list<int> The posts reindexed, in order. */
	private array $reindexed = array();

	protected function setUp(): void {
		parent::setUp();
		$this->locations = new InMemoryLinkLocations();
		$this->products  = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'current_user_can' )->alias(
			fn( string $cap, mixed ...$args ): bool => 'edit_post' === $cap
				? in_array( 'edit_post', $this->caps, true ) && ( array() === $this->editable || in_array( $args[0] ?? 0, $this->editable, true ) )
				: in_array( $cap, $this->caps, true )
		);
	}

	private function controller(): OpportunitiesController {
		$service  = new OpportunityService( $this->createStub( OpportunityRepository::class ), $this->locations, $this->products, function ( int $host ): ?array {
			$this->reindexed[] = $host;

			return null;
		} );
		$dir      = sys_get_temp_dir() . '/affibloom-opportunities-write-test';
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new OpportunitiesController( $service, new IntroBoxes( new InMemorySettingsRepository() ), $template );
	}

	/**
	 * A request as the REST server hands it over: the route's parameters and the HTTP method.
	 *
	 * @param array<string, mixed> $params The parameters.
	 * @param string               $method The HTTP method.
	 */
	private static function request( array $params, string $method ): WP_REST_Request {
		return new class( $params, $method ) extends WP_REST_Request {
			public function __construct( array $params, private string $method ) {
				parent::__construct( $params );
			}

			public function get_method() {
				return $this->method;
			}
		};
	}

	/**
	 * Puts one link in post 7 and answers its row's ID.
	 *
	 * @param int $product  The product the link's own address ties it to.
	 * @param int $assigned The product an editor assigned.
	 */
	private function link( int $product = 0, int $assigned = 0 ): int {
		$row = ( new LinkLocation( 7, 'https://site.example/p/', 'content', 1, $product, $product > 0 ? 'product' : 'external', 'Text', self::URL, LocationKey::md5( self::URL ), original_url: self::URL ) )->keeping( self::URL, false, $assigned );
		$this->locations->replace_host( 7, array( $row ) );

		return 1;
	}

	private function published(): int {
		return (int) $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) ) )->id;
	}

	private function assertGone( WP_REST_Response|WP_Error $answer ): void {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_location_gone', $answer->get_error_code() );
		$this->assertSame( 'This link is no longer on the page.', $answer->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $answer->get_error_data() );
	}

	// Who may call.

	public function test_who_may_call_is_the_products_right_and_edit_post_on_the_rows_host(): void {
		$row = $this->link();
		$can = $this->controller();

		$this->assertTrue( $can->can_dismiss( new WP_REST_Request( array( 'row' => $row ) ) ) );

		$this->editable = array( 99 );
		$this->assertFalse( $can->can_dismiss( new WP_REST_Request( array( 'row' => $row ) ) ), 'An author who cannot edit post 7' );

		$this->editable = array();
		$this->caps     = array( 'edit_post' );
		$this->assertFalse( $can->can_dismiss( new WP_REST_Request( array( 'row' => $row ) ) ), 'Without the products right' );
	}

	public function test_a_row_that_is_gone_passes_the_check_so_the_route_can_answer_404(): void {
		$this->caps = array( 'affibloom_products' );

		$this->assertTrue( $this->controller()->can_dismiss( new WP_REST_Request( array( 'row' => 41 ) ) ) );
	}

	// Dismiss and Undo.

	public function test_a_post_dismisses_the_row_and_answers_its_id_and_true(): void {
		$row = $this->link();

		$answer = $this->controller()->dismiss( self::request( array( 'row' => $row ), 'POST' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( array( 'data' => array( 'id' => $row, 'dismissed' => true ) ), $answer->get_data() );
		$this->assertSame( array( $row => true ), $this->locations->ignored );
	}

	public function test_a_delete_brings_the_row_back(): void {
		$row = $this->link();
		$this->controller()->dismiss( self::request( array( 'row' => $row ), 'POST' ) );

		$answer = $this->controller()->dismiss( self::request( array( 'row' => $row ), 'DELETE' ) );

		$this->assertSame( array( 'data' => array( 'id' => $row, 'dismissed' => false ) ), $answer->get_data() );
		$this->assertSame( array( $row => false ), $this->locations->ignored );
	}

	public function test_dismissing_or_undoing_a_row_that_is_gone_is_404(): void {
		$this->assertGone( $this->controller()->dismiss( self::request( array( 'row' => 41 ), 'POST' ) ) );
		$this->assertGone( $this->controller()->dismiss( self::request( array( 'row' => 41 ), 'DELETE' ) ) );
		$this->assertSame( array(), $this->locations->ignored );
	}

	// Monetize.

	public function test_assign_ties_an_untied_link_to_a_published_product_and_answers_id_and_product(): void {
		$row     = $this->link();
		$product = $this->published();

		$answer = $this->controller()->assign( new WP_REST_Request( array( 'row' => $row, 'product' => $product ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( array( 'data' => array( 'id' => $row, 'product' => $product ) ), $answer->get_data() );
		$this->assertSame( array( $row => $product ), $this->locations->assigned );
	}

	public function test_assign_a_row_that_is_gone_is_404(): void {
		$this->assertGone( $this->controller()->assign( new WP_REST_Request( array( 'row' => 41, 'product' => $this->published() ) ) ) );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_assign_a_link_tied_by_its_own_address_is_409_and_nothing_is_written(): void {
		$row    = $this->link( $this->published() );
		$answer = $this->controller()->assign( new WP_REST_Request( array( 'row' => $row, 'product' => $this->published() ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_tied_in_content', $answer->get_error_code() );
		$this->assertSame( "This link is in the post's content; edit the post to change it.", $answer->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $answer->get_error_data() );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_assign_a_product_that_is_not_published_is_422_and_nothing_is_written(): void {
		$row    = $this->link();
		$answer = $this->controller()->assign( new WP_REST_Request( array( 'row' => $row, 'product' => 999 ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_product', $answer->get_error_code() );
		$this->assertSame( 'Choose a published product.', $answer->get_error_message() );
		$this->assertSame( array( 'status' => 422 ), $answer->get_error_data() );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_assign_replaces_an_earlier_assignment(): void {
		$first  = $this->published();
		$second = $this->published();
		$row    = $this->link( $first, $first );

		$answer = $this->controller()->assign( new WP_REST_Request( array( 'row' => $row, 'product' => $second ) ) );

		$this->assertSame( $second, $answer->get_data()['data']['product'] );
		$this->assertSame( array( $row => $second ), $this->locations->assigned );
	}

	// Unmonetize.

	public function test_unassign_clears_the_assignment_indexes_the_post_again_and_answers_product_zero(): void {
		$product = $this->published();
		$row     = $this->link( $product, $product );

		$answer = $this->controller()->unassign( new WP_REST_Request( array( 'row' => $row ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( array( 'data' => array( 'id' => $row, 'product' => 0 ) ), $answer->get_data() );
		$this->assertSame( array( $row => 0 ), $this->locations->assigned );
		$this->assertSame( array( 7 ), $this->reindexed );
	}

	public function test_unassign_a_row_that_is_gone_is_404(): void {
		$this->assertGone( $this->controller()->unassign( new WP_REST_Request( array( 'row' => 41 ) ) ) );
		$this->assertSame( array(), $this->reindexed );
	}

	public function test_unassign_a_link_tied_by_its_own_address_with_no_other_original_is_409(): void {
		$row    = $this->link( $this->published() );
		$answer = $this->controller()->unassign( new WP_REST_Request( array( 'row' => $row ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_tied_in_content', $answer->get_error_code() );
		$this->assertSame( "This link is in the post's content; edit the post to change it.", $answer->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $answer->get_error_data() );
		$this->assertSame( array(), $this->locations->originals );
	}

	public function test_unassign_a_link_tied_by_its_own_address_turns_back_to_its_original_url(): void {
		// The link points at a product's own address now, and had another URL before another plugin rewrote it.
		$url = 'https://www.amazon.com/dp/B0ORIGINAL';
		$this->locations->replace_host( 7, array( ( new LinkLocation( 7, 'https://site.example/p/', 'content', 1, 4, 'product', 'Text', self::URL, LocationKey::md5( self::URL ), original_url: $url ) ) ) );

		$answer = $this->controller()->unassign( new WP_REST_Request( array( 'row' => 1 ) ) );

		$this->assertSame( array( 'data' => array( 'id' => 1, 'product' => 0 ) ), $answer->get_data() );
		$this->assertSame( array( 1 ), $this->locations->originals );
		$this->assertSame( array( 7 ), $this->reindexed );
	}
}
