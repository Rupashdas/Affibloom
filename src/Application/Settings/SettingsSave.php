<?php
/**
 * The one save of a Settings tab and of the Display screen.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Settings;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Domain\Display\DisplayType;
use InvalidArgumentException;

/**
 * What saving Settings does, in one place (Task AG46), for the screens' REST routes and for the abilities. Two modes:
 *
 * - **Off** (`$keep_missing` false), the screens': the form sends every field, so a checkbox missing from it is off, and
 *   the Display screen's element toggles and phone layout are replaced by what the form carries.
 * - **Keep** (`$keep_missing` true), the abilities': what is not sent is not changed. A switch not sent keeps its value,
 *   a key that is no field of the tab is refused and listed, only the elements named change, and the phone layout keeps
 *   its overrides and takes the ones sent.
 *
 * It never reads the current user: whether the caller may change `permission` and `delete_data_on_uninstall` comes in as
 * `$is_admin`.
 */
final class SettingsSave {

	/** The General keys only an administrator may change (F37 R34): who may use Affibloom, and whether deleting it removes its data. */
	public const ADMIN_ONLY = array( 'permission', 'delete_data_on_uninstall' );

	/** The tabs that also save the Product Data API card, with the geni.us switch. */
	private const AMAZON_TABS = array( 'amazon', 'setup_amazon' );

	/** The parts of one display type a save can carry. */
	private const DISPLAY_PARTS = array( 'theme', 'palette', 'elements', 'density', 'layout', 'columns' );

	/**
	 * Builds the save.
	 *
	 * @param SettingsService        $settings    Settings use cases.
	 * @param DisplaySettingsService $display     The Display screen's per-type model.
	 * @param CredentialsService     $credentials The Amazon tab's Product Data API card.
	 * @param GeniusCleanupService   $genius      The job "Keep Geni.us Formatting" queues and clears.
	 */
	public function __construct(
		private SettingsService $settings,
		private DisplaySettingsService $display,
		private CredentialsService $credentials,
		private GeniusCleanupService $genius
	) {}

	/**
	 * Saves one tab. Invalid values keep their old value and are named in `refused`. A caller who is not an
	 * administrator keeps `permission` and `delete_data_on_uninstall` as stored, silently (as the screen does; a caller
	 * that wants to say so, as `update-settings` does, checks before it calls). The Amazon tabs also save the Product
	 * Data API card (the stored values, or `$api`), validated when it is saved but not yet validated for the store.
	 *
	 * @param string                $tab          A key of SettingsService::fields().
	 * @param array<string, mixed>  $values       Setting => value (off mode: as posted).
	 * @param bool                  $keep_missing Keep mode: what is not sent is not changed; a key that is no field is refused.
	 * @param bool                  $is_admin     Whether the caller may change the admin-only keys.
	 * @param array<string, string> $api          The card's posted values by field name (off mode); keep mode keeps the stored Partner tag and Version when they are not given, and a blank Credential ID or Secret keeps the stored one.
	 * @return array{saved: list<string>, refused: list<string>, notice: string, unverified: string|null} `saved`: the keys sent that took effect (in off mode the checkboxes that were left out are off and are not listed); `refused`: keys that kept their value (keep mode: also keys that are no field of the tab); `notice`: the toast's code (Notice::text); `unverified`: `kept` or `refused` when the card's credentials could not be validated, else null.
	 * @throws InvalidArgumentException For an unknown tab.
	 */
	public function tab( string $tab, array $values, bool $keep_missing, bool $is_admin, array $api = array() ): array {
		$fields = $this->settings->fields()[ $tab ] ?? null;
		if ( null === $fields ) {
			throw new InvalidArgumentException( 'Unknown settings tab.' );
		}

		$unknown = array();
		if ( $keep_missing ) {
			foreach ( array_keys( $values ) as $key ) {
				if ( ! isset( $fields[ $key ] ) ) {
					$unknown[] = (string) $key;
					unset( $values[ $key ] );
				}
			}
		}
		$sent = array_keys( $values );
		if ( ! $is_admin ) {
			$stored = $this->settings->current();
			if ( $keep_missing ) {
				// Keeping what is not sent is what keeps them.
				$values = array_diff_key( $values, array_flip( self::ADMIN_ONLY ) );
				$sent   = array_values( array_diff( $sent, self::ADMIN_ONLY ) );
			} else {
				// A checkbox left out would be saved as off, so the stored values are put in, not the fields taken out.
				$values['permission']               = $stored->string( 'permission' );
				$values['delete_data_on_uninstall'] = $stored->bool( 'delete_data_on_uninstall' ) ? '1' : '';
				$sent                               = array_values( array_diff( $sent, self::ADMIN_ONLY ) );
			}
		}

		$keep_genius = $this->settings->current()->bool( 'keep_genius_formatting' );
		$refused     = $keep_missing ? $this->settings->import( $tab, $values ) : $this->settings->update_tab( $tab, $values );
		$this->announce( $tab );

		$unverified = null;
		if ( in_array( $tab, self::AMAZON_TABS, true ) ) {
			// Turned off: the job that re-saves geni.us products is queued; turned on: it is cleared (C1 R63).
			$this->genius->switched( $keep_genius, $this->settings->current()->bool( 'keep_genius_formatting' ) );
			if ( $keep_missing ) {
				// A save that sends no card keeps the stored one whole (the card's save would blank a Partner tag and Version it was not given).
				$stored_card = $this->credentials->stored();
				$api        += array(
					'partner_tag' => $stored_card->partner_tag,
					'version'     => $stored_card->version,
				);
			}
			// Saved after the tab, whose Default Tracking ID they are validated for.
			$unverified = $this->credentials->save( $api );
		}

		$refused = array_values( array_unique( array_merge( $refused, $unknown ) ) );
		if ( array() !== $refused ) {
			$notice = 'partly-saved';
		} elseif ( null !== $unverified ) {
			$notice = 'amazon-unverified-' . $unverified;
		} else {
			$notice = 'saved';
		}

		return array(
			'saved'      => array_values( array_diff( array_map( 'strval', $sent ), $refused ) ),
			'refused'    => $refused,
			'notice'     => $notice,
			'unverified' => $unverified,
		);
	}

