<?php
/**
 * A link-health row as plain data.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\LinkHealth;

use Affibloom\Domain\LinkHealth\LinkIssue;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A product's link-health row as the extension API and the agents' `get-product` give it: times in UTC, "Y-m-d H:i:s",
 * '' for none. One shaping for both.
 */
final class IssueRow {

	public const TIME = 'Y-m-d H:i:s';

	/**
	 * The row as data.
	 *
	 * @param LinkIssue $issue The row.
	 * @return array{issue_type: string, checked_url: string, detection_date: string, resolved: bool, resolved_at: string, last_checked_at: string}
	 */
	public static function of( LinkIssue $issue ): array {
		return array(
			'issue_type'      => $issue->issue_type,
			'checked_url'     => $issue->checked_url,
			'detection_date'  => self::text( $issue->detection_date ),
			'resolved'        => $issue->resolved,
			'resolved_at'     => self::text( $issue->resolved_at ),
			'last_checked_at' => self::text( $issue->last_checked_at ),
		);
	}

	/**
	 * A time as text, or ''.
	 *
	 * @param DateTimeImmutable|null $time The time.
	 */
	private static function text( ?DateTimeImmutable $time ): string {
		return null === $time ? '' : $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::TIME );
	}
}
