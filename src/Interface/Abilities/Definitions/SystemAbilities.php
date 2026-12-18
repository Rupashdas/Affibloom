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
		$bool    = array( 'type' => 'boolean' );
		$text    = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );

		return array(
			new Ability(
				'affibloom/get-system-status',
				__( 'Get system status', 'affibloom' ),
				__( "Reports Affibloom's health on this site: plugin version, PHP and WordPress versions against the requirements, whether WP-Cron runs, whether a database upgrade is pending, whether an update is available, whether each Affibloom table exists, setup and tour state, where every background queue stands, how many of the day's Amazon requests are left, and whether the SiteStripe notice is dismissed. queues lists each queue by name (amazon_import, price_refresh, link_check, link_index, bulk_add, amazon_bulk_sync, geni_us_cleanup and auto_detect) with its state: idle (nothing queued or running), waiting (a run is queued and has not started) or running; pending is the number of items left where the queue knows it (the geni.us clean-up and Auto-Detect say only their state). quota_left_today is the Amazon item requests left today (UTC), the same figure as get-amazon-status; the last few are kept for people on the screens, so an ability that asks Amazon is refused at that point. sitestripe_notice has dismissed (someone closed the \"Migrating from Amazon SiteStripe?\" notice for the whole site) and showing (it is on screen now: not dismissed while Auto-Monetization is off). Read-only: it runs, schedules and clears nothing, and asks Amazon nothing; use it first when something seems wrong, and run-background-task to push a stuck queue along.", 'affibloom' ),
				Category::System,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'version'           => $text,
						'php_version'       => $text,
						'wp_version'        => $text,
						'requirements_met'  => $bool,
						'wp_cron_works'     => $bool,
						'upgrade_pending'   => $bool,
						'update_available'  => $bool,
						'tables'            => array(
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
						'setup'             => $text,
						'tour_done'         => $bool,
						'queues'            => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'name'    => $text,
									'state'   => array(
										'type' => 'string',
										'enum' => array( 'idle', 'waiting', 'running' ),
									),
									'pending' => $integer,
								),
								'required'   => array( 'name', 'state' ),
							),
						),
						'quota_left_today'  => $integer,
						'sitestripe_notice' => array(
							'type'       => 'object',
							'properties' => array(
								'dismissed' => $bool,
								'showing'   => $bool,
							),
							'required'   => array( 'dismissed', 'showing' ),
						),
					),
					'required'   => array( 'version', 'php_version', 'wp_version', 'requirements_met', 'wp_cron_works', 'upgrade_pending', 'update_available', 'tables', 'setup', 'tour_done', 'queues', 'quota_left_today', 'sitestripe_notice' ),
				),
				Permissions::settings(),
				fn(): array => ( $this->status )()->read(),
				array( 'ext:Api::version', 'ext:Api::tour_done', 'ext:Api::sitestripe_notice_dismissed' )
			),
		);
	}
}
