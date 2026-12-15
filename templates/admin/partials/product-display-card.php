<?php
/**
 * Lasso's right card on the product page (F1, Task 14B): what a box shows besides the link, in Lasso's order
 * (url-details.php 299-510): the preview with the image and "Update Image", Display Theme beside the image link, Badge
 * Text beside Price, Description, Disclosure, then the toggles. Labels and help texts are Lasso's, with its product name
 * removed. Meadow (Task MD5) prints it in two parts: `preview`, the frame for the sticky aside, and `fields`, the rest
 * as two cards, *Display content* and *Disclosure & link attributes*, in the same order.
 *
 * The live preview draws the real box (Task 14E), Detect Opportunities is live (F22 D9, Task O5), and the Amazon price
 * is shown from Amazon's data (C1F). Lasso's Commission Upgrades is its cloud's and is left out (deviation 52). Nothing here is stored until Save Changes (Task 15, D2), except Refresh's
 * answer (C1D), which Lasso stores at once.
 *
 * @package Affibloom
 * @var array{part: string, product: \Affibloom\Domain\Product\Product, theme: string, themes: list<string>, disclosure: string, own_text: string, show_price: bool, amazon_tab: string, can_refresh: bool, choices: \Affibloom\Interface\Admin\IconChoices, amazon_row: \Affibloom\Domain\Amazon\AmazonProduct|null} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Amazon\ShownPrice;
use Affibloom\Domain\Product\ProductType;

$affibloom_product   = $view['product'];
$affibloom_is_amazon = ProductType::Amazon === $affibloom_product->type;
// Refresh needs an ASIN to ask for; an Amazon search or store page has none, and gets Apply only.
$affibloom_refresh = $affibloom_is_amazon && '' !== $affibloom_product->asin && $view['can_refresh'];
$affibloom_image   = $affibloom_product->image_url;
// D9: Lasso's label follows the link; decision 11 keeps Amazon's editable, and Refresh asks Amazon (C1D).
$affibloom_image_label = $affibloom_is_amazon ? __( 'Amazon Image', 'affibloom' ) : __( 'Product Image', 'affibloom' );
$affibloom_image_help  = __( 'Paste an image URL and click Apply, or click the preview image to choose from your Media Library.', 'affibloom' );
if ( $affibloom_is_amazon && '' !== $affibloom_product->asin ) {
	$affibloom_image_help = $affibloom_refresh
		? __( 'Click Refresh to grab an updated image from Amazon, or paste an image link and click Apply, or click the preview image to choose from your Media Library.', 'affibloom' )
		: __( 'Paste the image link from Amazon and click Apply, or click the preview image to choose from your Media Library. Refresh needs the Amazon API.', 'affibloom' );
}
// The toolbars are Lasso's, set by RichEditorSettings (other plugins may rewrite every editor's settings).
$affibloom_editor = static fn( int $height ): array => array(
	'media_buttons' => false,
	'quicktags'     => false,
	'teeny'         => false,
	'editor_height' => $height,
);
?>
<?php if ( 'preview' === $view['part'] ) : ?>
<section class="affibloom-card affibloom-product__preview" aria-labelledby="affibloom-preview-title">
	<h2 class="affibloom-card__title affibloom-product__preview-title" id="affibloom-preview-title"><?php esc_html_e( 'Live preview', 'affibloom' ); ?></h2>
	<?php // The live preview (Task 14E): the real box replaces the image here once drawn; the image editor stays behind it. Loading until then (product.js). ?>
	<div class="affibloom-image-frame is-loading" data-image-frame data-preview-title="<?php esc_attr_e( 'Product box preview', 'affibloom' ); ?>">
		<?php $this->render( 'admin/partials/box-skeleton' ); ?>
		<img class="affibloom-image-frame__image" src="<?php echo esc_url( $affibloom_image ); ?>" alt="" data-image-preview<?php echo '' === $affibloom_image ? ' hidden' : ''; ?>>
		<span class="affibloom-image-frame__empty" data-image-empty<?php echo '' === $affibloom_image ? '' : ' hidden'; ?>>
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'image' ) ); ?>
		</span>
		<button type="button" class="affibloom-button affibloom-button--small affibloom-button--secondary affibloom-image-frame__update" data-image-choose hidden
			data-media-title="<?php esc_attr_e( 'Select an Image', 'affibloom' ); ?>" data-media-button="<?php esc_attr_e( 'Select Image', 'affibloom' ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'image' ) ); ?>
			<span><?php esc_html_e( 'Update Image', 'affibloom' ); ?></span>
		</button>
		<p class="affibloom-image-frame__note"><?php esc_html_e( 'The box preview appears here.', 'affibloom' ); ?></p>
	</div>
</section>
	<?php
	return;
endif;
?>
<section class="affibloom-card affibloom-product__card affibloom-product__card--display" aria-labelledby="affibloom-card-display">
	<h2 class="affibloom-card__title" id="affibloom-card-display"><?php esc_html_e( 'Display content', 'affibloom' ); ?></h2>
	<div class="affibloom-product__pair affibloom-product__pair--even">
		<div class="affibloom-field">
			<div class="affibloom-field__head">
				<label class="affibloom-label" for="affibloom-theme"><?php esc_html_e( 'Display Theme', 'affibloom' ); ?></label>
				<?php
				$this->render(
					'admin/partials/help',
					array(
						'id'    => 'affibloom-theme-help',
						'text'  => __( 'Choose the default display theme for this link.', 'affibloom' ),
						'label' => __( 'Display Theme', 'affibloom' ),
					)
				);
				?>
			</div>
			<select class="affibloom-input" id="affibloom-theme" name="theme" aria-describedby="affibloom-theme-help">
				<?php /* translators: %s: the Single display type's theme, e.g. Lab. */ ?>
				<option value=""><?php echo esc_html( sprintf( __( 'Default (%s)', 'affibloom' ), $view['theme'] ) ); ?></option>
				<?php foreach ( $view['themes'] as $affibloom_theme_name ) : ?>
					<option value="<?php echo esc_attr( $affibloom_theme_name ); ?>" <?php selected( null !== $affibloom_product->theme && $affibloom_product->theme->name() === $affibloom_theme_name ); ?>><?php echo esc_html( $affibloom_theme_name ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="affibloom-field">
			<div class="affibloom-field__head">
				<label class="affibloom-label" for="affibloom-image-url"><?php echo esc_html( $affibloom_image_label ); ?></label>
				<?php
				$this->render(
					'admin/partials/help',
					array(
						'id'    => 'affibloom-image-url-help',
						'text'  => $affibloom_image_help,
						'label' => $affibloom_image_label,
					)
				);
				?>
			</div>
			<span class="affibloom-image-field">
				<input type="url" inputmode="url" spellcheck="false" class="affibloom-input" id="affibloom-image-url" name="image_url" value="<?php echo esc_attr( $affibloom_image ); ?>"
					aria-describedby="affibloom-image-url-help affibloom-image-url-error" data-image-url>
				<span class="affibloom-image-field__actions">
				<button type="button" class="affibloom-button affibloom-button--secondary" data-image-apply
					data-required="<?php esc_attr_e( 'Image URL is required.', 'affibloom' ); ?>" data-invalid="<?php esc_attr_e( 'Invalid image url.', 'affibloom' ); ?>"><?php esc_html_e( 'Apply', 'affibloom' ); ?></button>
				<?php if ( $affibloom_refresh ) : ?>
					<?php // Lasso's Refresh (R35): asks Amazon now; the answer is stored at once and fills the link, the preview, the price and a placeholder name (product.js). ?>
					<button type="button" class="affibloom-button affibloom-button--secondary" data-image-refresh data-product="<?php echo esc_attr( (string) $affibloom_product->id ); ?>"
						data-failed="<?php esc_attr_e( 'Could not fetch Amazon product image.', 'affibloom' ); ?>"><?php esc_html_e( 'Refresh', 'affibloom' ); ?></button>
				<?php elseif ( $affibloom_is_amazon && '' !== $affibloom_product->asin ) : ?>
					<?php // A disabled button cannot be focused, so a title alone never reaches a keyboard or touch user: the reason is text a screen reader reads with the button. ?>
					<button type="button" class="affibloom-button affibloom-button--secondary" disabled aria-describedby="affibloom-refresh-reason" title="<?php esc_attr_e( 'Needs the Amazon API', 'affibloom' ); ?>"><?php esc_html_e( 'Refresh', 'affibloom' ); ?></button>
					<span class="screen-reader-text" id="affibloom-refresh-reason"><?php esc_html_e( 'Needs the Amazon API', 'affibloom' ); ?></span>
				<?php endif; ?>
				</span>
			</span>
			<p class="affibloom-field__error" id="affibloom-image-url-error" data-image-error hidden></p>
			<input type="hidden" name="image_id" value="<?php echo esc_attr( (string) $affibloom_product->image_id ); ?>" data-image-id>
		</div>
	</div>

	<?php // Lasso's Badge Text and Price share a label row and an input row, so their boxes line up when Price's row wraps. ?>
	<div class="affibloom-product__pair affibloom-product__pair--even<?php echo $affibloom_is_amazon ? ' affibloom-product__pair--rows' : ' affibloom-product__pair--boxes-aligned'; ?>">
		<?php
		$this->render(
			'admin/partials/field-text',
			array(
				'id'          => 'affibloom-badge',
				'name'        => 'badge',
				'label'       => __( 'Badge Text', 'affibloom' ),
				'value'       => $affibloom_product->badge,
				'help'        => __( 'This text will appear as a badge in displays for this URL.', 'affibloom' ),
				'placeholder' => __( 'Our Pick', 'affibloom' ),
				'choices'     => $view['choices'],
			)
		);
		?>
		<div class="affibloom-field affibloom-price<?php echo $affibloom_is_amazon ? '' : ' affibloom-price--rich'; ?>">
			<div class="affibloom-field__head">
				<label class="affibloom-label" for="<?php echo $affibloom_is_amazon ? 'affibloom-price' : 'affibloom_price'; ?>"><?php esc_html_e( 'Price', 'affibloom' ); ?></label>
				<?php
				$this->render(
					'admin/partials/help',
					array(
						'id'    => 'affibloom-price-help',
						'text'  => __( "This price can be any text or amount that'll only be shown in displays. Prices automatically update every 24 hours with integrations like Amazon.", 'affibloom' ),
						'label' => __( 'Price', 'affibloom' ),
					)
				);
				?>
				<span class="affibloom-price__show">
					<?php
					$this->render(
						'admin/partials/switch-row',
						array(
							'id'      => 'affibloom-show-price',
							'name'    => 'show_price',
							'label'   => __( 'Show Price', 'affibloom' ),
							'checked' => $view['show_price'],
							'help'    => __( 'Turn this on to show the price in this display.', 'affibloom' ),
						)
					);
					?>
				</span>
			</div>
			<?php if ( $affibloom_is_amazon ) : ?>
				<?php // Lasso: "Can't change the price of an Amazon Product"; its price comes from the Amazon API (C1). ?>
				<?php // C1F: the price the box shows, from the stored Amazon data (R48, N3). ?>
				<input type="text" class="affibloom-input" id="affibloom-price" name="price" value="<?php echo esc_attr( ShownPrice::of( $view['amazon_row'], new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->price ); ?>"
					placeholder="$99.99" aria-describedby="affibloom-price-help" readonly>
				<p class="affibloom-field__hint">
					<?php esc_html_e( 'Amazon prices updated via', 'affibloom' ); ?>
					<a href="<?php echo esc_url( $view['amazon_tab'] ); ?>"><?php esc_html_e( 'Amazon API settings', 'affibloom' ); ?></a>
				</p>
			<?php else : ?>
				<?php // Lasso's one-line price editor: bold, italic, underline, strike and text colour. ?>
				<div class="affibloom-editor affibloom-editor--price">
					<?php wp_editor( $affibloom_product->price, 'affibloom_price', array( 'textarea_name' => 'price' ) + $affibloom_editor( 40 ) ); ?>
				</div>
			<?php endif; ?>
		</div>
	</div>

	<div class="affibloom-field">
		<div class="affibloom-field__head">
			<label class="affibloom-label" for="affibloom_description"><?php esc_html_e( 'Description', 'affibloom' ); ?></label>
			<?php
			$this->render(
				'admin/partials/help',
				array(
					'id'    => 'affibloom-description-help',
					'text'  => __( "Share more details about the product or service you're linking to. A short paragraph of 1-4 sentences typically performs best.", 'affibloom' ),
					'label' => __( 'Description', 'affibloom' ),
				)
			);
			?>
		</div>
		<?php // Lasso's toolbar: bold, italic, underline, strike, link, bulleted list, text colour, highlight, clear. ?>
		<div class="affibloom-editor">
			<?php wp_editor( $affibloom_product->description, 'affibloom_description', array( 'textarea_name' => 'description' ) + $affibloom_editor( 140 ) ); ?>
		</div>
	</div>

	<?php // Features (C1Q4): the product's bullets, Amazon's on add and Refresh, kept apart from the description. ?>
	<div class="affibloom-field" data-features>
		<div class="affibloom-field__head">
			<span class="affibloom-label" id="affibloom-features-label"><?php esc_html_e( 'Features', 'affibloom' ); ?></span>
			<?php
			$this->render(
				'admin/partials/help',
				array(
					'id'    => 'affibloom-features-help',
					'text'  => __( "The product's key points, one per line. Amazon products get Amazon's bullet points when they are added or refreshed.", 'affibloom' ),
					'label' => __( 'Features', 'affibloom' ),
				)
			);
			?>
			<span class="affibloom-field__show">
				<?php
				$this->render(
					'admin/partials/switch-row',
					array(
						'id'      => 'affibloom-show-features',
						'name'    => 'show_features',
						'label'   => __( 'Show Features', 'affibloom' ),
						'checked' => $affibloom_product->show_features,
						'help'    => __( 'Turn this on to show the features under the description in displays for this link.', 'affibloom' ),
					)
				);
				?>
			</span>
		</div>
		<?php
		// The labels' patterns, for product.js to number the bullets after a change.
		/* translators: %d: a bullet's place in the list, from 1. */
		$affibloom_feature_label = __( 'Feature %d', 'affibloom' );
		/* translators: %d: a bullet's place in the list, from 1. */
		$affibloom_feature_grip = __( 'Reorder Feature %d', 'affibloom' );
		/* translators: %d: a bullet's place in the list, from 1. */
		$affibloom_feature_remove = __( 'Remove Feature %d', 'affibloom' );
		?>
		<ol class="affibloom-features" aria-labelledby="affibloom-features-label" data-feature-list
			data-label="<?php echo esc_attr( $affibloom_feature_label ); ?>"
			data-grip-label="<?php echo esc_attr( $affibloom_feature_grip ); ?>"
			data-remove="<?php echo esc_attr( $affibloom_feature_remove ); ?>">
			<?php
			foreach ( $affibloom_product->features as $affibloom_index => $affibloom_feature ) {
				$this->render(
					'admin/partials/feature-row',
					array(
						'text'   => $affibloom_feature,
						'number' => $affibloom_index + 1,
					)
				);
			}
			?>
		</ol>
		<template data-feature-template>
		<?php
		$this->render(
			'admin/partials/feature-row',
			array(
				'text'   => '',
				'number' => 0,
			)
		);
		?>
		</template>
		<button type="button" class="affibloom-button affibloom-button--secondary affibloom-features__add" data-feature-add>
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
			<?php esc_html_e( 'Add Feature', 'affibloom' ); ?>
		</button>
	</div>
</section>

<section class="affibloom-card affibloom-product__card affibloom-product__card--display" aria-labelledby="affibloom-card-disclosure">
	<h2 class="affibloom-card__title" id="affibloom-card-disclosure"><?php esc_html_e( 'Disclosure & link attributes', 'affibloom' ); ?></h2>
	<div class="affibloom-field">
		<div class="affibloom-field__head">
			<label class="affibloom-label" for="affibloom-disclosure"><?php esc_html_e( 'Disclosure', 'affibloom' ); ?></label>
			<?php
			$this->render(
				'admin/partials/help',
				array(
					'id'    => 'affibloom-disclosure-help',
					'text'  => __( 'This disclosure will only be shown in displays', 'affibloom' ),
					'label' => __( 'Disclosure', 'affibloom' ),
				)
			);
			?>
		</div>
		<textarea class="affibloom-input affibloom-input--area" id="affibloom-disclosure" name="disclosure" rows="2"
			placeholder="<?php echo esc_attr( $view['disclosure'] ); ?>" aria-describedby="affibloom-disclosure-help"><?php echo esc_textarea( $view['own_text'] ); ?></textarea>
	</div>

	<div class="affibloom-product__switches">
		<?php
		$affibloom_switches = array(
			array( 'affibloom-sponsored', 'sponsored', __( 'Sponsored', 'affibloom' ), $affibloom_product->sponsored, __( 'When enabled, this link will be set to sponsored.', 'affibloom' ) ),
			array( 'affibloom-show-disclosure', 'show_disclosure', __( 'Show Disclosure', 'affibloom' ), $affibloom_product->show_disclosure, __( 'Turn this on to show the disclosure in displays for this link.', 'affibloom' ) ),
			array( 'affibloom-opportunities', 'is_opportunity', __( 'Detect Opportunities', 'affibloom' ), $affibloom_product->detect_opportunities, __( 'When disabled, Link Opportunities will not show for this product.', 'affibloom' ) ),
		);
		if ( ! $affibloom_is_amazon ) {
			// Lasso hides Link Cloaking for Amazon links (url-details.php 491).
			$affibloom_switches[] = array( 'affibloom-cloaking', 'link_cloaking', __( 'Link Cloaking', 'affibloom' ), $affibloom_product->cloak, __( 'The destination of this URL will be redirected from a pretty url on your domain. All non-Amazon Affiliate links should have this enabled.', 'affibloom' ) );
		} else {
			// Not on Lasso's page (its Amazon data sets it); kept so the editor can set it until C1 (interface spec, D7).
			$affibloom_switches[] = array( 'affibloom-prime', 'prime', __( 'Show Prime Logo', 'affibloom' ), $affibloom_product->prime, __( 'Show the blue Prime logo for this Amazon product.', 'affibloom' ) );
		}
		foreach ( $affibloom_switches as [ $affibloom_switch_id, $affibloom_switch_name, $affibloom_switch_label, $affibloom_switch_on, $affibloom_switch_help ] ) {
			$this->render(
				'admin/partials/switch-row',
				array(
					'id'      => $affibloom_switch_id,
					'name'    => $affibloom_switch_name,
					'label'   => $affibloom_switch_label,
					'checked' => $affibloom_switch_on,
					'help'    => $affibloom_switch_help,
				)
			);
		}
		?>
	</div>
</section>
