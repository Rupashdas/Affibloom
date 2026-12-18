<?php
/**
 * The settings abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Settings\Permission;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading the Settings screens (Phase A design 5.7; Task AG22): `get-settings` answers every field of a tab with its value,
 * its default and what it accepts, and `get-display-settings` answers how each display type looks. Both read the stored
 * options only: they write nothing, wake no job and ask no network. A field is answered only if the screen's own field
 * list holds it; the Amazon credentials live outside that list and are never read here, and a field that is named like a
 * secret would answer only whether it is set.
 */
final class SettingsAbilities implements AbilityDefinitions {

	/** The Settings screens' tabs (the test pins them to SettingsService::tabs(), which a definition cannot call while it is built). */
	private const TABS = array( 'general', 'display', 'amazon' );

	/** The most post types or ACF fields answered in `choices`; a site can have hundreds of ACF fields. */
	private const CHOICES_LIMIT = 100;

	/** Field names that hold a credential. None of the screens' fields does today; one that did would answer `set` only. */
	private const SECRET_NAME = '/secret|token|password|credential|api[_-]?key|licen[sc]e|private[_-]?key/i';

	/** Whole-number fields and what each takes (the save refuses any other value). */
	private const RANGES = array(
		'percent'       => array( 1, 100 ),
		'days'          => array( 0, 30 ),
		'cron_interval' => array( 0, 3 ),
		'process_limit' => array( 1, 3 ),
	);

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): SettingsService        $settings Builds the settings service when an ability runs.
	 * @param Closure(): DisplaySettingsService $display  Builds the display settings service when an ability runs.
	 */
	public function __construct( private Closure $settings, private Closure $display ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_settings(), $this->get_display_settings() );
	}

	/**
	 * One field's answer: its type, what it accepts, and its value and default, or only whether it is set when its name
	 * says it holds a credential.
	 *
	 * @param string $key     The field.
	 * @param string $type    The save's type for the field.
	 * @param mixed  $value   The stored value.
	 * @param mixed  $initial The default.
	 * @return array<string, mixed>
	 */
	public static function field( string $key, string $type, mixed $value, mixed $initial ): array {
		$allowed = match ( $type ) {
			'permission' => array_map( static fn( Permission $role ): string => $role->value, Permission::cases() ),
			'country'    => array_map( 'strval', array_keys( Marketplace::names() ) ),
			default      => null,
		};
		$range = isset( self::RANGES[ $type ] ) ? array(
			'min' => self::RANGES[ $type ][0],
			'max' => self::RANGES[ $type ][1],
		) : null;
		$kind  = match ( $type ) {
			'bool'                                                                    => 'boolean',
			'percent', 'days', 'cron_interval', 'process_limit'                       => 'integer',
			'tracking_ids', 'domains', 'boxes', 'post_types', 'custom_fields'         => 'list',
			default                                                                   => 'string',
		};

		if ( 1 === preg_match( self::SECRET_NAME, $key ) ) {
			return array(
				'set'     => array() !== $value && '' !== $value && false !== $value && null !== $value,
				'type'    => $kind,
				'allowed' => $allowed,
				'range'   => $range,
			);
		}

		return array(
			'value'   => $value,
			'default' => $initial,
			'type'    => $kind,
			'allowed' => $allowed,
			'range'   => $range,
		);
	}

	/**
	 * `get-settings`.
	 */
	private function get_settings(): Ability {
		$text  = array( 'type' => 'string' );
		$named = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'name'  => $text,
					'label' => $text,
				),
				'required'   => array( 'name', 'label' ),
			),
		);

		return new Ability(
			'affibloom/get-settings',
			__( 'Read the Affibloom settings', 'affibloom' ),
			__( 'Reads the Settings screens: for each tab (general, display, amazon) every field with its value, its default, its type (boolean, integer, string or list), allowed (the values a choice field takes, else null) and range (min and max of a whole-number field, else null). Give tab for one tab; without it all three are answered. The general tab also answers choices: the post types and ACF fields Custom Link Detection can scan (name and label; at most 100 of each, truncated says when more exist) and whether ACF is active; choices is null for the other tabs. Only the screens\' own fields are answered. Credentials are never answered: Amazon\'s Creators API credentials are not part of these settings, and a field that holds one would answer only set (true or false). Read-only: nothing is saved and no address is looked up.', 'affibloom' ),
			Category::Settings,
			Toolset::Admin,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'tab' => array(
						'type'        => 'string',
						'enum'        => self::TABS,
						'description' => __( 'One Settings tab; all of them when left out.', 'affibloom' ),
					),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'tabs'    => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'       => 'object',
								'properties' => array(
									'value'   => array(
										'type'  => array( 'boolean', 'integer', 'string', 'array' ),
										'items' => $text,
									),
									'default' => array(
										'type'  => array( 'boolean', 'integer', 'string', 'array' ),
										'items' => $text,
									),
									'set'     => array( 'type' => 'boolean' ),
									'type'    => $text,
									'allowed' => array(
										'type'  => array( 'array', 'null' ),
										'items' => $text,
									),
									'range'   => array(
										'type'       => array( 'object', 'null' ),
										'properties' => array(
											'min' => array( 'type' => 'integer' ),
											'max' => array( 'type' => 'integer' ),
										),
										'required'   => array( 'min', 'max' ),
									),
								),
								'required'   => array( 'type', 'allowed', 'range' ),
							),
						),
					),
					'choices' => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'post_types'    => $named,
							'custom_fields' => $named,
							'has_acf'       => array( 'type' => 'boolean' ),
							'truncated'     => array( 'type' => 'boolean' ),
						),
						'required'   => array( 'post_types', 'custom_fields', 'has_acf', 'truncated' ),
					),
				),
				'required'   => array( 'tabs', 'choices' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$service = ( $this->settings )();
				$tabs    = $service->tabs();
				$tab     = is_string( $input['tab'] ?? null ) && in_array( $input['tab'], $tabs, true ) ? $input['tab'] : null;
				$fields  = $service->fields();
				$stored  = $service->current()->to_array();
				$answer  = array();
				foreach ( null === $tab ? $tabs : array( $tab ) as $name ) {
					foreach ( $fields[ $name ] as $key => $type ) {
						$answer[ $name ][ $key ] = self::field( $key, $type, $stored[ $key ], Settings::DEFAULTS[ $key ] );
					}
				}

				return array(
					'tabs'    => $answer,
					'choices' => null === $tab || 'general' === $tab ? self::choices( $service ) : null,
				);
			},
			array( 'ext:Api::settings' )
		);
	}

	/**
	 * What Custom Link Detection can scan, capped.
	 *
	 * @param SettingsService $service The settings service.
	 * @return array{post_types: list<array{name: string, label: string}>, custom_fields: list<array{name: string, label: string}>, has_acf: bool, truncated: bool}
	 */
	private static function choices( SettingsService $service ): array {
		$choices   = $service->choices();
		$truncated = false;
		$lists     = array();
		foreach ( array( 'post_types', 'custom_fields' ) as $kind ) {
			$truncated      = $truncated || count( $choices[ $kind ] ) > self::CHOICES_LIMIT;
			$lists[ $kind ] = array();
			foreach ( array_slice( $choices[ $kind ], 0, self::CHOICES_LIMIT, true ) as $name => $label ) {
				$lists[ $kind ][] = array(
					'name'  => (string) $name,
					'label' => $label,
				);
			}
		}

		return array(
			'post_types'    => $lists['post_types'],
			'custom_fields' => $lists['custom_fields'],
			'has_acf'       => $choices['has_acf'],
			'truncated'     => $truncated,
		);
	}

	/**
	 * `get-display-settings`.
	 */
	private function get_display_settings(): Ability {
		$text    = array( 'type' => 'string' );
		$strings = array(
			'type'                 => 'object',
			'additionalProperties' => $text,
		);
		$config  = array(
			'type'       => 'object',
			'properties' => array(
				'theme'    => $text,
				'palette'  => $strings,
				'elements' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'boolean' ),
				),
				'density'  => array(
					'type'       => 'object',
					'properties' => array(
						'preset' => $text,
						'values' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
						),
					),
				),
				'layout'   => array(
					'type'                 => 'object',
					'properties'           => array( 'mobile' => $strings ),
					'additionalProperties' => $text,
				),
			),
			'required'   => array( 'theme', 'palette', 'elements', 'density', 'layout' ),
		);

		return new Ability(
			'affibloom/get-display-settings',
			__( 'Read how Affibloom displays look', 'affibloom' ),
			__( 'Reads Settings → Display: display, the grid\'s column count (columns, site-wide) and, for each display type (single, grid, list), its theme, palette (colours and button labels), elements (which parts show; price is left out until the type is saved with it, and then follows show_price below), density (preset and values), and layout (desktop values, and mobile overrides when set); and settings, the display tab\'s own fields as plain values (disclosure_text, show_price, show_disclosure, show_disclosure_grid, show_disclosure_table, link_from_display_title, keep_site_stripe_ui, custom_css). Read-only: nothing is saved.', 'affibloom' ),
			Category::Settings,
			Toolset::Admin,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'display'  => array(
						'type'                 => 'object',
						'properties'           => array( 'columns' => array( 'type' => 'integer' ) ),
						'additionalProperties' => $config,
						'required'             => array( 'columns' ),
					),
					'settings' => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type'  => array( 'boolean', 'integer', 'string', 'array' ),
							'items' => $text,
						),
					),
				),
				'required'   => array( 'display', 'settings' ),
			),
			Permissions::settings(),
			function (): array {
				$settings = ( $this->settings )();
				$stored   = $settings->current()->to_array();
				$site     = array();
				foreach ( array_keys( $settings->fields()['display'] ) as $key ) {
					$site[ $key ] = $stored[ $key ];
				}

				return array(
					'display'  => ( $this->display )()->current()->to_array(),
					'settings' => $site,
				);
			},
			array( 'ext:Api::display_settings' )
		);
	}
}
