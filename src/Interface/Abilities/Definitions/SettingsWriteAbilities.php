<?php
/**
 * The abilities that save settings.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsSave;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Display\Density;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Display\Elements;
use Affibloom\Domain\Display\Layout;
use Affibloom\Domain\Display\Palette;
use Affibloom\Domain\Display\Theme;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\Settings\Permission;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Closure;
use InvalidArgumentException;
use WP_Error;

/**
 * Saving the Settings screens (Phase A design 5.8; Task AG46): `update-settings` is a Settings tab's Save Changes and
 * `update-display-settings` is the Display screen's Save for one display type. Both go through `SettingsSave` in keep
 * mode, so what the call does not send is not changed (the screens post every field, so a checkbox left out there is off).
 * The Amazon credentials are not settings of a tab: the Secret and the Credential ID are never input here (they are
 * `validate-amazon-credentials`'s), and no answer, error or description holds them.
 *
 * Task AG47 adds `reset-display-settings` (the Display screen's Reset Settings) and `apply-link-default-to-all` (Lasso's
 * "Update Link Settings": one link switch set on every product), both destructive and needing `confirm: true`.
 *
 * Task AG49 adds `rebuild-link-index` (Rebuild Database for every post in the background, or one post now as
 * `wp affibloom links rebuild --post` does, with a dry run for one post that only reads).
 */
final class SettingsWriteAbilities implements AbilityDefinitions {

