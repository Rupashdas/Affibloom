<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Domain\Table\TableLocations;

/**
 * Where tables are used, kept in an array: table ID => posts (newest first, as the index answers them).
 */
final class InMemoryTableLocations implements TableLocations {
	/** @var array<int, list<array{id: int, title: string}>> */
	public array $posts = array();

	public function counts( array $table_ids ): array {
		$counts = array();
		foreach ( $table_ids as $id ) {
			$counts[ $id ] = count( $this->posts[ $id ] ?? array() );
		}

		return $counts;
	}

	public function page( int $table, int $page, int $per_page ): array {
		$all = $this->posts[ $table ] ?? array();

		return array(
			'items' => array_slice( $all, ( $page - 1 ) * $per_page, $per_page ),
			'total' => count( $all ),
		);
	}
}
