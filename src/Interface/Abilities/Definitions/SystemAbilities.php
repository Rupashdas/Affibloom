<?php
/**
 * The system abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Shell\SystemStatus;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Affibloom's health on this site (Phase A design 5.8; Task AG2).
 */
final class SystemAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): SystemStatus $status Builds the service when an ability runs.
	 */
	public function __construct( private Closure $status ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		$bool = array( 'type' => 'boolean' );
		$text = array( 'type' => 'string' );

		return array(
			new Ability(
				'affibloom/get-system-status',
				__( 'Get system status', 'affibloom' ),
				__( "Reports Affibloom's health on this site: plugin version, PHP and WordPress versions against the requirements, whether WP-Cron runs, whether a database upgrade is pending, whether an update is available, whether each Affibloom table exists, and setup and tour state. Read-only; use it first when something seems wrong.", 'affibloom' ),
				Category::System,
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
						'version'            => $text,
						'php_version'        => $text,
						'wp_version'         => $text,
						'requirements_met'   => $bool,
						'wp_cron_works'      => $bool,
						'upgrade_pending'    => $bool,
						'update_available'   => $bool,
						'tables'             => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'name'   => $text,
									'exists' => $bool,
								),
								'required'   => array( 'name', 'exists' ),
							),
						),
						'setup'              => $text,
						'tour_done'          => $bool,
						'mcp_adapter_active' => $bool,
					),
					'required'   => array( 'version', 'php_version', 'wp_version', 'requirements_met', 'wp_cron_works', 'upgrade_pending', 'update_available', 'tables', 'setup', 'tour_done', 'mcp_adapter_active' ),
				),
				Permissions::settings(),
				fn(): array => ( $this->status )()->read(),
				array( 'ext:Api::version', 'ext:Api::tour_done' )
			),
		);
	}
}
