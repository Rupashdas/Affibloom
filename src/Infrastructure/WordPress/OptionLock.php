<?php
/**
 * A lock as one option holding its expiry time.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Upgrade\RenewableLock;

/**
 * A lock as one option holding its expiry time, as Lasso's lasso_db_migration_lock_v2. A missing lock is taken with one
 * INSERT IGNORE (add_option() writes ON DUPLICATE KEY UPDATE, so two requests could both win, and it skips its check
 * when the request's cache already lists the name as missing), and only the request whose insert affected a row holds
 * it. A lock left by a request that died expires and is cleared.
 *
 * The option's value is the expiry, a bar and the holder's token (`1767225600|9f2c...`), so a leading integer cast still
 * reads the expiry. Release and renew only act on a lock that carries this holder's own token and has not expired: a run that outlasted its
 * lock cannot remove or extend the lock another run took after it.
 */
final class OptionLock implements RenewableLock {

	/**
	 * This holder's token, made when it takes the lock.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Builds the lock.
	 *
	 * @param string $name    The option's name.
	 * @param int    $seconds How long a lock lasts if its request dies before releasing it.
	 */
	public function __construct( private string $name, private int $seconds ) {}

	/**
	 * Takes the lock. False when another request holds it and it has not expired.
	 *
	 * An expired lock is replaced by one conditional write that only succeeds while the stored value is still the one
	 * read, so of two requests that both saw it expired only one takes it.
	 */
	public function acquire(): bool {
		$this->token = bin2hex( random_bytes( 8 ) );
		$taken       = $this->add();
		if ( ! $taken ) {
			$old = get_option( $this->name, false );
			if ( false === $old ) {
				$taken = $this->add();
			} elseif ( (int) $old < time() ) {
				$taken = $this->swap( (string) $old, $this->value() );
			}
		}
		if ( ! $taken ) {
			$this->token = '';
		}

		return $taken;
	}

	/**
	 * Pushes the expiry out by the full term, when the lock still carries this holder's token and has not expired.
	 *
	 * @return bool False when it no longer does (or it already expired, so another run may be taking it).
	 */
	public function renew(): bool {
		$stored = $this->mine();
		if ( null === $stored ) {
			return false;
		}
		$next = $this->value();
		if ( $next === $stored ) {
			// Same second as the take or the last renewal: the value would not change, and MySQL reports no row for that.
			return true;
		}

		return $this->swap( $stored, $next );
	}

	/**
	 * Gives the lock back, when it still carries this holder's token and has not expired.
	 */
	public function release(): void {
		$stored = $this->mine();
		if ( null !== $stored ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A conditional delete of the lock's own option, so a lock another run took meanwhile stays.
			$wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => $this->name,
					'option_value' => $stored,
				)
			);
			$this->forget_cache();
		}
		$this->token = '';
	}

	/**
	 * Whether the lock is held and not yet expired. Only reads.
	 */
	public function is_held(): bool {
		return (int) get_option( $this->name ) >= time();
	}

	/**
	 * The stored value when it is the lock this holder took and it has not expired; null otherwise.
	 */
	private function mine(): ?string {
		if ( '' === $this->token ) {
			return null;
		}
		$stored = (string) get_option( $this->name, '' );
		$parts  = explode( '|', $stored, 2 );
		if ( ! isset( $parts[1] ) || ! hash_equals( $this->token, $parts[1] ) || (int) $parts[0] < time() ) {
			return null;
		}

		return $stored;
	}

	/**
	 * Replaces the stored value with a new one only while it still is `$old`: false when it changed meanwhile.
	 *
	 * @param string $old The value that was read.
	 * @param string $replacement The value to store.
	 */
	private function swap( string $old, string $replacement ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One atomic compare-and-set on the lock's own option; add_option() cannot replace a value.
		$changed = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $replacement ),
			array(
				'option_name'  => $this->name,
				'option_value' => $old,
			)
		);
		$this->forget_cache();

		return 1 === $changed;
	}

	/**
	 * Drops the cached copies of the option after a direct write.
	 */
	private function forget_cache(): void {
		wp_cache_delete( $this->name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && array_key_exists( $this->name, $all ) ) {
			wp_cache_delete( 'alloptions', 'options' ); // An old autoloaded row.
		}
	}

	/**
	 * The value to store: the expiry and this holder's token.
	 */
	private function value(): string {
		return ( time() + $this->seconds ) . '|' . $this->token;
	}

	/**
	 * Creates the option with this lock's expiry, not autoloaded; false when it exists. One INSERT IGNORE, so exactly
	 * one of two requests that both found it missing affects a row.
	 */
	private function add(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic create-if-missing of the lock's own option; add_option() would overwrite on a duplicate.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $this->name, $this->value() ) );
		$this->forget_cache();

		return 1 === $inserted;
	}
}
