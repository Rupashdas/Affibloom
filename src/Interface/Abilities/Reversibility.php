<?php
/**
 * Whether a change that needs `confirm: true` can be undone.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * What an agent must do before it sends `confirm: true`. A permanent change (delete for good, merge, reset, replace
 * stored data) needs the user's answer: their request is not agreement. A reversible change (trash, which restore undoes)
 * needs only a clear request for exactly that change. The description sentence and the refusal message both come from here,
 * so they cannot drift apart.
 */
enum Reversibility {

	case Permanent;
	case Reversible;

	/**
	 * The sentence an ability's description starts with, by its confirm policy. An ability that always asks says it
	 * outright; one that asks only for the changes its own description names says so conditionally (most of its calls are
	 * ordinary edits that need no `confirm`); one that also asks before a read (`$reads`) applies the permanent rule to
	 * the stores only (manage-ai-text stores and reads, and deletes nothing).
	 *
	 * @param Confirm $confirm The ability's confirm policy.
	 * @param bool    $reads   Whether the ability asks before calls that only read.
	 */
	public function sentence( Confirm $confirm = Confirm::Always, bool $reads = false ): string {
		if ( self::Reversible === $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum method; the sniff reads this enum as plain code (as in Category).
			return __( 'This can be undone: a clear request from the user for exactly this change is enough to send confirm: true.', 'affibloom' );
		}
		if ( Confirm::When === $confirm ) {
			return __( 'When this call would make a change this description says cannot be undone, it is refused and lists it; the user\'s request is not agreement: name what will change (with its ID where it has one), say it cannot be undone, and wait for the user\'s answer before you send confirm: true.', 'affibloom' );
		}
		if ( $reads ) {
			return __( 'When this call stores something, that cannot be undone, and the user\'s request is not agreement: name what will change (with its ID where it has one), say it cannot be undone, and wait for the user\'s answer before you send confirm: true. A call that only reads changes nothing, but it asks for confirm: true too.', 'affibloom' );
		}

		return __( 'This cannot be undone, and the user\'s request is not agreement. Before you send confirm: true, name what will change (with its ID where it has one) to the user, say it cannot be undone, and wait for the user\'s answer.', 'affibloom' );
	}

	/**
	 * The message of the `affibloom_confirm_required` refusal, which is all a connector passes to the agent.
	 */
	public function refusal(): string {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum method; the sniff reads this enum as plain code (as in Category).
			self::Permanent  => __( 'This action changes or deletes data and cannot be undone, so the user\'s request is not agreement. Name what will change (with its ID where it has one) to the user, say it cannot be undone, and wait for the user\'s answer. Only then repeat the call with "confirm": true.', 'affibloom' ),
			self::Reversible => __( 'This action changes data, but it can be undone. A clear request from the user for exactly this change is enough: repeat the call with "confirm": true. When the request did not say what will change, ask the user first.', 'affibloom' ),
		};
	}
}
