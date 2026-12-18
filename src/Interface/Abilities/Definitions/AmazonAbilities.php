<?php
/**
 * The Amazon abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\AmazonStatus;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading where Amazon stands (Phase A design 5.8; Task AG25): `get-amazon-status` answers whether the Product Data API
 * is set up, the day's quota, the bulk sync banner, the Amazon import and the scheduled price refresh. It reads what is
 * stored: it wakes no job, writes nothing and asks Amazon nothing. The credentials are never answered, only whether
 * the Credential ID and the Secret are set; the Partner tag (an Associates tracking ID, public in every affiliate link)
 * and the Version are answered.
 */
final class AmazonAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): AmazonStatus $status Builds the status reader when an ability runs.
	 */
	public function __construct( private Closure $status ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_amazon_status() );
	}

	/**
	 * `get-amazon-status`.
	 */
	private function get_amazon_status(): Ability {
		$text    = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );
		$boolean = array( 'type' => 'boolean' );
		$ids     = array(
			'type'  => 'array',
			'items' => $integer,
		);

		return new Ability(
			'affibloom/get-amazon-status',
			__( 'Read Amazon\'s connection, quota and sync state', 'affibloom' ),
			__( 'Reads where Amazon stands: credentials (state: not-set-up, saved, validated or refused; refusal, Amazon\'s reason and time when it refused them, else null; partner_tag; version; has_credential_id and has_secret, whether those are set), countries (the stores, code and name) and default_country, quota_left_today (Creators API item calls left today, UTC; as stored) and quota_reserve (calls kept for people), bulk_sync (the banner\'s run: running, percent, total, counts, failures with their messages, completed; pending_count, pending_ids (the first 50), dismissed_by_me, whether the current user hid the banner for the pending set), import (the Amazon import: running, queue_count, dashboard_count, links_indexed, complete, batch_total, batch_completed, batch_percent) and price_refresh (the scheduled refresh: enabled, running, remaining, started_at). The Credential ID and the Secret are never answered. Read-only: it wakes no job, saves nothing and asks Amazon nothing, so every figure is what was stored and remembered.', 'affibloom' ),
			Category::Amazon,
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
					'credentials'      => array(
						'type'       => 'object',
						'properties' => array(
							'state'             => $text,
							'refusal'           => array(
								'type'       => array( 'object', 'null' ),
								'properties' => array(
									'reason' => $text,
									'at'     => $text,
								),
								'required'   => array( 'reason', 'at' ),
							),
							'partner_tag'       => $text,
							'version'           => $text,
							'has_credential_id' => $boolean,
							'has_secret'        => $boolean,
						),
						'required'   => array( 'state', 'refusal', 'partner_tag', 'version', 'has_credential_id', 'has_secret' ),
					),
					'countries'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'code' => $text,
								'name' => $text,
							),
							'required'   => array( 'code', 'name' ),
						),
					),
					'default_country'  => $text,
					'quota_left_today' => $integer,
					'quota_reserve'    => $integer,
					'bulk_sync'        => array(
						'type'       => 'object',
						'properties' => array(
							'running'         => $boolean,
							'percent'         => $integer,
							'total'           => $integer,
							'counts'          => array(
								'type'       => 'object',
								'properties' => array(
									'succeeded' => $integer,
									'skipped'   => $integer,
									'failed'    => $integer,
								),
								'required'   => array( 'succeeded', 'skipped', 'failed' ),
							),
							'failures'        => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'      => $integer,
										'message' => $text,
									),
									'required'   => array( 'id', 'message' ),
								),
							),
							'completed'       => $boolean,
							'pending_count'   => $integer,
							'pending_ids'     => $ids,
							'dismissed_by_me' => $boolean,
						),
						'required'   => array( 'running', 'percent', 'total', 'counts', 'failures', 'completed', 'pending_count', 'pending_ids', 'dismissed_by_me' ),
					),
					'import'           => array(
						'type'       => 'object',
						'properties' => array(
							'running'         => $boolean,
							'queue_count'     => $integer,
							'dashboard_count' => $integer,
							'links_indexed'   => $integer,
							'complete'        => $boolean,
							'batch_total'     => $integer,
							'batch_completed' => $integer,
							'batch_percent'   => $integer,
						),
						'required'   => array( 'running', 'queue_count', 'dashboard_count', 'links_indexed', 'complete', 'batch_total', 'batch_completed', 'batch_percent' ),
					),
					'price_refresh'    => array(
						'type'       => 'object',
						'properties' => array(
							'enabled'    => $boolean,
							'running'    => $boolean,
							'remaining'  => $integer,
							'started_at' => $integer,
						),
						'required'   => array( 'enabled', 'running', 'remaining', 'started_at' ),
					),
				),
				'required'   => array( 'credentials', 'countries', 'default_country', 'quota_left_today', 'quota_reserve', 'bulk_sync', 'import', 'price_refresh' ),
			),
			Permissions::products(),
			fn(): array => ( $this->status )()->read( get_current_user_id() ),
			array( 'rest:GET /amazon/bulk-sync', 'rest:GET /amazon-import', 'ext:Api::bulk_sync_pending', 'ext:Api::bulk_sync_dismissed' )
		);
	}
}
