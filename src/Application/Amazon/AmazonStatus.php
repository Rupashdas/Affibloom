<?php
/**
 * Where Amazon stands: the connection, the day's quota, the sync banner, the import and the scheduled refresh.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Amazon;

use Affibloom\Application\Logs\Redactor;
use Affibloom\Application\Monetize\AmazonImportStatusService;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Amazon\Refusal;

/**
 * Everything the Amazon screens know, read and never changed (Phase A, Task AG25): the credentials' state without their
 * values, the quota left today as stored, the bulk sync (as the banner's route answers it, plus the pending set and this
 * person's dismissal), the Amazon import and the scheduled price refresh. A read: no job is woken, nothing is written
 * and Amazon is not asked, so the state is what was stored and remembered. It also holds the words the banner uses for a
 * product that did not sync, which the REST route shares.
 */
final class AmazonStatus {

	/** The most pending products named: a site can have thousands. */
	public const PENDING_IDS_LIMIT = 50;

	/** The most characters of Amazon's reason for a refusal. */
	public const REFUSAL_LIMIT = 200;

	/**
	 * Builds the reader.
	 *
	 * @param CredentialsService        $credentials The card's use cases.
	 * @param GuardedCatalog            $quota       Amazon's limits and the day's count.
	 * @param BulkSyncService           $sync        Bulk Amazon sync.
	 * @param PriceRefreshService       $refresh     The scheduled refresh.
	 * @param AmazonImportStatusService $import      The Amazon import.
	 */
	public function __construct( private CredentialsService $credentials, private GuardedCatalog $quota, private BulkSyncService $sync, private PriceRefreshService $refresh, private AmazonImportStatusService $import ) {}

	/**
	 * The status for one person.
	 *
	 * @param int $user The person's user ID (whose dismissal of the banner is read).
	 * @return array{
	 *     credentials: array{state: string, refusal: array{reason: string, at: string}|null, partner_tag: string, version: string, has_credential_id: bool, has_secret: bool},
	 *     countries: list<array{code: string, name: string}>,
	 *     default_country: string,
	 *     quota_left_today: int,
	 *     quota_reserve: int,
	 *     bulk_sync: array{running: bool, percent: int, total: int, counts: array{succeeded: int, skipped: int, failed: int}, failures: list<array{id: int, message: string}>, completed: bool, pending_count: int, pending_ids: list<int>, dismissed_by_me: bool},
	 *     import: array<string, mixed>,
	 *     price_refresh: array{enabled: bool, running: bool, remaining: int, started_at: int}
	 * }
	 */
	public function read( int $user ): array {
		$stored = $this->credentials->stored();
		$ids    = $this->sync->pending_ids();
		$sync   = self::sync_answer( $this->sync->peek( $ids ) );
		$count  = $sync['pending'];
		unset( $sync['pending'] );
		$countries = array();
		foreach ( Marketplace::names() as $code => $name ) {
			$countries[] = array(
				'code' => (string) $code,
				'name' => $name,
			);
		}

		return array(
			'credentials'      => array(
				'state'             => $this->credentials->state()->value,
				'refusal'           => $this->refusal( array( $stored->credential_id, $stored->secret ) ),
				'partner_tag'       => $stored->partner_tag,
				'version'           => $stored->version,
				'has_credential_id' => '' !== $stored->credential_id,
				'has_secret'        => '' !== $stored->secret,
			),
			'countries'        => $countries,
			'default_country'  => $this->credentials->default_country(),
			'quota_left_today' => $this->quota->left_today(),
			'quota_reserve'    => GuardedCatalog::RESERVE,
			'bulk_sync'        => $sync + array(
				'pending_count'   => $count,
				'pending_ids'     => array_slice( $ids, 0, self::PENDING_IDS_LIMIT ),
				'dismissed_by_me' => $this->sync->dismissed( $user, $ids ),
			),
			'import'           => $this->import->status()->to_array(),
			'price_refresh'    => $this->refresh->status(),
		);
	}

	/**
	 * A run's status as the banner's script gets it: its failures in Lasso's words (R44; "Lasso" left out, D16).
	 *
	 * @param array{running: bool, percent: int, total: int, counts: array{succeeded: int, skipped: int, failed: int}, failures: list<array{id: int, reason: string}>, completed: bool, pending: int} $status From BulkSyncService.
	 * @return array{running: bool, percent: int, total: int, counts: array{succeeded: int, skipped: int, failed: int}, failures: list<array{id: int, message: string}>, completed: bool, pending: int}
	 */
	public static function sync_answer( array $status ): array {
		return array(
			'running'   => $status['running'],
			'percent'   => $status['percent'],
			'total'     => $status['total'],
			'counts'    => $status['counts'],
			'failures'  => array_map(
				static fn( array $failure ): array => array(
					'id'      => $failure['id'],
					'message' => self::reason_message( $failure['reason'] ),
				),
				$status['failures']
			),
			'completed' => $status['completed'],
			'pending'   => $status['pending'],
		);
	}

	/**
	 * Lasso's words for why a product did not sync (sync_amazon_metadata_for_post; "Lasso" left out, D16).
	 *
	 * @param string $reason A SyncOutcome reason.
	 */
	public static function reason_message( string $reason ): string {
		return match ( $reason ) {
			SyncOutcome::INVALID    => __( 'Invalid product ID.', 'affibloom' ),
			SyncOutcome::UNRESOLVED => __( 'Could not resolve Amazon ASIN.', 'affibloom' ),
			SyncOutcome::NOT_FOUND  => __( 'Amazon product not found.', 'affibloom' ),
			SyncOutcome::INCOMPLETE => __( 'Amazon sync returned incomplete product data.', 'affibloom' ),
			SyncOutcome::UNVERIFIED => __( 'Amazon sync failed to verify persisted product data.', 'affibloom' ),
			default                 => __( 'Amazon sync failed.', 'affibloom' ),
		};
	}

	/**
	 * Why and when Amazon refused the credentials: Amazon's own words, with the stored values taken out should it have echoed
	 * them, then anything else that looks like a secret (Redactor), then cut.
	 *
	 * @param list<string> $secrets The stored credential values.
	 * @return array{reason: string, at: string}|null
	 */
	private function refusal( array $secrets ): ?array {
		$refusal = $this->credentials->refusal();

		return null === $refusal ? null : self::clean_refusal( $refusal, $secrets );
	}

	/**
	 * A refusal as it may be shown: Amazon's words with the stored values taken out should it have echoed them, then
	 * anything else that looks like a secret (Redactor), then cut. The status card and the lookup ability both use it.
	 *
	 * @param Refusal      $refusal The stored refusal.
	 * @param list<string> $secrets The stored credential values.
	 * @return array{reason: string, at: string}
	 */
	public static function clean_refusal( Refusal $refusal, array $secrets ): array {
		$reason = $refusal->reason;
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret ) {
				$reason = str_replace( $secret, Redactor::MASK, $reason );
			}
		}
		$reason = Redactor::redact( $reason );

		return array(
			'reason' => mb_substr( $reason, 0, self::REFUSAL_LIMIT ),
			'at'     => $refusal->at,
		);
	}
}
