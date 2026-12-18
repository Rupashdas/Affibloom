<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Rest\SettingsRestController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG47: what POST /settings/display/reset and POST /settings/link-defaults/apply answer and store, pinned
 * before reset-display-settings and apply-link-default-to-all were built on the same code. The answers (message, reload
 * address, 422 for an unknown key) and what is stored must not change.
 */
final class SettingsRestControllerResetTest extends TestCase {

	private InMemorySettingsRepository $settings;

	private InMemoryDisplaySettingsRepository $display_store;

	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->settings      = new InMemorySettingsRepository(
			array(
				'permission'              => 'editor',
				'nofollow'                => false,
				'show_disclosure'         => false,
				'disclosure_text'         => 'Own words.',
				'show_price'              => false,
				'show_disclosure_grid'    => true,
				'show_disclosure_table'   => false,
				'link_from_display_title' => false,
				'keep_site_stripe_ui'     => true,
				'custom_css'              => '.a { color: red; }',
			)
		);
		$this->display_store = new InMemoryDisplaySettingsRepository();
		$this->display_store->save( $this->display_store->get()->with_columns( 2 ) );
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
	}

	private function controller(): SettingsRestController {
		$unused = static fn( string $class ): object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

		return new SettingsRestController(
			new LinkDefaultsService( $this->products ),
			new SettingsService( $this->settings ),
			new DisplaySettingsService( $this->display_store, $this->settings ),
			new CredentialsService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->settings ),
			$unused( GeniusCleanupService::class ),
			$unused( Template::class )
		);
	}

	public function test_reset_answers_the_message_and_the_address_that_shows_the_display_tab(): void {
		$answer = $this->controller()->reset_display( new WP_REST_Request( array( 'type' => 'grid' ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'message' => 'Display settings were reset to their defaults.',
					'failed'  => false,
					'refused' => array(),
					'reload'  => 'https://site.test/wp-admin/admin.php?page=affibloom-settings&tab=display&type=grid&affibloom_notice=reset',
				),
			),
			$answer->get_data()
		);
	}

	public function test_reset_puts_every_display_type_and_every_display_tab_key_back_to_the_defaults(): void {
		$this->controller()->reset_display( new WP_REST_Request( array( 'type' => 'single' ) ) );

		$this->assertSame( DisplaySettings::defaults()->to_array(), $this->display_store->get()->to_array() );
		$stored   = $this->settings->get()->to_array();
		$defaults = Settings::DEFAULTS;
		foreach ( array( 'disclosure_text', 'show_price', 'show_disclosure', 'show_disclosure_grid', 'show_disclosure_table', 'link_from_display_title', 'keep_site_stripe_ui', 'custom_css' ) as $key ) {
			$this->assertSame( $defaults[ $key ], $stored[ $key ], $key );
		}
	}

	public function test_reset_changes_no_other_setting(): void {
		$before = $this->settings->get()->to_array();

		$this->controller()->reset_display( new WP_REST_Request( array( 'type' => 'list' ) ) );

		$after   = $this->settings->get()->to_array();
		$changed = array_keys( array_filter( $before, static fn( $value, string $key ): bool => $value !== $after[ $key ], ARRAY_FILTER_USE_BOTH ) );
		sort( $changed );
		$this->assertSame( array( 'custom_css', 'disclosure_text', 'keep_site_stripe_ui', 'link_from_display_title', 'show_disclosure', 'show_disclosure_grid', 'show_disclosure_table', 'show_price' ), $changed );
		$this->assertSame( 'editor', $after['permission'] );
		$this->assertFalse( $after['nofollow'] );
	}

	public function test_apply_sets_one_switch_on_every_product_and_answers_how_many_hold_it(): void {
		$this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );
		$this->products->save( Product::draft( 'Two', AffiliateUrl::from_string( 'https://a.example/2' ), Settings::from_array( array() ) ) );

		$answer = $this->controller()->apply( new WP_REST_Request( array( 'key' => 'nofollow', 'value' => false ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'data' => array( 'updated' => 2 ) ), $answer->get_data() );
		$this->assertSame( array( 'nofollow' => false ), $this->products->flags_set );
		foreach ( $this->products->saved as $product ) {
			$this->assertFalse( $product->nofollow );
			$this->assertTrue( $product->new_tab );
		}
	}

	public function test_apply_pushes_link_cloaking_to_the_cloak_field(): void {
		$this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );

		$this->controller()->apply( new WP_REST_Request( array( 'key' => 'link_cloaking', 'value' => false ) ) );

		$this->assertSame( array( 'cloak' => false ), $this->products->flags_set );
	}

	public function test_apply_refuses_a_key_that_is_not_a_link_default_with_422_and_changes_nothing(): void {
		$this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );

		$answer = $this->controller()->apply( new WP_REST_Request( array( 'key' => 'allow_duplicates', 'value' => true ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_unknown_default', $answer->get_error_code() );
		$this->assertSame( 'This default cannot be applied to existing products.', $answer->get_error_message() );
		$this->assertSame( 422, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->flags_set );
	}
}
