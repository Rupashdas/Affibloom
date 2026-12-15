<?php
/**
 * Lasso's delete confirmations, with Lasso's words, laid out as the design system's Modal (F1 requirements 11):
 * - the product page's (admin/views/modals/url-delete.php, X2): "Delete This Link?", whose Delete removes the product
 *   for good (D33);
 * - the Dashboard's (view-js.php dashboard_configure_delete_modal, X7): "Delete the selected links?", whose Delete
 *   moves the ticked rows to the trash.
 * Each page passes its id, title and sentence; the script on the page does the delete.
 * Task 2X1 reuses it, on its second use, for the product page's "Remove this button?": a view may give the confirm
 * button's label, its attribute (the page's script finds the button by it) and the words of the busy and failed states;
 * without them it is the delete dialog. Task O7's "Dismiss This Opportunity" gives its chip's icon and the words its
 * script shows after the answer (`data`, printed as data-* attributes).
 *
 * @package Affibloom
 * @var array{id: string, title: string, text: string, confirm_label?: string, confirm_attr?: string, busy_label?: string, failed_text?: string, icon?: string, data?: array<string, string>} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Interface\Admin\AdminMenu;

$affibloom_modal_id      = $view['id'];
$affibloom_confirm_label = $view['confirm_label'] ?? __( 'Delete', 'affibloom' );
$affibloom_confirm_attr  = $view['confirm_attr'] ?? 'data-delete-confirm';
$affibloom_busy_label    = $view['busy_label'] ?? __( 'Deleting…', 'affibloom' );
$affibloom_failed_text   = $view['failed_text'] ?? __( 'Could not delete. Please try again.', 'affibloom' );
?>
<div id="<?php echo esc_attr( $affibloom_modal_id ); ?>" class="affibloom-modal" hidden
	data-dashboard-url="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG ) ); ?>"
	data-failed-text="<?php echo esc_attr( $affibloom_failed_text ); ?>"
	<?php foreach ( $view['data'] ?? array() as $affibloom_data_key => $affibloom_data_value ) : ?>
		data-<?php echo esc_attr( $affibloom_data_key ); ?>="<?php echo esc_attr( $affibloom_data_value ); ?>"
	<?php endforeach; ?>>
	<div class="affibloom-modal__backdrop" data-affibloom-close></div>
	<div class="affibloom-modal__panel" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr( $affibloom_modal_id ); ?>-title" aria-describedby="<?php echo esc_attr( $affibloom_modal_id ); ?>-text">
		<div class="affibloom-modal__head">
			<?php // Meadow's dialog chip (MD6): the danger tint and the bin, as the action destroys. ?>
			<span class="affibloom-chip affibloom-modal__chip affibloom-chip--danger" aria-hidden="true"><?php $this->render( 'admin/partials/icon', array( 'name' => $view['icon'] ?? 'trash' ) ); ?></span>
			<h2 id="<?php echo esc_attr( $affibloom_modal_id ); ?>-title" class="affibloom-modal__title"><?php echo esc_html( $view['title'] ); ?></h2>
			<button type="button" class="affibloom-modal__close" data-affibloom-close aria-label="<?php esc_attr_e( 'Close', 'affibloom' ); ?>">
				<?php $this->render( 'admin/partials/icon', array( 'name' => 'close' ) ); ?>
			</button>
		</div>
		<div class="affibloom-modal__body">
			<p id="<?php echo esc_attr( $affibloom_modal_id ); ?>-text" class="affibloom-modal__intro"><?php echo esc_html( $view['text'] ); ?></p>
		</div>
		<div class="affibloom-modal__foot">
			<button type="button" class="affibloom-button affibloom-button--secondary" data-affibloom-close><?php esc_html_e( 'Cancel', 'affibloom' ); ?></button>
			<button type="button" class="affibloom-button affibloom-button--danger" <?php echo esc_attr( $affibloom_confirm_attr ); ?>
				data-busy-label="<?php echo esc_attr( $affibloom_busy_label ); ?>"><?php echo esc_html( $affibloom_confirm_label ); ?></button>
		</div>
	</div>
</div>
