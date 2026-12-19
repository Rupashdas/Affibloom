<?php
/**
 * The Affibloom admin menu.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Admin;

use Affibloom\Module;

/**
 * The Affibloom admin menu: its place in the band plugins share (58.6, below Comments and above Appearance, since
 * 1.0.4; Lasso's was 20, after Pages) and Lasso's submenu order (F38 R10-R12, D4, D5), from the navigation the header
 * uses too.
 */
final class AdminMenu implements Module {

	public const SLUG = 'affibloom';

	/**
	 * Where the menu item sits. Lasso took 20, beside Pages; the directory's review (2026-11-28) asks a plugin not to
	 * stand among WordPress's own items, so Affibloom sits in the band plugins share, below Comments and above
	 * Appearance. The fraction keeps it off another plugin's slot.
	 */
	private const POSITION = 58.6;

	/**
	 * The flower's green on every admin colour scheme except Light: a lighter green of the brand hue, because the brand
	 * green is too dark to read on a dark menu.
	 */
	private const ICON_GREEN = '#2d9f6a';

	/**
	 * The flower's green on the Light scheme (`admin-color-light` on the body): Affibloom's brand green
	 * (`--affibloom-brand-600`, the logo mark's colour), which reads well on the light menu.
	 */
	private const ICON_GREEN_LIGHT = '#1e6b47';

	/**
	 * What each listed page prints, by slug.
	 *
	 * @var array<string, callable>
	 */
	private array $screens;

	/**
	 * Builds the menu.
	 *
	 * @param AdminNavigation          $navigation The screens in Lasso's order (Task ON1).
	 * @param DashboardScreen          $dashboard  The Dashboard screen.
	 * @param ProductScreen            $product    The product page (Task 14A).
	 * @param SettingsScreen           $settings   The Settings screen.
	 * @param GroupsScreen             $groups     The Groups list (Task G1).
	 * @param GroupScreen              $group      One group, or a new one (Task G1).
	 * @param FieldsScreen             $fields     The Fields list (Task FL1).
	 * @param FieldScreen              $field      One field, or a new one (Task FL2).
	 * @param OpportunitiesScreen|null $opportunities Opportunities (F22, Task O1).
	 * @param TablesScreen|null        $tables     The Tables list (F25, Task T1).
	 * @param TableScreen|null         $table      A table's builder (F25, Task T3).
	 * @param LogsScreen|null          $logs       The hidden Logs page (F37, Task TL3).
	 * @param DbStatusScreen|null      $db_status  The hidden DB Status page (F37, Task TL4).
	 * @param SetupScreen|null         $setup      The setup wizard (F38, Task ON6).
	 * @param ExtensionScreen|null     $extensions Pages helper plugins add through the extension API (Task LM1).
	 */
	public function __construct(
		private AdminNavigation $navigation,
		DashboardScreen $dashboard,
		private ProductScreen $product,
		SettingsScreen $settings,
		GroupsScreen $groups,
		private GroupScreen $group,
		FieldsScreen $fields,
		private FieldScreen $field,
		?OpportunitiesScreen $opportunities = null,
		?TablesScreen $tables = null,
		private ?TableScreen $table = null,
		private ?LogsScreen $logs = null,
		private ?DbStatusScreen $db_status = null,
		private ?SetupScreen $setup = null,
		private ?ExtensionScreen $extensions = null,
	) {
		$this->screens = array(
			self::SLUG           => array( $dashboard, 'render' ),
			GroupsScreen::SLUG   => array( $groups, 'render' ),
			FieldsScreen::SLUG   => array( $fields, 'render' ),
			SettingsScreen::SLUG => array( $settings, 'render' ),
		);
		if ( null !== $opportunities ) {
			$this->screens[ OpportunitiesScreen::SLUG ] = array( $opportunities, 'render' );
		}
		if ( null !== $tables ) {
			$this->screens[ TablesScreen::SLUG ] = array( $tables, 'render' );
		}
	}

