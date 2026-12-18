<?php
/**
 * One field of one product in a reader's comparison table (F25 R48-R50; Task T12; Lasso's fields/field-mapping.php
 * under Affibloom's names). A rating: its stars (an empty value is 3.5). Every other field inside `div.affibloom-fields`:
 * the product name (a link with the box's attributes when Link from Display Title is on, else an `h3`; the Prime logo
 * when the table has no Price field); the image (the cell's picture, else the product's, in the box's image link); the
 * Primary Button (the cell's text, else the box's, with the box's link: the live public link); the Secondary Button
 * (the cell's address, nothing without one); Pros and Cons; the description's HTML; the lists; Copy to Clipboard; the
 * price (an Amazon product's live price, else the cell's; blank "N/A"; the Prime logo); any other value as text with
 * "Yes" green and "No" red. The name label shows as TableCell::labelled() says (R49).
 *
 * @package Affibloom
 * @var \Affibloom\Application\Shortcode\TableCell $affibloom_cell
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\ProductType;

$affibloom_table_field = $affibloom_cell->field;
$affibloom_table_value = $affibloom_cell->value;
$affibloom_table_label = $affibloom_cell->label ? $affibloom_table_field->name : '';
$affibloom_table_lines = array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', $affibloom_table_value ) ) ), static fn( string $line ): bool => '' !== $line ) );
?>
<?php if ( FieldType::Rating === $affibloom_table_field->type ) : ?>
	<?php $affibloom_table_rating = is_numeric( trim( $affibloom_table_value ) ) ? trim( $affibloom_table_value ) : '3.5'; ?>
	<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
	<div data-tooltip="<?php echo esc_attr( $affibloom_table_field->name ); ?>">
		<div class="affibloom-stars" style="--rating: <?php echo esc_attr( $affibloom_table_rating ); ?>">
			<span class="affibloom-stars-value"><?php echo esc_html( number_format( (float) $affibloom_table_rating, 1, '.', '' ) ); ?></span>
		</div>
	</div>
<?php else : ?>
	<div class="affibloom-fields">
		<?php if ( FieldType::ProductName === $affibloom_table_field->type ) : ?>
			<?php if ( $affibloom_cell->box->title_linked ) : ?>
				<?php $affibloom_attributes = $affibloom_cell->box->link; ?>
				<a class="product-name affibloom-title"<?php require __DIR__ . '/attributes.php'; ?>><?php echo wp_kses_post( $affibloom_table_value ); ?></a>
			<?php else : ?>
				<h3 class="product-name affibloom-title"><?php echo wp_kses_post( $affibloom_table_value ); ?></h3>
			<?php endif; ?>
			<?php if ( $affibloom_cell->prime_in_name ) : ?>
				<i class="affibloom-amazon-prime"></i>
			<?php endif; ?>
		<?php elseif ( FieldType::Image === $affibloom_table_field->type ) : ?>
			<?php $affibloom_attributes = $affibloom_cell->box->link; ?>
			<div class="img-container">
				<a<?php require __DIR__ . '/attributes.php'; ?>>
					<img class="affibloom-image-no-lazy" src="<?php echo esc_url( '' !== $affibloom_table_value ? $affibloom_table_value : $affibloom_cell->box->image_src ); ?>" <?php echo esc_attr( \Affibloom\Interface\Front\ImageLoading::name() ); ?>="<?php echo esc_attr( \Affibloom\Interface\Front\ImageLoading::value() ); ?>" alt="<?php echo esc_attr( $affibloom_cell->box->name ); ?>"/>
				</a>
			</div>
		<?php elseif ( FieldType::Button === $affibloom_table_field->type ) : ?>
			<?php
			$affibloom_table_button = json_decode( $affibloom_table_value, true );
			$affibloom_table_button = is_array( $affibloom_table_button ) ? $affibloom_table_button : array();
			$affibloom_table_text   = is_string( $affibloom_table_button['button_text'] ?? null ) ? $affibloom_table_button['button_text'] : '';
			$affibloom_table_url    = is_string( $affibloom_table_button['url'] ?? null ) ? trim( $affibloom_table_button['url'] ) : '';
			$affibloom_table_box    = $affibloom_cell->box->buttons;
			?>
			<div class="btn-container">
				<?php if ( \Affibloom\Domain\Table\StartingLayout::PRIMARY_BUTTON === $affibloom_table_field->id && isset( $affibloom_table_box[0] ) ) : ?>
					<?php $affibloom_attributes = $affibloom_table_box[0]->attributes; ?>
					<a class="btn affibloom-button-1"<?php require __DIR__ . '/attributes.php'; ?>>
						<?php echo wp_kses_post( '' !== trim( $affibloom_table_text ) ? $affibloom_table_text : $affibloom_table_box[0]->text ); ?>
					</a>
				<?php elseif ( \Affibloom\Domain\Table\StartingLayout::PRIMARY_BUTTON !== $affibloom_table_field->id && '' !== $affibloom_table_url ) : ?>
					<?php
					// R50: the second button's attributes (`data-affibloom-btn="2"`, its own target and rel) with the cell's address.
					$affibloom_attributes         = isset( $affibloom_table_box[1] ) ? $affibloom_table_box[1]->attributes : ( isset( $affibloom_table_box[0] ) ? $affibloom_table_box[0]->attributes + array( 'data-affibloom-btn' => '2' ) : array() );
					$affibloom_attributes['href'] = $affibloom_table_url;
					?>
					<a class="btn affibloom-button-2"<?php require __DIR__ . '/attributes.php'; ?>>
						<?php echo wp_kses_post( $affibloom_table_text ); ?>
					</a>
				<?php endif; ?>
			</div>
		<?php elseif ( in_array( $affibloom_table_field->id, array( 2, 3 ), true ) ) : ?>
			<div class="affibloom-fields-<?php echo esc_attr( sanitize_title( $affibloom_table_field->name ) ); ?> affibloom-fields-<?php echo esc_attr( (string) $affibloom_table_field->id ); ?>">
				<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
				<?php if ( array() !== $affibloom_table_lines ) : ?>
					<ul>
						<?php foreach ( $affibloom_table_lines as $affibloom_table_line ) : ?>
							<?php if ( 2 === $affibloom_table_field->id ) : ?>
								<li><span class="affibloom-check"><span class="affibloom-check-content"></span></span><?php echo esc_html( $affibloom_table_line ); ?></li>
							<?php else : ?>
								<li><span class="affibloom-x"><span class="affibloom-x-1"></span><span class="affibloom-x-2"></span></span><?php echo esc_html( $affibloom_table_line ); ?></li>
							<?php endif; ?>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php elseif ( FieldType::Editor === $affibloom_table_field->type ) : ?>
			<div class="description-content">
				<div class="affibloom-fields-single">
					<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
					<div class="field-value">
						<span><?php echo wp_kses_post( $affibloom_table_value ); ?></span>
					</div>
				</div>
			</div>
		<?php elseif ( FieldType::BulletedList === $affibloom_table_field->type || FieldType::NumberedList === $affibloom_table_field->type ) : ?>
			<?php $affibloom_table_tag = FieldType::BulletedList === $affibloom_table_field->type ? 'ul' : 'ol'; ?>
			<div class="affibloom-fields-<?php echo esc_attr( sanitize_title( $affibloom_table_field->name ) ); ?> affibloom-fields-<?php echo esc_attr( (string) $affibloom_table_field->id ); ?>">
				<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
				<?php if ( array() !== $affibloom_table_lines ) : ?>
					<<?php echo tag_escape( $affibloom_table_tag ); ?> class="list">
						<?php foreach ( $affibloom_table_lines as $affibloom_table_line ) : ?>
							<li><?php echo esc_html( $affibloom_table_line ); ?></li>
						<?php endforeach; ?>
					</<?php echo tag_escape( $affibloom_table_tag ); ?>>
				<?php endif; ?>
			</div>
		<?php elseif ( FieldType::CopyClipboard === $affibloom_table_field->type ) : ?>
			<div class="affibloom-fields-single affibloom-field-copy-clipboard">
				<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
				<div class="field-value">
					<?php if ( '' !== $affibloom_table_value ) : ?>
						<span class="affibloom-copy-clipboard-value"><?php echo esc_html( $affibloom_table_value ); ?></span><button type="button" class="affibloom-copy-clipboard-btn" aria-label="<?php esc_attr_e( 'Copy to clipboard', 'affibloom' ); ?>" data-copy-value="<?php echo esc_attr( $affibloom_table_value ); ?>"><svg class="affibloom-copy-clipboard-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg></button>
					<?php endif; ?>
				</div>
			</div>
		<?php elseif ( FieldType::Label === $affibloom_table_field->type ) : ?>
			<?php
			if ( '' !== $affibloom_table_label ) {
				echo '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>';
			}
			$affibloom_table_amazon = ProductType::Amazon === $affibloom_cell->product->type && '' !== $affibloom_cell->product->asin;
			$affibloom_table_price  = $affibloom_table_amazon ? $affibloom_cell->product->price : $affibloom_table_value;
			$affibloom_table_price  = '' === trim( wp_strip_all_tags( $affibloom_table_price ) ) ? __( 'N/A', 'affibloom' ) : $affibloom_table_price;
			?>
			<div class="affibloom-price">
				<div class="affibloom-price-value"><span class="affibloom-discount-price"><?php echo $affibloom_table_amazon ? wp_kses_post( $affibloom_cell->box->discount ) : ''; ?></span><span class="affibloom-latest-price"><?php echo wp_kses_post( $affibloom_table_price ); ?></span></div>
				<?php if ( $affibloom_cell->box->prime ) : ?>
					<i class="affibloom-amazon-prime"></i>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<?php
			$affibloom_table_class = 0 === strcasecmp( trim( $affibloom_table_value ), 'Yes' ) ? 'green' : ( 0 === strcasecmp( trim( $affibloom_table_value ), 'No' ) ? 'red' : '' );
			?>
			<div class="affibloom-fields-single">
				<?php echo '' === $affibloom_table_label ? '' : '<div class="field-name"><strong>' . esc_html( $affibloom_table_label ) . ':</strong></div>'; ?>
				<div class="field-value">
					<span class="<?php echo esc_attr( $affibloom_table_class ); ?>"><?php echo nl2br( wp_kses_post( $affibloom_table_value ) ); ?></span>
				</div>
			</div>
		<?php endif; ?>
	</div>
<?php endif; ?>