	/**
	 * Puts the whole Display screen back to Lasso's factory defaults, as its Reset Settings does (Task AG47): every display
	 * type (theme, colours and labels, elements, density, layout) and the grid's column count, and every field of the
	 * display tab, which includes `show_disclosure`, a key the General tab shares. No other setting changes, and no
	 * `affibloom_settings_saved` hook fires (the screen's reset fires none).
	 */
	public function reset_display(): void {
		$this->display->reset();
		$this->settings->reset_tab( 'display' );
	}

	/**
	 * Saves one display type's configuration (the per-type half of the Display screen; the site-wide fields are the
	 * `display` tab, saved by tab()).
	 *
	 * @param string               $type                  `single`, `grid` or `list`.
	 * @param array<string, mixed> $values                Off mode: the form's `display[<type>]` array. Keep mode: any of `theme`, `columns`, `palette`, `elements` (element => bool), `density` and `layout` (`desktop`, `phone`).
	 * @param bool                 $keep_missing          Keep mode: only the elements named change, and the phone layout keeps its overrides and takes the ones sent.
	 * @param bool                 $clear_phone_overrides Keep mode: remove the phone overrides first ("Use desktop layout"); what is sent for `layout.phone` is then set.
	 * @param bool                 $announce              Whether to fire `affibloom_settings_saved` for `display` (the screen's route does it once, after both stores).
	 * @return array{saved: list<string>, refused: list<string>} `saved`: the parts sent that took effect; `refused`: the palette colours and labels that kept their value.
	 * @throws InvalidArgumentException For an unknown type.
	 */
	public function display( string $type, array $values, bool $keep_missing, bool $clear_phone_overrides, bool $announce = false ): array {
		$known = array_map( static fn( DisplayType $each ): string => $each->key(), DisplayType::all() );
		if ( ! in_array( $type, $known, true ) ) {
			throw new InvalidArgumentException( 'Unknown display type.' );
		}

		$input   = $keep_missing ? self::kept( $values, $clear_phone_overrides ) : $values;
		$refused = $this->display->update_type( DisplayType::from( $type ), $input );
		if ( $announce ) {
			$this->announce( 'display' );
		}

		$saved = array();
		foreach ( array_keys( $values ) as $part ) {
			if ( ! in_array( $part, self::DISPLAY_PARTS, true ) ) {
				continue;
			}
			if ( 'palette' === $part && is_array( $values['palette'] ) && array() !== $values['palette'] && array() === array_diff( array_keys( $values['palette'] ), $refused ) ) {
				continue;
			}
			$saved[] = (string) $part;
		}
		if ( $keep_missing && $clear_phone_overrides && ! in_array( 'layout', $saved, true ) ) {
			$saved[] = 'layout';
		}

		return array(
			'saved'   => $saved,
			'refused' => $refused,
		);
	}

	/**
	 * Tells site code a Settings tab was saved: `affibloom_settings_saved` with the tab and every setting as stored
	 * (Lasso's `lasso_after_saved_settings`, which gets its options). Values a save refused are their old ones.
	 *
	 * @param string $tab The tab saved.
	 */
	public function announce( string $tab ): void {
		do_action( 'affibloom_settings_saved', $tab, $this->settings->current()->to_array() );
	}

	/**
	 * A keep-mode display input in the shape DisplaySettingsService::update_type() takes: the elements named are merged
	 * (never the screen's "these toggles were on the form" marker), and the phone layout is merged, or cleared first.
	 *
	 * @param array<string, mixed> $values The keep-mode values.
	 * @param bool                 $clear  Whether to clear the phone overrides first.
	 * @return array<string, mixed>
	 */
	private static function kept( array $values, bool $clear ): array {
		$input = array_intersect_key( $values, array_flip( array( 'theme', 'columns', 'palette', 'density' ) ) );
		if ( isset( $values['elements'] ) && is_array( $values['elements'] ) ) {
			$input['elements_merge'] = $values['elements'];
		}
		$layout = isset( $values['layout'] ) && is_array( $values['layout'] ) ? $values['layout'] : array();
		if ( array() !== $layout || $clear ) {
			$input['layout'] = array(
				'desktop'     => isset( $layout['desktop'] ) && is_array( $layout['desktop'] ) ? $layout['desktop'] : array(),
				'phone'       => isset( $layout['phone'] ) && is_array( $layout['phone'] ) ? $layout['phone'] : array(),
				'phone_merge' => '1',
				'phone_clear' => $clear ? '1' : '',
			);
		}

		return $input;
	}
}
