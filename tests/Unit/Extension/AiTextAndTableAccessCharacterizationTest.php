<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Display\AiTextService;
use Affibloom\Domain\Display\AiText;
use Affibloom\Domain\Display\AiTextRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TableProduct;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Extension\AiTextAccess;
use Affibloom\Extension\TableAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryTables;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Phase A, Task AG55, written first against the unchanged code: what `TableAccess::put` and `AiTextAccess::store` do for
 * valid input today, which the Lasso Migrator relies on and the new abilities must not change. A "valid input" call keeps
 * answering and storing as pinned here; a refused call writes nothing.
 */
final class AiTextAndTableAccessCharacterizationTest extends TestCase {

	private InMemoryProductRepository $products;
	private InMemoryTables $tables;
	private int $one;
	private int $two;

	/** @var array<string, string> The AI texts kept, by key. */
	private array $texts = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		$this->products = new InMemoryProductRepository();
		$this->tables   = new InMemoryTables();
		$this->texts    = array();
		$this->one      = $this->make_product( 'One' );
		$this->two      = $this->make_product( 'Two' );
	}

	private function make_product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://a.example/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	private function access(): TableAccess {
		return new TableAccess( $this->tables, static fn ( int $field ): bool => $field < 1000, $this->products );
	}

	/** @return array<string, mixed> */
	private function table_data(): array {
		return array(
			'name'            => ' Shoes ',
			'style'           => 'row',
			'theme'           => 'Geek',
			'show_headers'    => false,
			'show_field_name' => true,
			'products'        => array(
				array( 'id' => $this->one, 'badge' => ' Best ' ),
				array( 'id' => $this->two ),
			),
			'groups'          => array(
				array( 'id' => 'g_a', 'fields' => array( '5', 6 ) ),
			),
			'values'          => array(
				$this->one => array( 5 => '<script>x</script>Raw', 6 => 7 ),
			),
		);
	}

	private function ai_texts(): AiTextAccess {
		return new AiTextAccess(
			new AiTextService(
				new class( $this ) implements AiTextRepository {
					public function __construct( private AiTextAndTableAccessCharacterizationTest $test ) {}
					public function find( string $key ): ?string {
						return $this->test->texts()[ $key ] ?? null;
					}
					public function save( string $key, string $text ): void {
						$this->test->keep( $key, $text );
					}
					public function all(): array {
						return $this->test->texts();
					}
				}
			)
		);
	}

	/** @return array<string, string> */
	public function texts(): array {
		return $this->texts;
	}

	public function keep( string $key, string $text ): void {
		$this->texts[ $key ] = $text;
	}

	// TableAccess::put.

	public function test_put_makes_a_new_table_at_revision_zero_and_stores_every_part_as_given(): void {
		$id    = $this->access()->put( 0, $this->table_data() );
		$table = $this->tables->get( $id );

		$this->assertInstanceOf( Table::class, $table );
		$this->assertSame( 'Shoes', $table->name, 'The name is trimmed' );
		$this->assertSame( TableStyle::Row, $table->style );
		$this->assertSame( 'Geek', $table->theme );
		$this->assertFalse( $table->show_headers );
		$this->assertTrue( $table->show_field_name );
		$this->assertSame( 0, $table->revision, 'A new table starts at revision 0 (the builder starts at 1)' );
		$this->assertEquals( array( new TableProduct( $this->one, 'Best' ), new TableProduct( $this->two, '' ) ), $table->products );
		$this->assertSame( array( array( 'id' => 'g_a', 'fields' => array( 5, 6 ) ) ), $table->groups );
		$this->assertSame( array( $this->one => array( 5 => '<script>x</script>Raw', 6 => '7' ) ), $table->values, 'Cells are kept as given, not cleaned' );
	}

	public function test_put_replaces_the_whole_table_in_place_and_bumps_the_revision_without_a_check(): void {
		$id = $this->access()->put( 0, $this->table_data() );
		$this->access()->put( $id, $this->table_data() );
		$again = $this->access()->put(
			$id,
			array(
				'name'     => 'Only a name',
				'products' => array( array( 'id' => $this->two, 'badge' => 'New' ) ),
			)
		);
		$table = $this->tables->get( $id );

		$this->assertSame( $id, $again );
		$this->assertSame( 1, count( $this->tables->stored ), 'Replaced in place, not added' );
		$this->assertSame( 2, $table->revision, 'Each replace is the stored revision plus one, whatever the caller saw' );
		$this->assertSame( 'Only a name', $table->name );
		$this->assertEquals( array( new TableProduct( $this->two, 'New' ) ), $table->products, 'The other product is dropped' );
		$this->assertSame( array(), $table->groups, 'A part left out is emptied: its fields are removed' );
		$this->assertSame( array(), $table->values, 'and so are the cells' );
		$this->assertSame( TableStyle::Column, $table->style, 'A setting left out goes back to its default' );
		$this->assertSame( 'Cactus', $table->theme );
		$this->assertTrue( $table->show_headers );
		$this->assertFalse( $table->show_field_name );
	}

	public function test_put_refuses_a_blank_name_an_unknown_product_an_unknown_field_and_a_gone_table_and_writes_nothing(): void {
		$id     = $this->access()->put( 0, $this->table_data() );
		$before = $this->tables->get( $id );
		$cases  = array(
			'name: table_title_blank'       => array( $id, array( 'name' => '  ' ) + $this->table_data() ),
			'products: product_invalid (9999)' => array( $id, array( 'products' => array( array( 'id' => 9999 ) ) ) + $this->table_data() ),
			'groups: field_invalid (1000)'  => array( $id, array( 'groups' => array( array( 'id' => 'g', 'fields' => array( 1000 ) ) ) ) + $this->table_data() ),
			'No table 77.'                  => array( 77, $this->table_data() ),
		);
		foreach ( $cases as $message => $case ) {
			try {
				$this->access()->put( $case[0], $case[1] );
				$this->fail( "$message was not refused" );
			} catch ( InvalidArgumentException $refused ) {
				$this->assertSame( $message, $refused->getMessage() );
			}
		}
		$this->assertSame( $before, $this->tables->get( $id ), 'The table is as it was' );
		$this->assertCount( 1, $this->tables->stored );
	}

	// AiTextAccess::store.

	public function test_store_keeps_the_text_as_given_under_lassos_key_and_replaces_an_earlier_one(): void {
		$this->ai_texts()->store( ' Best shoes? ', '', '<p>One</p><script>x</script>' );

		$this->assertSame( array( AiText::key( 'Best shoes?', 'html' ) => '<p>One</p><script>x</script>' ), $this->texts, 'Not cleaned here: the draw cleans it' );
		$this->ai_texts()->store( 'Best shoes?', 'markdown', '<p>Two</p>' );
		$this->ai_texts()->store( 'Best shoes?', 'text', 'Plain' );

		$this->assertSame( '<p>Two</p>', $this->texts[ AiText::key( 'Best shoes?', 'html' ) ], 'An unknown format is html; the earlier text is replaced' );
		$this->assertSame( 'Plain', $this->texts[ AiText::key( 'Best shoes?', 'text' ) ] );
		$this->assertCount( 2, $this->texts );
	}

	public function test_store_ignores_a_blank_prompt_and_a_text_with_no_words(): void {
		$this->ai_texts()->store( '  ', 'html', '<p>One</p>' );
		$this->ai_texts()->store( 'Prompt', 'html', '<p> </p><script></script>' );

		$this->assertSame( array(), $this->texts );
	}
}
