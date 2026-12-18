<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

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
 * Phase A, Task AG37: create-table, update-table, clone-table and delete-table, over the real TableService on in-memory
 * storage.
 */
final class TableWriteAbilitiesTest extends TestCase {

	private TableKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		TablePreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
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

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$expected = array(
			'create-table' => array( array( 'rest:POST /tables' ), Confirm::Never, false, false ),
			'update-table' => array( array( 'rest:PATCH /tables/(?P<id>\d+)' ), Confirm::Never, false, true ),
			'clone-table'  => array( array( 'rest:POST /tables/(?P<id>\d+)/clone' ), Confirm::Never, false, false ),
			'delete-table' => array( array( 'rest:DELETE /tables/(?P<id>\d+)' ), Confirm::Always, true, false ),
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
		}
	}

	public function test_the_descriptions_say_what_the_calls_do_and_refuse(): void {
		$delete = $this->ability( 'delete-table' )->description;
		foreach ( array( 'for good', 'cannot be undone', 'confirm: true', 'only after the user agreed', '409', 'affibloom_table_in_use', 'placed in content' ) as $words ) {
			$this->assertStringContainsString( $words, $delete );
		}
		$update = $this->ability( 'update-table' )->description;
		foreach ( array( 'revision', 'get-table', '409', 'affibloom_table_changed', 'data.revision', 'A key you leave out keeps' ) as $words ) {
			$this->assertStringContainsString( $words, $update );
		}
		$this->assertStringContainsString( ' - Copy', $this->ability( 'clone-table' )->description );
		$create = $this->ability( 'create-table' )->description;
		$this->assertStringContainsString( '422', $create );
		$this->assertStringContainsString( 'affibloom_invalid_field', $create );
		// A percent sign before a hyphen reads as a printf spec to the string extractor, which then wants a translators comment.
		$this->assertStringContainsString( 'percent codes', $create );
		$this->assertStringNotContainsString( '%', $create );
	}

	public function test_the_schemas_accept_valid_input(): void {
		$this->assertTrue( self::accepts( $this->ability( 'create-table' ), array( 'title' => 'Shoes' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'create-table' ), array( 'title' => str_repeat( 'a', 10000 ), 'style' => 'row' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-table' ), array( 'id' => 3, 'revision' => 0 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-table' ), array( 'id' => 3, 'revision' => 4, 'title' => 'Hats', 'style' => 'column', 'theme' => 'Money', 'show_headers' => false, 'show_field_name' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'clone-table' ), array( 'id' => 3 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'delete-table' ), array( 'id' => 3, 'confirm' => true ) ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'create: no title'          => array( 'create-table', array( 'style' => 'row' ) ),
			'create: title too long'    => array( 'create-table', array( 'title' => str_repeat( 'a', 10001 ) ) ),
			'create: a number'          => array( 'create-table', array( 'title' => 5 ) ),
			'create: confirm'           => array( 'create-table', array( 'title' => 'a', 'confirm' => true ) ),
			'update: no id'             => array( 'update-table', array( 'revision' => 1, 'title' => 'a' ) ),
			'update: no revision'       => array( 'update-table', array( 'id' => 1, 'title' => 'a' ) ),
			'update: negative revision' => array( 'update-table', array( 'id' => 1, 'revision' => -1 ) ),
			'update: id zero'           => array( 'update-table', array( 'id' => 0, 'revision' => 1 ) ),
			'update: toggle a string'   => array( 'update-table', array( 'id' => 1, 'revision' => 1, 'show_headers' => 'yes' ) ),
			'update: title too long'    => array( 'update-table', array( 'id' => 1, 'revision' => 1, 'title' => str_repeat( 'a', 10001 ) ) ),
			'update: dry_run'           => array( 'update-table', array( 'id' => 1, 'revision' => 1, 'dry_run' => true ) ),
			'clone: no id'              => array( 'clone-table', array() ),
			'clone: revision'           => array( 'clone-table', array( 'id' => 1, 'revision' => 1 ) ),
			'delete: no id'             => array( 'delete-table', array( 'confirm' => true ) ),
			'delete: confirm a string'  => array( 'delete-table', array( 'id' => 1, 'confirm' => 'yes' ) ),
			'delete: dry_run'           => array( 'delete-table', array( 'id' => 1, 'dry_run' => true ) ),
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

	public function test_what_each_call_must_send(): void {
		$this->assertSame( array( 'title' ), $this->ability( 'create-table' )->input_schema['required'] );
		$this->assertSame( array( 'id', 'revision' ), $this->ability( 'update-table' )->input_schema['required'] );
		$this->assertSame( array( 'id' ), $this->ability( 'clone-table' )->input_schema['required'] );
		$this->assertSame( array( 'id' ), $this->ability( 'delete-table' )->input_schema['required'] );
		$this->assertSame( array( 'column', 'row' ), $this->ability( 'create-table' )->input_schema['properties']['style']['enum'] );
		$this->assertSame( array( 'column', 'row' ), $this->ability( 'update-table' )->input_schema['properties']['style']['enum'] );
		$this->assertSame( array( 'Cactus', 'Cutter', 'Flow', 'Geek', 'Lab', 'Llama', 'Money', 'Splash' ), $this->ability( 'update-table' )->input_schema['properties']['theme']['enum'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'create' => array( 'create-table', array( 'title' => 'x' ) ),
			'update' => array( 'update-table', array( 'id' => 1, 'revision' => 1, 'title' => 'x' ) ),
			'clone'  => array( 'clone-table', array( 'id' => 1 ) ),
			'delete' => array( 'delete-table', array( 'id' => 1 ) ),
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

	public function test_create_makes_a_table_with_a_cleaned_title_and_answers_its_id_and_revision(): void {
		$answer = $this->call( 'create-table', array( 'title' => '  <b>Shoes</b> ', 'style' => 'row' ) );

		$this->assertSame( array( 'id' => 1, 'revision' => 1 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'create-table' )->output_schema, $answer ) );
		$this->assertSame( array( 'Shoes', TableStyle::Row ), array( $this->kit->tables->stored[1]->name, $this->kit->tables->stored[1]->style ) );
	}

	public function test_create_without_a_style_makes_a_column_table(): void {
		$this->call( 'create-table', array( 'title' => 'Shoes' ) );

		$this->assertSame( TableStyle::Column, $this->kit->tables->stored[1]->style );
	}

	public function test_create_with_a_title_that_cleans_to_nothing_is_422_and_makes_nothing(): void {
		$answer = $this->assertRefused( $this->call( 'create-table', array( 'title' => ' <i></i> ' ) ), 'affibloom_invalid_field', 422 );

		$this->assertSame( array( 'title' => 'Please fill out "Table Name" field' ), $answer->get_error_data()['fields'] );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_an_update_with_one_key_keeps_the_others(): void {
		$id = $this->table( 'Shoes' );
		$this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'theme' => 'Geek', 'show_headers' => false ) );

		$answer = $this->call( 'update-table', array( 'id' => $id, 'revision' => 2, 'title' => 'Boots' ) );

		$this->assertSame(
			array(
				'id'              => $id,
				'title'           => 'Boots',
				'style'           => 'column',
				'theme'           => 'Geek',
				'show_headers'    => false,
				'show_field_name' => true,
				'revision'        => 3,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'update-table' )->output_schema, $answer ) );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( 'Boots', TableStyle::Column, 'Geek', false, true, 3 ), array( $saved->name, $saved->style, $saved->theme, $saved->show_headers, $saved->show_field_name, $saved->revision ) );
	}

	public function test_an_update_can_turn_a_switch_off_and_change_the_style(): void {
		$id = $this->table();

		$answer = $this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'show_field_name' => false, 'style' => 'row' ) );

		$this->assertSame( array( 'row', true, false, 'Shoes', 2 ), array( $answer['style'], $answer['show_headers'], $answer['show_field_name'], $answer['title'], $answer['revision'] ) );
	}

	public function test_an_update_answers_the_title_as_get_table_does(): void {
		$id = $this->table( 'Shoes &amp; Socks' );

		$this->assertSame( 'Shoes & Socks', $this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'theme' => 'Lab' ) )['title'] );
	}

	public function test_a_stale_revision_answers_the_current_one(): void {
		$id = $this->table();
		$this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'title' => 'Boots' ) );
		$this->call( 'update-table', array( 'id' => $id, 'revision' => 2, 'theme' => 'Lab' ) );
		$before = $this->kit->tables->stored;

		$error = $this->assertRefused( $this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'title' => 'Hats', 'show_headers' => false ) ), 'affibloom_table_changed', 409 );

		$this->assertSame( 3, $error->get_error_data()['revision'] );
		$this->assertSame( 'This table was changed in another window. Reload to see the latest version.', $error->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored, 'Nothing was written.' );
		$this->assertSame( 'Boots', $this->kit->tables->stored[ $id ]->name );

		// A revision from the future is as stale as one from the past.
		$ahead = $this->assertRefused( $this->call( 'update-table', array( 'id' => $id, 'revision' => 9, 'title' => 'Hats' ) ), 'affibloom_table_changed', 409 );
		$this->assertSame( 3, $ahead->get_error_data()['revision'] );

		// With the revision the refusal named, the same call is written.
		$this->assertSame( 4, $this->call( 'update-table', array( 'id' => $id, 'revision' => 3, 'title' => 'Hats' ) )['revision'] );
	}

	public function test_the_revision_helper_answers_404_for_a_table_that_is_gone_and_lets_other_refusals_through(): void {
		$service = $this->kit->service();
		$id      = $this->table();

		$gone = null;
		try {
			\Affibloom\Interface\Abilities\TableRevision::write( $service, 99, static fn() => $service->update( 99, 1, array( 'title' => 'x' ) ) );
		} catch ( \Affibloom\Interface\Abilities\AbilityFailure $failure ) {
			$gone = $failure;
		}
		$this->assertSame( array( 'affibloom_table_not_found', 404 ), array( $gone?->error_code, $gone?->status ) );

		$this->expectException( \Affibloom\Domain\Table\TableRuleBroken::class );
		\Affibloom\Interface\Abilities\TableRevision::write( $service, $id, static fn() => $service->add_line( $id, 1 ) );
	}

	public function test_an_update_of_an_unknown_table_is_404_and_a_blank_title_422(): void {
		$id = $this->table();

		$missing = $this->assertRefused( $this->call( 'update-table', array( 'id' => 99, 'revision' => 1, 'title' => 'Hats' ) ), 'affibloom_table_not_found', 404 );
		$this->assertSame( 'That table does not exist.', $missing->get_error_message() );
		$this->assertRefused( $this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'title' => ' <i></i> ' ) ), 'affibloom_invalid_field', 422 );
		$this->assertSame( array( 'Shoes', 1 ), array( $this->kit->tables->stored[ $id ]->name, $this->kit->tables->stored[ $id ]->revision ) );
	}

	public function test_an_update_that_sends_no_setting_is_400_and_writes_nothing(): void {
		$id = $this->table();

		$this->assertRefused( $this->call( 'update-table', array( 'id' => $id, 'revision' => 1 ) ), 'affibloom_invalid_input', 400 );
		$this->assertSame( 1, $this->kit->tables->stored[ $id ]->revision );
		$this->assertStringContainsString( 'at least one', $this->ability( 'update-table' )->description );
	}

	public function test_the_descriptions_name_the_title_cleaning_and_the_code_of_the_no_setting_refusal(): void {
		$create = $this->ability( 'create-table' )->description;
		foreach ( array( 'tags, line breaks and percent codes removed', 'spaces collapsed' ) as $words ) {
			$this->assertStringContainsString( $words, $create, $words );
		}
		$this->assertStringNotContainsString( 'spaces trimmed', $create );
		$this->assertStringContainsString( '400 (code affibloom_invalid_input)', $this->ability( 'update-table' )->description );
	}

	public function test_clone_copies_the_table_and_names_it_copy(): void {
		$id = $this->table( 'Shoes' );
		$this->call( 'update-table', array( 'id' => $id, 'revision' => 1, 'theme' => 'Lab' ) );

		$answer = $this->call( 'clone-table', array( 'id' => $id ) );

		$this->assertSame( array( 'id' => 2 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'clone-table' )->output_schema, $answer ) );
		$this->assertSame( array( 'Shoes - Copy', 'Lab' ), array( $this->kit->tables->stored[2]->name, $this->kit->tables->stored[2]->theme ) );
		$this->assertSame( 'Shoes', $this->kit->tables->stored[ $id ]->name );
	}

	public function test_clone_of_an_unknown_table_is_404_and_makes_nothing(): void {
		$this->assertRefused( $this->call( 'clone-table', array( 'id' => 99 ) ), 'affibloom_table_not_found', 404 );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_delete_without_confirm_true_is_400_and_deletes_nothing(): void {
		$id     = $this->table();
		$before = $this->kit->tables->stored;

		foreach ( array( array( 'id' => $id ), array( 'id' => $id, 'confirm' => false ) ) as $input ) {
			$this->assertRefused( $this->call( 'delete-table', $input ), 'affibloom_confirm_required', 400 );
			$this->assertEquals( $before, $this->kit->tables->stored );
		}
	}

	public function test_delete_with_confirm_removes_the_table_and_answers_its_id(): void {
		$id = $this->table();

		$answer = $this->call( 'delete-table', array( 'id' => $id, 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'delete-table' )->output_schema, $answer ) );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_delete_of_a_table_placed_in_content_is_409_and_deletes_nothing(): void {
		$id                                  = $this->table();
		$this->kit->locations->posts[ $id ] = array(
			array(
				'id'    => 5,
				'title' => 'A post',
			),
		);
		$before                              = $this->kit->tables->stored;

		$error = $this->assertRefused( $this->call( 'delete-table', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_table_in_use', 409 );

		$this->assertSame( "You can't delete a Table if it is in use on your site. Remove this Table from your content first.", $error->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_delete_of_an_unknown_table_is_404(): void {
		$this->assertRefused( $this->call( 'delete-table', array( 'id' => 99, 'confirm' => true ) ), 'affibloom_table_not_found', 404 );
	}
}
