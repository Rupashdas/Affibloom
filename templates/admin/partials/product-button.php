<?php
/**
 * One button block on the product page (F29, Task 14H): its link and text side by side (Lasso's 8 / 4 columns), then
 * its two toggles, in a group named "Button <n>" with a grip it is dragged by (Arrow Up / Down from the keyboard; the
 * user, 2026-11-16: drag and drop, as Lasso's rows). The default button ("main") is the product's own link, under
 * Lasso's primary labels and 14A's ids, marked "Main link", and cannot be removed; an added button has Remove.
 * product-buttons.js shows the grip and the actions and renumbers the names when the order changes.
 *
 * @package Affibloom
 * @var array{main: bool, index: int|string, key: string, number: int|string, url: string, text: string, new_tab: bool, nofollow: bool, placeholder: string, choices: \Affibloom\Interface\Admin\IconChoices} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_main = $view['main'];
if ( $affibloom_main ) {
	$affibloom_ids         = array( 'affibloom-url', 'affibloom-button-text', 'affibloom-new-tab', 'affibloom-nofollow' );
	$affibloom_field_names = array( 'url', 'button_text', 'new_tab', 'nofollow' );
} else {
	// An added button's ids carry a key of their own, so they stay unique however the blocks are moved.
	$affibloom_ids         = array_map( static fn( string $part ): string => 'affibloom-extra-' . $view['key'] . '-' . $part, array( 'url', 'text', 'new-tab', 'nofollow' ) );
	$affibloom_field_names = array_map( static fn( string $part ): string => 'buttons[' . $view['index'] . '][' . $part . ']', array( 'url', 'text', 'new_tab', 'nofollow' ) );
}
/* translators: %s: the button's place in the box, e.g. 2. */
$affibloom_legend  = sprintf( __( 'Button %s', 'affibloom' ), (string) $view['number'] );
$affibloom_fields  = array(
	array(
		'id'          => $affibloom_ids[0],
		'name'        => $affibloom_field_names[0],
		'label'       => $affibloom_main ? __( 'Primary Destination URL', 'affibloom' ) : __( 'Additional Destination URL', 'affibloom' ),
		'value'       => $view['url'],
		'help'        => $affibloom_main
			? __( 'The actual URL you want people to go to when they click a link', 'affibloom' )
			: __( 'Another URL you want people to go to when they click an extra button in displays', 'affibloom' ),
		'placeholder' => $affibloom_main ? 'https://www.example.com/affiliate-id' : 'https://www.example.com/affiliate-id2',
		'type'        => 'url',
	),
	array(
		'id'          => $affibloom_ids[1],
		'name'        => $affibloom_field_names[1],
		'label'       => __( 'Button Text', 'affibloom' ),
		'value'       => $view['text'],
		'help'        => $affibloom_main
			? __( 'This text will appear in the primary button', 'affibloom' )
			: __( 'This text will appear in this extra button', 'affibloom' ),
		'placeholder' => $view['placeholder'],
		'choices'     => $view['choices'],
	),
);
$affibloom_toggles = array(
	array( $affibloom_ids[2], $affibloom_field_names[2], __( 'New Window / Tab', 'affibloom' ), $view['new_tab'], __( 'When enabled, users who click this link will have it loaded in a new tab.', 'affibloom' ) ),
	array( $affibloom_ids[3], $affibloom_field_names[3], __( 'NoFollow / NoIndex', 'affibloom' ), $view['nofollow'], __( "When enabled, this link will be set to nofollow. This indicates to Google that it's an affiliate link.", 'affibloom' ) ),
);
?>
<fieldset class="affibloom-product__button affibloom-button-block" data-button<?php echo $affibloom_main ? ' data-main-button' : ' data-extra-button'; ?>>
	<?php // The grip floats left of the legend; the legend is still the group's first legend, so it names the group. ?>
	<button type="button" class="affibloom-grip affibloom-button-block__grip" data-grip hidden title="<?php esc_attr_e( 'Drag to reorder, or press Arrow Up or Arrow Down', 'affibloom' ); ?>">
		<?php $this->render( 'admin/partials/icon', array( 'name' => 'grip' ) ); ?>
	</button>
	<legend class="affibloom-button-block__legend"><?php echo esc_html( $affibloom_legend ); ?></legend>
	<?php if ( $affibloom_main ) : ?>
		<?php // The product's own link stays its main link wherever its button sits (F29 D6). ?>
		<span class="affibloom-button-block__tag" title="<?php esc_attr_e( "This button's link is the product's main link. The first button in the list is the box's primary button.", 'affibloom' ); ?>"><?php esc_html_e( 'Main link', 'affibloom' ); ?></span>
	<?php endif; ?>
	<span class="affibloom-button-block__actions" hidden>
		<?php if ( ! $affibloom_main ) : ?>
			<button type="button" class="affibloom-button affibloom-button--small affibloom-button--secondary" data-remove><?php esc_html_e( 'Remove', 'affibloom' ); ?></button>
		<?php endif; ?>
	</span>
	<div class="affibloom-product__pair">
		<?php
		foreach ( $affibloom_fields as $affibloom_field ) {
			$this->render( 'admin/partials/field-text', $affibloom_field );
		}
		?>
	</div>
	<div class="affibloom-product__toggles">
		<?php
		foreach ( $affibloom_toggles as [ $affibloom_toggle_id, $affibloom_toggle_name, $affibloom_toggle_label, $affibloom_toggle_on, $affibloom_toggle_help ] ) {
			$this->render(
				'admin/partials/switch-row',
				array(
					'id'      => $affibloom_toggle_id,
					'name'    => $affibloom_toggle_name,
					'label'   => $affibloom_toggle_label,
					'checked' => $affibloom_toggle_on,
					'help'    => $affibloom_toggle_help,
				)
			);
		}
		?>
	</div>
</fieldset>
