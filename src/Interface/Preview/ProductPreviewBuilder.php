<?php
/**
 * Draws a product's box with unsaved changes.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\BoxFields;
use Affibloom\Application\Display\DisplayPresentation;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Box\BoxOverrides;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Fields\FieldRepository;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\IconStyles;

/**
 * The product page's preview (F5 R100-R102, D11; F1 B2-B4): the product's real box drawn with the page's unsaved form
 * values (the payload Save sends), nothing saved. The REST route and the preview-product ability both call it. The answer
 * is what a preview frame needs: the HTML, the stylesheets, the `:root` block and the phone script.
 */
final class ProductPreviewBuilder {

	/**
	 * Builds the builder.
	 *
	 * @param ProductService          $products The product use cases.
	 * @param ProductRepository       $catalog  The products, for their fields.
	 * @param FieldRepository         $fields   The field library.
	 * @param AmazonProductRepository $amazon   The stored Amazon data.
	 * @param DisplaySettingsService  $display  The Display settings.
	 * @param SettingsRepository      $settings The site's settings.
	 * @param BoxBuilder              $builder  The box engine.
	 * @param BoxHtml                 $html     The box's printer.
	 * @param BoxAssets               $assets   The box's stylesheets.
	 * @param IconStyles              $icons    The site's icon CSS.
	 */
	public function __construct(
		private readonly ProductService $products,
		private readonly ProductRepository $catalog,
		private readonly FieldRepository $fields,
		private readonly AmazonProductRepository $amazon,
		private readonly DisplaySettingsService $display,
		private readonly SettingsRepository $settings,
		private readonly BoxBuilder $builder,
		private readonly BoxHtml $html,
		private readonly BoxAssets $assets,
		private readonly IconStyles $icons,
	) {}

	/**
	 * The preview.
	 *
	 * @param int                  $id      The product's ID.
	 * @param array<string, mixed> $changes The form's field values, as Save sends them (`url` and `groups` are ignored).
	 * @return array{html: string, styles: list<string>, script: string, root: string}
	 * @throws ProductNotFound When there is no published product with that ID.
	 */
	public function preview( int $id, array $changes ): array {
		$product = $this->products->preview( $id, $changes );

		$values  = $this->catalog->fields( (int) $product->id );
		$amazon  = ProductType::Amazon === $product->type && '' !== $product->asin ? $this->amazon->find( $product->asin, $product->amazon_country ) : null;
		$display = $this->display->current();
		$view    = $this->builder->build(
			$product,
			$display,
			$this->settings->get(),
			BoxOverrides::from_block( array( 'productId' => (int) $product->id ) ),
			0,
			null === $values ? null : new BoxFields( $values, $this->fields->load() ),
			$amazon
		);

		return array(
			'html'   => $this->html->render( $view ),
			'styles' => $this->assets->stylesheets( $display->advanced() ),
			'script' => $this->assets->phone_script(),
			'root'   => BoxAssets::head_style( DisplayPresentation::root( $display->config( DisplayType::single() ), $display->columns(), true ), $this->settings->get()->string( 'custom_css' ) ) . "\n" . $this->icons->preview_css(),
		);
	}
}
