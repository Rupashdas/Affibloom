<?php
/**
 * One value of a product inline (F31 R11; Lasso's aawp/fields.php under Affibloom's names): `span.affibloom-aawp-fields`
 * holding the part's value, a linked thumbnail, the product's button, Amazon's stars or a link; nothing for an unknown
 * part.
 *
 * @package Affibloom
 * @var \Affibloom\Application\Box\BoxView $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Application\Products\ProductInput;

$affibloom_inline = $view->inline;
if ( empty( $affibloom_inline['part'] ) ) {
	return;
}
?>
<span class="affibloom-aawp-fields">
<?php
switch ( $affibloom_inline['part'] ) {
	case 'thumb':
		$affibloom_src = $view->image_src;
		if ( str_contains( $affibloom_src, 'media-amazon' ) && in_array( $affibloom_inline['image_size'], array( 'small', 'medium' ), true ) ) {
			$affibloom_src = str_replace( '.jpg', 'small' === $affibloom_inline['image_size'] ? '._SL75_.jpg' : '._SL160_.jpg', $affibloom_src );
		}
		$affibloom_align   = array(
			'center' => 'aligncenter',
			'left'   => 'alignleft',
			'right'  => 'alignright',
		)[ $affibloom_inline['image_align'] ] ?? '';
		$affibloom_classes = trim( $affibloom_inline['image_class'] . ' ' . $affibloom_align );
		$affibloom_sized   = ctype_digit( $affibloom_inline['image_width'] ) && ctype_digit( $affibloom_inline['image_height'] );

		$affibloom_attributes = $view->buttons[0]->attributes ?? $view->link;
		?>
		<a<?php require __DIR__ . '/partials/attributes.php'; ?>><img src="<?php echo esc_url( $affibloom_src ); ?>" class="<?php echo esc_attr( $affibloom_classes ); ?>"<?php echo $affibloom_sized ? ' width="' . esc_attr( $affibloom_inline['image_width'] ) . '" height="' . esc_attr( $affibloom_inline['image_height'] ) . '"' : ''; ?> <?php echo esc_attr( \Affibloom\Interface\Front\ImageLoading::name() ); ?>="<?php echo esc_attr( \Affibloom\Interface\Front\ImageLoading::value() ); ?>" alt="<?php echo esc_attr( $view->image_alt ); ?>"></a>
		<?php
		break;
	case 'button':
		$affibloom_buttons = array_slice( $view->buttons, 0, 1 );
		?>
		<span class="aawp-fields-button <?php echo esc_attr( $view->theme ); ?>"><?php require __DIR__ . '/partials/buttons.php'; ?></span>
		<?php
		break;
	case 'star_rating':
		?>
		<a target="_blank" href="<?php echo esc_url( $affibloom_inline['reviews'] ); ?>" class="affibloom-stars" style="--rating: 0"><span class="affibloom-stars-value">0.0</span></a>
		<?php
		break;
	case 'link':
		if ( '' !== $affibloom_inline['name'] ) {
			$affibloom_attributes = $view->link;
			?>
			<a<?php require __DIR__ . '/partials/attributes.php'; ?>><?php echo esc_html( $affibloom_inline['name'] ); ?></a>
			<?php
		}
		break;
	case 'description':
		echo wp_kses_post( $affibloom_inline['value'] );
		break;
	case 'price':
		echo wp_kses( $affibloom_inline['value'], ProductInput::PRICE_TAGS );
		break;
	default:
		echo esc_html( $affibloom_inline['value'] );
}
?>
</span><?php