	/**
	 * Affibloom's flower in the admin menu, in place of WordPress's shopping cart (2026-11-28, the user). The menu
	 * shows it through a mask filled with Affibloom's own green (a lighter one on every scheme but Light, the brand
	 * green on Light), so it keeps its colour in the normal, hover and current states: WordPress's rules for those set
	 * `color`, not `background-color`, and the fill no longer reads it. `add_menu_page()` is told 'none', so WordPress
	 * leaves the icon to this rule (`menu-header.php`). Both rules name Affibloom's own menu item only.
	 */
	public function menu_icon(): void {
		$petal  = '<ellipse cy="-7.4" rx="4.7" ry="7.4"%s/>';
		$petals = sprintf( $petal, '' );
		foreach ( array( 72, 144, 216, 288 ) as $turn ) {
			$petals .= sprintf( $petal, ' transform="rotate(' . $turn . ')"' );
		}

		/*
		 * Meadow's logo mark (partials/logo.php) in one colour, petal for petal. Its own mask paints the five petals,
		 * clears the ring the mark leaves white, and paints the dot inside it, so the shape that reaches the menu is
		 * the mark itself and not a flower-shaped blob.
		 */
		$flower = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
			. '<mask id="a"><g fill="#fff" transform="translate(16 16)">' . $petals . '</g>'
			. '<circle cx="16" cy="16" r="3.6" fill="#000"/><circle cx="16" cy="16" r="1.5" fill="#fff"/></mask>'
			. '<rect width="32" height="32" fill="#000" mask="url(#a)"/></svg>';
		$mask   = 'url("data:image/svg+xml,' . rawurlencode( $flower ) . '") no-repeat center / 20px 20px';
		$css    = '#adminmenu #toplevel_page_' . self::SLUG . ' .wp-menu-image::before{content:"";display:block;width:20px;height:20px;margin:7px auto 0;padding:0;line-height:1;background-color:' . self::ICON_GREEN . ';-webkit-mask:' . $mask . ';mask:' . $mask . ';}'
			. '.admin-color-light #adminmenu #toplevel_page_' . self::SLUG . ' .wp-menu-image::before{background-color:' . self::ICON_GREEN_LIGHT . ';}';
		wp_add_inline_style( 'admin-menu', wp_strip_all_tags( $css ) );
	}

