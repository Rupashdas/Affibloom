<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Tests\Unit\TestCase;

/**
 * The schema fragments the write abilities share (AG29).
 */
final class SchemasWriteTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	public function test_confirm_and_dry_run_are_described_booleans(): void {
		$this->assertSame( 'boolean', Schemas::confirm()['type'] );
		$this->assertStringContainsString( 'only after the user agreed', Schemas::confirm()['description'] );
		$this->assertStringContainsString( 'Without it nothing is written', Schemas::confirm()['description'] );
		$this->assertStringContainsString( 'when that can be known in advance', Schemas::confirm()['description'], 'Not every refusal lists what would change.' );
		$this->assertStringNotContainsString( 'lists what would change', Schemas::confirm()['description'] );
		$this->assertSame( 'boolean', Schemas::dry_run()['type'] );
		$this->assertStringContainsString( 'nothing is written', Schemas::dry_run()['description'] );
	}

	public function test_ids_are_one_to_max_unique_positive_integers(): void {
		$this->assertSame(
			array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => 50,
				'uniqueItems' => true,
			),
			Schemas::ids( 50 )
		);
	}

	public function test_a_revision_is_a_non_negative_integer(): void {
		$this->assertSame(
			array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			Schemas::revision()
		);
	}

	public function test_the_fragments_use_no_keyword_part_1_forbids(): void {
		$fragment = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => array(),
			'properties'           => array(
				'confirm' => Schemas::confirm(),
				'dry_run' => Schemas::dry_run(),
				'ids'     => Schemas::ids( 10 ),
				'rev'     => Schemas::revision(),
			),
		);
		$ability  = ( new \ReflectionClass( \Affibloom\Interface\Abilities\Ability::class ) )->newInstance(
			'affibloom/set-things',
			'Set things',
			'Sets things.',
			\Affibloom\Interface\Abilities\Category::System,
			\Affibloom\Interface\Abilities\Annotations::read(),
			$fragment,
			array(),
			static fn(): bool => true,
			static fn(): array => array()
		);

		$problems = implode( "\n", CatalogRules::problems( array( $ability ) ) );

		$this->assertStringNotContainsString( 'outside core', $problems );
	}
}
