<?php
/**
 * The Affibloom header: logo mark, wordmark, the plugin's navigation and, on the right, "Add New Link", which
 * sits in the header on every screen (docs/ui/design-system.md, 0b.4 Header; F18 entry point 1). The modal it
 * opens is printed after the header.
 *
 * The tabs are the navigation's, as words (Meadow, MD2), in the order of F38 D1 (Task ON1); the one the page belongs
 * to is current, so a product page marks Dashboard (R3). Below 992 px they fold behind a Menu button (R6). The notice
 * region follows the header (Task ON2).
 *
 * @package Affibloom
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Interface\Admin\AdminMenu;
use Affibloom\Interface\Admin\Capabilities;

$affibloom_header_tabs    = array_filter( $this->navigation()->tabs(), static fn ( $item ) => current_user_can( $item->capability ) );
$affibloom_header_current = $this->navigation()->current( AdminMenu::requested_page() );
$affibloom_header_can_add = current_user_can( Capabilities::PRODUCTS );
?>
<header class="affibloom-header">
	<a class="affibloom-header__brand" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG ) ); ?>">
		<?php $this->render( 'admin/partials/logo' ); ?>
		<span class="affibloom-header__name"><?php esc_html_e( 'Affibloom', 'affibloom' ); ?></span>
	</a>
	<button type="button" class="affibloom-header__menu-button" aria-expanded="false" aria-controls="affibloom-header-nav" data-affibloom-nav-toggle>
		<?php $this->render( 'admin/partials/icon', array( 'name' => 'menu' ) ); ?>
		<span class="affibloom-header__action-label"><?php esc_html_e( 'Menu', 'affibloom' ); ?></span>
	</button>
	<nav id="affibloom-header-nav" class="affibloom-header__nav" aria-label="<?php esc_attr_e( 'Affibloom', 'affibloom' ); ?>">
		<?php foreach ( $affibloom_header_tabs as $affibloom_header_tab ) : ?>
			<?php $affibloom_header_is_current = $affibloom_header_tab === $affibloom_header_current; ?>
			<a class="affibloom-header__tab<?php echo $affibloom_header_is_current ? ' is-active' : ''; ?>"
				href="<?php echo esc_url( admin_url( 'admin.php?page=' . $affibloom_header_tab->slug ) ); ?>"
				<?php echo $affibloom_header_is_current ? 'aria-current="page"' : ''; ?>>
				<span class="affibloom-header__tab-label"><?php echo esc_html( $affibloom_header_tab->label() ); ?></span>
			</a>
		<?php endforeach; ?>
	</nav>
	<?php if ( $affibloom_header_can_add ) : ?>
		<?php // Automations (F38 R40, Task ON3): the running background jobs; shell.js fills the count and the list. ?>
		<div class="affibloom-header__jobs">
			<button type="button" class="affibloom-header__action affibloom-jobs-button" data-jobs aria-expanded="false" aria-controls="affibloom-jobs"
				aria-label="<?php esc_attr_e( 'Automations', 'affibloom' ); ?>" title="<?php esc_attr_e( 'Automations', 'affibloom' ); ?>">
				<?php $this->render( 'admin/partials/icon', array( 'name' => 'refresh' ) ); ?>
				<span class="affibloom-jobs__count" data-jobs-count hidden></span>
			</button>
			<div id="affibloom-jobs" class="affibloom-menu affibloom-jobs" hidden>
				<p class="affibloom-jobs__title"><?php esc_html_e( 'Automations', 'affibloom' ); ?></p>
				<ul class="affibloom-jobs__list" data-jobs-list></ul>
				<p class="affibloom-jobs__idle" data-jobs-idle><?php esc_html_e( 'Silence is a source of great strength - Lao Tzu', 'affibloom' ); ?></p>
			</div>
		</div>
		<?php // The split button: the main part opens the single-link dialog, the caret lists the other ways to add. ?>
		<div class="affibloom-header__add">
			<button type="button" class="affibloom-header__action" data-affibloom-open="affibloom-add-modal" aria-haspopup="dialog">
				<?php $this->render( 'admin/partials/icon', array( 'name' => 'plus' ) ); ?>
				<span class="affibloom-header__action-label"><?php esc_html_e( 'Add New Link', 'affibloom' ); ?></span>
			</button>
			<button type="button" class="affibloom-header__caret" aria-expanded="false" aria-controls="affibloom-add-menu"
				aria-label="<?php esc_attr_e( 'More ways to add links', 'affibloom' ); ?>" title="<?php esc_attr_e( 'More ways to add links', 'affibloom' ); ?>">
				<?php $this->render( 'admin/partials/icon', array( 'name' => 'chevron-down' ) ); ?>
			</button>
			<div id="affibloom-add-menu" class="affibloom-menu" hidden>
				<button type="button" class="affibloom-menu__item" data-affibloom-open="affibloom-add-modal" data-affibloom-mode="bulk" aria-haspopup="dialog">
					<span class="affibloom-chip"><?php $this->render( 'admin/partials/icon', array( 'name' => 'layers' ) ); ?></span>
					<span class="affibloom-menu__text">
						<span class="affibloom-menu__title"><?php esc_html_e( 'Bulk add links', 'affibloom' ); ?></span>
						<span class="affibloom-menu__desc"><?php esc_html_e( 'Import many URLs at once', 'affibloom' ); ?></span>
					</span>
				</button>
				<?php // The Marketplace item opens the Amazon tab (C1M; F18 D5). ?>
				<button type="button" class="affibloom-menu__item" data-affibloom-open="affibloom-add-modal" data-affibloom-mode="amazon" aria-haspopup="dialog">
					<span class="affibloom-chip"><?php $this->render( 'admin/partials/icon', array( 'name' => 'box' ) ); ?></span>
					<span class="affibloom-menu__text">
						<span class="affibloom-menu__title"><?php esc_html_e( 'Amazon', 'affibloom' ); ?></span>
						<span class="affibloom-menu__desc"><?php esc_html_e( 'Discover products to add as links', 'affibloom' ); ?></span>
					</span>
				</button>
			</div>
		</div>
	<?php endif; ?>
</header>
<?php // WordPress's admin script moves every admin notice to here, below the header. ?>
<hr class="wp-header-end">
<?php
// The notice region sits right under the header on every screen (Task ON2), so no screen passes notices itself.
$this->render( 'admin/partials/notices', array( 'notices' => $this->notice_board()->for_page( AdminMenu::requested_page() ) ) );
if ( $affibloom_header_can_add ) {
	$this->render( 'admin/partials/add-modal' );
}
