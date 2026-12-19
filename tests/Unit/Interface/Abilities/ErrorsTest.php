<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\BulkSyncRefused;
use Affibloom\Application\Amazon\CredentialsNotValidated;
use Affibloom\Application\Amazon\RefreshFailed;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Dashboard\ViewNotFound;
use Affibloom\Application\Fields\FieldBuiltIn;
use Affibloom\Application\Fields\FieldInTables;
use Affibloom\Application\Fields\FieldInUse;
use Affibloom\Application\Fields\FieldNotFound;
use Affibloom\Application\Groups\AlreadyInGroup;
use Affibloom\Application\Groups\GroupInUse;
use Affibloom\Application\Groups\GroupNotFound;
use Affibloom\Application\Products\BulkAddRunning;
use Affibloom\Application\Products\DuplicateLink;
use Affibloom\Application\Products\ProductInUse;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\RepointRefused;
use Affibloom\Application\Products\ValidationFailed;
use Affibloom\Application\Tables\TableInUse;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Table\TableChanged;
use Affibloom\Domain\Table\TableRuleBroken;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Messages;
use Affibloom\Interface\Rest\AmazonController;
use Affibloom\Interface\Rest\FieldError;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Tests\Unit\TestCase;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;
use WP_Error;

/**
 * The failures an ability answers with. `Errors::from` is one table of the REST answers the controllers give today: each
 * row below is compared with the controller's own answer (built by its own method where that is private and static, else
 * copied from the line the row names), so the two cannot drift apart unnoticed.
 */
