<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\TableFilter;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySavedViews;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG36: save-view and delete-view, over the real SavedViewService on in-memory storage.
 */
final class ViewWriteAbilitiesTest extends TestCase {

	private InMemorySavedViews $store;
	private DashboardKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	private int $user = 9;

	/** @var list<string> The ids wp_generate_uuid4 gives next; 'new-uuid' once they run out. */
	private array $uuids = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store = new InMemorySavedViews();
		$opps        = $this->createMock( OpportunityRepository::class );
		$opps->method( 'counts_for' )->willReturn( array() );
		$this->kit                    = new DashboardKit( new InMemoryProductRepository(), $opps );
		$this->kit->groups->groups[5] = new Group( 5, 'Shoes', 'shoes', '', 1 );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'wp_generate_uuid4' )->alias( fn(): string => array_shift( $this->uuids ) ?? 'new-uuid' );
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->user );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$kit   = $this->kit;
		$store = $this->store;
		$fail  = static fn() => throw new LogicException( 'Not used by these abilities.' );

		return ( new ReportAbilities( static fn() => $kit->query(), static fn(): int => 1797588000, $fail, $fail, static fn(): SavedViewService => new SavedViewService( $store ), $fail, $fail, $fail, $fail, $fail ) )->abilities();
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

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @return list<SavedView> */
	private function saved( int $user = 9 ): array {
		return $this->store->for_user( $user )->all();
	}

	/** @return list<string> */
	private function ids( int $user = 9 ): array {
		return array_map( static fn( SavedView $view ): string => $view->id, $this->saved( $user ) );
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$expected = array(
			'save-view'   => array( array( 'rest:POST /dashboard/views', 'ext:Api::save_view' ), Confirm::Never, false ),
			'delete-view' => array( array( 'rest:DELETE /dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})' ), Confirm::Always, true ),
		);
		foreach ( $expected as $name => [ $covers, $confirm, $destructive ] ) {
			$ability = $this->ability( $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertSame( $confirm, $ability->confirm, $name );
			$this->assertSame( $destructive, $ability->annotations->destructive, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->open_world, $name );
			$this->assertSame( Category::Reports, $ability->category, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'] ?? array(), $name );
		}
	}

	public function test_the_descriptions_state_the_replace_rule_the_limits_and_the_confirm_rule(): void {
		$save = $this->ability( 'save-view' )->description;
		foreach ( array( 'changes only what you send', 'a key you leave out keeps what the view had', 'an empty value clears a filter', 'An id the user has no view under is a 404', 'affibloom_not_found', 'name is required without an id', 'at most 30', 'at most 80 characters', 'a name of only spaces', 'ability_invalid_input', 'affibloom_invalid_field', 'does not change the page size', 'nobody can read, change or delete another user\'s view' ) as $words ) {
			$this->assertStringContainsString( $words, $save );
		}
		$delete = $this->ability( 'delete-view' )->description;
		foreach ( array( 'confirm: true', '400', 'including another user\'s view', '404', 'affibloom_not_found' ) as $words ) {
			$this->assertStringContainsString( $words, $delete );
		}
	}

	public function test_the_schemas_accept_valid_input(): void {
		$save = $this->ability( 'save-view' );
		$this->assertTrue( self::accepts( $save, array( 'name' => 'Shoes' ) ) );
		$this->assertTrue(
			self::accepts(
				$save,
				array(
					'name'             => str_repeat( 'a', 80 ),
					'id'               => 'abc-1_x',
					'search'           => 'boots',
					'link_type'        => 'amazon',
					'group'            => -1,
					'placements'       => 'has_placements',
					'comparison_table' => 'in_table',
					'orderby'          => 'clicks',
					'order'            => 'desc',
					'filter'           => 'broken-links',
					'per_page'         => 25,
				)
			)
		);
		$delete = $this->ability( 'delete-view' );
		$this->assertTrue( self::accepts( $delete, array( 'id' => 'ABC-1_x' ) ) );
		$this->assertTrue(
			self::accepts(
				$delete,
				array(
					'id'      => 'abc',
					'confirm' => true,
				)
			)
		);
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'save: empty name'      => array( 'save-view', array( 'name' => '' ) ),
			'save: name too long'   => array( 'save-view', array( 'name' => str_repeat( 'a', 81 ) ) ),
			'save: id too long'     => array(
				'save-view',
				array(
					'name' => 'a',
					'id'   => str_repeat( 'a', 65 ),
				),
			),
			'save: group a string'  => array(
				'save-view',
				array(
					'name'  => 'a',
					'group' => 'five',
				),
			),
			'save: group below -1'  => array(
				'save-view',
				array(
					'name'  => 'a',
					'group' => -2,
				),
			),
			'save: search too long' => array(
				'save-view',
				array(
					'name'   => 'a',
					'search' => str_repeat( 'a', 201 ),
				),
			),
			'save: unknown key'     => array(
				'save-view',
				array(
					'name'        => 'a',
					'redirect_to' => 'x',
				),
			),
			'save: confirm'         => array(
				'save-view',
				array(
					'name'    => 'a',
					'confirm' => true,
				),
			),
			'save: dry_run'         => array(
				'save-view',
				array(
					'name'    => 'a',
					'dry_run' => true,
				),
			),
			'delete: no id'         => array( 'delete-view', array( 'confirm' => true ) ),
			'delete: id too long'   => array( 'delete-view', array( 'id' => str_repeat( 'a', 65 ) ) ),
			'delete: confirm text'  => array(
				'delete-view',
				array(
					'id'      => 'a',
					'confirm' => 'yes',
				),
			),
			'delete: dry_run'       => array(
				'delete-view',
				array(
					'id'      => 'a',
					'dry_run' => true,
				),
			),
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

	public function test_the_schemas_hold_the_enums_patterns_and_the_name_length_storage_keeps(): void {
		$save = $this->ability( 'save-view' )->input_schema;
		$this->assertSame( 80, $save['properties']['name']['maxLength'] );
		$this->assertSame( array( 10, 25, 50 ), $save['properties']['per_page']['enum'] );
		$this->assertSame( 1, preg_match( '/' . $save['properties']['id']['pattern'] . '/', 'abc-1_x' ) );
		$this->assertSame( 0, preg_match( '/' . $save['properties']['id']['pattern'] . '/', 'ABC' ) );
		$this->assertSame( 0, preg_match( '/' . $save['properties']['id']['pattern'] . '/', 'a b' ) );
		$this->assertArrayNotHasKey( 'required', $save );
		$this->assertSame( array( '', 'amazon', 'non_amazon' ), $save['properties']['link_type']['enum'] );
		$delete = $this->ability( 'delete-view' )->input_schema;
		$this->assertSame( 1, preg_match( '/' . $delete['properties']['id']['pattern'] . '/', 'ABC-1_x' ) );
		$this->assertSame( 0, preg_match( '/' . $delete['properties']['id']['pattern'] . '/', 'a/b' ) );
		$this->assertSame( array( 'id' ), $delete['required'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'save'   => array( 'save-view', array( 'name' => 'x' ) ),
			'delete' => array( 'delete-view', array( 'id' => 'abc' ) ),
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
		foreach ( ( new ReportAbilities( $count, $count, $count, $count, $count, $count, $count, $count, $count, $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$found = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $found )( $input ) );
		$this->assertSame( 0, $built );
	}

	public function test_save_stores_the_cleaned_filters_and_answers_the_new_id(): void {
		$answer = $this->call(
			'save-view',
			array(
				'name'             => ' <b>Shoes</b> only ',
				'search'           => ' boots ',
				'link_type'        => 'amazon',
				'group'            => 5,
				'placements'       => 'has_placements',
				'comparison_table' => 'in_table',
				'orderby'          => 'clicks',
				'order'            => 'desc',
				'per_page'         => 25,
			)
		);

		$this->assertSame( array( 'id' => 'new-uuid' ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'save-view' )->output_schema, $answer ) );
		$this->assertSame(
			array(
				'id'      => 'new-uuid',
				'name'    => 'Shoes only',
				'filters' => array(
					's'                => 'boots',
					'link_type'        => 'amazon',
					'per_page'         => 25,
					'group'            => 5,
					'filter'           => '',
					'placements'       => 'has_placements',
					'orderby'          => 'clicks',
					'order'            => 'desc',
					'comparison_table' => 'in_table',
				),
			),
			$this->saved()[0]->to_stored()
		);
	}

	public function test_save_with_only_a_name_stores_the_defaults_and_a_page_size_of_10(): void {
		$this->call( 'save-view', array( 'name' => 'Plain' ) );

		$this->assertSame(
			array( '', '', 10, 0, '', '', '', '', '' ),
			array_values( $this->saved()[0]->to_stored()['filters'] )
		);
	}

	public function test_save_does_not_change_the_users_page_size_preference(): void {
		Functions\expect( 'update_user_meta' )->never();
		Functions\expect( 'get_user_meta' )->never();

		$this->call(
			'save-view',
			array(
				'name'     => 'Big',
				'per_page' => 50,
			)
		);

		$this->assertSame( 50, $this->saved()[0]->per_page );
	}

	public function test_save_turns_a_group_that_does_not_exist_into_all_groups_and_keeps_minus_one(): void {
		$this->call(
			'save-view',
			array(
				'name'  => 'Gone',
				'group' => 777,
			)
		);
		$this->uuids = array( 'other' );
		$this->call(
			'save-view',
			array(
				'name'  => 'None',
				'group' => -1,
			)
		);

		$this->assertSame( array( 0, -1 ), array_map( static fn( SavedView $view ): int => $view->group, $this->saved() ) );
	}

	/** Gives the acting user a view with only a name, without going through the ability. */
	private function seed( string $id, string $name ): void {
		$views                   = $this->store->for_user( 9 );
		$this->store->by_user[9] = $views->with( new SavedView( $id, $name, '', LinkKind::All, 10 ) );
		$this->store->saves      = 0;
	}

	/** Two views, the first with every filter set, for the partial-update tests. */
	private function seed_full_view(): void {
		$this->store->by_user[9] = new SavedViews(
			array(
				new SavedView( 'abc', 'First', 'boots', LinkKind::Amazon, 50, 5, 'broken-links', Placement::InContent, ListOrder::from_input( 'clicks', 'desc' )->for_tab( 'broken-links' ), TableFilter::InTable ),
				new SavedView( 'def', 'Second', '', LinkKind::All, 10 ),
			)
		);
	}

	public function test_save_with_an_id_changes_only_the_keys_sent_so_a_rename_keeps_every_filter_and_the_page_size(): void {
		$this->seed_full_view();
		$before = $this->saved()[0]->to_stored();

		$answer = $this->call(
			'save-view',
			array(
				'name' => ' First renamed ',
				'id'   => 'abc',
			)
		);

		$this->assertSame( array( 'id' => 'abc' ), $answer );
		$this->assertSame( array( 'abc', 'def' ), $this->ids() );
		$this->assertSame(
			array(
				'id'      => 'abc',
				'name'    => 'First renamed',
				'filters' => $before['filters'],
			),
			$this->saved()[0]->to_stored()
		);
		$this->assertSame( 50, $this->saved()[0]->per_page );
		$this->assertSame( 'Second', $this->saved()[1]->name );
	}

	public function test_save_with_an_id_and_one_filter_changes_that_filter_only_and_needs_no_name(): void {
		$this->seed_full_view();
		$before = $this->saved()[0]->to_stored();

		$this->call(
			'save-view',
			array(
				'id'        => 'abc',
				'link_type' => 'non_amazon',
			)
		);

		$after = $this->saved()[0]->to_stored();
		$this->assertSame( 'First', $after['name'] );
		$this->assertSame( 'non_amazon', $after['filters']['link_type'] );
		$this->assertSame( array_diff_key( $before['filters'], array( 'link_type' => 1 ) ), array_diff_key( $after['filters'], array( 'link_type' => 1 ) ) );
	}

	public function test_save_with_an_id_keeps_a_stored_group_that_is_gone_and_checks_a_sent_one(): void {
		$this->store->by_user[9] = new SavedViews( array( new SavedView( 'abc', 'First', '', LinkKind::All, 25, 777 ) ) );

		$this->call(
			'save-view',
			array(
				'id'   => 'abc',
				'name' => 'Renamed',
			)
		);
		$this->assertSame( 777, $this->saved()[0]->group );

		$this->call(
			'save-view',
			array(
				'id'    => 'abc',
				'group' => 888,
			)
		);
		$this->assertSame( 0, $this->saved()[0]->group );
	}

	public function test_save_with_an_id_and_an_empty_value_clears_that_filter(): void {
		$this->seed_full_view();

		$this->call(
			'save-view',
			array(
				'id'     => 'abc',
				'search' => '',
				'group'  => 0,
			)
		);

		$view = $this->saved()[0];
		$this->assertSame( array( '', 0 ), array( $view->term, $view->group ) );
		$this->assertSame( array( LinkKind::Amazon, 50, 'broken-links' ), array( $view->link_kind, $view->per_page, $view->filter ) );
	}

	public function test_save_without_an_id_and_without_a_name_is_400_and_stores_nothing(): void {
		$error = $this->assertRefused( $this->call( 'save-view', array( 'search' => 'x' ) ), 'affibloom_invalid_input', 400 );

		$this->assertStringContainsString( 'name', $error->get_error_message() );
		$this->assertSame( 0, $this->store->saves );
	}

	public function test_save_with_an_id_the_user_has_no_view_under_is_404_and_saves_nothing(): void {
		$this->seed( 'abc', 'First' );
		$saves = $this->store->saves;

		$error = $this->assertRefused(
			$this->call(
				'save-view',
				array(
					'name' => 'Second',
					'id'   => 'zzz',
				)
			),
			'affibloom_not_found',
			404
		);

		$this->assertSame( 'Saved view not found.', $error->get_error_message() );
		$this->assertSame( array( 'abc' ), $this->ids() );
		$this->assertSame( $saves, $this->store->saves );
	}

	public function test_save_refuses_a_blank_name_with_422_under_name_and_stores_nothing(): void {
		$error = $this->assertRefused( $this->call( 'save-view', array( 'name' => '   ' ) ), 'affibloom_invalid_field', 422 );

		$this->assertSame( array( 'name' => 'Invalid view name.' ), $error->get_error_data()['fields'] );
		$this->assertSame( 0, $this->store->saves );
	}

	public function test_a_31st_view_is_refused_with_422_under_views_and_a_change_at_30_still_works(): void {
		$full = array();
		for ( $i = 1; $i <= 30; ++$i ) {
			$full[] = new SavedView( "v$i", "View $i", '', LinkKind::All, 10 );
		}
		$this->store->by_user[9] = new SavedViews( $full );

		$error = $this->assertRefused( $this->call( 'save-view', array( 'name' => 'One too many' ) ), 'affibloom_invalid_field', 422 );

		$this->assertSame( array( 'views' => 'Saved view limit reached.' ), $error->get_error_data()['fields'] );
		$this->assertCount( 30, $this->saved() );
		$this->assertSame( 0, $this->store->saves );

		$this->call(
			'save-view',
			array(
				'name' => 'Renamed',
				'id'   => 'v7',
			)
		);
		$this->assertCount( 30, $this->saved() );
		$this->assertSame( 'Renamed', $this->saved()[6]->name );

		$saves = $this->store->saves;
		$this->assertRefused(
			$this->call(
				'save-view',
				array(
					'name' => 'Unknown',
					'id'   => 'v99',
				)
			),
			'affibloom_not_found',
			404
		);
		$this->assertCount( 30, $this->saved() );
		$this->assertSame( $saves, $this->store->saves );
	}

	public function test_a_view_of_another_user_cannot_be_changed_or_deleted(): void {
		$this->store->by_user[4] = new SavedViews( array( new SavedView( 'theirs', 'Theirs', 'x', LinkKind::All, 10 ) ) );

		$this->assertRefused(
			$this->call(
				'delete-view',
				array(
					'id'      => 'theirs',
					'confirm' => true,
				)
			),
			'affibloom_not_found',
			404
		);
		$this->assertRefused(
			$this->call(
				'save-view',
				array(
					'name' => 'Mine',
					'id'   => 'theirs',
				)
			),
			'affibloom_not_found',
			404
		);

		$this->assertSame( array( 'Theirs', 'x' ), array( $this->saved( 4 )[0]->name, $this->saved( 4 )[0]->term ) );
		$this->assertSame( array(), $this->saved() );
	}

	public function test_delete_without_confirm_true_is_400_and_deletes_nothing(): void {
		$this->seed( 'abc', 'First' );
		$saves = $this->store->saves;

		foreach ( array(
			array( 'id' => 'abc' ),
			array(
				'id'      => 'abc',
				'confirm' => false,
			),
		) as $input ) {
			$this->assertRefused( $this->call( 'delete-view', $input ), 'affibloom_confirm_required', 400 );
		}

		$this->assertSame( array( 'abc' ), $this->ids() );
		$this->assertSame( $saves, $this->store->saves );
	}

	public function test_delete_with_confirm_removes_the_view_and_answers_its_id(): void {
		$this->seed( 'abc', 'First' );
		$this->seed( 'def', 'Second' );

		$answer = $this->call(
			'delete-view',
			array(
				'id'      => 'abc',
				'confirm' => true,
			)
		);

		$this->assertSame( array( 'id' => 'abc' ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'delete-view' )->output_schema, $answer ) );
		$this->assertSame( array( 'def' ), $this->ids() );
	}

	public function test_delete_of_an_unknown_view_is_404_and_changes_nothing(): void {
		$this->seed( 'abc', 'First' );
		$saves = $this->store->saves;

		$error = $this->assertRefused(
			$this->call(
				'delete-view',
				array(
					'id'      => 'nope',
					'confirm' => true,
				)
			),
			'affibloom_not_found',
			404
		);

		$this->assertSame( 'Saved view not found.', $error->get_error_message() );
		$this->assertSame( $saves, $this->store->saves );
		$this->assertSame( array( 'abc' ), $this->ids() );
	}

	public function test_neither_answer_carries_html(): void {
		foreach ( array( 'save-view', 'delete-view' ) as $name ) {
			$this->assertArrayNotHasKey( 'html', $this->ability( $name )->output_schema['properties'], $name );
		}
	}
}