	/** The tabs `update-settings` saves: the Settings screens' own, and the Logs page's `logs` and the Extension's `import` (the wizard's `setup_*` tabs repeat keys of general, display and amazon). */
	private const TABS = array( 'general', 'display', 'amazon', 'logs', 'import' );

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): SettingsSave        $save          Builds the one save of the Settings tabs and the Display screen when an ability runs.
	 * @param Closure(): SettingsService     $settings      Builds the settings service (the stored values a confirmation compares with) when an ability runs.
	 * @param Closure(): LinkDefaultsService $link_defaults Builds the service that pushes a link default to every product when an ability runs.
	 * @param Closure(): LinkIndexRebuild    $link_index    Builds the link index rebuild when an ability runs.
	 */
	public function __construct( private Closure $save, private Closure $settings, private Closure $link_defaults, private Closure $link_index ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->update_settings(), $this->update_display_settings(), $this->reset_display_settings(), $this->apply_link_default_to_all(), $this->rebuild_link_index() );
	}

	/**
	 * The update-settings ability.
	 */
	private function update_settings(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/update-settings',
			__( 'Change the Affibloom settings', 'affibloom' ),
			__( 'Saves some of the settings of one Settings tab (general, display, amazon, logs or import), as that tab\'s Save Changes does (logs and import are the hidden Logs page\'s switch and the Extension API\'s keys, saved as they are there), but changes only what you send: a switch, a text or a list that is left out keeps its value (the screen posts every field, so a switch it leaves out is turned off; here it is not). Send tab and values, an object of setting => value; read the names, types, allowed values and ranges with get-settings first. A switch is on for true, 1, "1", "on", "true" or "yes" and off for any other value; a list (tracking IDs, post types and the like) is the whole list, and replaces the saved one. Each value is cleaned and checked by the same rules as the screen: a value that is not valid keeps its old value and its key is in refused. A key that is not a setting of that tab is not saved either and is also in refused, nothing else is lost, and everything valid is saved; saved lists the keys sent that were saved, and a key sent with its stored value is in saved. The display tab holds only the site-wide Display settings (disclosure text, Show Price and the like); how each display type looks is update-display-settings. The logs tab is one switch, enable_logs (Enable Logs: whether Affibloom writes its log files; the agent log is written either way). The import tab holds three keys no Settings screen shows, saved as the Extension API\'s save_settings saves them: tracking_id_blacklist (a list of Amazon tracking IDs of the form shop-20, sorted, each once, and one invalid ID refuses the whole list; the link rewriter replaces these IDs, and an ID taken off the amazon tab\'s whitelist is added here), default_thumbnail (a web address, or an empty string for Affibloom\'s own picture; the picture a box shows for a product that has none) and education_hidden (the Opportunities intro boxes closed for good, a list of links, domains and content; a name that is not one of the three refuses the list, and an empty list brings every box back). Neither tab needs confirm or the administrator right. The setup wizard\'s own tabs (setup_display, setup_amazon, setup_analytics) are not offered: each repeats keys of the general, display and amazon tabs. The Amazon credentials (Credential ID, Secret, Partner tag, Version) are not settings of any tab: send them with validate-amazon-credentials, and a key such as secret here is refused and its value is not read. Two keys of the general tab, permission (who may use Affibloom) and delete_data_on_uninstall, are the administrators\' to change: a caller who does not hold manage_options and names either of them, even with the stored value, is refused with 403 affibloom_admin_only and nothing is saved. An administrator who changes either to a value that differs from the stored one needs the user\'s agreement: without confirm: true the call is refused with 400 affibloom_confirm_required and nothing is saved, and data.would_change lists each change as key, from and to; send confirm: true as the first sentence says. Sending the stored value needs no confirm. Saving also does what the screen\'s save does: a change of scan_post_types or scan_custom_fields starts a background rebuild of the link index; a change of link_prefix keeps the addresses under the old prefix answering; Click Tracking needs a Google Analytics ID, and Pageview and IP Anonymization need Click Tracking, or they are saved off; removing a tracking ID from the whitelist adds it to the blacklist; turning keep_genius_formatting off queues the job that re-saves geni.us products, and on clears it; and the affibloom_settings_saved action fires once for site code. On the amazon tab it also does what the screen\'s save does with the stored credentials, and so can reach Amazon: when they are saved but not validated for the Default Tracking ID\'s store (after a change of default_country, for one), it asks Amazon for an access token (not a catalogue request, so no quota is spent). Valid credentials are then validated, and credentials Amazon refuses are kept and marked refused, as the screen does; amazon_unverified in the answer says it (refused, or kept when Amazon was unavailable), and is left out otherwise. The settings themselves are saved either way; the stored credentials are never changed by the values you send. Because it can reach Amazon it counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds); a call refused for a missing confirm does not count. A repeat of the same call changes nothing more. A missing tab or values, a tab that is not one of the five, an empty values, a text over 20,000 characters (custom_css: 100,000, as the screen has no limit on it), a list over 200 items or an item over 200 characters, more than 40 keys, a key of the call itself that is not tab, values or confirm, or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, false, true, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'tab'     => array(
						'type'        => 'string',
						'enum'        => self::TABS,
						'description' => __( 'The Settings tab to save: general, display, amazon, or the hidden logs (enable_logs) and import (tracking_id_blacklist, default_thumbnail, education_hidden).', 'affibloom' ),
					),
					'values'  => array(
						'type'                 => 'object',
						'minProperties'        => 1,
						'maxProperties'        => 40,
						'properties'           => array(
							// The screen puts no limit on Custom CSS, and a site's own stylesheet can be longer than the 20,000 of the others.
							'custom_css' => array(
								'type'      => 'string',
								'maxLength' => 100000,
							),
						),
						'additionalProperties' => array(
							'type'      => array( 'boolean', 'integer', 'string', 'array' ),
							'maxLength' => 20000,
							'maxItems'  => 200,
							'items'     => array(
								'type'      => 'string',
								'maxLength' => 200,
							),
						),
						'description'          => __( 'Setting => value, only the settings to change (names from get-settings). A key that is not a setting of the tab is refused. A text is at most 20,000 characters (custom_css 100,000), a list at most 200 items of at most 200 characters.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'tab', 'values' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'saved'             => array(
						'type'        => 'array',
						'items'       => $text,
						'description' => __( 'The keys sent that were saved.', 'affibloom' ),
					),
					'refused'           => array(
						'type'        => 'array',
						'items'       => $text,
						'description' => __( 'The keys that kept their value: not valid, or not a setting of the tab.', 'affibloom' ),
					),
					'amazon_unverified' => array(
						'type'        => 'string',
						'enum'        => array( 'kept', 'refused' ),
						'description' => __( 'Only on the amazon tab, when the stored credentials could not be validated: kept (Amazon was unavailable) or refused (Amazon refused them).', 'affibloom' ),
					),
				),
				'required'   => array( 'saved', 'refused' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$tab    = is_string( $input['tab'] ?? null ) ? $input['tab'] : '';
				$values = is_array( $input['values'] ?? null ) ? $input['values'] : array();
				// Also checked here, because a call with confirm: true never meets the check.
				self::admin_only( $tab, $values );
				$saved  = ( $this->save )()->tab( $tab, $values, true, true );
				$answer = array(
					'saved'   => $saved['saved'],
					'refused' => $saved['refused'],
				);
				if ( null !== $saved['unverified'] ) {
					$answer['amazon_unverified'] = $saved['unverified'];
				}

				return $answer;
			},
			array( 'rest:POST /settings/tabs/(?P<tab>[a-z_]+)', 'ext:Api::save_settings' ),
			array(),
			Confirm::When,
			function ( array $input ): array {
				$tab    = is_string( $input['tab'] ?? null ) ? $input['tab'] : '';
				$values = is_array( $input['values'] ?? null ) ? $input['values'] : array();
				// Before anything is read: whoever may not change these keys is told so, not asked to confirm.
				self::admin_only( $tab, $values );

				return 'general' === $tab ? $this->changes( $values ) : array();
			},
			'would_change',
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The update-display-settings ability.
	 */
	private function update_display_settings(): Ability {
		$text    = array( 'type' => 'string' );
		$colours = array();
		foreach ( Palette::COLOR_KEYS as $key ) {
			$colours[ $key ] = array(
				'type'      => 'string',
				'maxLength' => 64,
			);
		}
		foreach ( Palette::TEXT_KEYS as $key ) {
			$colours[ $key ] = array(
				'type'      => 'string',
				'maxLength' => 500,
			);
		}
		$elements = array();
		foreach ( Elements::KEYS as $key ) {
			$elements[ $key ] = array( 'type' => 'boolean' );
		}
		$density = array();
		foreach ( Density::LIMITS as $key => $limit ) {
			$density[ $key ] = array(
				'type'    => 'integer',
				'minimum' => $limit['min'],
				'maximum' => $limit['max'],
			);
		}
		foreach ( Density::LINE_KEYS as $key ) {
			$density[ $key ] = array(
				'type' => 'integer',
				'enum' => Density::LINE_OPTIONS,
			);
		}
		$desktop = array();
		foreach ( Layout::OPTIONS as $key => $options ) {
			$desktop[ $key ] = array(
				'type' => 'string',
				'enum' => $options,
			);
		}
		$phone = array_intersect_key( $desktop, array_flip( Layout::PHONE_KEYS ) );

		$values = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'maxProperties'        => 6,
			'description'          => __( 'The parts of the type to change; a part left out keeps what is saved.', 'affibloom' ),
			'properties'           => array(
				'theme'    => array(
					'type' => 'string',
					'enum' => Theme::NAMES,
				),
				'columns'  => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => DisplaySettings::MAX_COLUMNS,
					'description' => __( 'The grid\'s column count, one for every grid on the site.', 'affibloom' ),
				),
				'palette'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'maxProperties'        => count( $colours ),
					'properties'           => $colours,
					'description'          => __( 'Colours (hex, rgb(), hsl() or a colour name) and the button and badge labels; one left out keeps its value.', 'affibloom' ),
				),
				'elements' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'maxProperties'        => count( $elements ),
					'properties'           => $elements,
					'description'          => __( 'Which parts of the box show; a part left out keeps what is saved.', 'affibloom' ),
				),
				'density'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'maxProperties'        => 2,
					'properties'           => array(
						'preset' => array(
							'type' => 'string',
							'enum' => array_keys( Density::PRESETS ),
						),
						'values' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'maxProperties'        => count( $density ),
							'properties'           => $density,
						),
					),
				),
				'layout'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'maxProperties'        => 2,
					'properties'           => array(
						'desktop' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'maxProperties'        => count( $desktop ),
							'properties'           => $desktop,
						),
						'phone'   => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'maxProperties'        => count( $phone ),
							'properties'           => $phone,
							'description'          => __( 'Phone overrides; these are set on top of the saved ones (use clear_phone_overrides to remove those first).', 'affibloom' ),
						),
					),
				),
			),
		);

		return new Ability(
			'affibloom/update-display-settings',
			__( 'Change how one display type looks', 'affibloom' ),
			__( 'Saves some of how one display type (single, grid or list) looks, as the Save of Settings → Display does for that type, but changes only what you send. Send type and values, an object of any of theme (one of the eight themes), columns (1 to 3, the grid\'s column count, saved for the whole site whichever type is sent), palette (colours and the button and badge labels, each key on its own), elements (element => true or false), density (a preset, and values for single measures) and layout (desktop values, and phone overrides). Everything left out is kept: the screen posts the whole form, so an element its form leaves out is hidden and the phone layout is replaced by what the form carries; here an element you do not name keeps its state (naming price also stops it following Show Price, as saving the screen does), and the phone overrides you send are set on top of the saved ones. clear_phone_overrides true removes the saved phone overrides first ("Use desktop layout"), and then sets the ones sent in layout.phone, if any; with it you may send no values. Send values with something in it, or clear_phone_overrides true; neither is a 400 affibloom_invalid_input. A density preset sets every density value to the preset\'s first, and the values you send then change single ones; without a preset only the values sent change. The shape of layout here is the shape preview-display takes (desktop and phone), not as get-display-settings answers it (mobile); a phone orientation for a grid is ignored, as the screen ignores it, and a desktop layout value is kept in line with the others as the screen keeps it (the grid stays stacked, and an image position fits the orientation). A colour that is not a hex, rgb(), hsl() or colour name keeps its old value and its key is in refused (only the palette can be refused: every other value is checked by the call\'s schema). saved lists the parts of values that were saved (a palette whose every key was refused is not in it), and layout when clear_phone_overrides was true. The site-wide Display fields (disclosure_text, show_price, show_disclosure_grid and the like, custom_css) are not saved here: they are the display tab of update-settings. The affibloom_settings_saved action fires for the display tab. Read the current values with get-display-settings and try a change first with preview-display, but note that preview-display replaces the saved phone overrides with the layout.phone you send, while this call merges them with the saved ones: to preview what this call would save, send the saved phone overrides (get-display-settings\'s layout.mobile) in layout.phone too. A repeat of the same call changes nothing more. A missing type, an unknown key, a type that is not single, grid or list, or a value of the wrong type or outside its range is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'type'                  => array(
						'type'        => 'string',
						'enum'        => array( DisplayType::SINGLE, DisplayType::GRID, DisplayType::LIST ),
						'description' => __( 'The display type to change.', 'affibloom' ),
					),
					'values'                => $values,
					'clear_phone_overrides' => array(
						'type'        => 'boolean',
						'description' => __( 'Remove the saved phone overrides first, so phones follow the desktop layout; layout.phone is then set on top of nothing.', 'affibloom' ),
					),
				),
				'required'             => array( 'type' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'saved'   => array(
						'type'        => 'array',
						'items'       => $text,
						'description' => __( 'The parts of values that were saved.', 'affibloom' ),
					),
					'refused' => array(
						'type'        => 'array',
						'items'       => $text,
						'description' => __( 'The palette keys that kept their value because it was not a valid colour or label.', 'affibloom' ),
					),
				),
				'required'   => array( 'saved', 'refused' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$values = is_array( $input['values'] ?? null ) ? $input['values'] : array();
				$clear  = true === ( $input['clear_phone_overrides'] ?? false );
				if ( array() === $values && ! $clear ) {
					throw Errors::invalid_input( __( 'Send values with something in it, or clear_phone_overrides: true.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return ( $this->save )()->display( is_string( $input['type'] ?? null ) ? $input['type'] : '', $values, true, $clear, true );
			},
			array( 'rest:POST /settings/display', 'ext:Api::save_display' )
		);
	}

	/**
	 * The reset-display-settings ability.
	 */
	private function reset_display_settings(): Ability {
		return new Ability(
			'affibloom/reset-display-settings',
			__( 'Reset the Display settings', 'affibloom' ),
			__( 'Puts the whole Display screen back to its factory defaults, as Settings → Display\'s Reset Settings does, and answers reset: true. It resets every display type (single, grid and list: theme, colours and button and badge labels, elements, density and layout, the phone overrides included), the grid\'s column count (back to 3), and every field of the display tab: disclosure_text, show_price, show_disclosure, show_disclosure_grid, show_disclosure_table, link_from_display_title, keep_site_stripe_ui and custom_css. show_disclosure is also the General tab\'s Show Disclosure link default (one setting, shared by both tabs), so it is reset there too. Every other setting is left as it is (the rest of the General tab, the amazon tab, the credentials, the products and their own switches); the affibloom_settings_saved action does not fire, as it does not for the screen\'s reset. This overwrites what the person chose, so without confirm: true the call is refused with 400 affibloom_confirm_required and nothing is changed. There is no dry run. A repeat of the same call changes nothing more. A key of the call itself that is not confirm, or a value of the wrong type, is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'confirm' => Schemas::confirm(),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'reset' => array(
						'type'        => 'boolean',
						'description' => __( 'Always true: the Display settings are back to their factory defaults.', 'affibloom' ),
					),
				),
				'required'   => array( 'reset' ),
			),
			Permissions::settings(),
			function (): array {
				( $this->save )()->reset_display();

				return array( 'reset' => true );
			},
			array( 'rest:POST /settings/display/reset' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The apply-link-default-to-all ability.
	 */
	private function apply_link_default_to_all(): Ability {
		$count = static fn( string $description ): array => array(
			'type'        => 'integer',
			'description' => $description,
		);

		return new Ability(
			'affibloom/apply-link-default-to-all',
			__( 'Set a link default on every product', 'affibloom' ),
			__( 'Sets one link switch on every product at once, as the Update Link Settings dialog of Settings → General does, and answers updated. key is one of new_tab, nofollow, sponsored, show_disclosure, link_cloaking and detect_opportunities, and on is true or false. It writes every product of any status (published, draft, in the trash or retired), and adds the switch where a product has none; link_cloaking sets the product\'s own cloak flag (Amazon products included) and detect_opportunities its own switch. Nothing else on a product changes, its modified date included, and the site-wide default in Settings is not changed (that is update-settings with tab general). updated is how many products hold the value afterwards, as POST /settings/link-defaults/apply answers it: every product, those that already held it too. This overwrites what each product had, so without confirm: true the call is refused with 400 affibloom_confirm_required and nothing is changed; data.would_update says how many products it would change (the ones that do not hold the value now), to put to the user, and you repeat the call with confirm: true as the first sentence says. Send dry_run: true to see that count without writing anything: it answers dry_run: true and would_update, needs no confirm, and the dry run wins when confirm: true is sent with it. A repeat of the same call changes nothing more. A key that is not one of the six, a missing key or on, an unknown key of the call itself or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'key'     => array(
						'type'        => 'string',
						'enum'        => LinkDefaultsService::KEYS,
						'description' => __( 'The link switch to set on every product.', 'affibloom' ),
					),
					'on'      => array(
						'type'        => 'boolean',
						'description' => __( 'The value to set: true for on, false for off.', 'affibloom' ),
					),
					'dry_run' => Schemas::dry_run(),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'key', 'on' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'updated'      => $count( __( 'How many products hold the value afterwards (every product, those that already held it too). Not in a dry run.', 'affibloom' ) ),
					'would_update' => $count( __( 'A dry run only: how many products would change (those that do not hold the value now).', 'affibloom' ) ),
					'dry_run'      => array(
						'type'        => 'boolean',
						'description' => __( 'True for a dry run, which writes nothing.', 'affibloom' ),
					),
				),
			),
			Permissions::settings(),
			function ( array $input ): array {
				try {
					$updated = ( $this->link_defaults )()->apply_to_all( self::default_key( $input ), true === ( $input['on'] ?? null ) );
				} catch ( InvalidArgumentException $e ) {
					throw self::unknown_default( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array( 'updated' => $updated );
			},
			array( 'rest:POST /settings/link-defaults/apply' ),
			array(),
			Confirm::Always,
			null,
			'would_remove',
			function ( array $input ): array {
				// Only reads: a count of the products the write would change, never the write.
				try {
					$would = ( $this->link_defaults )()->count_affected( self::default_key( $input ), true === ( $input['on'] ?? null ) );
				} catch ( InvalidArgumentException $e ) {
					throw self::unknown_default( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array( 'would_update' => $would );
			},
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The rebuild-link-index ability.
	 */
	private function rebuild_link_index(): Ability {
		$count   = static fn( string $description ): array => array(
			'type'        => 'integer',
			'description' => $description,
		);
		$figures = array(
			'type'       => 'object',
			'properties' => array(
				'hosts'    => $count( __( '1 when the post is indexed, 0 when it is not indexed, such as a post of a type that is not scanned.', 'affibloom' ) ),
				'links'    => $count( __( 'Links and displays found in the post.', 'affibloom' ) ),
				'tied'     => $count( __( 'Of them, the ones tied to a product.', 'affibloom' ) ),
				'products' => $count( __( 'The distinct products they are tied to.', 'affibloom' ) ),
				'by_type'  => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'integer' ),
					'description'          => __( 'Links by type (product, internal, external, sitestripe and the like); a type with none is left out.', 'affibloom' ),
				),
			),
			'required'   => array( 'hosts', 'links', 'tied', 'products', 'by_type' ),
		);

		return new Ability(
			'affibloom/rebuild-link-index',
			__( 'Rebuild the link index', 'affibloom' ),
			__( 'Rebuilds the link index, the table of every link and display Affibloom found in posts, as Settings, General, Rebuild Database does for the whole site and wp affibloom links rebuild does for all posts or one. scope all starts a rebuild of every indexed post in the background, as Rebuild Database does, and answers started: true at once: nothing is indexed when the call answers. The posts are indexed in batches by WP-Cron, so the index fills over the next minutes (follow it with get-link-index-status); it is refused with 409 affibloom_rebuild_running, in the words "A rebuild is already running.", while a rebuild is running, one the site started included, and nothing changes. scope post indexes one post now, in this call, as wp affibloom links rebuild --post does, and needs post_id: it stores the post\'s links in place of its old ones (a post that is not indexed, such as one of a post type that is not scanned, loses its stored links), never changes the post itself, and answers indexed, the post\'s figures: hosts (1, or 0 when the post is not indexed), links, tied (the links tied to a product), products (the distinct products tied) and by_type (links by type). It works while a background rebuild runs and does not touch that run. dry_run: true with scope post shows the same figures without writing: it answers dry_run: true and would_index, and stores no link, removes none (not even for a post that is not indexed), fires no affibloom_link_index_indexed action and starts nothing; it needs no confirm (the call needs none, a dry run or not). dry_run with scope all is refused with 422 affibloom_dry_run_needs_post, because only one post can be previewed; nothing is started. Send post_id only with scope post, and always with it: post_id with scope all, or scope post without post_id, is 400 affibloom_invalid_input and nothing is done. It needs the settings right, and with scope post also the right to edit that post: a post that does not exist, or that you may not edit, is a 403, even for a dry run. The call itself asks no outside site and spends no Amazon quota, so it is not counted in the 30 outside calls a minute and is never refused at the quota reserve. Indexing a post fires affibloom_link_index_indexed, as saving the post does: its links may be recorded for Auto-Detect, which may then make products in the background, and Amazon tracking IDs may be learned into the whitelist. A dry run fires nothing. A repeat of scope post stores the same links. A missing scope, a scope that is not all or post, a post_id that is not a whole number from 1, or a key of the call itself that is not scope, post_id or dry_run (confirm included: the schema has none) is core\'s 400 ability_invalid_input.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'scope'   => array(
						'type'        => 'string',
						'enum'        => array( 'all', 'post' ),
						'description' => __( 'all starts a background rebuild of every indexed post; post indexes the one post post_id names, now.', 'affibloom' ),
					),
					'post_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The post to index. Send it with scope post, and only with it.', 'affibloom' ),
					),
					'dry_run' => Schemas::dry_run(),
				),
				'required'             => array( 'scope' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'started'     => array(
						'type'        => 'boolean',
						'description' => __( 'scope all only: always true, the background rebuild is queued and has not indexed anything yet.', 'affibloom' ),
					),
					'indexed'     => $figures + array( 'description' => __( 'scope post only: what indexing the post stored.', 'affibloom' ) ),
					'would_index' => $figures + array( 'description' => __( 'A dry run only: what indexing the post would store; nothing was written.', 'affibloom' ) ),
					'dry_run'     => array(
						'type'        => 'boolean',
						'description' => __( 'True for a dry run, which writes nothing.', 'affibloom' ),
					),
				),
			),
			static function ( array $input ): bool {
				if ( ! Permissions::settings()( $input ) ) {
					return false;
				}
				$post = self::rebuild_post_id( $input['post_id'] ?? null );
				// Whoever names a post to index must be able to edit it, as for every ability that acts on a post. A call that names its post wrongly names none to check and does nothing: the ability answers 400.
				return 'post' !== ( $input['scope'] ?? null ) || $post < 1 || current_user_can( 'edit_post', $post );
			},
			function ( array $input ): array {
				$post    = self::rebuild_post( $input );
				$rebuild = ( $this->link_index )();
				if ( 0 === $post ) {
					if ( ! $rebuild->start() ) {
						throw Errors::rebuild_running();
					}

					return array( 'started' => true );
				}

				return array( 'indexed' => self::index_figures( $rebuild->run_inline( $post ) ) );
			},
			array( 'rest:POST /link-index/rebuild', 'cli:wp affibloom links', 'cron:affibloom_link_index_start', 'cron:affibloom_link_index_batch' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			function ( array $input ): array {
				// Only reads: the post's links as the indexer finds them, never a write, a removal or the rebuild itself.
				$post = self::rebuild_post( $input );
				if ( 0 === $post ) {
					throw Errors::dry_run_needs_post();
				}

				return array( 'would_index' => self::index_figures( ( $this->link_index )()->preview_post( $post ) ) );
			}
		);
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factories build the AbilityFailure the tag names.
	/**
	 * The post a rebuild-link-index call names: 0 for scope all, or the post for scope post. The exactly-one rules are checked
	 * here, not by the schema (an object with a dependency would be outside core's JSON Schema subset).
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @throws AbilityFailure With 400 when post_id is sent with scope all, scope post comes without a post_id, or the scope is none of the two.
	 */
	private static function rebuild_post( array $input ): int {
		$scope = $input['scope'] ?? null;
		$post  = self::rebuild_post_id( $input['post_id'] ?? null );
		if ( 'all' === $scope && ! array_key_exists( 'post_id', $input ) ) {
			return 0;
		}
		if ( 'post' === $scope && $post > 0 ) {
			return $post;
		}

		throw Errors::invalid_input( __( 'Send scope "post" with a post_id (a whole number from 1) to index one post, or scope "all" with no post_id to rebuild every post.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	/**
	 * A post_id as a post number: a whole number, or a string of digits (core does not cast), else 0.
	 *
	 * @param mixed $post What the agent sent.
	 */
	private static function rebuild_post_id( $post ): int {
		if ( is_string( $post ) && ctype_digit( $post ) ) {
			$post = (int) $post;
		}

		return is_int( $post ) && $post > 0 ? $post : 0;
	}

	/**
	 * The figures of a rebuild as the ability answers them.
	 *
	 * @param LinkIndexStats $stats What was found.
	 * @return array{hosts: int, links: int, tied: int, products: int, by_type: array<array-key, mixed>|\stdClass}
	 */
	private static function index_figures( LinkIndexStats $stats ): array {
		return array(
			'hosts'    => $stats->hosts,
			'links'    => $stats->links,
			'tied'     => $stats->tied,
			'products' => $stats->products,
			'by_type'  => Schemas::map( $stats->by_type ),
		);
	}

	/**
	 * The `key` an ability was sent, as a string.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	private static function default_key( array $input ): string {
		return is_string( $input['key'] ?? null ) ? $input['key'] : '';
	}

	/**
	 * The refusal for a key that is not a link default, as POST /settings/link-defaults/apply answers it (the schema's enum
	 * stops it first; this is for a caller that skipped the schema).
	 *
	 * @param InvalidArgumentException $e What the service threw.
	 */
	private static function unknown_default( InvalidArgumentException $e ): AbilityFailure {
		// The code and words, written as a `new WP_Error(` line (which keeps the code out of the stored names).
		$error = new WP_Error( 'affibloom_unknown_default', $e->getMessage(), array( 'status' => 422 ) );

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 422 );
	}

	/**
	 * Refuses a caller who may not change the admin-only keys of the general tab and names one: 403 `affibloom_admin_only`
	 * (the screen silently keeps them; an agent is told). Any call that names them is refused, even with the stored value.
	 *
	 * @param string               $tab    The tab.
	 * @param array<string, mixed> $values The values sent.
	 * @throws AbilityFailure When the caller does not hold `manage_options` and names `permission` or `delete_data_on_uninstall`.
	 */
	private static function admin_only( string $tab, array $values ): void {
		if ( 'general' !== $tab || current_user_can( 'manage_options' ) ) {
			return;
		}
		$named = array_values( array_intersect( SettingsSave::ADMIN_ONLY, array_map( 'strval', array_keys( $values ) ) ) );
		if ( array() === $named ) {
			return;
		}

		// The code and words, written as a `new WP_Error(` line (which keeps the code out of the stored names).
		$error = new WP_Error(
			'affibloom_admin_only',
			__( 'Only an administrator (the manage_options right) may change who can use Affibloom (permission) or whether deleting Affibloom removes its data (delete_data_on_uninstall). Nothing was saved. Leave these keys out, or ask an administrator.', 'affibloom' ),
			array( 'status' => 403 )
		);

		throw new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 403, array( 'keys' => $named ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}

	/**
	 * The admin-only keys the call would change to another value than the stored one, as `would_change` lists them. A value
	 * the save would refuse changes nothing, so it is not listed.
	 *
	 * @param array<string, mixed> $values The values sent.
	 * @return list<array{key: string, from: string|bool, to: string|bool}>
	 */
	private function changes( array $values ): array {
		$stored  = ( $this->settings )()->current();
		$changes = array();
		if ( array_key_exists( 'permission', $values ) && is_string( $values['permission'] ) && null !== Permission::tryFrom( $values['permission'] ) && $values['permission'] !== $stored->string( 'permission' ) ) {
			$changes[] = array(
				'key'  => 'permission',
				'from' => $stored->string( 'permission' ),
				'to'   => $values['permission'],
			);
		}
		if ( array_key_exists( 'delete_data_on_uninstall', $values ) && SettingsService::is_on( $values['delete_data_on_uninstall'] ) !== $stored->bool( 'delete_data_on_uninstall' ) ) {
			$changes[] = array(
				'key'  => 'delete_data_on_uninstall',
				'from' => $stored->bool( 'delete_data_on_uninstall' ),
				'to'   => SettingsService::is_on( $values['delete_data_on_uninstall'] ),
			);
		}

		return $changes;
	}
}
