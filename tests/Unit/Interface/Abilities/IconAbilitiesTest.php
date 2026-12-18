<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\IconUpload;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\IconAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Interface\Rest\IconsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG48: add-icon and remove-icon, over the real IconService and IconUpload with the media library
 * stood in for. Each refusal, the attachment an agent may not read, an image that is not an icon type, the same link
 * stored as the Display screen stores it, a removal without confirm, and no service built to decide who may call.
 */
final class IconAbilitiesTest extends TestCase {

	/** The icon set as stored, and how many times it was written. */
	private IconRepository $store;

	/** @var array<int, array{mime: string, image: bool, url: string, title: string, readable: bool}> The media library. */
	private array $media = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_settings' );

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> What the agent log was asked to write. */
	public array $log_lines = array();

	/** @var list<string> The links esc_url_raw cleaned. */
	private array $cleaned = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store = new class() implements IconRepository {
			public ?IconSet $stored = null;

			public int $saves = 0;

			public function load(): ?IconSet {
				return $this->stored;
			}

			public function save( IconSet $set ): void {
				$this->stored = $set;
				++$this->saves;
			}
		};
		// The set is stored already (the Display tab or a page stored it), so a call that writes nothing leaves it untouched.
		$this->store->save( new IconSet( array( Icon::imported( 'medal-icon', '/wp-content/themes/t/medal.svg', 0 ), new Icon( 'old-icon', 'Old', 'https://site.test/old.png', 3, false ) ) ) );
		$this->store->saves = 0;
		$this->media        = array(
			10 => self::item( 'image/svg+xml', 'https://site.test/wp-content/uploads/gold medal.svg', 'Gold Medal' ),
			11 => self::item( 'image/png', 'https://site.test/wp-content/uploads/star.png', 'Star' ),
			12 => self::item( 'image/webp', 'https://site.test/wp-content/uploads/crown.webp', 'Crown' ),
			13 => self::item( 'image/gif', 'https://site.test/wp-content/uploads/spin.gif', 'Spin' ),
			14 => self::item( 'application/pdf', 'https://site.test/wp-content/uploads/guide.pdf', 'Guide', false ),
			15 => self::item( 'image/png', 'https://site.test/wp-content/uploads/private.png', 'Private', true, false ),
			16 => self::item( 'image/png', 'https://site.test/wp-content/uploads/long.png', str_repeat( 'Long ', 12 ) ),
			17 => self::item( 'image/png', 'https://site.test/wp-content/uploads/untitled.png', '' ),
		);
		$this->caps         = array( 'affibloom_settings' );
		$this->built        = array();
		$this->log_lines    = array();
		$this->cleaned      = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'esc_url_raw' )->alias(
			function ( string $url ): string {
				$this->cleaned[] = $url;

				return str_starts_with( $url, 'javascript:' ) ? '' : str_replace( ' ', '%20', $url );
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, int $id = 0 ): bool {
				if ( 'read_post' === $cap ) {
					return in_array( 'read', $this->caps, true ) && ( $this->media[ $id ]['readable'] ?? false );
				}

				return in_array( $cap, $this->caps, true );
			}
		);
		Functions\when( 'wp_attachment_is_image' )->alias( fn( int $id ): bool => $this->media[ $id ]['image'] ?? false );
		Functions\when( 'get_post_mime_type' )->alias( fn( int $id ) => $this->media[ $id ]['mime'] ?? false );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( int $id ) => $this->media[ $id ]['url'] ?? false );
		Functions\when( 'get_post_field' )->alias( fn( string $field, int $id, string $context = 'display' ): string => 'post_title' === $field && 'raw' === $context ? ( $this->media[ $id ]['title'] ?? '' ) : '' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text, $quotes = ENT_NOQUOTES ): string => htmlspecialchars_decode( $text, $quotes ) );
		Functions\when( 'get_attached_file' )->justReturn( '' );
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => 'https://site.test/wp-content/uploads',
				'basedir' => '/nonexistent/uploads',
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
		$this->caps = array( 'affibloom_settings', 'read' );
	}

	/** @return array{mime: string, image: bool, url: string, title: string, readable: bool} */
	private static function item( string $mime, string $url, string $title, bool $image = true, bool $readable = true ): array {
		return array(
			'mime'     => $mime,
			'image'    => $image,
			'url'      => $url,
			'title'    => $title,
			'readable' => $readable,
		);
	}

	private function service(): IconService {
		$site = new class() implements SiteIcons {
			public function found(): array {
				return array();
			}
		};

		return new IconService( $this->store, $site );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new IconAbilities(
			function (): IconService {
				$this->built[] = 'icons';

				return $this->service();
			}
		) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function runner(): Runner {
		$logger = new class( $this ) implements Logger {
			public function __construct( private IconAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};

		return new Runner( new AgentLog( $logger, static fn(): string => 'admin', static fn(): bool => true ) );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function permitted( string $name, array $input = array() ): bool {
		return $this->runner()->permit( $this->ability( $name ) )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @param array<string, mixed> $input The call's input. */
	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	/** @return list<string> The classes stored, in order. */
	private function stored_classes(): array {
		$set = $this->store->load();

		return null === $set ? array() : array_map( static fn( Icon $icon ): string => $icon->css_class, $set->all() );
	}

	private function assertNothingWritten(): void {
		$this->assertSame( 0, $this->store->saves, 'The icon set was not written' );
		$this->assertSame( array( 'medal-icon', 'old-icon' ), $this->stored_classes() );
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertSame( array( 'affibloom/add-icon', 'affibloom/remove-icon' ), array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ) );

		$add    = $this->ability( 'add-icon' );
		$remove = $this->ability( 'remove-icon' );

		$this->assertSame( array( 'rest:POST /icons' ), $add->covers );
		$this->assertSame( array( 'rest:DELETE /icons/(?P<class>[a-z0-9_-]+)' ), $remove->covers );
		// W: it writes and adds one more icon each time, so a repeat is not harmless. Never destructive, never outside the site.
		$this->assertSame( array( false, false, false, false ), array( $add->annotations->readonly, $add->annotations->destructive, $add->annotations->idempotent, $add->annotations->open_world ) );
		// W D: it deletes an icon, and a repeat is refused.
		$this->assertSame( array( false, true, false, false ), array( $remove->annotations->readonly, $remove->annotations->destructive, $remove->annotations->idempotent, $remove->annotations->open_world ) );
		$this->assertSame( Confirm::Never, $add->confirm );
		$this->assertSame( Confirm::Always, $remove->confirm );
		$this->assertNull( $add->preview );
		$this->assertNull( $remove->preview );
		foreach ( array( $add, $remove ) as $ability ) {
			$this->assertFalse( $ability->spends_quota, $ability->name );
			$this->assertFalse( $ability->background, $ability->name );
		}
		$this->assertSame( array( 'attachment_id' ), $add->input_schema['required'] );
		$this->assertSame( array( 'class' ), $remove->input_schema['required'] );
		$this->assertArrayNotHasKey( 'confirm', $add->input_schema['properties'] );
		$this->assertArrayHasKey( 'confirm', $remove->input_schema['properties'] );
		$this->assertArrayNotHasKey( 'dry_run', $remove->input_schema['properties'] );
		$this->assertSame( array( 'class' ), $add->output_schema['required'] );
		$this->assertSame( array( 'class' ), $remove->output_schema['required'] );
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$add = $this->ability( 'add-icon' )->description;
		foreach ( array( 'attachment_id', 'name', 'SVG, PNG or WebP', 'read', '403', 'affibloom_icon_refused', '422', 'ability_invalid_input', '400', 'settings right', 'list-icons', 'class', '1 to 40 characters', 'title', 'cleaned', 'last' ) as $words ) {
			$this->assertStringContainsString( $words, $add, $words );
		}
		$remove = $this->ability( 'remove-icon' )->description;
		foreach ( array( 'class', 'confirm: true', 'affibloom_confirm_required', '400', 'affibloom_icon_kept', '422', 'site\'s CSS', 'not in the set', 'buttons', 'badges', 'ability_invalid_input', 'settings right', 'list-icons', 'no dry run' ) as $words ) {
			$this->assertStringContainsString( $words, $remove, $words );
		}
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$add = $this->ability( 'add-icon' );

		$this->assertTrue( self::accepts( $add, array( 'attachment_id' => 11 ) ) );
		$this->assertTrue( self::accepts( $add, array( 'attachment_id' => 11, 'name' => 'Star' ) ) );
		$this->assertFalse( self::accepts( $add, array() ), 'attachment_id is required' );
		$this->assertFalse( self::accepts( $add, array( 'attachment_id' => 0 ) ) );
		$this->assertFalse( self::accepts( $add, array( 'attachment_id' => 11, 'name' => str_repeat( 'a', 41 ) ) ), 'A name is at most 40 characters' );
		$this->assertFalse( self::accepts( $add, array( 'attachment_id' => 11, 'colour' => 'red' ) ) );
		$this->assertFalse( self::accepts( $add, array( 'attachment_id' => 11, 'confirm' => true ) ), 'add-icon takes no confirm' );

		$remove = $this->ability( 'remove-icon' );
		$this->assertTrue( self::accepts( $remove, array( 'class' => 'old-icon' ) ) );
		$this->assertTrue( self::accepts( $remove, array( 'class' => 'old-icon', 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $remove, array() ), 'class is required' );
		$this->assertFalse( self::accepts( $remove, array( 'class' => '' ) ) );
		$this->assertFalse( self::accepts( $remove, array( 'class' => 'Old Icon!' ) ), 'A class is lower-case letters, digits, dashes and underscores, as the route has it' );
		$this->assertFalse( self::accepts( $remove, array( 'class' => 'old-icon', 'confirm' => 'yes' ) ) );
		$this->assertFalse( self::accepts( $remove, array( 'class' => 'old-icon', 'dry_run' => true ) ) );
	}

	// Permission, and nothing built before it.

	public function test_adding_needs_the_settings_right_and_the_right_to_read_the_attachment(): void {
		$this->caps = array( 'affibloom_settings', 'read' );
		$this->assertTrue( $this->permitted( 'add-icon', array( 'attachment_id' => 11 ) ) );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 15 ) ), 'An attachment the user may not read' );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 999 ) ), 'An attachment that is not there' );
		$this->assertFalse( $this->permitted( 'add-icon', array() ) );
		$this->assertTrue( $this->permitted( 'add-icon', array( 'attachment_id' => '11' ) ), 'Core\'s integer check also lets a numeric string through' );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => '15' ) ) );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 'x' ) ) );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 11.5 ) ) );

		$this->caps = array( 'read' );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 11 ) ), 'Reading is not the settings right' );
		$this->caps = array( 'affibloom_products', 'edit_posts', 'read' );
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 11 ) ) );
	}

	public function test_removing_needs_the_settings_right(): void {
		$this->caps = array( 'affibloom_settings' );
		$this->assertTrue( $this->permitted( 'remove-icon', array( 'class' => 'old-icon' ) ) );
		foreach ( array( array( 'affibloom_products' ), array( 'edit_posts', 'read' ), array() ) as $caps ) {
			$this->caps = $caps;
			$this->assertFalse( $this->permitted( 'remove-icon', array( 'class' => 'old-icon' ) ), implode( ',', $caps ) );
		}
	}

	public function test_no_service_is_built_to_decide_who_may_call(): void {
		$this->permitted( 'add-icon', array( 'attachment_id' => 11 ) );
		$this->permitted( 'add-icon', array( 'attachment_id' => 15 ) );
		$this->permitted( 'remove-icon', array( 'class' => 'old-icon' ) );
		$this->caps = array();
		$this->permitted( 'add-icon', array( 'attachment_id' => 11 ) );
		$this->permitted( 'remove-icon', array( 'class' => 'old-icon' ) );

		$this->assertSame( array(), $this->built );
		$this->assertNothingWritten();
	}

	// add-icon.

	public function test_a_png_is_added_under_the_title_of_its_media_item_and_the_class_is_answered(): void {
		$answer = $this->call( 'add-icon', array( 'attachment_id' => 11 ) );

		$this->assertSame( array( 'class' => 'star-icon' ), $answer );
		$this->assertSame( array( 'medal-icon', 'old-icon', 'star-icon' ), $this->stored_classes() );
		$added = $this->store->load()?->find( 'star-icon' );
		$this->assertSame( 'Star', $added?->name );
		$this->assertSame( 'https://site.test/wp-content/uploads/star.png', $added?->url );
		$this->assertSame( 11, $added?->attachment );
		$this->assertFalse( $added?->imported );
		$this->assertSame( array( 'icons' ), $this->built );
		$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $this->ability( 'add-icon' )->output_schema, $answer ) );
	}

	public function test_a_name_is_cleaned_as_the_screen_cleans_it_and_names_the_class(): void {
		$answer = $this->call( 'add-icon', array( 'attachment_id' => 12, 'name' => '<b>Royal</b> Crown ' ) );

		$this->assertSame( array( 'class' => 'royal-crown-icon' ), $answer );
		$this->assertSame( 'Royal Crown', $this->store->load()?->find( 'royal-crown-icon' )?->name );
	}

	public function test_a_name_that_is_empty_once_cleaned_falls_back_to_the_title_cut_to_40_characters(): void {
		$this->assertSame( array( 'class' => 'star-icon' ), $this->call( 'add-icon', array( 'attachment_id' => 11, 'name' => '<i></i>' ) ) );

		$this->call( 'add-icon', array( 'attachment_id' => 16 ) );
		$name = $this->store->load()?->all()[3]->name;
		// Cut at 40 characters, which ends on a space the trim then drops.
		$this->assertSame( 39, mb_strlen( (string) $name ) );
		$this->assertStringStartsWith( 'Long Long', (string) $name );
	}

	public function test_the_title_fallback_is_the_raw_title_the_screen_shows(): void {
		$this->media[18] = self::item( 'image/png', 'https://site.test/wp-content/uploads/shoes.png', 'Men&#039;s shoes &amp; socks' );

		$this->assertSame( array( 'class' => 'men-s-shoes-socks-icon' ), $this->call( 'add-icon', array( 'attachment_id' => 18 ) ) );
		$this->assertSame( "Men's shoes & socks", $this->store->load()?->find( 'men-s-shoes-socks-icon' )?->name );
	}

	public function test_a_name_taken_by_an_icon_is_numbered(): void {
		$this->assertSame( array( 'class' => 'old-2-icon' ), $this->call( 'add-icon', array( 'attachment_id' => 11, 'name' => 'Old' ) ) );
		$this->assertSame( array( 'medal-icon', 'old-icon', 'old-2-icon' ), $this->stored_classes() );
	}

	public function test_an_svg_link_is_stored_exactly_as_the_display_screen_stores_it(): void {
		$ability_answer = $this->call( 'add-icon', array( 'attachment_id' => 10, 'name' => 'Gold Medal' ) );
		$by_ability     = $this->store->load()?->find( 'gold-medal-icon' );
		$this->assertSame( array( 'class' => 'gold-medal-icon' ), $ability_answer );

		// The screen: the same media item through the REST route.
		$this->store->stored = new IconSet( array( Icon::imported( 'medal-icon', '/wp-content/themes/t/medal.svg', 0 ), new Icon( 'old-icon', 'Old', 'https://site.test/old.png', 3, false ) ) );
		$this->cleaned       = array();
		$site                = new class() implements SiteIcons {
			public function found(): array {
				return array();
			}
		};
		$service             = new IconService( $this->store, $site );
		$dir                 = sys_get_temp_dir() . '/affibloom-icon-abilities-test-' . getmypid();
		mkdir( $dir . '/admin/partials', 0777, true );
		file_put_contents( $dir . '/admin/partials/icon-set-item.php', '' );
		file_put_contents( $dir . '/admin/partials/icon-menu-item.php', '' );
		$template   = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
		$controller = new IconsController( $service, new IconChoices( $service ), $template, new IconUpload() );
		$answer     = $controller->add( new WP_REST_Request( array( 'name' => 'Gold Medal', 'attachment' => 10 ) ) );
		$by_screen  = $this->store->load()?->find( 'gold-medal-icon' );
		foreach ( array( 'icon-set-item.php', 'icon-menu-item.php' ) as $file ) {
			unlink( $dir . '/admin/partials/' . $file );
		}
		rmdir( $dir . '/admin/partials' );
		rmdir( $dir . '/admin' );
		rmdir( $dir );

		$this->assertNotNull( $by_screen, 'The screen added the icon too: ' . json_encode( $answer->get_data() ) );
		$this->assertSame( $by_screen->url, $by_ability?->url );
		$this->assertSame( 'https://site.test/wp-content/uploads/gold%20medal.svg', $by_ability?->url );
		$this->assertSame( $by_screen->attachment, $by_ability?->attachment );
		$this->assertSame( array( 'https://site.test/wp-content/uploads/gold medal.svg' ), $this->cleaned, 'The link went through esc_url_raw, and only the link' );
	}

	public function test_a_link_esc_url_raw_empties_is_a_refused_icon(): void {
		$this->media[18] = self::item( 'image/svg+xml', 'javascript:alert(1)', 'Bad' );

		$this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => 18 ) ), 'affibloom_icon_refused', 422 );
		$this->assertNothingWritten();
	}

	/** @return array<string, array{int}> */
	public static function unusable(): array {
		return array(
			'a file that is not an image'  => array( 14 ),
			'an image type that is not allowed' => array( 13 ),
		);
	}

	/**
	 * @dataProvider unusable
	 * @param int $attachment The media item.
	 */
	public function test_an_item_that_is_not_an_svg_png_or_webp_is_refused_with_422_and_nothing_is_written( int $attachment ): void {
		$answer = $this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => $attachment ) ), 'affibloom_icon_refused', 422 );

		$this->assertSame( 'The icon was not added. Give it a name of 1 to 40 characters and choose an SVG, PNG or WebP image.', $answer->get_error_message() );
		$this->assertNothingWritten();
		$this->assertSame( array( 'Agent admin affibloom/add-icon refused affibloom_icon_refused' ), $this->log_lines );
	}

	public function test_an_item_with_no_title_and_no_name_is_refused(): void {
		$this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => 17 ) ), 'affibloom_icon_refused', 422 );
		$this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => 17, 'name' => ' ' ) ), 'affibloom_icon_refused', 422 );
		$this->assertNothingWritten();
	}

	public function test_an_attachment_the_user_may_not_read_is_never_added_even_when_the_permission_is_skipped(): void {
		// The runner asks the permission first; this calls execute alone, as a caller that skipped it would.
		$this->assertFalse( $this->permitted( 'add-icon', array( 'attachment_id' => 15 ) ) );

		$this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => 15, 'name' => 'Secret' ) ), 'affibloom_icon_refused', 422 );
		$this->assertNothingWritten();
		$this->assertSame( array(), $this->cleaned, 'The link of an item the user may not read was not even cleaned' );
	}

	public function test_a_call_that_sends_dry_run_is_refused_as_the_ability_has_no_dry_run(): void {
		$this->assertRefused( $this->call( 'add-icon', array( 'attachment_id' => 11, 'dry_run' => true ) ), 'affibloom_invalid_input', 400 );
		$this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'old-icon', 'dry_run' => true ) ), 'affibloom_invalid_input', 400 );
		$this->assertNothingWritten();
	}

	// remove-icon.

	public function test_removing_without_confirm_changes_nothing_and_builds_nothing(): void {
		$answer = $this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'old-icon' ) ), 'affibloom_confirm_required', 400 );

		$this->assertSame( array(), array_diff_key( $answer->get_error_data(), array( 'status' => 1 ) ) );
		$this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'old-icon', 'confirm' => false ) ), 'affibloom_confirm_required', 400 );
		$this->assertNothingWritten();
		$this->assertSame( array(), $this->built, 'The service was not built for an unconfirmed call' );
	}

	public function test_an_icon_added_here_is_removed_with_confirm(): void {
		$answer = $this->call( 'remove-icon', array( 'class' => 'old-icon', 'confirm' => true ) );

		$this->assertSame( array( 'class' => 'old-icon' ), $answer );
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes() );
		$this->assertSame( array( 'icons' ), $this->built, 'Only the icon set was touched' );
		$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $this->ability( 'remove-icon' )->output_schema, $answer ) );
	}

	public function test_an_icon_from_the_sites_css_is_refused_with_422_and_stays(): void {
		$answer = $this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'medal-icon', 'confirm' => true ) ), 'affibloom_icon_kept', 422 );

		$this->assertSame( "That icon comes from your site's CSS, so it stays.", $answer->get_error_message() );
		$this->assertNothingWritten();
	}

	public function test_a_class_that_is_not_in_the_set_is_refused_with_422(): void {
		$answer = $this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'nothing-icon', 'confirm' => true ) ), 'affibloom_icon_kept', 422 );

		$this->assertSame( 'There is no icon with this class. list-icons lists them.', $answer->get_error_message() );
		$this->assertNothingWritten();
	}

	public function test_the_class_is_cleaned_as_a_key_as_the_route_cleans_it(): void {
		$this->assertSame( array( 'class' => 'old-icon' ), $this->call( 'remove-icon', array( 'class' => 'Old-Icon', 'confirm' => true ) ) );
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes() );
	}

	public function test_a_repeat_of_a_removal_is_refused_and_changes_nothing_more(): void {
		$this->call( 'remove-icon', array( 'class' => 'old-icon', 'confirm' => true ) );
		$this->store->saves = 0;

		$this->assertRefused( $this->call( 'remove-icon', array( 'class' => 'old-icon', 'confirm' => true ) ), 'affibloom_icon_kept', 422 );
		$this->assertSame( 0, $this->store->saves );
	}

	public function test_a_refusal_is_in_the_agent_log(): void {
		$this->call( 'remove-icon', array( 'class' => 'old-icon' ) );
		$this->call( 'remove-icon', array( 'class' => 'medal-icon', 'confirm' => true ) );

		$this->assertCount( 2, $this->log_lines );
		$this->assertStringContainsString( 'affibloom_confirm_required', $this->log_lines[0] );
		$this->assertStringContainsString( 'affibloom_icon_kept', $this->log_lines[1] );
	}
}
