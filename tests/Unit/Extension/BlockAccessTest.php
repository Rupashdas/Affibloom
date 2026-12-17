<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Extension\BlockAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG14: what the extension API's `block_for_shortcode` answers, pinned before it moved into the codec.
 */
final class BlockAccessTest extends TestCase {

	private GroupService $groups;

	protected function setUp(): void {
		$this->groups = new GroupService( new InMemoryGroupRepository(), new InMemoryProductRepository() );
	}

	public function test_lost_attributes_are_listed(): void {
		$access = new BlockAccess( $this->groups );

		$answer = $access->from_shortcode(
			array(
				'id'              => '7',
				'badge'           => 'Best',
				'rating'          => '4.5',
				'prime'           => 'yes',
				'tracking_id'     => 'tag-20',
				'schema_review'   => 'enable',
				'schema_price'    => '9.99',
				'unknown_thing'   => 'x',
				5                 => 'stray',
			)
		);

		$this->assertSame( array( 'attributes', 'lost' ), array_keys( $answer ?? array() ) );
		$this->assertSame(
			array(
				'type'         => 'single',
				'productId'    => 7,
				'overrides'    => array( 'badge' => 'Best' ),
				'schemaReview' => true,
				'schemaPrice'  => '9.99',
			),
			$answer['attributes']
		);
		$this->assertSame( array( 'rating', 'prime', 'tracking_id', 'unknown_thing' ), $answer['lost'] );
	}

	public function test_a_group_is_its_id_and_a_missing_one_is_null(): void {
		$access = new BlockAccess( $this->groups );
		$group  = $this->groups->create( 'Best shoes', '' );

		$this->assertSame(
			array(
				'type'    => 'gallery',
				'groupId' => $group->id,
			),
			$access->from_shortcode( array( 'type' => 'gallery', 'categories' => $group->slug ) )['attributes']
		);
		$this->assertSame( array(), $access->from_shortcode( array( 'type' => 'gallery', 'category' => $group->slug, 'columns' => '3' ) )['lost'] );
		$this->assertNull( $access->from_shortcode( array( 'type' => 'grid', 'group' => 'nope' ) ) );
		$this->assertNull( $access->from_shortcode( array( 'type' => 'link', 'id' => '7' ) ) );
		$this->assertNull( $access->from_shortcode( array( 'badge' => 'x' ) ) );
		$this->assertSame( array( 'type' => 'table', 'tableId' => 4 ), $access->from_shortcode( array( 'type' => 'table', 'id' => '4' ) )['attributes'] );
		$this->assertSame( array( 'anchor_id' ), $access->from_shortcode( array( 'type' => 'table', 'id' => '4', 'anchor_id' => 'x' ) )['lost'] );
	}
}
