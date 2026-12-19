<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityCatalogFactory;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use ReflectionClass;

/**
 * AG29: the catalog list moved out of Plugin into AbilityCatalogFactory. The same abilities, in the same order, and no
 * service built while they are listed.
 */
final class AbilityCatalogFactoryTest extends TestCase {

	/** The abilities of the plugin as Plugin listed them before the move: area by area, each area in its own order. */
	private const NAMES = array(
		'affibloom/get-system-status',
		'affibloom/list-groups',
		'affibloom/get-group',
		'affibloom/create-group',
		'affibloom/update-group',
		'affibloom/delete-group',
		'affibloom/add-group-products',
		'affibloom/remove-group-products',
		'affibloom/set-group-products',
		'affibloom/add-products-to-groups',
		'affibloom/list-fields',
		'affibloom/get-field',
		'affibloom/create-field',
		'affibloom/update-field',
		'affibloom/delete-field',
		'affibloom/list-products',
		'affibloom/get-product',
		'affibloom/list-product-locations',
		'affibloom/get-bulk-add-status',
		'affibloom/preview-product',
		'affibloom/update-product',
		'affibloom/create-products',
		'affibloom/start-bulk-add',
		'affibloom/trash-products',
		'affibloom/restore-products',
		'affibloom/delete-product',
		'affibloom/repoint-product',
		'affibloom/set-product-variants',
		'affibloom/set-product-fields',
		'affibloom/dismiss-product-alert',
		'affibloom/get-dashboard-summary',
		'affibloom/get-click-report',
		'affibloom/list-saved-views',
		'affibloom/list-jobs',
		'affibloom/list-link-issues',
		'affibloom/export-data',
		'affibloom/save-view',
		'affibloom/delete-view',
		'affibloom/list-tables',
		'affibloom/get-table',
		'affibloom/list-table-locations',
		'affibloom/preview-table',
		'affibloom/create-table',
		'affibloom/update-table',
		'affibloom/clone-table',
		'affibloom/delete-table',
		'affibloom/add-table-products',
		'affibloom/remove-table-product',
		'affibloom/set-table-product-badge',
		'affibloom/add-table-row',
		'affibloom/remove-table-row',
		'affibloom/add-table-row-field',
		'affibloom/remove-table-row-field',
		'affibloom/move-table-field',
		'affibloom/reorder-table',
		'affibloom/set-table-cell',
		'affibloom/preview-location',
		'affibloom/list-opportunities',
		'affibloom/list-posts-using-affibloom',
		'affibloom/set-opportunity-dismissed',
		'affibloom/assign-opportunity-product',
		'affibloom/create-products-from-detected-links',
		'affibloom/check-product-link',
		'affibloom/run-due-jobs',
		'affibloom/detect-affiliate-network',
		'affibloom/resolve-cloaked-link',
		'affibloom/inspect-post-links',
		'affibloom/parse-shortcode',
		'affibloom/build-shortcode',
		'affibloom/shortcode-reference',
		'affibloom/render-display',
		'affibloom/get-schema-preview',
		'affibloom/get-settings',
		'affibloom/get-display-settings',
		'affibloom/preview-display',
		'affibloom/list-icons',
		'affibloom/get-link-index-status',
		'affibloom/get-logs',
		'affibloom/get-amazon-status',
		'affibloom/search-amazon',
		'affibloom/lookup-amazon-item',
		'affibloom/refresh-product-amazon',
		'affibloom/start-amazon-bulk-sync',
		'affibloom/validate-amazon-credentials',
		'affibloom/set-default-tracking-id',
		'affibloom/update-settings',
		'affibloom/update-display-settings',
		'affibloom/reset-display-settings',
		'affibloom/apply-link-default-to-all',
		'affibloom/rebuild-link-index',
		'affibloom/add-icon',
		'affibloom/remove-icon',
		'affibloom/run-background-task',
		'affibloom/run-cleanup-task',
		'affibloom/repair-database',
		'affibloom/run-upgrade',
		'affibloom/dismiss-notice',
		'affibloom/import-product',
		'affibloom/migrate-product-meta',
		'affibloom/import-amazon-data',
		'affibloom/import-link-issue',
		'affibloom/import-clicks',
		'affibloom/set-original-link',
		'affibloom/manage-ai-text',
		'affibloom/put-table',
		'affibloom/guide',
	);

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private static function factory(): AbilityCatalogFactory {
		$unused    = static function (): never {
			throw new LogicException( 'A service was built while the catalog was listed.' );
		};
		$arguments = array();
		foreach ( ( new ReflectionClass( AbilityCatalogFactory::class ) )->getConstructor()?->getParameters() ?? array() as $parameter ) {
			$arguments[ $parameter->getName() ] = $unused;
		}

		return new AbilityCatalogFactory( ...$arguments );
	}

	public function test_the_catalog_lists_the_106_abilities_in_order(): void {
		$names = array_map( static fn( Ability $ability ): string => $ability->name, self::factory()->create()->all() );

		$this->assertCount( 106, $names );
		$this->assertSame( self::NAMES, $names );
	}

	public function test_every_definitions_class_is_in_the_catalog(): void {
		$listed = array();
		foreach ( self::factory()->create()->all() as $ability ) {
			$listed[ $ability->name ] = true;
		}
		$missing = array();
		foreach ( glob( __DIR__ . '/../../../../src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$class     = 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' );
			$arguments = array_fill( 0, ( new ReflectionClass( $class ) )->getConstructor()?->getNumberOfParameters() ?? 0, static fn() => null );
			foreach ( ( new $class( ...$arguments ) )->abilities() as $ability ) {
				if ( ! isset( $listed[ $ability->name ] ) ) {
					$missing[] = $ability->name;
				}
			}
		}

		$this->assertSame( array(), $missing, 'In a Definitions class but not in AbilityCatalogFactory::create()' );
	}

	public function test_the_catalog_follows_the_rules(): void {
		$this->assertSame( array(), CatalogRules::problems( self::factory()->create()->all() ) );
	}
}