final class ErrorsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
		\Brain\Monkey\Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		\Brain\Monkey\Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://example.test/wp-admin/' . $path );
		\Brain\Monkey\Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
	}

	public function test_forbidden_is_the_403_the_rest_routes_answer_with(): void {
		$failure = Errors::forbidden( 'You cannot view this.' );

		$this->assertSame( 'rest_forbidden', $failure->error_code );
		$this->assertSame( 403, $failure->status );
		$this->assertSame( 'You cannot view this.', $failure->getMessage() );
	}

	public function test_variants_not_saved_is_the_500_the_variants_route_answers_with(): void {
		$failure = Errors::variants_not_saved();

		$this->assertSame( 'affibloom_variants_not_saved', $failure->error_code );
		$this->assertSame( 500, $failure->status );
		$this->assertSame( 'Could not save variants.', $failure->getMessage() );
	}

	public function test_confirm_required_keeps_its_code_and_status_and_merges_data(): void {
		$plain = Errors::confirm_required();
		$full  = Errors::confirm_required( array( 'would_remove' => array( array( 'id' => 4 ) ) ) );

		$this->assertSame( 'affibloom_confirm_required', $plain->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $plain->get_error_data() );
		$this->assertSame(
			array(
				'would_remove' => array( array( 'id' => 4 ) ),
				'status'       => 400,
			),
			$full->get_error_data()
		);
	}

	public function test_an_unknown_exception_is_not_mapped(): void {
		$this->assertNull( Errors::from( new RuntimeException( 'db gone' ) ) );
		$this->assertNull( Errors::from( new \TypeError( 'x' ) ) );
		$this->assertNull( Errors::from( new \DomainException( 'x' ) ) );
	}

	public function test_invalid_field_is_what_field_error_builds(): void {
		$error = new InvalidField( 'name', 'required' );

		$this->assertSameAnswer( FieldError::from( $error ), Errors::from( $error ) );
		$this->assertSame( array( 'name' ), array_keys( Errors::from( $error )->data['fields'] ) );
	}

	public function test_a_missing_product_is_the_404_of_the_products_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_not_found', 'This product does not exist.', array( 'status' => 404 ) ), Errors::from( new ProductNotFound() ) ); // ProductsController::update().
	}

	public function test_a_missing_group_is_the_404_of_the_groups_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_not_found', 'This group does not exist.', array( 'status' => 404 ) ), Errors::from( new GroupNotFound() ) ); // GroupsController::not_found().
	}

	public function test_a_missing_field_is_the_404_of_the_fields_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_not_found', 'That field does not exist.', array( 'status' => 404 ) ), Errors::from( new FieldNotFound() ) ); // FieldsController::missing().
	}

	public function test_a_missing_view_is_the_404_of_the_dashboard_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_not_found', Messages::for_reason( 'view_not_found' ), array( 'status' => 404 ) ), Errors::from( new ViewNotFound() ) ); // DashboardController::delete_view().
	}

	public function test_a_product_in_use_is_what_the_products_controller_answers(): void {
		$used     = new ProductInUse( array( 4, 9 ) );
		$expected = ( new ReflectionMethod( ProductsController::class, 'in_use' ) )->invoke( null, $used );

		$this->assertSameAnswer( $expected, Errors::from( $used ) );
		$this->assertSame( array( 4, 9 ), Errors::from( $used )->data['ids'] );
	}

	public function test_a_duplicate_link_offers_the_other_product(): void {
		$other     = new Product( 7, 'Other', AffiliateUrl::from_string( 'https://www.example.com/other' ), ProductType::Other, true, true, false, true );
		$offer     = ( new ReflectionMethod( ProductsController::class, 'offer' ) )->invoke( null, $other );
		// The one deliberate difference: an ability answers with data only, so the controller's admin `page` address is left out.
		unset( $offer['page'] );
		$failure   = Errors::from( new DuplicateLink( $other ) );
		$expected  = new WP_Error(
			'affibloom_duplicate',
			'This Product Already Exists',
			array(
				'status' => 409,
				'from'   => null,
				'to'     => $offer,
			)
		);

		// ProductsController::update(): `from` is the product being saved, which the exception does not carry.
		$this->assertSameAnswer( $expected, $failure );
		$this->assertSame( array( 'id', 'name', 'url' ), array_keys( $failure->data['to'] ) );
		$this->assertArrayNotHasKey( 'page', $failure->data['to'] );
	}

	public function test_a_validation_failure_is_the_422_of_the_products_controller(): void {
		$refused  = new ValidationFailed(
			array(
				'name' => 'required',
				'url'  => 'invalid_url',
			)
		);
		$fields   = array(
			'name' => Messages::for_reason( 'required' ),
			'url'  => Messages::for_reason( 'invalid_url' ),
		);
		$expected = new WP_Error(
			'affibloom_invalid',
			Messages::for_reason( 'required' ),
			array(
				'status' => 422,
				'fields' => $fields,
			)
		); // ProductsController::update().

		$this->assertSameAnswer( $expected, Errors::from( $refused ) );
	}

	public function test_a_refused_repoint_is_the_400_of_the_products_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_repoint_refused', Messages::for_reason( 'repoint_url' ), array( 'status' => 400 ) ), Errors::from( new RepointRefused( 'repoint_url' ) ) ); // ProductsController::repoint().
	}

	public function test_a_group_in_use_and_a_repeated_member_are_the_409s_of_the_groups_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_group_in_use', "You can't delete a Group if it has associated Links. Remove all Links using this Group first.", array( 'status' => 409 ) ), Errors::from( new GroupInUse() ) ); // GroupsController::delete().
		$this->assertSameAnswer( new WP_Error( 'affibloom_already_in_group', 'Link already exists.', array( 'status' => 409 ) ), Errors::from( new AlreadyInGroup() ) ); // GroupsController::add_product().
	}

	public function test_a_field_a_table_gained_since_the_check_is_the_409_not_a_500(): void {
		$tables = array( array( 'id' => 7, 'title' => 'Best kettles' ) );
		$this->assertSameAnswer( new WP_Error( 'affibloom_field_in_table', 'This field is used by comparison tables. Remove it from them first: Best kettles', array( 'status' => 409, 'tables' => $tables ) ), Errors::from( new FieldInTables( $tables ) ) );
	}

	public function test_more_than_five_tables_are_listed_by_title_with_a_count_of_the_rest(): void {
		$tables = array();
		foreach ( range( 1, 7 ) as $n ) {
			$tables[] = array( 'id' => $n, 'title' => 'T' . $n );
		}
		$answer = Errors::from( new FieldInTables( $tables ) );

		$this->assertSame( 'This field is used by comparison tables. Remove it from them first: T1, T2, T3, T4, T5 and 2 more', $answer->getMessage() );
		$this->assertSame( $tables, $answer->data['tables'] );
	}

	public function test_a_built_in_or_used_field_are_the_409s_of_the_fields_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_field_built_in', "This is a built-in field, so it can't be deleted.", array( 'status' => 409 ) ), Errors::from( new FieldBuiltIn() ) ); // FieldsController::delete().
		$this->assertSameAnswer( new WP_Error( 'affibloom_field_in_use', "You can't delete a Field if there are Links using it. Remove all Links using this Field first.", array( 'status' => 409 ) ), Errors::from( new FieldInUse() ) );
	}

	public function test_a_changed_table_is_the_409_of_the_tables_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_table_changed', 'This table was changed in another window. Reload to see the latest version.', array( 'status' => 409 ) ), Errors::from( new TableChanged() ) ); // TablesController::write().
	}

	public function test_a_table_in_use_is_the_409_of_the_tables_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_table_in_use', "You can't delete a Table if it is in use on your site. Remove this Table from your content first.", array( 'status' => 409 ) ), Errors::from( new TableInUse() ) ); // TablesController::delete().
	}

	/**
	 * What TablesController answers for each broken rule, which it takes from this map since Task AG37 (pinned through its routes by TablesControllerWriteTest).
	 *
	 * @return array<string, array{string, string, int, string}>
	 */
	public static function table_rules(): array {
		return array(
			'product_exists'  => array( 'product_exists', 'affibloom_table_product_exists', 409, 'This product already exists, please select another product' ),
			'product_invalid' => array( 'product_invalid', 'affibloom_table_product_invalid', 422, 'That product does not exist.' ),
			'group_invalid'   => array( 'group_invalid', 'affibloom_table_group_invalid', 422, 'That group does not exist.' ),
			'no_products'     => array( 'no_products', 'affibloom_table_no_products', 409, 'Please add a Product before adding a field' ),
			'empty_group'     => array( 'empty_group', 'affibloom_table_empty_group', 409, 'Please add a Field to the empty column before adding another' ),
			'field_exists'    => array( 'field_exists', 'affibloom_table_field_exists', 409, 'This field already exists, please select another field' ),
			'field_invalid'   => array( 'field_invalid', 'affibloom_table_field_invalid', 422, 'That field does not exist.' ),
			'group_missing'   => array( 'group_missing', 'affibloom_table_field_missing', 404, 'That field is no longer in this table. Reload to see the latest version.' ),
			'field_missing'   => array( 'field_missing', 'affibloom_table_field_missing', 404, 'That field is no longer in this table. Reload to see the latest version.' ),
			'cell_missing'    => array( 'cell_missing', 'affibloom_table_cell_missing', 404, 'Unexpected error. Please contact your developer' ),
			'invalid_order'   => array( 'invalid_order', 'affibloom_table_invalid_order', 409, 'Invalid data' ),
			'product_missing' => array( 'product_missing', 'affibloom_table_product_missing', 404, 'That product is no longer in this table. Reload to see the latest version.' ),
		);
	}

	/**
	 * @dataProvider table_rules
	 */
	public function test_a_broken_table_rule_is_the_answer_the_tables_controller_gives( string $rule, string $code, int $status, string $message ): void {
		$this->assertSameAnswer( new WP_Error( $code, $message, array( 'status' => $status ) ), Errors::from( new TableRuleBroken( $rule ) ) );
	}

	public function test_a_bulk_add_already_running_is_the_409_of_the_bulk_add_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_bulk_running', Messages::for_reason( 'bulk_running' ), array( 'status' => 409 ) ), Errors::from( new BulkAddRunning() ) ); // BulkAddController::start().
	}

	/**
	 * @return array<string, array{string, string, int}>
	 */
	public static function searches(): array {
		return array(
			'not configured' => array( SearchRefused::NOT_CONFIGURED, 'affibloom_search_not_configured', 409 ),
			'unavailable'    => array( SearchRefused::UNAVAILABLE, 'affibloom_search_unavailable', 503 ),
			'failed'         => array( SearchRefused::FAILED, 'affibloom_search_failed', 502 ),
		);
	}

	/**
	 * @dataProvider searches
	 */
	public function test_a_refused_search_is_what_the_amazon_controller_answers( string $reason, string $code, int $status ): void {
		$failure = Errors::from( new SearchRefused( $reason ) ); // AmazonController::search().

		$this->assertSame( $code, $failure->error_code );
		$this->assertSame( $status, $failure->status );
		$this->assertSame( array(), $failure->data );
	}

	public function test_a_selection_amazon_did_not_offer_is_the_400_of_the_products_controller(): void {
		$this->assertSameAnswer( new WP_Error( 'affibloom_invalid_selection', 'Invalid selection. Search again and select the product.', array( 'status' => 400 ) ), Errors::from( new SearchRefused( SearchRefused::INVALID ) ) ); // ProductsController::create_selected().
	}

	/**
	 * @return array<string, array{string, string, int}>
	 */
	public static function syncs(): array {
		return array(
			'running'        => array( BulkSyncRefused::RUNNING, 'affibloom_bulk_sync_running', 409 ),
			'nothing'        => array( BulkSyncRefused::NOTHING, 'affibloom_bulk_sync_nothing', 400 ),
			'not configured' => array( BulkSyncRefused::NOT_CONFIGURED, 'affibloom_bulk_sync_not_configured', 409 ),
		);
	}

	/**
	 * @dataProvider syncs
	 */
	public function test_a_refused_bulk_sync_is_what_the_amazon_controller_answers( string $reason, string $code, int $status ): void {
		$failure = Errors::from( new BulkSyncRefused( $reason ) ); // AmazonController::bulk_sync_start().

		$this->assertSame( $code, $failure->error_code );
		$this->assertSame( $status, $failure->status );
		$this->assertSame( array(), $failure->data );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function refreshes(): array {
		return array(
			'not found'      => array( RefreshFailed::NOT_FOUND, '' ),
			'not amazon'     => array( RefreshFailed::NOT_AMAZON, '' ),
			'not configured' => array( RefreshFailed::NOT_CONFIGURED, '' ),
			'failed'         => array( RefreshFailed::FAILED, 'NotFound' ),
			'no image'       => array( RefreshFailed::NO_IMAGE, '' ),
		);
	}

	/**
	 * @dataProvider refreshes
	 */
	public function test_a_failed_refresh_is_what_the_amazon_controller_answers( string $reason, string $kind ): void {
		$refused  = new RefreshFailed( $reason, $kind );
		$expected = ( new ReflectionMethod( AmazonController::class, 'refresh_error' ) )->invoke( null, $refused );

		$this->assertSameAnswer( $expected, Errors::from( $refused ) );
	}

	public function test_credentials_that_are_missing_name_the_fields_with_a_422(): void {
		$failure = Errors::from( new CredentialsNotValidated( CredentialsNotValidated::MISSING, array( 'secret', 'partner_tag' ) ) ); // AmazonController::refusal().

		$this->assertSame( 'affibloom_amazon_missing', $failure->error_code );
		$this->assertSame( 422, $failure->status );
		$this->assertSame( 'Missing required fields: Secret, Partner tag', $failure->getMessage() );
	}

	public function test_credentials_amazon_refused_or_could_not_check_are_401_and_503(): void {
		$rejected    = Errors::from( new CredentialsNotValidated( CredentialsNotValidated::REJECTED ) );
		$unavailable = Errors::from( new CredentialsNotValidated( CredentialsNotValidated::UNAVAILABLE ) );

		$this->assertSame( array( 'affibloom_amazon_rejected', 401, Messages::for_reason( 'amazon_rejected' ) ), array( $rejected->error_code, $rejected->status, $rejected->getMessage() ) );
		$this->assertSame( array( 'affibloom_amazon_unavailable', 503, Messages::for_reason( 'amazon_unavailable' ) ), array( $unavailable->error_code, $unavailable->status, $unavailable->getMessage() ) );
	}

	public function test_the_opportunity_refusals_are_what_the_opportunities_controller_answers(): void {
		$gone = Errors::location_gone();
		$this->assertSame( array( 'affibloom_location_gone', 'This link is no longer on the page.', 404, array() ), array( $gone->error_code, $gone->getMessage(), $gone->status, $gone->data ) );
		$tied = Errors::tied_in_content();
		$this->assertSame( array( 'affibloom_tied_in_content', "This link is in the post's content; edit the post to change it.", 409, array() ), array( $tied->error_code, $tied->getMessage(), $tied->status, $tied->data ) );
		$product = Errors::invalid_product();
		$this->assertSame( array( 'affibloom_invalid_product', 'Choose a published product.', 422, array() ), array( $product->error_code, $product->getMessage(), $product->status, $product->data ) );
	}

	public function test_the_two_detection_refusals_are_409s_with_their_own_codes(): void {
		$off = Errors::auto_detect_off();
		$this->assertSame( array( 'affibloom_auto_detect_off', 409 ), array( $off->error_code, $off->status ) );
		$busy = Errors::detection_running();
		$this->assertSame( array( 'affibloom_busy', 409 ), array( $busy->error_code, $busy->status ), 'RateGuard answers the same code with a 429 for full job slots' );
		$this->assertNotSame( $off->getMessage(), $busy->getMessage() );
	}
	public function test_a_plain_invalid_argument_is_not_in_the_map(): void {
		$this->assertNull( Errors::from( new InvalidArgumentException( 'name: required' ) ) );
	}

	public function test_an_extension_refusal_is_a_422_with_its_own_message(): void {
		$failure = Errors::extension_refusal( new InvalidArgumentException( 'name: required' ) );

		$this->assertSame( 'affibloom_invalid_input', $failure->error_code );
		$this->assertSame( 422, $failure->status );
		$this->assertSame( 'name: required', $failure->getMessage() );
	}

	public function test_an_ability_failure_is_not_in_the_map(): void {
		// The Runner handles an AbilityFailure itself; it is never mapped twice.
		$this->assertNull( Errors::from( new AbilityFailure( 'affibloom_x', 'x', 400 ) ) );
	}

	/**
	 * The ability's failure has the REST answer's code, message and status, and its data keys.
	 *
	 * @param WP_Error            $expected What the controller answers.
	 * @param AbilityFailure|null $actual   What `Errors::from` answers.
	 */
	private function assertSameAnswer( WP_Error $expected, ?AbilityFailure $actual ): void {
		$this->assertNotNull( $actual );
		$data   = $expected->get_error_data();
		$status = $data['status'];
		unset( $data['status'] );

		$this->assertSame( $expected->get_error_code(), $actual->error_code );
		$this->assertSame( $expected->get_error_message(), $actual->getMessage() );
		$this->assertSame( $status, $actual->status );
		$this->assertSame( $data, $actual->data );
	}
}
