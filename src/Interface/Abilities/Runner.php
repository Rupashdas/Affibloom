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
	 * @param AgentLog $log Where each outcome is recorded.
	 */
	public function __construct( private AgentLog $log ) {}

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
	 * 3. A missing `confirm` is a 400 `affibloom_confirm_required` that lists what would change; nothing is written.
	 * 4. Otherwise `execute` runs, and an error it throws becomes a `WP_Error`.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): (array<string, mixed>|WP_Error)
	 */
	public function execute( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ) {
			$input   = is_array( $input ) ? $input : array();
			$dry_run = $input['dry_run'] ?? false;

			if ( true === $dry_run ) {
				return $this->dry_run( $ability, $input );
			}
			if ( false !== $dry_run ) {
				// Not a boolean: the schema refuses it; if it got here, a preview or a write must not guess.
				return $this->refuse( $ability, Errors::no_dry_run() );
			}

			try {
				$refusal = $this->unconfirmed( $ability, $input );
				if ( null !== $refusal ) {
					return $this->refuse( $ability, $refusal );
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
				return Errors::confirm_required( null === $ability->preview ? array() : ( $ability->preview )( $input ) );
			case Confirm::When:
				$items = null === $ability->confirm_check ? array() : ( $ability->confirm_check )( $input );

				return array() === $items ? null : Errors::confirm_required( array( $ability->confirm_key => $items ) );
			default:
				return null;
		}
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
