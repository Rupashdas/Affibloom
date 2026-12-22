<?php
/**
 * Settings stored in one autoloaded option, read once per request.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\Settings\CustomCss;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Settings\SettingsRepository;
use RuntimeException;

/**
 * Settings stored in one autoloaded option, read once per request.
 */
final class OptionSettingsRepository implements SettingsRepository {

	public const OPTION = 'affibloom_settings';

	/**
	 * Settings that were removed, which schema steps take out of the stored option (2026-11-25): Commission Upgrades,
	 * Mobile Deep Linking and Send Readers to Their Local Store worked only through an external cloud service (deviation 52; decision
	 * B4 reversed; step 13); the others were read by nothing or did less than they said (deviation 168; step 14).
	 */
	public const RETIRED = array(
		'commission_upgrades',
		'mobile_deep_linking',
		'international_click',
		'no_feature_description',
		'restrict_prefix',
		'disable_amazon_notice',
		'disable_import_notice',
		'performance_mode',
		'show_disclosure_list',
		'force_change_from_link_details',
	);

	/**
	 * The Custom CSS setting Affibloom had until 1.1.1, now the site's own Additional CSS (move_custom_css()).
	 */
	private const CUSTOM_CSS = 'custom_css';

	/**
	 * Settings already read in this request.
	 *
	 * @var Settings|null
	 */
	private ?Settings $loaded = null;

	/**
	 * The current settings.
	 */
	public function get(): Settings {
		$this->loaded ??= Settings::from_array( (array) get_option( self::OPTION, array() ) );
		return $this->loaded;
	}

	/**
	 * Replaces the stored settings. Autoloaded, because every page with a box reads them.
	 *
	 * @param Settings $settings New settings.
	 */
	public function save( Settings $settings ): void {
		update_option( self::OPTION, $settings->to_array(), true );
		$this->loaded = $settings;
	}

	/**
	 * Moves a stored Custom CSS to the end of the active theme's Additional CSS (Appearance → Customize), once, and takes
	 * it out of the stored option, so a site keeps its styles now that Affibloom holds no CSS of its own. The text was
	 * cleaned when it was saved: no `<` can be in it.
	 *
	 * @throws RuntimeException When WordPress cannot save it; the setting stays stored and the step is tried again.
	 */
	public static function move_custom_css(): void {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! array_key_exists( self::CUSTOM_CSS, $stored ) ) {
			return;
		}
		$css  = is_string( $stored[ self::CUSTOM_CSS ] ) ? trim( CustomCss::clean( $stored[ self::CUSTOM_CSS ] ) ) : '';
		$site = wp_get_custom_css();
		if ( '' !== $css && ! str_contains( $site, $css ) ) {
			/*
			 * An upgrade step runs on whoever opens the admin first. For a user without unfiltered_html, WordPress's HTML
			 * filter would turn the `>` of a selector into `&gt;`, so it is set aside for this one save.
			 */
			kses_remove_filters();
			try {
				$saved = wp_update_custom_css_post( ltrim( $site . "\n\n" ) . "/* Moved from Affibloom's Custom CSS setting. */\n" . $css );
			} finally {
				kses_init();
			}
			if ( is_wp_error( $saved ) ) {
				$failure = new RuntimeException( esc_html( $saved->get_error_message() ) );
				throw $failure;
			}
		}
		unset( $stored[ self::CUSTOM_CSS ] );
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Takes the retired keys out of the stored option, leaving every other stored value as it is. Writes nothing when
	 * none is stored. Settings already drops unknown keys when it reads, so this only tidies what a site keeps.
	 */
	public static function remove_retired(): void {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$kept = array_diff_key( $stored, array_flip( self::RETIRED ) );
		if ( count( $kept ) !== count( $stored ) ) {
			update_option( self::OPTION, $kept, true );
		}
	}
}
