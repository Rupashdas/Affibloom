<?php
namespace Affibloom\Tests\Integration;

use Affibloom\Infrastructure\Schema\Table;
use Affibloom\Infrastructure\WordPress\PostMetaDueAmazonData;
use Affibloom\Infrastructure\WordPress\ProductPostType;
use Affibloom\Infrastructure\WordPress\TableAmazonProductRepository;
use Affibloom\Infrastructure\WordPress\TableLinkLocationRepository;
use WP_UnitTestCase;

/**
 * The hourly Amazon refresh's due rows (C1 R38, Task C1E): due() lists what count() counts, missing rows first, then
 * the oldest. Staging 2026-11-30: on MariaDB (the live host's, and wp-env's) `ORDER BY updated IS NOT NULL` named an
 * aggregate's alias inside an expression, which MariaDB refuses ("Reference 'updated' not supported"); due() then
 * returned nothing and the refresh never asked Amazon, while MySQL (the Local site's) ran it. Runs only where wp-env is
 * available (progress.md, deviation 10).
 */
final class DueAmazonDataTest extends WP_UnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		( new Table( TableAmazonProductRepository::TABLE, TableAmazonProductRepository::COLUMNS ) )->create();
		( new Table( TableLinkLocationRepository::TABLE, TableLinkLocationRepository::COLUMNS ) )->create();
	}

	private function product( string $asin ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => ProductPostType::NAME,
				'post_status' => 'publish',
				'meta_input'  => array(
					'_affibloom_type'           => 'amazon',
					'_affibloom_asin'           => $asin,
					'_affibloom_amazon_country' => 'us',
					'_affibloom_url'            => 'https://www.amazon.com/dp/' . $asin . '?tag=vbvault-20',
				),
			)
		);
	}

	private function row( string $asin, string $updated ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . TableAmazonProductRepository::TABLE,
			array(
				'asin'          => $asin,
				'country'       => 'us',
				'name'          => $asin,
				'base_url'      => '',
				'monetized_url' => '',
				'image'         => '',
				'features'      => '[]',
				'source'        => 'imported',
				'last_updated'  => $updated,
			)
		);
	}

	public function test_due_lists_what_count_counts_missing_first_then_oldest(): void {
		$this->product( 'B0TEST0001' );
		$this->product( 'B0TEST0002' );
		$this->product( 'B0TEST0003' );
		$this->product( 'B0TEST0004' );
		$this->row( 'B0TEST0002', '2026-11-20 00:00:00' );
		$this->row( 'B0TEST0003', '2026-11-10 00:00:00' );
		$this->row( 'B0TEST0004', '2026-11-29 23:00:00' );
		$due = new PostMetaDueAmazonData();

		self::assertSame( 3, $due->count( '2026-11-29 00:00:00' ) );
		self::assertSame(
			array( 'B0TEST0001', 'B0TEST0003', 'B0TEST0002' ),
			array_column( $due->due( '2026-11-29 00:00:00', 10 ), 'asin' ),
			'Missing first, then oldest; the row updated after the cutoff is not due.'
		);
		self::assertSame( array( 'B0TEST0001' ), array_column( $due->due( '2026-11-29 00:00:00', 1 ), 'asin' ) );
	}
}
