<?php
/**
 * Plugin Name: Affibloom E2E stubs
 * Description: Test only: loads Affibloom's Amazon and link stubs. tests/E2E/global-setup.ts copies this file into
 * wp-content/mu-plugins of the site under test; it is never part of a release.
 *
 * @package Affibloom
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' === wp_get_environment_type() ) {
	foreach ( array( 'amazon-stub.php', 'link-stub.php' ) as $affibloom_e2e_stub ) {
		$affibloom_e2e_file = WP_PLUGIN_DIR . '/affibloom/tests/E2E/' . $affibloom_e2e_stub;
		if ( is_readable( $affibloom_e2e_file ) ) {
			require_once $affibloom_e2e_file;
		}
	}
}
