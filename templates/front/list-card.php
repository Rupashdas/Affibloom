<?php
/**
 * One list card (F30 R22; Lasso's list-box.php under Affibloom's names): the title (whatever the Title element says;
 * the CSS hides it), then the image, stars, price, description (an empty block without one), fields, the first and
 * second buttons, and the product's own disclosure and date. Never a badge.
 *
 * @package Affibloom
 * @var \Affibloom\Application\Box\BoxView $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_card_classes = trim( 'affibloom-box affibloom-list ' . $view->theme . ' affibloom-url-' . $view->slug . ' ' . strtolower( $view->title_tag ) );
// R22: the first button and the first second button (Lasso's secondary URL).
$affibloom_card_buttons = array_slice( $view->buttons, 0, 1 );
foreach ( array_slice( $view->buttons, 1 ) as $affibloom_card_button ) {
	if ( 'affibloom-button-2' === $affibloom_card_button->css_class ) {
		$affibloom_card_buttons[] = $affibloom_card_button;
		break;
	}
}
?>
<li>
<div class="<?php echo esc_attr( $affibloom_card_classes ); ?>"<?php echo isset( $view->wrapper['data-hide-price'] ) ? ' data-hide-price="1"' : ''; ?>>
	<!-- PRODUCT LIST BOX -->
	<?php if ( '' !== $view->name ) : ?>
		<div class="affibloom-list-title">
			<?php
			$affibloom_attributes = $view->link;
			if ( '' !== $view->title_tag ) {
				echo '<' . tag_escape( $view->title_tag ) . '>';
			}
			if ( $view->title_linked ) :
				?>
				<a class="affibloom-title"<?php require __DIR__ . '/partials/attributes.php'; ?>>
					<?php echo esc_html( $view->name ); ?>
				</a>
			<?php else : ?>
				<span class="affibloom-title"><?php echo esc_html( $view->name ); ?></span>
				<?php
			endif;
			if ( '' !== $view->title_tag ) {
				echo '</' . tag_escape( $view->title_tag ) . '>';
			}
			?>
		</div>
	<?php else : ?>
		<div class="affibloom-title"></div>
	<?php endif; ?>

	<div class="affibloom-list-content">
		<?php $affibloom_attributes = $view->link; ?>
		<?php // R22: Lasso's list card keeps the browser's lazy loading whatever the lazy-load plugins (R27). ?>
		<a class="affibloom-image"<?php require __DIR__ . '/partials/attributes.php'; ?>>
			<img class="affibloom-image-no-lazy" src="<?php echo esc_url( $view->image_src ); ?>" loading="lazy" height="500" width="500" alt="<?php echo esc_attr( $view->name ); ?>">
		</a>
		<?php require __DIR__ . '/partials/stars.php'; ?>
		<?php require __DIR__ . '/partials/price.php'; ?>
		<div class="affibloom-description">
			<?php
			echo null === $view->description ? '' : wp_kses_post( $view->description );
			require __DIR__ . '/partials/features.php';
			?>
		</div>
		<?php require __DIR__ . '/partials/fields.php'; ?>
		<?php
		$affibloom_buttons = $affibloom_card_buttons;
		require __DIR__ . '/partials/buttons.php';
		?>
		<div>
			<?php if ( null !== $view->disclosure ) : ?>
				<div class="affibloom-disclosure">
					<p><?php echo esc_html( $view->disclosure ); ?></p>
				</div>
			<?php endif; ?>
			<?php require __DIR__ . '/partials/date.php'; ?>
		</div>
	</div>
</div>
</li>
