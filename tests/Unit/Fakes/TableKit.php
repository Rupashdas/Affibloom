<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Tables\TableService;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;

/**
 * A TableService built on in-memory parts, for the tests of the table list, the table data and the table abilities.
 */
final class TableKit {

	public InMemoryTables $tables;
	public InMemoryTableLocations $locations;
	public InMemoryProductRepository $products;
	public InMemoryGroupRepository $groups;

	public function __construct() {
		$this->tables    = new InMemoryTables();
		$this->locations = new InMemoryTableLocations();
		$this->products  = new InMemoryProductRepository();
		$this->groups    = new InMemoryGroupRepository();
	}

	public function service(): TableService {
		return new TableService(
			$this->tables,
			$this->locations,
			$this->products,
			new TableValues( static fn( Product $product ): string => 'https://site.test/go/' . $product->id . '/' ),
			static fn(): FieldLibrary => FieldLibrary::from_array( array() ),
			new GroupService( $this->groups, $this->products )
		);
	}

	/**
	 * A stored product, by name; the changes are Product::with() keys.
	 *
	 * @param array<string, mixed> $changes What differs from a plain product.
	 */
	public function product( string $name, array $changes = array() ): int {
		$product = Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . rawurlencode( strtolower( $name ) ) ), Settings::from_array( array() ) );

		return (int) $this->products->save( $product->with( $changes ) )->id;
	}
}
