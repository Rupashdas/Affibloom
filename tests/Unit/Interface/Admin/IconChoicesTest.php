<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

final class IconChoicesTest extends TestCase {
	private const BASEURL = 'http://volleyballvault.local/wp-content/uploads';
	private const BASEDIR = 'C:/site/wp-content/uploads';

	public function test_a_link_into_the_uploads_folder_is_its_file_there(): void {
		self::assertSame(
			'C:/site/wp-content/uploads/2023/04/youtube-icon.svg',
			IconChoices::upload_file( 'http://volleyballvault.local/wp-content/uploads/2023/04/youtube-icon.svg', self::BASEURL, self::BASEDIR )
		);
	}

	/** The admin may run on https while the uploads URL says http, or the other way round. */
	public function test_the_scheme_does_not_matter_and_a_query_is_dropped(): void {
		self::assertSame(
			'C:/site/wp-content/uploads/2023/06/amazon-icon.svg',
			IconChoices::upload_file( 'https://volleyballvault.local/wp-content/uploads/2023/06/amazon-icon.svg?v=2', self::BASEURL, self::BASEDIR )
		);
	}

	/** Another host, or a file outside uploads: Affibloom cannot tell, so it does not flag it. */
	public function test_a_link_outside_the_uploads_folder_has_no_file(): void {
		self::assertSame( '', IconChoices::upload_file( 'https://cdn.example.com/wp-content/uploads/a.svg', self::BASEURL, self::BASEDIR ) );
		self::assertSame( '', IconChoices::upload_file( 'http://volleyballvault.local/wp-content/themes/x/a.svg', self::BASEURL, self::BASEDIR ) );
		self::assertSame( '', IconChoices::upload_file( 'http://volleyballvault.local/wp-content/uploads-old/a.svg', self::BASEURL, self::BASEDIR ) );
	}

	/** The table builder's picker list: class, name, picture, missing, in the set's order; a missing file is flagged. */
	public function test_the_listing_shape(): void {
		$dir = sys_get_temp_dir() . '/affibloom-icons-' . uniqid();
		mkdir( $dir );
		touch( $dir . '/there.svg' );
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => self::BASEURL,
				'basedir' => $dir,
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'http://volleyballvault.local' . $path );
		Functions\when( 'wp_get_attachment_url' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( '' );

		$set   = new IconSet(
			array(
				Icon::imported( 'amazon-icon', '/wp-content/themes/x/amazon.svg', 0 ),
				new Icon( 'mine-icon', 'Mine', self::BASEURL . '/there.svg', 0, false ),
				new Icon( 'gone-icon', 'Gone', self::BASEURL . '/gone.svg', 0, false ),
			)
		);
		$store = new class( $set ) implements IconRepository {
			public function __construct( private IconSet $set ) {}
			public function load(): ?IconSet {
				return $this->set;
			}
			public function save( IconSet $set ): void {}
		};
		$site  = new class() implements SiteIcons {
			public function found(): array {
				return array();
			}
		};

		$list = ( new IconChoices( new IconService( $store, $site ) ) )->listing();
		unlink( $dir . '/there.svg' );
		rmdir( $dir );

		self::assertSame(
			array(
				array(
					'class'   => 'amazon-icon',
					'name'    => 'Amazon',
					'src'     => 'http://volleyballvault.local/wp-content/themes/x/amazon.svg',
					'missing' => false,
				),
				array(
					'class'   => 'mine-icon',
					'name'    => 'Mine',
					'src'     => self::BASEURL . '/there.svg',
					'missing' => false,
				),
				array(
					'class'   => 'gone-icon',
					'name'    => 'Gone',
					'src'     => self::BASEURL . '/gone.svg',
					'missing' => true,
				),
			),
			$list
		);
	}
}
