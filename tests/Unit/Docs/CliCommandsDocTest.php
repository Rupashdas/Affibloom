<?php
namespace Affibloom\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Phase A, Task AG1: the coverage manifest reads the WP-CLI commands from `docs/reviews/entry-points.md`, so a command
 * registered in `src/` and missing from that file would escape the "if Affibloom can do it, an agent can" check.
 */
final class CliCommandsDocTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../';

	public function test_entry_points_lists_exactly_the_registered_wp_cli_commands(): void {
		$registered = array();
		$files      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::ROOT . 'src', RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			preg_match_all( "/WP_CLI::add_command\\(\\s*'(affibloom[^']*)'/", (string) file_get_contents( $file->getPathname() ), $found );
			foreach ( $found[1] as $command ) {
				$registered[] = 'wp ' . $command;
			}
		}

		$doc = (string) file_get_contents( self::ROOT . 'docs/reviews/entry-points.md' );
		$this->assertSame( 1, preg_match( '/^## WP-CLI[^\n]*\n(.*?)(?=^## |\z)/ms', $doc, $section ), 'No WP-CLI section in entry-points.md' );
		preg_match_all( '/`(wp affibloom [a-z -]+)`/', $section[1], $listed );

		$registered = array_values( array_unique( $registered ) );
		$listed     = array_values( array_unique( $listed[1] ) );
		sort( $registered );
		sort( $listed );

		$this->assertNotSame( array(), $registered, 'No WP_CLI::add_command found in src/' );
		$this->assertSame( $registered, $listed, 'src/ WP_CLI::add_command calls and the WP-CLI section of docs/reviews/entry-points.md differ' );
	}
}
