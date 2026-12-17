<?php
namespace Affibloom\Tests\Unit\Application\Opportunities;

use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Application\Opportunities\ContentExport;
use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\CsvRow;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG18: the Content Opportunities lines, the file's and a page's.
 */
final class ContentExportTest extends TestCase {

	/** @param list<int> $reads Filled with each post whose content was read. */
	private function export( array &$reads ): ContentExport {
		$post = static fn( string $id ): array => array(
			'host_id'       => $id,
			'post_title'    => 'Post ' . $id,
			'host_url'      => 'https://site.test/p' . $id,
			'post_type'     => 'post',
			'post_modified' => '2026-12-01 10:00:00',
			'clicks'        => '0',
			'unmonetized'   => '2',
		);
		$link = static fn( string $row, string $host ): array => array(
			'id'           => $row,
			'host_id'      => $host,
			'anchor_text'  => '<b>Buy</b>',
			'url'          => 'https://shop.example/' . $row,
			'domain'       => 'shop.example',
			'link_type'    => 'text',
			'display_type' => 'text',
			'source'       => 'content',
			'occurrence'   => '0',
		);
		$repo = $this->createMock( OpportunityRepository::class );
		$repo->method( 'export_posts' )->willReturn( array( $post( '1' ), $post( '2' ), $post( '3' ) ) );
		$repo->method( 'export_links' )->willReturn( array( $link( '10', '1' ), $link( '11', '1' ), $link( '12', '3' ) ) );
		$repo->method( 'categories' )->willReturn( array( 1 => 'News' ) );
		$repo->method( 'suggestions' )->willReturn( array() );
		$repo->method( 'export_count' )->willReturn( 3 );
		$source = $this->createMock( ContentSource::class );
		$source->method( 'read' )->willReturnCallback(
			static function ( int $id ) use ( &$reads ) {
				$reads[] = $id;

				return null;
			}
		);

		return new ContentExport( $repo, $source, static fn( int $id ): string => 'edit/' . $id );
	}

	public function test_the_file_is_the_header_then_a_line_per_anchor_with_each_posts_content_read_once(): void {
		$reads = array();

		$lines = iterator_to_array( $this->export( $reads )->rows( new OpportunityQuery(), new ContentFilter(), 1797588000 ), false );

		$this->assertSame( CsvRow::HEADERS, $lines[0] );
		$this->assertCount( 4, $lines );
		$this->assertSame( array( 'Post 1', 'Post 1', 'Post 3' ), array_column( array_slice( $lines, 1 ), 0 ) );
		$this->assertSame( 'Buy', $lines[1][7] );
		$this->assertSame( 'News', $lines[1][4] );
		$this->assertSame( array( 1, 3 ), $reads );
	}

	public function test_a_page_is_a_slice_of_the_file_and_only_its_posts_are_read(): void {
		$reads = array();
		$file  = iterator_to_array( $this->export( $reads )->rows( new OpportunityQuery(), new ContentFilter(), 1797588000 ), false );
		$reads = array();

		$page = $this->export( $reads )->page( new OpportunityQuery(), new ContentFilter(), 1797588000, 2, 2 );

		$this->assertSame( array( 3, 2, 2, 2 ), array( $page['total'], $page['page'], $page['per_page'], $page['pages'] ) );
		$this->assertSame( array_slice( $file, 3 ), array_map( static fn( array $item ): array => array_values( $item ), $page['items'] ) );
		$this->assertSame( CsvRow::HEADERS, array_keys( $page['items'][0] ) );
		$this->assertSame( array( 3 ), $reads );
	}

	public function test_a_page_past_the_end_is_empty_and_keeps_the_total(): void {
		$reads = array();

		$page = $this->export( $reads )->page( new OpportunityQuery(), new ContentFilter(), 1797588000, 9, 2 );

		$this->assertSame( array(), $page['items'] );
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( array(), $reads );
	}
}
