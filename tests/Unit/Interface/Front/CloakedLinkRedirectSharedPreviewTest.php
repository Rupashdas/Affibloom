<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Interface\Front\CloakedLinkRedirect;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, fix round 1: the redirect takes the shared answer on its own, with nothing else built for it.
 */
final class CloakedLinkRedirectSharedPreviewTest extends TestCase {

	public function test_the_redirect_is_built_from_the_shared_answer_alone(): void {
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'get_posts' )->justReturn( array() );
		$repo = new InMemoryProductRepository();
		$shoe = $repo->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://shop.example/shoe' ), Settings::from_array( array() ) )->with( array( 'slug' => 'shoe', 'cloak' => false ) ) );
		$sub  = new class() implements NetworkSubIds {
			public function first_for( string $url ): ?string {
				return null;
			}
		};

		$preview  = new CloakTargetPreview( new CloakResolver( $repo, new InMemoryVariantRepository() ), new InMemorySettingsRepository( array( 'link_prefix' => 'go' ) ), new WpPostSlugGuard(), $sub );
		$redirect = new CloakedLinkRedirect( $preview );

		$this->assertSame( $shoe->id, $redirect->target( '/go/shoe/' )['product'] );
		$this->assertNull( $redirect->target( '/other/shoe/' ) );
		$this->assertSame( $shoe->id, $redirect->product_at( 'https://site.test/go/shoe/' )?->id );
	}
}
