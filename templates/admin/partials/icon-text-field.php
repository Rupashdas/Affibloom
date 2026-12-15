<?php
/**
 * A button or badge text field with its icon picker (F28, Task 14G; register U11). The named field is the stored
 * text, exactly as before (D3): without JavaScript, or for a text holding other HTML, it is the only control. With
 * JavaScript (icon-picker.js) it is hidden and written from the picker and the words box beside it, so the stored form
 * stays `<span class="<class>"></span> <words>`.
 *
 * @package Affibloom
 * @var array{id: string, name: string, label: string, value: string, placeholder: string, help_id: string, text: \Affibloom\Domain\Icons\IconText|null, words_placeholder: string, current: array{icon: \Affibloom\Domain\Icons\Icon, src: string, missing: bool}|null, unknown: string, rows: list<array{icon: \Affibloom\Domain\Icons\Icon, src: string, missing: bool}>} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_text      = $view['text'];
$affibloom_menu_id   = $view['id'] . '-icons';
$affibloom_current   = $view['current'];
$affibloom_css_class = null === $affibloom_text ? '' : $affibloom_text->css_class;
if ( null !== $affibloom_current ) {
	$affibloom_shown = $affibloom_current['icon']->name;
} elseif ( '' !== $view['unknown'] ) {
	/* translators: %s: a class no icon in the set has, e.g. madel-icon. */
	$affibloom_shown = sprintf( __( 'Unknown icon: %s', 'affibloom' ), $view['unknown'] );
} else {
	$affibloom_shown = __( 'No icon', 'affibloom' );
}
/* translators: 1: the field's label, 2: the icon's name, "No icon" or "Unknown icon: …". */
$affibloom_button_name = __( 'Icon for %1$s: %2$s', 'affibloom' );
?>
<span class="affibloom-icon-field"<?php echo null === $affibloom_text ? '' : ' data-icon-field data-icon-class="' . esc_attr( $affibloom_css_class ) . '"'; ?>
	data-name-format="<?php echo esc_attr( $affibloom_button_name ); ?>" data-label="<?php echo esc_attr( $view['label'] ); ?>">
	<?php if ( null !== $affibloom_text ) : ?>
		<button type="button" class="affibloom-icon-field__button" aria-haspopup="menu" aria-expanded="false" aria-controls="<?php echo esc_attr( $affibloom_menu_id ); ?>"
			aria-label="<?php echo esc_attr( sprintf( $affibloom_button_name, $view['label'], $affibloom_shown ) ); ?>" title="<?php echo esc_attr( $affibloom_shown ); ?>" hidden>
			<?php if ( null !== $affibloom_current ) : ?>
				<?php $this->render( 'admin/partials/icon-picture', array( 'row' => $affibloom_current ) ); ?>
			<?php elseif ( '' !== $view['unknown'] ) : ?>
				<span class="affibloom-icon-field__glyph affibloom-icon-field__glyph--unknown"><?php $this->render( 'admin/partials/icon', array( 'name' => 'warning' ) ); ?></span>
			<?php else : ?>
				<span class="affibloom-icon-field__glyph"><?php $this->render( 'admin/partials/icon', array( 'name' => 'image' ) ); ?></span>
			<?php endif; ?>
		</button>
		<span id="<?php echo esc_attr( $affibloom_menu_id ); ?>" class="affibloom-menu affibloom-icon-menu" role="menu" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: the field's label. */ __( 'Icons for %s', 'affibloom' ), $view['label'] ) ); ?>" hidden>
			<button type="button" class="affibloom-menu__item" role="menuitemradio" aria-checked="<?php echo '' === $affibloom_css_class ? 'true' : 'false'; ?>" data-icon="" tabindex="-1">
				<span class="affibloom-icon-field__glyph"><?php $this->render( 'admin/partials/icon', array( 'name' => 'image' ) ); ?></span>
				<span class="affibloom-menu__title"><?php esc_html_e( 'No icon', 'affibloom' ); ?></span>
			</button>
			<?php foreach ( $view['rows'] as $affibloom_row ) : ?>
				<?php
				$this->render(
					'admin/partials/icon-menu-item',
					array(
						'row'     => $affibloom_row,
						'checked' => $affibloom_row['icon']->css_class === $affibloom_css_class,
					)
				);
				?>
			<?php endforeach; ?>
			<?php if ( '' !== $view['unknown'] ) : ?>
				<?php // D2: the class a stored text names stays a choice until another is picked. ?>
				<button type="button" class="affibloom-menu__item" role="menuitemradio" aria-checked="true" data-icon="<?php echo esc_attr( $view['unknown'] ); ?>" data-unknown tabindex="-1">
					<span class="affibloom-icon-field__glyph affibloom-icon-field__glyph--unknown"><?php $this->render( 'admin/partials/icon', array( 'name' => 'warning' ) ); ?></span>
					<span class="affibloom-menu__title"><?php echo esc_html( $affibloom_shown ); ?></span>
				</button>
			<?php endif; ?>
		</span>
		<input type="text" class="affibloom-input affibloom-icon-field__words" id="<?php echo esc_attr( $view['id'] ); ?>-words"
			value="<?php echo esc_attr( $affibloom_text->words ); ?>" placeholder="<?php echo esc_attr( $view['words_placeholder'] ); ?>"
			aria-describedby="<?php echo esc_attr( $view['help_id'] ); ?>" hidden>
	<?php endif; ?>
	<input type="text" class="affibloom-input" id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>"
		value="<?php echo esc_attr( $view['value'] ); ?>" placeholder="<?php echo esc_attr( $view['placeholder'] ); ?>"
		aria-describedby="<?php echo esc_attr( $view['help_id'] ); ?>" data-icon-raw>
</span>
