<?php
/**
 * Runs an ability's closures for WordPress.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Closure;
use Throwable;
use WP_Error;

/**
 * Wraps an ability's permission and execute closures for `wp_register_ability` (Phase A design 4.1, 4.3). The
 * confirmation is checked here, not in the permission callback: core replaces a permission callback's WP_Error with a
 * generic one, so the agent would never learn what to do.
 */
final class Runner {

	/**
	 * Builds the runner.
	 *
	 * @param AgentLog                    $log        Where each outcome is recorded.
	 * @param (Closure(): RateGuard)|null $rate_guard Builds the rate-limit, quota and job-slot guard when an `open_world` ability runs (so listing builds nothing); null refuses every `open_world` ability (503).
	 */
	public function __construct( private AgentLog $log, private ?Closure $rate_guard = null ) {}

	/**
	 * The permission callback for an ability.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): bool
	 */
	public function permit( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ): bool {
			$allowed = ( $ability->permission )( is_array( $input ) ? $input : array() );
			if ( ! $allowed && $this->log->signed_in() ) {
				$this->log->record( $ability->name, 'refused', 'permission' );
			}

			return $allowed;
		};
	}

	/**
	 * The execute callback for an ability, applying the one rule for `dry_run` and `confirm` (plan part 3, "Confirm and dry
	 * run"), after core has checked the input schema and the permission callback:
	 *
	 * 1. `dry_run: true` answers the `preview` and never runs `execute`; no `confirm` is needed, and the dry run wins when
	 *    `confirm: true` is also sent. An ability with no preview refuses it with a 400.
	 * 2. `Confirm::Always` needs `confirm: true`; `Confirm::When` needs it only when its check lists something.
	 * 3. A missing `confirm` is a 400 `affibloom_confirm_required`; nothing is written. Its data lists what would change when that is known in advance (`confirm_key` for `When`, the preview's figures for `Always`).
	 * 4. An `open_world` ability then meets `RateGuard`: the per-user rate limit first (it counts the call), then, for a call
	 *    that may spend quota, the quota reserve, and for background work the job slots, each a 429. A dry run never does.
	 * 5. Otherwise `execute` runs, and an error it throws becomes a `WP_Error`.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): (array<string, mixed>|WP_Error)
	 */
	public function execute( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ) {
			$input = is_array( $input ) ? $input : array();

			// WordPress 7.2 turns a boolean-like `dry_run` or `confirm` ("true", "0", 1 …) into a real boolean before the
			// ability runs; 7.1 only validates it, so the raw value arrives here. Treat both versions alike: what core's
			// rest_is_boolean() accepts counts as its boolean, and anything else is refused with nothing run.
			foreach ( array( 'dry_run', 'confirm' ) as $key ) {
				if ( ! array_key_exists( $key, $input ) || null === $input[ $key ] ) {
					continue;
				}
				$flag = self::as_boolean( $input[ $key ] );
				if ( null === $flag ) {
					return $this->refuse( $ability, self::not_boolean() );
				}
				$input[ $key ] = $flag;
			}
			$dry_run = $input['dry_run'] ?? false;
			if ( $dry_run ) {
				return $this->dry_run( $ability, $input );
			}

			try {
				$refusal = $this->unconfirmed( $ability, $input );
				if ( null !== $refusal ) {
					return $this->refuse( $ability, $refusal );
				}
				if ( self::metered( $ability ) && null === $this->rate_guard ) {
					// Fail closed: an ability that reaches outside the site, with nothing to meter it, must not run (a wiring mistake, not the agent's).
					return $this->refuse( $ability, Errors::no_rate_guard() );
				}
				$limit = $this->limit( $ability, $input );
				if ( null !== $limit ) {
					return $this->failure( $ability, $limit );
				}
				$answer = ( $ability->execute )( $input );
			} catch ( Throwable $e ) {
				return $this->failure( $ability, $e );
			}
			$this->log->record( $ability->name, 'ok' );

			return $answer;
		};
	}

	/**
	 * The boolean a `dry_run` or `confirm` value stands for, exactly as core's rest_is_boolean() and rest_sanitize_boolean()
	 * read it (true, false, "true", "false" in any case, "1", "0", 1, 0), or null for anything else.
	 *
	 * @param mixed $value The value sent.
	 */
	private static function as_boolean( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			$value = strtolower( $value );
			if ( in_array( $value, array( 'true', '1' ), true ) ) {
				return true;
			}
			return in_array( $value, array( 'false', '0' ), true ) ? false : null;
		}
		if ( is_int( $value ) && in_array( $value, array( 0, 1 ), true ) ) {
			return 1 === $value;
		}

		return null;
	}

	/**
	 * The refusal for a `dry_run` or `confirm` that does not stand for true or false.
	 */
	private static function not_boolean(): WP_Error {
		return new WP_Error( 'affibloom_invalid_input', __( 'dry_run and confirm must be true or false.', 'affibloom' ), array( 'status' => 400 ) );
	}

	/**
	 * A `dry_run: true` call: the preview's answer with `dry_run: true`, and nothing written.
	 *
	 * @param Ability              $ability The ability.
	 * @param array<string, mixed> $input   Its input.
	 * @return array<string, mixed>|WP_Error
	 */
	private function dry_run( Ability $ability, array $input ): array|WP_Error {
		if ( null === $ability->preview ) {
			// The input schema leaves `dry_run` out of an ability with no preview, so only a caller that skipped it gets here.
			return $this->refuse( $ability, Errors::no_dry_run() );
		}
		try {
			$answer = array_merge( ( $ability->preview )( $input ), array( 'dry_run' => true ) );
		} catch ( Throwable $e ) {
			return $this->failure( $ability, $e );
		}
		$this->log->record( $ability->name, 'ok', 'dry_run' );

		return $answer;
	}

	/**
	 * The refusal for a call that needs `confirm: true` and has not got it, or null when it may run.
	 *
	 * @param Ability              $ability The ability.
	 * @param array<string, mixed> $input   Its input.
	 */
	private function unconfirmed( Ability $ability, array $input ): ?WP_Error {
		if ( true === ( $input['confirm'] ?? null ) ) {
			return null;
		}
		switch ( $ability->confirm ) {
			case Confirm::Always:
				// The preview, when there is one, tells the agent the figures to put to the user.
				return Errors::confirm_required(
					null === $ability->preview ? array() : ( $ability->preview )( $input ),
					null !== $ability->confirm_reads && true === ( $ability->confirm_reads )( $input ),
					$ability->reversibility
				);
			case Confirm::When:
				$items = null === $ability->confirm_check ? array() : ( $ability->confirm_check )( $input );

				return array() === $items ? null : Errors::confirm_required( array( $ability->confirm_key => $items ), false, $ability->reversibility );
			default:
				return null;
		}
	}

	/**
	 * What the rate limit, quota and job slots say to this call, or null when it may run. Only an `open_world` ability, or one that spends quota (whatever it is marked), is asked (and `execute` refuses one that has no guard before it gets here).
	 *
	 * @param Ability              $ability The ability.
	 * @param array<string, mixed> $input   Its input.
	 */
	private function limit( Ability $ability, array $input ): ?AbilityFailure {
		if ( ! self::metered( $ability ) || null === $this->rate_guard ) {
			return null;
		}
		$spends = $ability->spends_quota && ( null === $ability->spends_quota_when || ( $ability->spends_quota_when )( $input ) );

		return ( $this->rate_guard )()->check( $spends, $ability->background );
	}

	/**
	 * Whether the ability meets the guard: it reaches outside the site, or it may spend quota (so a spender wrongly marked closed-world is still metered).
	 *
	 * @param Ability $ability The ability.
	 */
	private static function metered( Ability $ability ): bool {
		return $ability->annotations->open_world || $ability->spends_quota;
	}

	/**
	 * Logs and returns a refusal.
	 *
	 * @param Ability  $ability The ability.
	 * @param WP_Error $refusal What the agent is told.
	 */
	private function refuse( Ability $ability, WP_Error $refusal ): WP_Error {
		$this->log->record( $ability->name, 'refused', $refusal->get_error_code() );

		return $refusal;
	}

	/**
	 * What an error thrown by the ability, its preview or its check becomes: a failure it chose to tell the agent about, one
	 * the REST layer answers (`Errors::from`), or the generic `affibloom_failed` with the reason only in the log.
	 *
	 * @param Ability   $ability The ability.
	 * @param Throwable $e       What was thrown.
	 */
	private function failure( Ability $ability, Throwable $e ): WP_Error {
		$failure = $e instanceof AbilityFailure ? $e : Errors::from( $e );
		if ( null === $failure ) {
			$this->log->record( $ability->name, 'error', $e::class . ': ' . $e->getMessage() );

			return Errors::failed();
		}
		$this->log->record( $ability->name, 'refused', $failure->error_code );

		return new WP_Error( $failure->error_code, $failure->getMessage(), array_merge( $failure->data, array( 'status' => $failure->status ) ) );
	}
}
