<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Admin\PermissionCaps;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Phase A, Tasks AG27 and AG56: who may call each of the 106 abilities. Four people (an administrator; an Editor while
 * Settings, Permissions says Editor, who holds P and S; an Editor while it says Administrator, who holds nothing but IB; and
 * an Author, who holds IB only) are run through the permission callback of every ability in the catalog, with their
 * capabilities worked out by the real PermissionCaps, and the answers are compared with the table in MATRIX (the rights each
 * ability declares in the guide's "Who may call what", not what the code answers). The list of abilities comes from the
 * catalog, so a new ability with no row in the table fails here.
 */
final class PermissionMatrixTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../../';

	private const ADMIN  = 1;
	private const EDITOR = 2;
	private const AUTHOR = 3;

	/** An Editor while Settings, Permissions says Editor: act_as() gives this person that setting (the Editor above has Administrator). */
	private const EDITOR_PERMITTED = 4;

	/** The Author wrote this post; the administrator wrote the other. */
	private const AUTHORS_POST = 10;
	private const OTHERS_POST  = 20;

	/**
	 * What each level lets in. P is the right to manage products, S the right to manage settings, IB the right to insert
	 * boxes (edit_posts), P/IB is either of P and IB, M is manage_options (an administrator only: Settings, Permissions never opens it).
	 *
	 * | level | administrator | Editor, Permission = Administrator | Editor, Permission = Editor | Author |
	 * |-------|---------------|------------------------------------|-----------------------------|--------|
	 * | P     | yes           | no                                 | yes                         | no     |
	 * | S     | yes           | no                                 | yes                         | no     |
	 * | IB    | yes           | yes                                | yes                         | yes    |
	 * | P/IB  | yes           | yes                                | yes                         | yes    |
	 * | M     | yes           | no                                 | no                          | no     |
	 */
	private const LEVELS = array(
		'P'    => array(
			self::ADMIN  => true,
			self::EDITOR => false,
			self::EDITOR_PERMITTED => true,
			self::AUTHOR => false,
		),
		'S'    => array(
			self::ADMIN  => true,
			self::EDITOR => false,
			self::EDITOR_PERMITTED => true,
			self::AUTHOR => false,
		),
		'IB'   => array(
			self::ADMIN  => true,
			self::EDITOR => true,
			self::EDITOR_PERMITTED => true,
			self::AUTHOR => true,
		),
		'P/IB' => array(
			self::ADMIN  => true,
			self::EDITOR => true,
			self::EDITOR_PERMITTED => true,
			self::AUTHOR => true,
		),
		'M'    => array(
			self::ADMIN  => true,
			self::EDITOR => false,
			self::EDITOR_PERMITTED => false,
			self::AUTHOR => false,
		),
	);

	/** The level of every ability: the expected matrix, one row per ability. */
	private const MATRIX = array(
		'affibloom/list-products'              => 'P',
		'affibloom/get-product'                => 'P',
		'affibloom/list-product-locations'     => 'P',
		'affibloom/get-bulk-add-status'        => 'P',
		'affibloom/preview-product'            => 'P',
		'affibloom/update-product'             => 'P',
		'affibloom/create-products'            => 'P',
		'affibloom/start-bulk-add'             => 'P',
		'affibloom/trash-products'             => 'P',
		'affibloom/restore-products'           => 'P',
		'affibloom/delete-product'             => 'P',
		'affibloom/repoint-product'            => 'P',
		'affibloom/set-product-variants'       => 'P',
		'affibloom/set-product-fields'         => 'P',
		'affibloom/dismiss-product-alert'      => 'P',
		'affibloom/preview-location'           => 'P',
		'affibloom/get-dashboard-summary'      => 'P',
		'affibloom/get-click-report'           => 'P',
		'affibloom/list-saved-views'           => 'P',
		'affibloom/list-jobs'                  => 'P',
		'affibloom/list-link-issues'           => 'P',
		'affibloom/export-data'                => 'P',
		'affibloom/save-view'                  => 'P',
		'affibloom/delete-view'                => 'P',
		'affibloom/list-fields'                => 'P',
		'affibloom/get-field'                  => 'P',
		'affibloom/create-field'              => 'P',
		'affibloom/update-field'              => 'P',
		'affibloom/delete-field'              => 'P',
		'affibloom/get-group'                  => 'P',
		'affibloom/create-group'               => 'P',
		'affibloom/update-group'               => 'P',
		'affibloom/delete-group'               => 'P',
		'affibloom/add-group-products'         => 'P',
		'affibloom/remove-group-products'      => 'P',
		'affibloom/set-group-products'         => 'P',
		'affibloom/add-products-to-groups'     => 'P',
		'affibloom/get-table'                  => 'P',
		'affibloom/list-table-locations'       => 'P',
		'affibloom/preview-table'              => 'P',
		'affibloom/create-table'               => 'P',
		'affibloom/update-table'               => 'P',
		'affibloom/clone-table'                => 'P',
		'affibloom/delete-table'               => 'P',
		'affibloom/add-table-products'         => 'P',
		'affibloom/remove-table-product'       => 'P',
		'affibloom/set-table-product-badge'    => 'P',
		'affibloom/add-table-row'              => 'P',
		'affibloom/remove-table-row'           => 'P',
		'affibloom/add-table-row-field'        => 'P',
		'affibloom/remove-table-row-field'     => 'P',
		'affibloom/move-table-field'           => 'P',
		'affibloom/reorder-table'              => 'P',
		'affibloom/set-table-cell'             => 'P',
		'affibloom/list-opportunities'         => 'P',
		'affibloom/list-posts-using-affibloom' => 'P',
		'affibloom/set-opportunity-dismissed'  => 'P',
		'affibloom/assign-opportunity-product' => 'P',
		'affibloom/create-products-from-detected-links' => 'P',
		'affibloom/check-product-link'         => 'P',
		'affibloom/run-due-jobs'               => 'P',
		'affibloom/resolve-cloaked-link'       => 'P',
		'affibloom/detect-affiliate-network'   => 'P',
		'affibloom/inspect-post-links'         => 'P',
		'affibloom/get-amazon-status'          => 'P',
		'affibloom/search-amazon'              => 'P',
		'affibloom/lookup-amazon-item'         => 'P',
		'affibloom/refresh-product-amazon'     => 'P',
		'affibloom/start-amazon-bulk-sync'     => 'P',
		'affibloom/validate-amazon-credentials' => 'S',
		'affibloom/set-default-tracking-id'    => 'S',
		'affibloom/update-settings'            => 'S',
		'affibloom/update-display-settings'    => 'S',
		'affibloom/reset-display-settings'     => 'S',
		'affibloom/apply-link-default-to-all'  => 'S',
		'affibloom/rebuild-link-index'         => 'S',
		'affibloom/add-icon'                   => 'S',
		'affibloom/remove-icon'                => 'S',
		'affibloom/run-background-task'        => 'S',
		'affibloom/run-cleanup-task'           => 'S',
		'affibloom/repair-database'           => 'S',
		'affibloom/run-upgrade'               => 'M',
		'affibloom/import-product'            => 'M',
		'affibloom/migrate-product-meta'      => 'M',
		'affibloom/import-amazon-data'        => 'M',
		'affibloom/import-link-issue'         => 'M',
		'affibloom/import-clicks'             => 'M',
		'affibloom/set-original-link'         => 'M',
		'affibloom/manage-ai-text'            => 'M',
		'affibloom/put-table'                 => 'M',
		// Per notice: S for sitestripe and setup_wizard, P for the rest (test_dismiss_notice_asks_each_notice_its_own_right); the row is the call the INPUT below makes.
		'affibloom/dismiss-notice'            => 'S',
		'affibloom/get-settings'               => 'S',
		'affibloom/get-display-settings'       => 'S',
		'affibloom/preview-display'            => 'S',
		'affibloom/list-icons'                 => 'S',
		'affibloom/get-link-index-status'      => 'S',
		'affibloom/get-logs'                   => 'S',
		'affibloom/get-system-status'          => 'S',
		'affibloom/guide'                      => 'IB',
		'affibloom/shortcode-reference'        => 'IB',
		'affibloom/build-shortcode'            => 'IB',
		'affibloom/parse-shortcode'            => 'IB',
		'affibloom/render-display'             => 'IB',
		'affibloom/get-schema-preview'         => 'IB',
		'affibloom/list-groups'                => 'IB',
		'affibloom/list-tables'                => 'P/IB',
	);

	/** The capabilities each person's role holds, before Affibloom adds its own. */
	private const ROLES = array(
		self::ADMIN  => array( 'manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts', 'read' ),
		self::EDITOR => array( 'edit_others_posts', 'publish_posts', 'edit_posts', 'read' ),
		self::AUTHOR => array( 'publish_posts', 'edit_posts', 'read' ),
		self::EDITOR_PERMITTED => array( 'edit_others_posts', 'publish_posts', 'edit_posts', 'read' ),
	);

	/**
	 * The input an ability's permission callback needs to answer at all: dismiss-product-alert also asks for the right to
	 * edit the product, and the two opportunity writes for the right to edit the post the link is in (named here by post and
	 * url; the row form needs the link index and is tested in ContentWriteAbilitiesTest), so each names a post every person in
	 * the matrix may edit (the Author's own).
	 */
	private const INPUT = array(
		'affibloom/dismiss-product-alert'      => array( 'id' => self::AUTHORS_POST ),
		'affibloom/dismiss-notice'             => array( 'notice' => 'sitestripe' ),
		'affibloom/add-icon'                   => array( 'attachment_id' => self::AUTHORS_POST ),
		'affibloom/set-opportunity-dismissed'  => array(
			'post' => self::AUTHORS_POST,
			'url'  => 'https://shop.example/boots',
		),
		'affibloom/assign-opportunity-product' => array(
			'post' => self::AUTHORS_POST,
			'url'  => 'https://shop.example/boots',
		),
	);

	/** @var array<string, bool> What the acting user holds. */
	private array $held = array();

	private int $user = 0;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->user );
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				if ( 'edit_post' === $cap ) {
					$author = self::AUTHORS_POST === ( $args[0] ?? 0 ) ? self::AUTHOR : self::ADMIN;

					return ! empty( $this->held['edit_posts'] ) && ( $author === $this->user || ! empty( $this->held['edit_others_posts'] ) );
				}

				// Anyone who is signed in may read the media item the matrix names (add-icon's read_post).
				if ( 'read_post' === $cap ) {
					return ! empty( $this->held['read'] );
				}

				return ! empty( $this->held[ $cap ] );
			}
		);
	}

	/**
	 * Makes this person the acting user, with the capabilities PermissionCaps gives them under this Permissions setting.
	 *
	 * @param int    $user       ADMIN, EDITOR, AUTHOR or EDITOR_PERMITTED (always under Permission = Editor).
	 * @param string $permission The Settings, Permissions value.
	 */
	private function act_as( int $user, string $permission = 'administrator' ): void {
		if ( self::EDITOR_PERMITTED === $user ) {
			$permission = 'editor';
		}
		$this->user = $user;
		$this->held = ( new PermissionCaps( new InMemorySettingsRepository( array( 'permission' => $permission ) ) ) )->grant( array_fill_keys( self::ROLES[ $user ], true ) );
	}

	/**
	 * What to call an ability's permission callback with.
	 *
	 * @param string $name The ability.
	 * @return array<string, mixed>
	 */
	private static function input( string $name ): array {
		return self::INPUT[ $name ] ?? array();
	}

	/**
	 * Every ability in the catalog, built with services that must not be used.
	 *
	 * @return array<string, Ability>
	 */
	private static function registered(): array {
		$definitions = array();
		foreach ( glob( self::ROOT . 'src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$reflection = new ReflectionClass( 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' ) );
			self::assertTrue( $reflection->implementsInterface( AbilityDefinitions::class ) );
			$arguments = array();
			foreach ( $reflection->getConstructor()?->getParameters() ?? array() as $parameter ) {
				$type = $parameter->getType();
				self::assertTrue( $type instanceof ReflectionNamedType && Closure::class === $type->getName() );
				$arguments[] = static function (): never {
					throw new LogicException( 'not in this test' );
				};
			}
			$definitions[] = $reflection->newInstanceArgs( $arguments );
		}
		$all = array();
		foreach ( ( new Catalog( $definitions ) )->all() as $ability ) {
			$all[ $ability->name ] = $ability;
		}

		return $all;
	}

	public function test_every_ability_in_the_catalog_has_a_row_and_every_row_an_ability(): void {
		$names = array_keys( self::registered() );

		$this->assertSame( array(), array_values( array_diff( $names, array_keys( self::MATRIX ) ) ), 'An ability with no row in the permission matrix' );
		$this->assertSame( array(), array_values( array_diff( array_keys( self::MATRIX ), $names ) ), 'A row for an ability that is not registered' );
		$this->assertCount( 106, $names );
		foreach ( self::MATRIX as $name => $level ) {
			$this->assertArrayHasKey( $level, self::LEVELS, $name );
		}
	}

	public function test_each_person_gets_the_expected_answer_from_every_permission_callback(): void {
		$checked = 0;
		foreach ( self::registered() as $name => $ability ) {
			$level = self::MATRIX[ $name ] ?? null;
			$this->assertNotNull( $level, "$name has no row in the permission matrix" );
			foreach ( self::LEVELS[ $level ] as $user => $expected ) {
				$this->act_as( $user );
				$this->assertSame( $expected, ( $ability->permission )( self::input( $name ) ), "$name ($level) for user $user" );
				++$checked;
			}
		}
		$this->assertSame( 106 * 4, $checked );
	}

	/**
	 * The abilities whose answer also depends on the input: the same four people, each input, and the answer worked out from
	 * the declared rights (the base right of the ability, and edit_post on the named post where the guide says so), not from
	 * the code. The Author's own post is 10, someone else's 20: an Author never edits the latter.
	 */
	public function test_input_dependent_abilities_give_each_person_the_declared_answer_for_each_input(): void {
		$all  = self::registered();
		$post = static fn( int $id ): array => array(
			'post' => $id,
			'url'  => 'https://shop.example/boots',
		);
		// ability => [ base right, input maker, whether the right to edit the post is needed ].
		$cases = array(
			'affibloom/dismiss-product-alert'      => array( 'P', static fn( int $id ): array => array( 'id' => $id ), true ),
			'affibloom/set-opportunity-dismissed'  => array( 'P', $post, true ),
			'affibloom/assign-opportunity-product' => array( 'P', $post, true ),
			'affibloom/render-display'             => array( 'IB', static fn( int $id ): array => array( 'post_id' => $id ), true ),
			'affibloom/get-schema-preview'         => array(
				'IB',
				static fn( int $id ): array => array(
					'product' => 1,
					'post'    => $id,
				),
				true,
			),
			// add-icon asks only S and read_post, which anyone signed in holds for the item.
			'affibloom/add-icon'                   => array( 'S', static fn( int $id ): array => array( 'attachment_id' => $id ), false ),
		);
		// Who may edit which post: the administrator and both Editors any post; the Author only their own.
		$may_edit = static fn( int $user, int $id ): bool => self::AUTHOR !== $user || self::AUTHORS_POST === $id;

		$rows = 0;
		foreach ( $cases as $name => $case ) {
			list( $level, $input, $needs_edit ) = $case;
			foreach ( array_keys( self::LEVELS[ $level ] ) as $user ) {
				foreach ( array( self::AUTHORS_POST, self::OTHERS_POST ) as $id ) {
					$this->act_as( $user );
					$expected = self::LEVELS[ $level ][ $user ] && ( ! $needs_edit || $may_edit( $user, $id ) );
					$this->assertSame( $expected, ( $all[ $name ]->permission )( $input( $id ) ), "$name with post $id for user $user" );
					++$rows;
				}
			}
		}
		$this->assertSame( count( $cases ) * 4 * 2, $rows );
	}

	/**
	 * dismiss-notice, per notice and per person: P for six notices and S for two (sitestripe, setup_wizard), so the answer
	 * for each person is the one their right gives; unknown or missing notices are refused to all four.
	 */
	public function test_dismiss_notice_gives_each_person_the_right_answer_for_each_notice(): void {
		$ability = self::registered()['affibloom/dismiss-notice'];
		$notices = array(
			'amazon_bulk_sync' => 'P',
			'amazon_import'    => 'P',
			'intro_links'      => 'P',
			'intro_domains'    => 'P',
			'intro_content'    => 'P',
			'dashboard_tour'   => 'P',
			'sitestripe'       => 'S',
			'setup_wizard'     => 'S',
		);
		$rows    = 0;
		foreach ( $notices as $notice => $level ) {
			foreach ( self::LEVELS[ $level ] as $user => $expected ) {
				$this->act_as( $user );
				$this->assertSame( $expected, ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for user $user" );
				++$rows;
			}
		}
		$this->assertSame( 8 * 4, $rows );
		foreach ( array_keys( self::LEVELS['P'] ) as $user ) {
			$this->act_as( $user );
			$this->assertFalse( ( $ability->permission )( array() ), "no notice, user $user" );
			$this->assertFalse( ( $ability->permission )( array( 'notice' => 'intro_box' ) ), "unknown notice, user $user" );
		}
	}

	public function test_a_person_with_no_right_at_all_is_refused_everything(): void {
		$this->user = 9;
		$this->held = array( 'read' => true );
		foreach ( self::registered() as $name => $ability ) {
			$this->assertFalse( ( $ability->permission )( self::input( $name ) ), $name );
		}
	}

	public function test_the_permissions_setting_moves_an_editor_up_but_never_an_author(): void {
		$all = self::registered();
		$this->act_as( self::EDITOR, 'editor' );
		foreach ( $all as $name => $ability ) {
			// manage_options is no Affibloom right: the Permissions setting never opens an M ability.
			$this->assertSame( 'M' !== self::MATRIX[ $name ], ( $ability->permission )( self::input( $name ) ), "$name for an Editor when Permission is Editor" );
		}
		$this->act_as( self::AUTHOR, 'editor' );
		foreach ( $all as $name => $ability ) {
			$this->assertSame( self::LEVELS[ self::MATRIX[ $name ] ][ self::AUTHOR ], ( $ability->permission )( self::input( $name ) ), "$name for an Author when Permission is Editor" );
		}
		$this->act_as( self::AUTHOR, 'author' );
		foreach ( $all as $name => $ability ) {
			$this->assertSame( 'M' !== self::MATRIX[ $name ], ( $ability->permission )( self::input( $name ) ), "$name for an Author when Permission is Author" );
		}
	}

	/**
	 * render-display with post_id and get-schema-preview with post also need the right to edit that post; without one they
	 * need only IB.
	 */
	public function test_the_two_abilities_that_take_a_post_also_ask_for_the_right_to_edit_it(): void {
		$all   = self::registered();
		$cases = array(
			'affibloom/render-display'     => static fn( int $post ): array => array( 'post_id' => $post ),
			'affibloom/get-schema-preview' => static fn( int $post ): array => array(
				'product' => 1,
				'post'    => $post,
			),
		);
		// Who may edit which post: the Author only their own; the Editor and the administrator both.
		$expected = array(
			self::ADMIN  => array(
				self::AUTHORS_POST => true,
				self::OTHERS_POST  => true,
			),
			self::EDITOR => array(
				self::AUTHORS_POST => true,
				self::OTHERS_POST  => true,
			),
			self::AUTHOR => array(
				self::AUTHORS_POST => true,
				self::OTHERS_POST  => false,
			),
		);
		foreach ( $cases as $name => $input ) {
			foreach ( $expected as $user => $posts ) {
				$this->act_as( $user );
				$this->assertTrue( ( $all[ $name ]->permission )( array() ), "$name with no post, user $user" );
				foreach ( $posts as $post => $may ) {
					$this->assertSame( $may, ( $all[ $name ]->permission )( $input( $post ) ), "$name with post $post, user $user" );
				}
			}
		}
	}

	/**
	 * dismiss-product-alert also asks for the right to edit the product: an Author who holds P (Permission = Author) may not
	 * close the bar of a product someone else's post stands for, and an ID that names no post is refused for everyone.
	 */
	public function test_dismiss_product_alert_also_asks_for_the_right_to_edit_the_product(): void {
		$ability = self::registered()['affibloom/dismiss-product-alert'];

		$this->act_as( self::AUTHOR, 'author' );
		$this->assertTrue( ( $ability->permission )( array( 'id' => self::AUTHORS_POST ) ) );
		$this->assertFalse( ( $ability->permission )( array( 'id' => self::OTHERS_POST ) ) );
		$this->assertFalse( ( $ability->permission )( array() ) );
		$this->act_as( self::ADMIN );
		$this->assertTrue( ( $ability->permission )( array( 'id' => self::OTHERS_POST ) ) );
	}

	/**
	 * The two opportunity writes also ask for the right to edit the post the link is in: an Author who holds P (Permission =
	 * Author) may not dismiss or tie a link in someone else's post.
	 * (With a row instead of a post the check finds the post through the link index: ContentWriteAbilitiesTest.)
	 */
	public function test_the_opportunity_writes_also_ask_for_the_right_to_edit_the_post_the_link_is_in(): void {
		foreach ( array( 'affibloom/set-opportunity-dismissed', 'affibloom/assign-opportunity-product' ) as $name ) {
			$ability = self::registered()[ $name ];
			$link    = static fn( int $post ): array => array(
				'post' => $post,
				'url'  => 'https://shop.example/boots',
			);

			$this->act_as( self::AUTHOR, 'author' );
			$this->assertTrue( ( $ability->permission )( $link( self::AUTHORS_POST ) ), $name );
			$this->assertFalse( ( $ability->permission )( $link( self::OTHERS_POST ) ), $name );
			$this->act_as( self::EDITOR, 'editor' );
			$this->assertTrue( ( $ability->permission )( $link( self::OTHERS_POST ) ), $name );
			$this->act_as( self::EDITOR );
			$this->assertFalse( ( $ability->permission )( $link( self::OTHERS_POST ) ), $name . ' for an Editor while Permission is Administrator' );
		}
	}

	/**
	 * dismiss-notice asks each notice for the right its route asks: P for the bulk sync banner, the Amazon import notice, the
	 * three intro boxes and the tour; S for the SiteStripe notice and the setup wizard. An administrator may dismiss all; an
	 * Editor or Author none while Permission is Administrator; with Permission = Editor an Editor all (both rights follow
	 * it) and an Author none.
	 */
	public function test_dismiss_notice_asks_each_notice_its_own_right(): void {
		$ability = self::registered()['affibloom/dismiss-notice'];
		$notices = array( 'amazon_bulk_sync', 'amazon_import', 'sitestripe', 'intro_links', 'intro_domains', 'intro_content', 'dashboard_tour', 'setup_wizard' );

		foreach ( $notices as $notice ) {
			$this->act_as( self::ADMIN );
			$this->assertTrue( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for an administrator" );
			$this->act_as( self::EDITOR );
			$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for an Editor while Permission is Administrator" );
			$this->act_as( self::AUTHOR );
			$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for an Author" );
			$this->act_as( self::EDITOR, 'editor' );
			$this->assertTrue( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for an Editor while Permission is Editor" );
			$this->act_as( self::AUTHOR, 'editor' );
			$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice for an Author while Permission is Editor" );
		}
		// A missing or unknown notice is refused to everyone.
		$this->act_as( self::ADMIN );
		$this->assertFalse( ( $ability->permission )( array() ) );
		$this->assertFalse( ( $ability->permission )( array( 'notice' => 'intro_box' ) ) );
	}


	/**
	 * inspect-post-links passes the products check first and then refuses, with a 403, whoever may not edit the post. Only an
	 * administrator holds P among the three, and may edit every post, so a products user who cannot edit is made up here.
	 */
	public function test_inspect_post_links_refuses_a_products_user_who_may_not_edit_the_post(): void {
		$ability = self::registered()['affibloom/inspect-post-links'];
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => self::OTHERS_POST ) );

		$this->user = self::AUTHOR;
		$this->held = array(
			'affibloom_products' => true,
			'edit_posts'         => true,
		);
		$this->assertTrue( ( $ability->permission )( array( 'post' => self::OTHERS_POST ) ) );
		try {
			( $ability->execute )( array( 'post' => self::OTHERS_POST ) );
			$this->fail( 'A user who may not edit the post was let in' );
		} catch ( AbilityFailure $e ) {
			$this->assertSame( 403, $e->status );
		}

		// An administrator gets past the check: the next thing to run is the inspector, which this test does not provide.
		$this->act_as( self::ADMIN );
		$this->expectException( LogicException::class );
		( $ability->execute )( array( 'post' => self::OTHERS_POST ) );
	}
}
