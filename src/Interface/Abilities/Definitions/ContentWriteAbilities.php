<?php
/**
 * The abilities that act on link opportunities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Admin\Capabilities;
use Closure;

/**
 * Acting on link opportunities (Phase A design 5.6; Task AG41): dismiss one and bring it back, tie a link in a post to a
 * product and undo it, and make products for detected links, through the same OpportunityService and AutoDetectRun as the
 * Opportunities screens' REST routes and the Auto-Detect cron. A post's content is never edited: what changes is the
 * link index's row (a flag, an assignment) that readers' pages are drawn from, and, for an undo, the post's index rows.
 */
final class ContentWriteAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): OpportunityService $opportunities Builds the Opportunities service when an ability runs.
	 * @param Closure(): AutoDetectRun      $auto_detect   Builds one Auto-Detect run when an ability runs.
	 * @param Closure(): GuardedCatalog     $quota         Builds the Amazon quota guard when an ability runs.
	 */
	public function __construct( private Closure $opportunities, private Closure $auto_detect, private Closure $quota ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->set_opportunity_dismissed(), $this->assign_opportunity_product(), $this->create_products_from_detected_links() );
	}

	/**
	 * The properties that name a link's place: a row, or a post with an address.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function place_properties(): array {
		return array(
			'row'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'The place of the link: row_id from list-opportunities. Send this, or post with url, not both.', 'affibloom' ),
			),
			'post' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'With url: the post the link is in, as an alternative to row.', 'affibloom' ),
			),
			'url'  => array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 2000,
				'description' => __( 'With post: the link\'s address as list-opportunities shows it (a trailing slash does not matter). It names the first place the post holds that link; send row for another place of the same link.', 'affibloom' ),
			),
		);
	}

	/**
	 * The set-opportunity-dismissed ability.
	 */
	private function set_opportunity_dismissed(): Ability {
		$int  = array( 'type' => 'integer' );
		$bool = array( 'type' => 'boolean' );

		return new Ability(
			'affibloom/set-opportunity-dismissed',
			__( 'Dismiss a link opportunity, or bring it back', 'affibloom' ),
			__( 'Dismisses a link opportunity, as the Dismiss button on the Opportunities screen does, or brings it back, as its Undo does: a dismissed link leaves the Link Opportunities list, the product page\'s Opportunities tab and their counts (the other lists still show it), and stays dismissed when the post is scanned again. Name the place of the link with row (row_id from list-opportunities), or with post and url together; send one way, not both: row with post or url, neither, or a post without a url is a 400 affibloom_invalid_input and nothing changes. post and url name the first place the post holds that link, and an address the index has no place for in that post is a 404 affibloom_location_gone. dismissed true dismisses, false brings it back; repeating a call changes nothing more. The post\'s content is never edited. It needs the products right and the right to edit the post the link is in: otherwise a 403. A row that does not exist is also a 403 (the check cannot tell whose post it would be), and a row removed after that check is a 404 affibloom_location_gone. A missing required key, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. Answers row and dismissed.', 'affibloom' ),
			Category::Content,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => self::place_properties() + array(
					'dismissed' => array(
						'type'        => 'boolean',
						'description' => __( 'true to dismiss the opportunity, false to bring it back.', 'affibloom' ),
					),
				),
				'required'             => array( 'dismissed' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'row'       => $int,
					'dismissed' => $bool,
				),
				'required'   => array( 'row', 'dismissed' ),
			),
			$this->permission(),
			function ( array $input ): array {
				$row       = $this->row( $input );
				$dismissed = true === ( $input['dismissed'] ?? null );
				$service   = ( $this->opportunities )();
				if ( ! ( $dismissed ? $service->dismiss( $row ) : $service->restore( $row ) ) ) {
					$this->refuse( Errors::location_gone() );
				}

				return array(
					'row'       => $row,
					'dismissed' => $dismissed,
				);
			},
			array(
				'rest:POST /opportunities/locations/(?P<row>\d+)/dismiss',
				'rest:DELETE /opportunities/locations/(?P<row>\d+)/dismiss',
				'ext:Api::dismiss_opportunity',
			)
		);
	}

	/**
	 * The assign-opportunity-product ability.
	 */
	private function assign_opportunity_product(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/assign-opportunity-product',
			__( 'Tie a link in a post to a product, or undo it', 'affibloom' ),
			__( 'Monetizes a link in a post by tying it to a published product, as the Assign button on the Opportunities screen does: readers\' pages print the product\'s link, target and rel for it, while the post\'s own content is never edited. product 0 undoes it, as the screen\'s Undo does: the assignment is cleared so readers see the stored link again and the post is indexed again; a link tied by its own address is turned back to the address it had before another plugin rewrote it, when it has one. Name the place of the link with row (row_id from list-opportunities), or with post and url together; send one way, not both: row with post or url, neither, or a post without a url is a 400 affibloom_invalid_input and nothing changes. post and url name the first place the post holds that link, and an address the index has no place for in that post is a 404 affibloom_location_gone. Tying a link to a product already tied to it, or undoing what is not assigned, changes nothing more. Refused, changing nothing: 409 affibloom_tied_in_content for a link tied by its own address in the post\'s content (edit the post to change it; undoing it is refused the same way when it has no other original address), 422 affibloom_invalid_product when the product is not published, and 404 affibloom_location_gone for a row that was removed after the permission check. It needs the products right and the right to edit the post the link is in: otherwise a 403; a row that does not exist is also a 403. A missing required key, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. Answers row and product (0 after an undo).', 'affibloom' ),
			Category::Content,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => self::place_properties() + array(
					'product' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'The id of a published product to tie the link to, or 0 to undo the assignment.', 'affibloom' ),
					),
				),
				'required'             => array( 'product' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'row'     => $int,
					'product' => $int,
				),
				'required'   => array( 'row', 'product' ),
			),
			$this->permission(),
			function ( array $input ): array {
				$row     = $this->row( $input );
				$product = max( 0, (int) ( $input['product'] ?? 0 ) );
				$service = ( $this->opportunities )();
				$result  = $product > 0 ? $service->assign( $row, $product ) : $service->unassign( $row );
				match ( $result ) {
					'gone'       => $this->refuse( Errors::location_gone() ),
					'in_content' => $this->refuse( Errors::tied_in_content() ),
					'no_product' => $this->refuse( Errors::invalid_product() ),
					default      => null,
				};

				return array(
					'row'     => $row,
					'product' => $product,
				);
			},
			array(
				'rest:POST /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:PUT /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:PATCH /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:DELETE /opportunities/locations/(?P<row>\d+)/assignment',
				'ext:Api::tie_link',
				'ext:Api::untie_link',
			)
		);
	}

	/**
	 * The create-products-from-detected-links ability.
	 */
	private function create_products_from_detected_links(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/create-products-from-detected-links',
			__( 'Make products for detected affiliate links', 'affibloom' ),
			__( 'Runs one Auto-Detect pass now, the work the Auto-Detect Affiliate Links background job does: it makes products for up to 100 affiliate links the index has detected in posts that have no product yet. Each becomes a product as Add A New Link makes one, with Link Cloaking off and the link as written; a link that already is a product is reused (a trashed one is published again), and a link the add path refuses is skipped. No post is edited. Sends no input; answers created (the products recorded, which may be fewer than the links waiting) and quota_left_today. It is background work that is treated as spending Amazon\'s request quota (it may follow a link outside the site): it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens, and every call past 30 outside calls a minute with 429 affibloom_rate_limited (retry_after seconds). Two different busy answers: 429 affibloom_busy means both of Affibloom\'s background slots are taken by other jobs, and is answered before anything starts; 409 affibloom_busy means another detection run (the schedule\'s or an earlier call) is going right now and holds its five-minute lock, so this call did nothing, and trying again in a few minutes is right. 409 affibloom_auto_detect_off means Auto-Detect Affiliate Links is off in Settings, General; nothing is done and nothing is switched on. It needs the products right; no post is named, so no edit_post check applies. The post\'s content is never edited.', 'affibloom' ),
			Category::Content,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'created'          => array(
						'type'        => 'integer',
						'description' => __( 'How many detected links got a product in this run.', 'affibloom' ),
					),
					'quota_left_today' => $int,
				),
				'required'   => array( 'created', 'quota_left_today' ),
			),
			Permissions::products(),
			function (): array {
				$run = ( $this->auto_detect )()->run();
				if ( $run['off'] ) {
					$this->refuse( Errors::auto_detect_off() );
				}
				if ( $run['locked'] ) {
					$this->refuse( Errors::detection_running() );
				}

				return array(
					'created'          => $run['created'],
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			array( 'cron:affibloom_auto_detect', 'cron:affibloom_auto_detect_daily' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			true
		);
	}

	/**
	 * Who may call an ability that names a link's place: the products right, and edit_post on the post the link is in
	 * (REST's rule). With a row, the post is the row's host, found through the Opportunities service, which is built only
	 * after the products right is held; a row that does not exist is refused. A call that names its place wrongly (row
	 * with post or url, neither, or only one of post and url) names no post to check and does nothing: it passes here and the ability answers 400.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	private function permission(): Closure {
		$by_post = Permissions::products_and_edit_post( 'post' );

		return function ( array $input ) use ( $by_post ): bool {
			if ( ! current_user_can( Capabilities::PRODUCTS ) ) {
				return false;
			}
			$has_row  = array_key_exists( 'row', $input );
			$has_link = array_key_exists( 'post', $input ) && array_key_exists( 'url', $input );
			if ( $has_link && ! $has_row ) {
				return $by_post( $input );
			}
			if ( ! $has_row ) {
				return true;
			}
			if ( array_key_exists( 'post', $input ) || array_key_exists( 'url', $input ) ) {
				return true;
			}
			$host = is_int( $input['row'] ) && $input['row'] > 0 ? ( $this->opportunities )()->host_of( $input['row'] ) : 0;

			return $host > 0 && current_user_can( 'edit_post', $host );
		};
	}

	/**
	 * The row the call names.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @throws AbilityFailure With 400 when the place is named wrongly, and 404 when post and url have no row.
	 */
	private function row( array $input ): int {
		$has_row  = array_key_exists( 'row', $input );
		$has_post = array_key_exists( 'post', $input );
		$has_url  = array_key_exists( 'url', $input );
		// Exactly one way in: a row, or a post with its url.
		$by_link = $has_post && $has_url;
		if ( $has_row ? ( $has_post || $has_url ) : ! $by_link ) {
			$this->refuse( Errors::invalid_input( __( 'Name the link with row, or with post and url together, and not both.', 'affibloom' ) ) );
		}
		if ( $has_row ) {
			return (int) $input['row'];
		}
		$row = ( $this->opportunities )()->row_for( (int) $input['post'], is_string( $input['url'] ) ? $input['url'] : '' );
		if ( null === $row ) {
			$this->refuse( Errors::location_gone() );
		}

		return $row;
	}

	/**
	 * Throws a failure the agent should hear about.
	 *
	 * @param AbilityFailure $failure What to answer.
	 * @throws AbilityFailure Always.
	 */
	private function refuse( AbilityFailure $failure ): never {
		throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}
}