	/**
	 * The admin page being shown, '' outside one (`?page=`, which WordPress also reads to pick the page).
	 */
	public static function requested_page(): string {
		return AdminRequest::key( 'page', '' );
	}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_action( 'admin_head', array( $this, 'hide_detail_pages' ) );
		// The menu's own icon, on every admin page: the menu is drawn everywhere, not only on Affibloom's screens.
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon' ) );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
		// After core_update_footer (priority 10), which prints WordPress's version.
		add_filter( 'update_footer', array( $this, 'update_footer' ), 11 );
	}

	/**
	 * Adds the top-level menu and the listed pages in Lasso's order, then the detail pages, which are registered so
	 * WordPress checks the capability and runs their guards, and are taken off the list on admin_head.
	 */
	public function add_pages(): void {
		add_menu_page(
			__( 'Affibloom', 'affibloom' ),
			__( 'Affibloom', 'affibloom' ),
			Capabilities::PRODUCTS,
			self::SLUG,
			$this->screens[ self::SLUG ],
			// The icon is Affibloom's flower, drawn by menu_icon() in Affibloom's own green, not the admin colour scheme's.
			'none',
			self::POSITION
		);
		// A helper's page (Task LM1) joins on plugins_loaded, after this menu was built.
		$screens = $this->screens + ( null === $this->extensions ? array() : $this->extensions->screens() );
		foreach ( $this->navigation->menu() as $item ) {
			add_submenu_page( self::SLUG, $item->label(), $item->label(), $item->capability, $item->slug, $screens[ $item->slug ] );
		}

		// Lasso's title for a product page (R13, D6); its guard runs on the load hook, before any output, so a missing
		// product can still be redirected.
		$this->add_detail_page( __( 'Link Details', 'affibloom' ), ProductScreen::SLUG, array( $this->product, 'render' ), array( $this->product, 'guard' ) );
		$this->add_detail_page( __( 'Group', 'affibloom' ), GroupScreen::SLUG, array( $this->group, 'render' ), array( $this->group, 'guard' ) );
		$this->add_detail_page( __( 'Field', 'affibloom' ), FieldScreen::SLUG, array( $this->field, 'render' ), array( $this->field, 'guard' ) );
		if ( null !== $this->table ) {
			$this->add_detail_page( __( 'Table', 'affibloom' ), TablesScreen::TABLE_SLUG, array( $this->table, 'render' ), array( $this->table, 'guard' ) );
		}
		// Lasso's hidden Settings pages, reached by their address (F37 R1, R9).
		if ( null !== $this->logs ) {
			$this->add_detail_page( __( 'Logs', 'affibloom' ), LogsScreen::SLUG, array( $this->logs, 'render' ), static function (): void {}, Capabilities::SETTINGS );
		}
		if ( null !== $this->setup ) {
			$this->add_detail_page( __( 'Setup', 'affibloom' ), SetupScreen::SLUG, array( $this->setup, 'render' ), static function (): void {}, Capabilities::SETTINGS );
		}
		if ( null !== $this->db_status ) {
			$this->add_detail_page( __( 'DB Status', 'affibloom' ), DbStatusScreen::SLUG, array( $this->db_status, 'render' ), static function (): void {}, Capabilities::SETTINGS );
		}
	}

	/**
	 * The detail pages are reached from their lists, never from the menu, as Lasso's. Removed after admin_menu, so
	 * they stay registered (reachable, capability-checked) but are not listed.
	 */
	public function hide_detail_pages(): void {
		remove_submenu_page( self::SLUG, ProductScreen::SLUG );
		remove_submenu_page( self::SLUG, GroupScreen::SLUG );
		remove_submenu_page( self::SLUG, FieldScreen::SLUG );
		remove_submenu_page( self::SLUG, TablesScreen::TABLE_SLUG );
		remove_submenu_page( self::SLUG, LogsScreen::SLUG );
		remove_submenu_page( self::SLUG, DbStatusScreen::SLUG );
		remove_submenu_page( self::SLUG, SetupScreen::SLUG );
		foreach ( null === $this->extensions ? array() : $this->extensions->unlisted() as $slug ) {
			remove_submenu_page( self::SLUG, $slug );
		}
	}

	/**
	 * Keeps Affibloom's menu open on every Affibloom page.
	 *
	 * @param string|null $parent_file The menu WordPress would open.
	 */
	public function parent_file( ?string $parent_file ): ?string {
		return null === $this->navigation->current( self::requested_page() ) ? $parent_file : self::SLUG;
	}

	/**
	 * Marks the list a detail page belongs to (D5): Dashboard on a product page, Groups on a group, Fields on a field.
	 *
	 * @param string|null $submenu_file The item WordPress would mark.
	 */
	public function submenu_file( ?string $submenu_file ): ?string {
		return $this->navigation->current( self::requested_page() )->slug ?? $submenu_file;
	}

	/**
	 * Blanks WordPress's version line on Affibloom's pages only (N6); Affibloom's own footer shows its version (D7).
	 *
	 * @param string $content The footer's right-hand text.
	 */
	public function update_footer( string $content ): string {
		return null === $this->navigation->current( self::requested_page() ) ? $content : '';
	}

	/**
	 * Registers a page that is reached from a list and not listed itself.
	 *
	 * @param string   $title  The browser title.
	 * @param string   $slug   The page slug.
	 * @param callable $render What the page prints.
	 * @param callable $guard  Runs before any output.
	 * @param string   $capability Who may open it.
	 */
	private function add_detail_page( string $title, string $slug, callable $render, callable $guard, string $capability = Capabilities::PRODUCTS ): void {
		$hook = add_submenu_page( self::SLUG, $title, $title, $capability, $slug, $render );
		if ( false !== $hook ) {
			add_action( 'load-' . $hook, $guard );
		}
	}
}
