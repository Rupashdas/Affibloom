import { chromium, type FullConfig } from '@playwright/test';
import { wp } from './utils';

// Logs in once and saves the cookies, so each test starts signed in.
export default async function globalSetup( config: FullConfig ) {
	// The test-only Amazon and link stubs load from a mu-plugin, so the plugin itself never loads test code. Installed
	// into the site under test on every run; it does nothing outside a local site.
	wp(
		'eval',
		'wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . "/affibloom/tests/E2E/mu/affibloom-e2e-stubs.php", WPMU_PLUGIN_DIR . "/affibloom-e2e-stubs.php" ) || WP_CLI::error( "The test stubs were not installed." );'
	);

	const baseURL = config.projects[ 0 ].use.baseURL as string;
	const user = process.env.WP_USER ?? 'vvadmin';
	const password = process.env.WP_PASSWORD ?? 'password';

	const browser = await chromium.launch();
	const page = await browser.newPage();
	await page.goto( `${ baseURL }/wp-login.php` );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', password );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
	await page.context().storageState( { path: 'tests/E2E/.auth/admin.json' } );
	await browser.close();
}
