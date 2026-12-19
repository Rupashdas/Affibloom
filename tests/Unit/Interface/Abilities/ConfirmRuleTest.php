<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Item 13: a request is not agreement to a permanent change. The rule is said the same way in the description, the
 * `confirm` input, the refusal and the guide.
 */
final class ConfirmRuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private static function ability( ?Reversibility $kind, Confirm $confirm = Confirm::Always, ?\Closure $reads = null ): Ability {
		return new Ability(
			'affibloom/delete-thing',
			'Delete thing',
			'Deletes a thing.',
			Category::System,
			new Annotations( false, true, false, false ),
			array(),
			array(),
			static fn(): bool => true,
			static fn(): array => array(),
			confirm: $confirm,
			confirm_reads: $reads,
			reversibility: $kind
		);
	}

	public function test_the_two_kinds_have_different_sentences_and_messages(): void {
		$this->assertNotSame( Reversibility::Permanent->sentence(), Reversibility::Reversible->sentence() );
		$this->assertNotSame( Reversibility::Permanent->refusal(), Reversibility::Reversible->refusal() );
	}

	public function test_a_permanent_description_starts_with_the_rule_that_a_request_is_not_agreement(): void {
		$description = self::ability( Reversibility::Permanent )->description;

		$this->assertStringStartsWith( Reversibility::Permanent->sentence(), $description );
		$this->assertStringEndsWith( 'Deletes a thing.', $description );
		foreach ( array( 'cannot be undone', 'is not agreement', 'ID', 'wait for the user', 'confirm: true' ) as $words ) {
			$this->assertStringContainsString( $words, Reversibility::Permanent->sentence() );
		}
	}

	public function test_a_reversible_description_says_a_clear_request_for_that_item_is_enough(): void {
		$this->assertStringStartsWith( Reversibility::Reversible->sentence(), self::ability( Reversibility::Reversible )->description );
		foreach ( array( 'can be undone', 'clear request', 'exactly this change', 'confirm: true' ) as $words ) {
			$this->assertStringContainsString( $words, Reversibility::Reversible->sentence() );
		}
		$this->assertStringNotContainsString( 'is not agreement', Reversibility::Reversible->sentence() );
	}

	public function test_the_permanent_wording_does_not_ask_for_ids_an_item_may_not_have(): void {
		foreach ( array( Reversibility::Permanent->sentence(), Reversibility::Permanent->sentence( Confirm::When ), Reversibility::Permanent->refusal() ) as $text ) {
			$this->assertStringContainsStringIgnoringCase( 'name what will change (with its ID where it has one)', $text );
			$this->assertStringNotContainsString( 'items and their IDs', $text );
		}
		$this->assertStringNotContainsString( 'items and their IDs', Schemas::confirm()['description'] );
	}

	public function test_a_when_ability_gets_a_conditional_sentence_not_an_unconditional_one(): void {
		$when   = Reversibility::Permanent->sentence( Confirm::When );
		$always = Reversibility::Permanent->sentence();

		$this->assertNotSame( $always, $when );
		$this->assertStringStartsWith( 'When this call would make a change this description says cannot be undone, it is refused and lists it', $when );
		foreach ( array( 'cannot be undone', 'is not agreement', 'ID', 'wait for the user', 'confirm: true' ) as $words ) {
			$this->assertStringContainsString( $words, $when );
		}
		$this->assertStringStartsNotWith( 'This cannot be undone', $when );
		$description = self::ability( Reversibility::Permanent, Confirm::When )->description;
		$this->assertStringStartsWith( $when, $description );
		$this->assertStringEndsWith( 'Deletes a thing.', $description );
		$this->assertSame( Reversibility::Reversible->sentence(), Reversibility::Reversible->sentence( Confirm::When ) );
	}

	public function test_an_ability_that_asks_before_reads_does_not_call_a_read_permanent(): void {
		$reads = static fn(): bool => false;
		$text  = Reversibility::Permanent->sentence( Confirm::Always, true );

		$this->assertNotSame( Reversibility::Permanent->sentence(), $text );
		$this->assertStringStartsNotWith( 'This cannot be undone', $text );
		$this->assertStringContainsString( 'stores something', $text );
		$this->assertStringNotContainsString( 'deletes', $text );
		$this->assertStringContainsString( 'only reads', $text );
		foreach ( array( 'cannot be undone', 'is not agreement', 'ID', 'wait for the user', 'confirm: true' ) as $words ) {
			$this->assertStringContainsString( $words, $text );
		}
		$this->assertStringStartsWith( $text, self::ability( Reversibility::Permanent, Confirm::Always, $reads )->description );
	}

	public function test_an_ability_that_declares_nothing_keeps_its_description(): void {
		$this->assertSame( 'Deletes a thing.', self::ability( null )->description );
	}

	public function test_the_confirm_input_says_the_agent_sends_it_only_after_the_user_answered(): void {
		$text = Schemas::confirm()['description'];

		$this->assertStringContainsString( 'cannot be undone', $text );
		$this->assertStringContainsString( 'is not agreement', $text );
		$this->assertStringContainsString( 'wait for the user', $text );
		$this->assertStringContainsString( 'clear request', $text );
		$this->assertStringNotContainsString( 'only after the user agreed', $text );
	}

	public function test_the_permanent_refusal_names_what_to_do_and_keeps_code_status_and_data(): void {
		$refusal = Errors::confirm_required( array( 'would_remove' => array( array( 'id' => 4 ) ) ), false, Reversibility::Permanent );

		$this->assertSame( 'affibloom_confirm_required', $refusal->get_error_code() );
		$this->assertSame( array( 'would_remove' => array( array( 'id' => 4 ) ), 'status' => 400 ), $refusal->get_error_data() );
		$this->assertSame( Reversibility::Permanent->refusal(), $refusal->get_error_message() );
		foreach ( array( 'cannot be undone', 'is not agreement', 'ID', 'wait for the user', '"confirm": true' ) as $words ) {
			$this->assertStringContainsString( $words, $refusal->get_error_message() );
		}
	}

	public function test_the_reversible_refusal_accepts_a_clear_request(): void {
		$refusal = Errors::confirm_required( array(), false, Reversibility::Reversible );

		$this->assertSame( array( 'status' => 400 ), $refusal->get_error_data() );
		$this->assertSame( Reversibility::Reversible->refusal(), $refusal->get_error_message() );
		$this->assertStringContainsString( 'can be undone', $refusal->get_error_message() );
		$this->assertStringContainsString( 'clear request', $refusal->get_error_message() );
		$this->assertStringContainsString( '"confirm": true', $refusal->get_error_message() );
		$this->assertStringNotContainsString( 'is not agreement', $refusal->get_error_message() );
	}

	public function test_without_a_declared_kind_the_refusal_is_the_strict_one(): void {
		$this->assertSame( Reversibility::Permanent->refusal(), Errors::confirm_required()->get_error_message() );
	}

	public function test_the_read_only_refusal_stays(): void {
		$message = Errors::confirm_required( array(), true )->get_error_message();

		$this->assertStringStartsWith( 'This call only reads', $message );
		$this->assertStringNotContainsString( 'changes or deletes', $message );
	}

	public function test_the_runner_refuses_with_the_message_of_the_abilitys_kind(): void {
		$runner = new Runner( AgentLogTest::silent() );

		$this->assertSame( Reversibility::Reversible->refusal(), $runner->execute( self::ability( Reversibility::Reversible ) )( array() )->get_error_message() );
		$this->assertSame( Reversibility::Permanent->refusal(), $runner->execute( self::ability( Reversibility::Permanent ) )( array() )->get_error_message() );
	}

	public function test_a_confirm_when_ability_refuses_with_its_kind_too(): void {
		$ability = new Ability(
			'affibloom/set-things',
			'Set things',
			'Sets things.',
			Category::System,
			new Annotations( false, true, false, false ),
			array(),
			array(),
			static fn(): bool => true,
			static fn(): array => array(),
			confirm: Confirm::When,
			confirm_check: static fn(): array => array( array( 'id' => 3 ) ),
			reversibility: Reversibility::Reversible
		);

		$this->assertSame( Reversibility::Reversible->refusal(), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() )->get_error_message() );
	}

	public function test_the_catalog_rule_flags_a_confirm_ability_that_declares_nothing_and_a_wrong_declaration(): void {
		$undeclared = self::ability( null );
		$stray      = self::ability( Reversibility::Permanent, Confirm::Never );

		$this->assertContains( 'affibloom/delete-thing: a confirm ability must declare reversibility (Reversibility::Permanent or Reversibility::Reversible)', array_filter( CatalogRules::problems( array( $undeclared ) ), static fn( string $p ): bool => str_contains( $p, 'declare reversibility' ) ) );
		$this->assertNotEmpty( array_filter( CatalogRules::problems( array( $stray ) ), static fn( string $p ): bool => str_contains( $p, 'only an ability with a confirm policy' ) ) );
	}

	public function test_the_catalog_rule_wants_the_sentence_of_the_confirm_policy(): void {
		$wrong = new Ability(
			'affibloom/set-things',
			'Set things',
			Reversibility::Permanent->sentence() . ' Sets things.',
			Category::System,
			new Annotations( false, true, false, false ),
			array(),
			array(),
			static fn(): bool => true,
			static fn(): array => array(),
			confirm: Confirm::When,
			confirm_check: static fn(): array => array(),
			reversibility: Reversibility::Permanent
		);
		// The constructor puts the right sentence first, so a description that already holds the wrong one is still caught.
		$this->assertStringStartsWith( Reversibility::Permanent->sentence( Confirm::When ), $wrong->description );
		$this->assertSame( array(), array_filter( CatalogRules::problems( array( $wrong ) ), static fn( string $p ): bool => str_contains( $p, 'confirm sentence' ) ) );
		$this->assertStringNotContainsString( 'This cannot be undone', substr( $wrong->description, 0, 40 ) );
	}

	public function test_the_guide_states_the_rule(): void {
		$guide = (string) file_get_contents( __DIR__ . '/../../../../src/Interface/Abilities/guide.md' );

		foreach ( array( 'is not agreement', 'cannot be undone', 'wait for', 'clear request', 'not proof', 'approval' ) as $words ) {
			$this->assertStringContainsString( $words, $guide );
		}
	}
}
