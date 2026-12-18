<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Tables\TableCellInput;
use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG38: add-table-products, remove-table-product and set-table-product-badge, over the real TableService on
 * in-memory storage.
 */
final class TableProductAbilitiesTest extends TestCase {

	private TableKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		TablePreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_kses' )->alias( static fn( string $text, array $allowed ): string => strip_tags( $text, array_map( static fn( string $tag ): string => "<$tag>", array_keys( $allowed ) ) ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service = $this->kit->service();
		$data    = new TableData( $service );

		return ( new TableAbilities( static fn() => $data, static fn() => null, static fn() => $service ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function call( string $name, array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function table( string $name = 'Shoes' ): int {
		return (int) $this->kit->service()->create( $name, TableStyle::Column )->id;
	}

	private function revision( int $table ): int {
		return $this->kit->tables->stored[ $table ]->revision;
	}

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** A table holding one product: the table, the product. */
	private function with_a_product(): array {
		$id      = $this->table();
		$product = $this->kit->product( 'One', array( 'badge' => 'Best' ) );
		$this->call(
			'add-table-products',
			array(
				'id'       => $id,
				'revision' => 1,
				'product'  => $product,
			)
		);

		return array( $id, $product );
	}

	/** A group of three products: the group, then its products. */
	private function a_group(): array {
		$products                  = array( $this->kit->product( 'A' ), $this->kit->product( 'B' ), $this->kit->product( 'C' ) );
		$group                     = $this->kit->groups->create( 'Top', '' )->id;
		$this->kit->groups->members[ $group ] = $products;

		return array( $group, ...$products );
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$expected = array(
			'add-table-products'       => array( array( 'rest:POST /tables/(?P<id>\d+)/products' ), Confirm::Never, false, false ),
			'remove-table-product'     => array( array( 'rest:DELETE /tables/(?P<id>\d+)/products/(?P<product>\d+)' ), Confirm::Always, true, false ),
			'set-table-product-badge'  => array( array( 'rest:PATCH /tables/(?P<id>\d+)/products/(?P<product>\d+)' ), Confirm::Never, false, true ),
		);
		foreach ( $expected as $name => [ $covers, $confirm, $destructive, $idempotent ] ) {
			$ability = $this->ability( $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertSame( $confirm, $ability->confirm, $name );
			$this->assertSame( $destructive, $ability->annotations->destructive, $name );
			$this->assertSame( $idempotent, $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->annotations->open_world, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
			$this->assertSame( array( 'id', 'revision' ), array_slice( $ability->input_schema['required'], 0, 2 ), $name );
		}
	}

	public function test_the_descriptions_say_what_the_calls_do_and_refuse(): void {
		$add = $this->ability( 'add-table-products' )->description;
		foreach ( array( 'product or group', 'exactly one', 'affibloom_invalid_input', 'skipped', 'ability_invalid_input', 'affibloom_table_product_exists', 'affibloom_table_product_invalid', 'affibloom_table_group_invalid', '409', '422', 'affibloom_table_changed', 'data.revision', 'last' ) as $words ) {
			$this->assertStringContainsString( $words, $add, $words );
		}
		$remove = $this->ability( 'remove-table-product' )->description;
		foreach ( array( 'cells', 'last product', 'layout', 'confirm: true', 'only after the user agreed', 'affibloom_table_product_missing', '404', 'affibloom_table_changed' ) as $words ) {
			$this->assertStringContainsString( $words, $remove, $words );
		}
		$badge = $this->ability( 'set-table-product-badge' )->description;
		foreach ( array( 'icon', 'span', '10,000', 'ability_invalid_input', 'affibloom_table_product_missing', 'empty', 'affibloom_table_changed' ) as $words ) {
			$this->assertStringContainsString( $words, $badge, $words );
		}
	}

	public function test_the_schemas_accept_valid_input(): void {
		$this->assertTrue( self::accepts( $this->ability( 'add-table-products' ), array( 'id' => 3, 'revision' => 0, 'product' => 9 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'add-table-products' ), array( 'id' => 3, 'revision' => 2, 'group' => 4 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'remove-table-product' ), array( 'id' => 3, 'revision' => 2, 'product' => 9, 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'set-table-product-badge' ), array( 'id' => 3, 'revision' => 2, 'product' => 9, 'badge' => '' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'set-table-product-badge' ), array( 'id' => 3, 'revision' => 2, 'product' => 9, 'badge' => str_repeat( 'a', TableCellInput::BADGE_MAX ) ) ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'add: no id'                  => array( 'add-table-products', array( 'revision' => 1, 'product' => 1 ) ),
			'add: no revision'            => array( 'add-table-products', array( 'id' => 1, 'product' => 1 ) ),
			'add: negative revision'      => array( 'add-table-products', array( 'id' => 1, 'revision' => -1, 'product' => 1 ) ),
			'add: product zero'           => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'product' => 0 ) ),
			'add: group zero'             => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'group' => 0 ) ),
			'add: a list of products'     => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'product' => array( 1, 2 ) ) ),
			'add: confirm'                => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'confirm' => true ) ),
			'add: dry_run'                => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'dry_run' => true ) ),
			'remove: no product'          => array( 'remove-table-product', array( 'id' => 1, 'revision' => 1, 'confirm' => true ) ),
			'remove: no revision'         => array( 'remove-table-product', array( 'id' => 1, 'product' => 1, 'confirm' => true ) ),
			'remove: confirm a string'    => array( 'remove-table-product', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'confirm' => 'yes' ) ),
			'remove: dry_run'             => array( 'remove-table-product', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'dry_run' => true ) ),
			'badge: no badge'             => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'product' => 1 ) ),
			'badge: no product'           => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'badge' => 'x' ) ),
			'badge: a number'             => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'badge' => 5 ) ),
			'badge: too long'             => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'badge' => str_repeat( 'a', TableCellInput::BADGE_MAX + 1 ) ) ),
			'badge: confirm'              => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'badge' => 'x', 'confirm' => true ) ),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schemas_reject_bad_input( string $name, array $input ): void {
		$this->assertFalse( self::accepts( $this->ability( $name ), $input ) );
	}

	public function test_the_add_schema_has_no_root_choice_and_names_both_ways_in(): void {
		$schema = $this->ability( 'add-table-products' )->input_schema;

		$this->assertArrayNotHasKey( 'anyOf', $schema );
		$this->assertArrayNotHasKey( 'oneOf', $schema );
		$this->assertSame( array( 'id', 'revision' ), $schema['required'] );
		$this->assertArrayHasKey( 'product', $schema['properties'] );
		$this->assertArrayHasKey( 'group', $schema['properties'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'add'    => array( 'add-table-products', array( 'id' => 1, 'revision' => 1, 'product' => 1 ) ),
			'remove' => array( 'remove-table-product', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'confirm' => true ) ),
			'badge'  => array( 'set-table-product-badge', array( 'id' => 1, 'revision' => 1, 'product' => 1, 'badge' => 'x' ) ),
		);
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_a_products_user_is_let_in_and_anyone_else_refused( string $name, array $input ): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability( $name ) );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $permit( $input ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings', 'manage_options' );
		$this->assertFalse( $permit( $input ) );
		$this->caps = array();
		$this->assertFalse( $permit( $input ) );
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_no_service_is_built_before_the_permission_check( string $name, array $input ): void {
		$built = 0;
		$count = static function () use ( &$built ): never {
			++$built;
			throw new LogicException( 'built' );
		};
		$found = null;
		foreach ( ( new TableAbilities( $count, $count, $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$found = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $found )( $input ) );
		$this->assertSame( 0, $built );
	}

	public function test_add_puts_a_product_last_with_its_badge_and_answers_the_revision_and_count(): void {
		$id    = $this->table();
		$first = $this->kit->product( 'One', array( 'badge' => 'Best' ) );
		$other = $this->kit->product( 'Two' );

		$one = $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'product' => $first ) );
		$two = $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $other ) );

		$this->assertSame( array( 'revision' => 2, 'product_count' => 1, 'skipped' => array() ), $one );
		$this->assertSame( array( 'revision' => 3, 'product_count' => 2, 'skipped' => array() ), $two );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-table-products' )->output_schema, $two ) );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( $first, $other ), $saved->product_ids() );
		$this->assertSame( 'Best', $saved->products[0]->badge );
		$this->assertNotSame( array(), $saved->groups, 'The first product brings the starting layout.' );
	}

	public function test_add_with_both_product_and_group_or_neither_is_400_and_writes_nothing(): void {
		$id     = $this->table();
		$before = $this->kit->tables->stored;

		$both    = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'product' => 1, 'group' => 1 ) ), 'affibloom_invalid_input', 400 );
		$neither = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1 ) ), 'affibloom_invalid_input', 400 );

		$this->assertStringContainsString( 'product or group', $both->get_error_message() );
		$this->assertStringContainsString( 'product or group', $neither->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_add_refuses_an_unknown_product_a_repeat_and_an_unknown_group_as_rest_does(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;
		$revision         = $this->revision( $id );

		$missing = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => $revision, 'product' => 999 ) ), 'affibloom_table_product_invalid', 422 );
		$again   = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => $revision, 'product' => $product ) ), 'affibloom_table_product_exists', 409 );
		$group   = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => $revision, 'group' => 999 ) ), 'affibloom_table_group_invalid', 422 );

		$this->assertSame( 'That product does not exist.', $missing->get_error_message() );
		$this->assertSame( 'This product already exists, please select another product', $again->get_error_message() );
		$this->assertSame( 'That group does not exist.', $group->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_add_to_an_unknown_table_is_404(): void {
		$product = $this->kit->product( 'One' );

		$error = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => 99, 'revision' => 1, 'product' => $product ) ), 'affibloom_table_not_found', 404 );

		$this->assertSame( 'That table does not exist.', $error->get_error_message() );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_add_with_a_stale_revision_answers_the_current_one_and_writes_nothing(): void {
		[ $id ] = $this->with_a_product();
		$other  = $this->kit->product( 'Two' );
		$group  = $this->a_group()[0];
		$before = $this->kit->tables->stored;

		foreach ( array( array( 'product' => $other ), array( 'group' => $group ) ) as $what ) {
			$error = $this->assertRefused( $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1 ) + $what ), 'affibloom_table_changed', 409 );
			$this->assertSame( 2, $error->get_error_data()['revision'] );
		}
		$this->assertEquals( $before, $this->kit->tables->stored );

		$this->assertSame( 3, $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $other ) )['revision'] );
	}

	public function test_add_a_group_brings_its_products_and_skips_those_already_in_the_table(): void {
		$id                        = $this->table();
		[ $group, $a, $b, $c ]     = $this->a_group();
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'product' => $b ) );

		$answer = $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'group' => $group ) );

		$this->assertSame( array( 'revision' => 3, 'product_count' => 3, 'skipped' => array( $b ) ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-table-products' )->output_schema, $answer ) );
		$this->assertSame( array( $b, $a, $c ), $this->kit->tables->stored[ $id ]->product_ids() );
	}

	public function test_add_a_group_whose_members_are_all_in_the_table_skips_them_all(): void {
		$id                    = $this->table();
		[ $group, $a, $b, $c ] = $this->a_group();
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'group' => $group ) );

		$answer = $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'group' => $group ) );

		$this->assertSame( array( 'revision' => 3, 'product_count' => 3, 'skipped' => array( $a, $b, $c ) ), $answer );
	}

	public function test_add_an_empty_group_adds_nothing_and_is_not_refused_as_rest_does_not_refuse_it(): void {
		$id    = $this->table();
		$group = $this->kit->groups->create( 'Empty', '' )->id;

		$answer = $this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'group' => $group ) );

		$this->assertSame( array( 'revision' => 2, 'product_count' => 0, 'skipped' => array() ), $answer );
		$this->assertSame( array(), $this->kit->tables->stored[ $id ]->product_ids() );
	}

	public function test_remove_without_confirm_true_is_400_and_changes_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;

		foreach ( array( array(), array( 'confirm' => false ) ) as $extra ) {
			$this->assertRefused( $this->call( 'remove-table-product', array( 'id' => $id, 'revision' => $this->revision( $id ), 'product' => $product ) + $extra ), 'affibloom_confirm_required', 400 );
			$this->assertEquals( $before, $this->kit->tables->stored );
		}
	}

	public function test_remove_takes_the_product_and_its_cells_out_and_the_last_one_takes_the_layout(): void {
		[ $id, $first ] = $this->with_a_product();
		$second         = $this->kit->product( 'Two' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $second ) );

		$answer = $this->call( 'remove-table-product', array( 'id' => $id, 'revision' => 3, 'product' => $first, 'confirm' => true ) );

		$this->assertSame( array( 'revision' => 4, 'product_count' => 1 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'remove-table-product' )->output_schema, $answer ) );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( $second ), $saved->product_ids() );
		$this->assertArrayNotHasKey( $first, $saved->values );
		$this->assertNotSame( array(), $saved->groups );

		$last = $this->call( 'remove-table-product', array( 'id' => $id, 'revision' => 4, 'product' => $second, 'confirm' => true ) );

		$this->assertSame( array( 'revision' => 5, 'product_count' => 0 ), $last );
		$this->assertSame( array(), $this->kit->tables->stored[ $id ]->groups );
		$this->assertSame( array(), $this->kit->tables->stored[ $id ]->values );
	}

	public function test_remove_of_a_product_not_in_the_table_is_404_and_a_missing_table_404(): void {
		[ $id ]   = $this->with_a_product();
		$before   = $this->kit->tables->stored;

		$product = $this->assertRefused( $this->call( 'remove-table-product', array( 'id' => $id, 'revision' => 2, 'product' => 999, 'confirm' => true ) ), 'affibloom_table_product_missing', 404 );
		$table   = $this->assertRefused( $this->call( 'remove-table-product', array( 'id' => 99, 'revision' => 1, 'product' => 1, 'confirm' => true ) ), 'affibloom_table_not_found', 404 );

		$this->assertSame( 'That product is no longer in this table. Reload to see the latest version.', $product->get_error_message() );
		$this->assertSame( 'That table does not exist.', $table->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_remove_and_badge_with_a_stale_revision_answer_the_current_one_and_write_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;

		$remove = $this->assertRefused( $this->call( 'remove-table-product', array( 'id' => $id, 'revision' => 1, 'product' => $product, 'confirm' => true ) ), 'affibloom_table_changed', 409 );
		$badge  = $this->assertRefused( $this->call( 'set-table-product-badge', array( 'id' => $id, 'revision' => 9, 'product' => $product, 'badge' => 'New' ) ), 'affibloom_table_changed', 409 );

		$this->assertSame( 2, $remove->get_error_data()['revision'] );
		$this->assertSame( 2, $badge->get_error_data()['revision'] );
		$this->assertEquals( $before, $this->kit->tables->stored );
		$this->assertSame( 3, $this->call( 'set-table-product-badge', array( 'id' => $id, 'revision' => 2, 'product' => $product, 'badge' => 'New' ) )['revision'] );
	}

	public function test_badge_is_cleaned_as_rest_cleans_it_and_the_stored_text_is_answered(): void {
		[ $id, $product ] = $this->with_a_product();
		$raw              = '  <script>bad()</script><span class="medal-icon"></span> Top <b>pick</b> ';

		$answer = $this->call( 'set-table-product-badge', array( 'id' => $id, 'revision' => 2, 'product' => $product, 'badge' => $raw ) );

		$this->assertSame( array( 'revision' => 3, 'badge' => '<span class="medal-icon"></span> Top pick' ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'set-table-product-badge' )->output_schema, $answer ) );
		$this->assertSame( trim( TableCellInput::badge( $raw ) ), $answer['badge'] );
		$this->assertSame( $answer['badge'], $this->kit->tables->stored[ $id ]->products[0]->badge );
	}

	public function test_an_empty_badge_clears_it_and_another_product_keeps_its_own(): void {
		[ $id, $first ] = $this->with_a_product();
		$second         = $this->kit->product( 'Two', array( 'badge' => 'Cheap' ) );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $second ) );

		$answer = $this->call( 'set-table-product-badge', array( 'id' => $id, 'revision' => 3, 'product' => $first, 'badge' => '' ) );

		$this->assertSame( array( 'revision' => 4, 'badge' => '' ), $answer );
		$this->assertSame( array( '', 'Cheap' ), array( $this->kit->tables->stored[ $id ]->products[0]->badge, $this->kit->tables->stored[ $id ]->products[1]->badge ) );
	}

	public function test_badge_of_a_product_not_in_the_table_is_404_and_writes_nothing(): void {
		[ $id ] = $this->with_a_product();
		$before = $this->kit->tables->stored;

		$this->assertRefused( $this->call( 'set-table-product-badge', array( 'id' => $id, 'revision' => 2, 'product' => 999, 'badge' => 'x' ) ), 'affibloom_table_product_missing', 404 );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}
}
