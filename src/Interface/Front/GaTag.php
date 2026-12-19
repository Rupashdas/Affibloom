<?php
/**
 * Google Analytics on the site, when it is set and the visitor agrees.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Front;

use Affibloom\Domain\Analytics\GaSettings;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Module;

/**
 * Lasso loads Google Analytics itself (C3 R11; decision C6, built; Task C3C). Affibloom does too, but only for a visitor
 * who has agreed (1.1.1; WordPress.org guideline 7): with GA Click Tracking on and an ID, every page gets Affibloom's own
 * `assets/front/analytics.js` and the IDs with Pageview (`send_page_view`) and IP Anonymization (`anonymize_ip`). That
 * script asks the consent API for the visitor's answer on statistics cookies and loads Google's `gtag.js` only on a yes.
 * PHP prints nothing of Google's. Without the settings nothing is printed at all (AC3).
 */
final class GaTag implements Module {

	/** The script's handle. */
	public const HANDLE = 'affibloom-analytics';

	/** The consent API's own script (the WP Consent API plugin), which this one follows when it is there. */
	private const CONSENT_API = 'wp-consent-api';

	/**
	 * Builds the tag.
	 *
	 * @param string             $url      The plugin's address, with a trailing slash.
	 * @param string             $version  The plugin's version.
	 * @param string             $basename The plugin's basename, by which the consent API knows it.
	 * @param SettingsRepository $settings The site's settings.
	 */
	public function __construct( private string $url, private string $version, private string $basename, private SettingsRepository $settings ) {}

	/**
	 * Hooks into WordPress, after the consent API has registered its script.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 999 );
		add_filter( 'wp_consent_api_registered_' . $this->basename, '__return_true' );
	}

	/**
	 * Enqueues the consent gate and its settings when GA is set.
	 */
	public function enqueue(): void {
		$ga = GaSettings::of( $this->settings->get() );
		if ( ! $ga->clicks || ! ClickScript::tracking_allowed() ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			$this->url . 'assets/front/analytics.js',
			wp_script_is( self::CONSENT_API, 'registered' ) ? array( self::CONSENT_API ) : array(),
			$this->version,
			true
		);
		$settings = array(
			'ids'    => $ga->ids,
			'config' => array(
				'send_page_view' => $ga->pageview,
				'anonymize_ip'   => $ga->anonymize,
			),
		);
		wp_add_inline_script( self::HANDLE, 'window.affibloomAnalytics = ' . wp_json_encode( $settings ) . ';', 'before' );
	}
}
