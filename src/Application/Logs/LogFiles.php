<?php
/**
 * The stored logs, to read and to prune (Task TL3).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Logs;

use Affibloom\Domain\Logs\LogType;

/**
 * The stored logs, to read and to prune (F37 R3, R6; Task TL3).
 */
interface LogFiles {

	/** Days a log is kept (Lasso's clean-up). */
	public const KEEP_DAYS = 14;

	/**
	 * The newest log of a type, as text, or '' when there is none.
	 *
	 * @param LogType $type Which log.
	 */
	public function newest( LogType $type ): string;

	/**
	 * The path of the newest log file of a type, or '' when there is none. Only Affibloom's own files are ever answered
	 * (a name made of a day and the type), so a reader that takes this path reads nothing else.
	 *
	 * @param LogType $type Which log.
	 */
	public function newest_file( LogType $type ): string;

	/**
	 * The names of the log files older than KEEP_DAYS: the ones prune() deletes. Only reads; nothing is removed.
	 *
	 * @param int $now The time, as a Unix timestamp.
	 * @return list<string> File names only, never a path.
	 */
	public function expired( int $now ): array;

	/**
	 * Deletes the logs older than KEEP_DAYS.
	 *
	 * @param int $now The time, as a Unix timestamp.
	 * @return int How many files were deleted.
	 */
	public function prune( int $now ): int;
}
