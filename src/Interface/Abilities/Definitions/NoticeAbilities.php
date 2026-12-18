<?php
/**
 * The ability that dismisses Affibloom's notices, banners and intro boxes.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Monetize\AmazonImportStatusService;
use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Application\Shell\SetupState;
use Affibloom\Application\Shell\SiteStripeNotice;
use Affibloom\Application\Shell\TourState;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Closure;

/**
 * `dismiss-notice` (Phase A design 5.8; Task AG52): the × of the bulk sync banner, the Amazon import notice, the
 * SiteStripe notice, the three Opportunities intro boxes, the Dashboard tour and the setup wizard, each through the
 * service the screen's route calls. Each notice needs the right its route needs (the permission callback looks at the
 * input), so a call for a notice the person may not dismiss is refused before any service is built.
 */
final class NoticeAbilities implements AbilityDefinitions {

	/** The notices that are one person's own: user meta, so a dismissal hides it for the caller only. */
	public const PER_USER = array( 'amazon_bulk_sync', 'amazon_import' );

	/** The notices that need the products right (P), as their routes do. */
	public const PRODUCTS = array( 'amazon_bulk_sync', 'amazon_import', 'intro_links', 'intro_domains', 'intro_content', 'dashboard_tour' );

	/** The notices that need the settings right (S), as their routes do. */
	public const SETTINGS = array( 'sitestripe', 'setup_wizard' );

	/** The intro notices, by the box `IntroBoxes::hide` takes. */
	private const INTRO_BOXES = array(
		'intro_links'   => 'links',
		'intro_domains' => 'domains',
		'intro_content' => 'content',
	);

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): BulkSyncService           $bulk_sync     Builds the bulk sync service when an ability runs.
	 * @param Closure(): AmazonImportStatusService $amazon_import Builds the Amazon import status when an ability runs.
	 * @param Closure(): SiteStripeNotice          $sitestripe    Builds the SiteStripe notice's state when an ability runs.
	 * @param Closure(): IntroBoxes                $intro_boxes   Builds the intro boxes when an ability runs.
	 * @param Closure(): TourState                 $tour          Builds the Dashboard tour's state when an ability runs.
	 * @param Closure(): SetupState                $setup         Builds the setup wizard's state when an ability runs.
	 */
	public function __construct(
		private Closure $bulk_sync,
		private Closure $amazon_import,
		private Closure $sitestripe,
		private Closure $intro_boxes,
		private Closure $tour,
		private Closure $setup,
	) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->dismiss_notice() );
	}

	/**
	 * The dismiss-notice ability.
	 */
	private function dismiss_notice(): Ability {
		$right = array();
		foreach ( self::PRODUCTS as $notice ) {
			$right[ $notice ] = Permissions::products();
		}
		foreach ( self::SETTINGS as $notice ) {
			$right[ $notice ] = Permissions::settings();
		}

		return new Ability(
			'affibloom/dismiss-notice',
			__( 'Dismiss an Affibloom notice', 'affibloom' ),
			__( 'Dismisses one notice, banner or box of Affibloom\'s admin screens, as its × (or Done, Skip or Go to Dashboard) does. notice is one of amazon_bulk_sync (the bulk Amazon sync banner: hidden for the calling user only, until the set of products waiting for a sync changes; it changes nothing when no product waits), amazon_import (the Amazon import notice: hidden for the calling user only, until the import\'s counts change), sitestripe (the "Migrating from Amazon SiteStripe?" notice: hidden for everyone on the site, for good), intro_links, intro_domains and intro_content (the intro box of the Opportunities screen for Links, Domains or Content: hidden for everyone on the site, for good, kept in the settings), dashboard_tour (the Dashboard tour, ended for every user, as its Done or Skip does) and setup_wizard (the setup wizard, marked finished for the whole site, as Go to Dashboard does, so it does not open by itself again). A dismissal only hides the notice: it starts no job, changes no product, link or setting other than the one record of the notice, and the intro boxes also stay hidden while Settings has Disable help tips on. Repeating a call changes nothing more (a per-user notice shows again by itself if its counts or its pending set changed in between, and a dismissal for another user is never touched). It answers notice, dismissed (always true: the call went through) and scope, user (this user only) or site (everyone). The right it needs depends on the notice, as the screen\'s route does: the products right for amazon_bulk_sync, amazon_import, the three intro boxes and dashboard_tour, and the settings right for sitestripe and setup_wizard; without it the call is a 403 and nothing runs. A missing notice, one that is not in the list, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input.', 'affibloom' ),
			Category::System,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'notice' => array(
						'type'        => 'string',
						'enum'        => array( 'amazon_bulk_sync', 'amazon_import', 'sitestripe', 'intro_links', 'intro_domains', 'intro_content', 'dashboard_tour', 'setup_wizard' ),
						'description' => __( 'The notice to dismiss. The products right: amazon_bulk_sync and amazon_import (this user only), intro_links, intro_domains, intro_content and dashboard_tour (everyone). The settings right: sitestripe and setup_wizard (everyone).', 'affibloom' ),
					),
				),
				'required'             => array( 'notice' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'notice'    => array(
						'type'        => 'string',
						'description' => __( 'The notice that was dismissed, as sent.', 'affibloom' ),
					),
					'dismissed' => array(
						'type'        => 'boolean',
						'description' => __( 'Always true: the call went through.', 'affibloom' ),
					),
					'scope'     => array(
						'type'        => 'string',
						'enum'        => array( 'user', 'site' ),
						'description' => __( 'user: hidden for the calling user only. site: hidden for everyone.', 'affibloom' ),
					),
				),
				'required'   => array( 'notice', 'dismissed', 'scope' ),
			),
			Permissions::by_input( 'notice', $right ),
			function ( array $input ): array {
				$notice = is_string( $input['notice'] ?? null ) ? $input['notice'] : '';
				$this->dismiss( $notice );

				return array(
					'notice'    => $notice,
					'dismissed' => true,
					'scope'     => in_array( $notice, self::PER_USER, true ) ? 'user' : 'site',
				);
			},
			array(
				'rest:POST /amazon/bulk-sync/dismiss',
				'rest:POST /amazon-import/dismiss',
				'rest:POST /notices/sitestripe/dismiss',
				'rest:POST /opportunities/intros/(?P<box>[a-z]+)',
				'rest:POST /tour/done',
				'rest:POST /setup/done',
				'ext:Api::dismiss_bulk_sync',
				'ext:Api::dismiss_sitestripe_notice',
				'ext:Api::finish_tour',
			)
		);
	}

	/**
	 * Calls the one service that dismisses the notice.
	 *
	 * @param string $notice One of the enum.
	 * @throws \Affibloom\Interface\Abilities\AbilityFailure With 400 for a notice the schema does not list.
	 */
	private function dismiss( string $notice ): void {
		switch ( $notice ) {
			case 'amazon_bulk_sync':
				( $this->bulk_sync )()->dismiss( get_current_user_id() );
				break;
			case 'amazon_import':
				( $this->amazon_import )()->dismiss( get_current_user_id() );
				break;
			case 'sitestripe':
				( $this->sitestripe )()->dismiss();
				break;
			case 'intro_links':
			case 'intro_domains':
			case 'intro_content':
				( $this->intro_boxes )()->hide( self::INTRO_BOXES[ $notice ] );
				break;
			case 'dashboard_tour':
				( $this->tour )()->finish();
				break;
			case 'setup_wizard':
				( $this->setup )()->finish();
				break;
			default:
				$failure = Errors::invalid_input( __( 'notice is not one Affibloom can dismiss.', 'affibloom' ) );
				throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
	}
}
