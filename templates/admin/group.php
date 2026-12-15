<?php
/**
 * A group's page, or "Add a New Group" (Lasso's `admin/views/groups/{header,group-details,group-urls}.php`; F23
 * R5-R6, R10, R17): the page head holds the heading, the tabs (Links <n> and Details) and, on the right, Add a
 * Link (Links tab) and Copy Shortcode (F31 R32, Task 18S12). The Links tab lists the group's products in its order
 * (Task G4); the Details tab holds Name, Slug (once the group exists) and Description with Save Changes (Task G2).
 * Delete This Group is in the footer of both (R10).
 *
 * @package Affibloom
 * @var array{group: ?\Affibloom\Domain\Group\Group, tab: string, members: list<\Affibloom\Domain\Product\Product>, notice: string} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Interface\Admin\GroupScreen;

$affibloom_group       = $view['group'];
$affibloom_is_new      = null === $affibloom_group;
$affibloom_current_tab = $view['tab'];
$affibloom_heading     = $affibloom_is_new ? __( 'Add a New Group', 'affibloom' ) : $affibloom_group->name;
$affibloom_gid         = $affibloom_is_new ? 0 : $affibloom_group->id;
?>
<div class="wrap affibloom-admin">
	<?php $this->render( 'admin/partials/header' ); ?>

	<div class="affibloom-page">
		<?php
		// An existing group has its tabs (Links <n> and Details) and its actions; "Add a New Group" has the title only.
		$affibloom_group_head = array(
			'title'    => $affibloom_heading,
			'title_id' => 'affibloom-group-title',
		);
		if ( ! $affibloom_is_new ) {
			$affibloom_group_head['tabs']         = array(
				'label' => __( 'Group sections', 'affibloom' ),
				'items' => array(
					array(
						/* translators: %s: how many products are in the group. */
						'label'   => sprintf( __( 'Links %s', 'affibloom' ), number_format_i18n( $affibloom_group->count ) ),
						'url'     => GroupScreen::url( $affibloom_gid, 'links' ),
						'current' => 'links' === $affibloom_current_tab,
					),
					array(
						'label'   => __( 'Details', 'affibloom' ),
						'url'     => GroupScreen::url( $affibloom_gid, 'details' ),
						'current' => 'details' === $affibloom_current_tab,
					),
				),
			);
			$affibloom_group_head['actions']      = 'admin/partials/group-head-actions';
			$affibloom_group_head['actions_args'] = array(
				'tab'       => $affibloom_current_tab,
				'shortcode' => \Affibloom\Interface\ShortcodeText::group( $affibloom_group->slug ),
			);
		}
		$this->render( 'admin/partials/page-head', $affibloom_group_head );
		?>

		<div class="affibloom-page__body affibloom-group">
			<?php if ( $affibloom_is_new || 'details' === $affibloom_current_tab ) : ?>
				<?php // Save Changes, or Enter in the name, sends the form through groups.js (POST /groups, PATCH /groups/{id}). ?>
				<form id="affibloom-group-form" class="affibloom-card" novalidate data-group-id="<?php echo esc_attr( (string) $affibloom_gid ); ?>"
					data-name-required="<?php esc_attr_e( 'Name is required.', 'affibloom' ); ?>"
					data-saving-title="<?php esc_attr_e( 'Updating Group', 'affibloom' ); ?>"
					data-saving-text="<?php esc_attr_e( 'Saving your changes now.', 'affibloom' ); ?>"
					data-failed-text="<?php esc_attr_e( "Try again. For some reason your group didn't save.", 'affibloom' ); ?>">
					<div class="affibloom-card__body affibloom-group__fields">
						<div class="affibloom-field">
							<div class="affibloom-field__head">
								<label class="affibloom-label" for="affibloom-group-name"><?php esc_html_e( 'Name', 'affibloom' ); ?></label>
							</div>
							<input type="text" class="affibloom-input" id="affibloom-group-name" name="name" value="<?php echo esc_attr( $affibloom_is_new ? '' : $affibloom_group->name ); ?>"
								placeholder="<?php esc_attr_e( 'Group Name Goes Here', 'affibloom' ); ?>">
						</div>

						<?php if ( ! $affibloom_is_new ) : ?>
							<?php // Lasso shows the slug once the group exists, and never lets it change (R6). ?>
							<div class="affibloom-field">
								<div class="affibloom-field__head">
									<label class="affibloom-label" for="affibloom-group-slug"><?php esc_html_e( 'Slug', 'affibloom' ); ?></label>
								</div>
								<input type="text" class="affibloom-input" id="affibloom-group-slug" value="<?php echo esc_attr( $affibloom_group->slug ); ?>" readonly>
							</div>
						<?php endif; ?>

						<div class="affibloom-field">
							<div class="affibloom-field__head">
								<label class="affibloom-label" for="affibloom-group-description"><?php esc_html_e( 'Description', 'affibloom' ); ?></label>
							</div>
							<textarea class="affibloom-input affibloom-input--area" id="affibloom-group-description" name="description" rows="4"><?php echo esc_textarea( $affibloom_is_new ? '' : $affibloom_group->description ); ?></textarea>
						</div>
					</div>

					<div class="affibloom-card__foot">
						<button type="submit" class="affibloom-button affibloom-button--primary"><?php esc_html_e( 'Save Changes', 'affibloom' ); ?></button>
					</div>
				</form>
			<?php else : ?>
				<?php
				/* translators: %s: how many links are selected (one). */
				$affibloom_selected_one = _n( '%s link selected', '%s links selected', 1, 'affibloom' );
				/* translators: %s: how many links are selected (several). */
				$affibloom_selected_many = _n( '%s link selected', '%s links selected', 2, 'affibloom' );
				?>
				<div id="affibloom-members" class="affibloom-members" data-group-id="<?php echo esc_attr( (string) $affibloom_gid ); ?>"
					data-failed-text="<?php esc_attr_e( 'Could not remove links from this group.', 'affibloom' ); ?>"
					data-order-failed-text="<?php esc_attr_e( 'Could not save the order. Please try again.', 'affibloom' ); ?>"
					data-empty-text="<?php esc_attr_e( 'No links in this group yet.', 'affibloom' ); ?>">
					<div class="affibloom-selection" hidden>
						<strong class="affibloom-selection__count" aria-live="polite"
							data-one="<?php echo esc_attr( $affibloom_selected_one ); ?>" data-many="<?php echo esc_attr( $affibloom_selected_many ); ?>"></strong>
						<button type="button" class="affibloom-button affibloom-button--small affibloom-button--secondary" data-select-all><?php esc_html_e( 'Select All', 'affibloom' ); ?></button>
						<button type="button" class="affibloom-button affibloom-button--small affibloom-button--secondary" data-clear-selection><?php esc_html_e( 'Clear Selection', 'affibloom' ); ?></button>
						<button type="button" class="affibloom-button affibloom-button--small affibloom-button--danger" data-affibloom-open="affibloom-members-remove-many" aria-haspopup="dialog">
							<?php $this->render( 'admin/partials/icon', array( 'name' => 'trash' ) ); ?>
							<span><?php esc_html_e( 'Remove', 'affibloom' ); ?></span>
						</button>
					</div>

					<div class="affibloom-card affibloom-card--table">
						<p class="affibloom-members__empty" data-members-empty <?php echo array() === $view['members'] ? '' : 'hidden'; ?>><?php esc_html_e( 'No links in this group yet.', 'affibloom' ); ?></p>
						<ul class="affibloom-members__list" data-members aria-label="<?php esc_attr_e( 'Links in this group, in display order', 'affibloom' ); ?>">
							<?php foreach ( $view['members'] as $affibloom_product ) : ?>
								<?php $this->render( 'admin/partials/group-member-row', array( 'product' => $affibloom_product ) ); ?>
							<?php endforeach; ?>
						</ul>
					</div>
					<p id="affibloom-members-status" class="screen-reader-text" role="status" aria-live="polite"></p>
				</div>
			<?php endif; ?>

			<?php if ( ! $affibloom_is_new ) : ?>
				<div class="affibloom-group__footer">
					<button type="button" class="affibloom-link-button affibloom-link-button--danger" id="affibloom-group-delete" data-group-delete
						data-group-id="<?php echo esc_attr( (string) $affibloom_gid ); ?>" data-members="<?php echo esc_attr( (string) $affibloom_group->count ); ?>">
						<?php $this->render( 'admin/partials/icon', array( 'name' => 'trash' ) ); ?>
						<span><?php esc_html_e( 'Delete This Group', 'affibloom' ); ?></span>
					</button>
				</div>
			<?php endif; ?>
		</div>
	</div>

	<?php $this->render( 'admin/partials/save-modal' ); ?>
	<?php if ( ! $affibloom_is_new ) : ?>
		<?php
		// Lasso's two answers to Delete This Group (R8): the question, or "Hold Up" when the group has links.
		$this->render(
			'admin/partials/delete-modal',
			array(
				'id'    => 'affibloom-group-delete-modal',
				'title' => __( 'Delete This Group?', 'affibloom' ),
				'text'  => __( "If deleted, you won't be able to get it back.", 'affibloom' ),
			)
		);
		$this->render( 'admin/partials/group-holdup-modal' );
		if ( 'links' === $affibloom_current_tab ) {
			$this->render(
				'admin/partials/delete-modal',
				array(
					'id'            => 'affibloom-members-remove-one',
					'title'         => __( 'Remove This Link From Group?', 'affibloom' ),
					'text'          => __( 'This will remove the link from this group, but the link will remain in Affibloom and in other Groups (if applicable).', 'affibloom' ),
					'confirm_label' => __( 'Remove', 'affibloom' ),
					'confirm_attr'  => 'data-remove-confirm',
					'busy_label'    => __( 'Removing…', 'affibloom' ),
				)
			);
			$this->render(
				'admin/partials/delete-modal',
				array(
					'id'            => 'affibloom-members-remove-many',
					'title'         => __( 'Remove Selected Links From Group?', 'affibloom' ),
					'text'          => __( 'This will remove the selected links from this group, but the links will remain in Affibloom and other Groups (if applicable).', 'affibloom' ),
					'confirm_label' => __( 'Remove', 'affibloom' ),
					'confirm_attr'  => 'data-remove-confirm',
					'busy_label'    => __( 'Removing…', 'affibloom' ),
				)
			);
			$this->render( 'admin/partials/add-to-group-modal', array( 'group' => $affibloom_gid ) );
		}
		?>
	<?php endif; ?>
	<?php $this->render( 'admin/partials/toast', array( 'message' => $view['notice'] ) ); ?>
	<?php $this->render( 'admin/partials/toast-template' ); ?>
	<?php $this->render( 'admin/partials/footer' ); ?>
</div>
