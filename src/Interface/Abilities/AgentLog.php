<?php
/**
 * The agent activity log.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\Logs\LogType;
use Closure;

/**
 * One line per AI agent call: who, which ability, the outcome (Phase A design 4.1, section 8). Written even with
 * "Enable Logs" off, so the site owner can always see what agents did. No ability input is logged.
 */
final class AgentLog {

	/** The most characters of a reason that go in one line. */
	private const DETAIL_LIMIT = 300;

	/**
	 * Builds the log.
	 *
	 * @param Logger            $log  Where lines go.
	 * @param Closure(): string $user The current user's login, or 'unknown'.
	 * @param Closure(): bool   $signed_in Whether a user is signed in; anonymous visitors' refusals are not logged.
	 */
	public function __construct( private Logger $log, private Closure $user, private Closure $signed_in ) {}

	/**
	 * Whether a user is signed in. WordPress answers a signed-out visitor 401 itself, so their refusals are not worth a line.
	 */
	public function signed_in(): bool {
		return ( $this->signed_in )();
	}

	/**
	 * Records one call.
	 *
	 * @param string $ability The ability name.
	 * @param string $outcome 'ok', 'refused' or 'error'.
	 * @param string $detail  Why, when there is a reason.
	 */
	public function record( string $ability, string $outcome, string $detail = '' ): void {
		// Logging is a side effect: a failed write must never change the agent's result or its permission check.
		try {
			$detail = trim( (string) preg_replace( '/\s+/', ' ', $detail ) );
			if ( mb_strlen( $detail ) > self::DETAIL_LIMIT ) {
				$detail = mb_substr( $detail, 0, self::DETAIL_LIMIT ) . '…';
			}
			$line = ( $this->user )() . ' ' . $ability . ' ' . $outcome . ( '' === $detail ? '' : ' ' . $detail );

			$this->log->write( LogType::Agent, str_replace( array( "\r", "\n" ), ' ', $line ), true );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			return;
		}
	}
}
