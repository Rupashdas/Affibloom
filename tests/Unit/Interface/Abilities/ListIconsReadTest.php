<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Interface\Abilities\Definitions\SettingsAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Batch A.7 fix round 1: list-icons is a read. On a site that has never stored its icon set, it answers the icons the
 * site's CSS defines and stores nothing (the Display tab keeps storing them on its first read).
 */
final class ListIconsReadTest extends TestCase {

	public function test_it_answers_the_defaults_and_writes_nothing_on_a_site_with_no_stored_set(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option' ) as $function ) {
			Functions\expect( $function )->never();
		}
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => 'http://site.local/wp-content/uploads',
				'basedir' => sys_get_temp_dir(),
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'http://site.local' . $path );
		$repo    = new class() implements IconRepository {
			public int $saves = 0;
			public function load(): ?IconSet {
				return null;
			}
			public function save( IconSet $set ): void {
				++$this->saves;
			}
		};
		$site    = new class() implements SiteIcons {
			public function found(): array {
				return array( Icon::imported( 'medal-icon', '/m.svg', 0 ) );
			}
		};
		$icons   = new IconChoices( new IconService( $repo, $site ) );
		$throw   = static function (): never {
			throw new LogicException( 'not in this test' );
		};
		$all     = ( new SettingsAbilities( $throw, $throw, $throw, static fn() => $icons, $throw, $throw, $throw ) )->abilities();
		$ability = null;
		foreach ( $all as $one ) {
			if ( 'affibloom/list-icons' === $one->name ) {
				$ability = $one;
			}
		}
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		$answer = ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'medal-icon', $answer['icons'][0]['class'] );
		$this->assertSame( 'http://site.local/m.svg', $answer['icons'][0]['src'] );
		$this->assertSame( 0, $repo->saves );
	}
}
