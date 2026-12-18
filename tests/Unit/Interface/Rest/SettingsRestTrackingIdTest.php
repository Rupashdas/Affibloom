<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Interface\Rest\SettingsRestController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG45: what POST /settings/tracking-id answers and stores, pinned before the ability set-default-tracking-id
 * (which shares SettingsService::set_tracking_id) was built. A refused ID is still a 200, with the failure flag set.
 */
final class SettingsRestTrackingIdTest extends TestCase {

	private InMemorySettingsRepository $settings;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		$this->settings = new InMemorySettingsRepository( array( 'tracking_id' => 'vbvault-20' ) );
	}

	/** @return array{data: array<string, mixed>} */
	private function save( string $id ): array {
		$unused     = static fn( string $class ): object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		$controller = new SettingsRestController(
			new LinkDefaultsService( new InMemoryProductRepository() ),
			new SettingsService( $this->settings ),
			$unused( DisplaySettingsService::class ),
			new CredentialsService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->settings ),
			$unused( GeniusCleanupService::class ),
			$unused( Template::class )
		);
		$answer     = $controller->save_tracking_id( new WP_REST_Request( array( 'tracking_id' => $id ) ) );

		$this->assertSame( 200, $answer->get_status() );

		return $answer->get_data();
	}

	public function test_a_valid_id_is_saved_alone(): void {
		$before = $this->settings->get()->to_array();

		$answer = $this->save( 'newtag-21' );

		$this->assertSame(
			array(
				'data' => array(
					'message' => 'Tracking ID Saved!',
					'failed'  => false,
					'refused' => array(),
				),
			),
			$answer
		);
		$this->assertSame( array_merge( $before, array( 'tracking_id' => 'newtag-21' ) ), $this->settings->get()->to_array(), 'Every other setting stays' );
	}

	public function test_outer_spaces_and_tags_are_removed_before_the_rule(): void {
		$this->assertFalse( $this->save( '  <b>my.tag_1-20</b> ' )['data']['failed'] );
		$this->assertSame( 'my.tag_1-20', $this->settings->get()->string( 'tracking_id' ) );
	}

	/** @return array<string, array{string}> */
	public static function refused(): array {
		return array(
			'empty'               => array( '' ),
			'spaces only'         => array( '   ' ),
			'no number'           => array( 'vbvault' ),
			'one digit'           => array( 'vbvault-2' ),
			'four digits'         => array( 'vbvault-2021' ),
			'inner space'         => array( 'vb vault-20' ),
			'a forbidden letter'  => array( 'vb$vault-20' ),
			'nothing before dash' => array( '-20' ),
		);
	}

	/** @dataProvider refused */
	public function test_a_refused_id_is_a_200_that_says_so_and_saves_nothing( string $id ): void {
		$before = $this->settings->get()->to_array();

		$answer = $this->save( $id );

		$this->assertSame(
			array(
				'data' => array(
					'message' => 'That was not a valid Tracking ID, so it was not saved.',
					'failed'  => true,
					'refused' => array(),
				),
			),
			$answer
		);
		$this->assertSame( $before, $this->settings->get()->to_array() );
	}
}
