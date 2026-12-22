<?php
/**
 * "N product links look broken." on the WordPress Dashboard and Affibloom's pages.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Admin;

use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Shell\NoticeProvider;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Shell\ShellNotice;
use Affibloom\Infrastructure\WordPress\ProductPostType;
use Affibloom\Interface\NoticeText;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Module;
use WP_REST_Response;
use WP_REST_Server;

/**
 * F11 D20 (Task 32B; an Affibloom addition, R30): while products have broken links, people who manage
 * products see "{n} product links look broken." with "See broken URLs" (the Dashboard's broken tab) on WordPress's
 * Dashboard and in the notice region of Affibloom's pages. The count is kept for an hour in the transient
 * `affibloom_link_issue_counts`, which every stored check deletes (TableLinkIssueRepository::save()). The Dashboard's
 * notice can be dismissed; a person's dismissal holds while the number of broken links stays what it was then.
 */
final class BrokenLinksNotice implements NoticeProvider, Module {

	public const KEY = 'broken_links';

	/** The cached count. */
	public const TRANSIENT = 'affibloom_link_issue_counts';

	/** The user meta that keeps a person's dismissal of the Dashboard's notice. */
	public const DISMISSED_META = 'affibloom_broken_links_dismissed';

	/** The dismissal's route, under the REST namespace. */
	public const DISMISS_ROUTE = '/notices/broken-links/dismiss';

	/** The script that reports the dismissal. */
	public const SCRIPT = 'affibloom-broken-links-notice';

	/**
	 * Builds the notice.
	 *
	 * @param LinkIssueQuery   $alerts     The broken count.
	 * @param BannerDismissals $dismissals Who dismissed the Dashboard's notice, at which count.
	 * @param string           $plugin_url The plugin's URL, with a trailing slash.
	 * @param string           $version    The plugin's version, for cache busting.
	 */
	public function __construct( private LinkIssueQuery $alerts, private BannerDismissals $dismissals, private string $plugin_url, private string $version ) {}

	/**
	 * Hooks into WordPress's own Dashboard.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'dashboard_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// A product trashed, restored or deleted changes the count without a check (the exit check found it an hour stale).
		add_action( 'transition_post_status', array( $this, 'status_changed' ), 10, 3 );
		add_action( 'after_delete_post', array( $this, 'deleted' ), 10, 2 );
	}

	/**
	 * Clears the cached count when a product's status changes.
	 *
	 * @param string   $new_status The new status.
	 * @param string   $old_status The old status.
	 * @param \WP_Post $post       The post.
	 */
	public function status_changed( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status && ProductPostType::NAME === $post->post_type ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Clears the cached count when a product is deleted for good.
	 *
	 * @param int      $post_id The post's ID.
	 * @param \WP_Post $post    The post as it was.
	 */
	public function deleted( $post_id, $post ): void {
		unset( $post_id );
		if ( ProductPostType::NAME === $post->post_type ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Registers the dismissal's route. WordPress's REST cookie check asks for the nonce wp.apiFetch sends.
	 */
	public function routes(): void {
		register_rest_route(
			ProductsController::NAMESPACE,
			self::DISMISS_ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::PRODUCTS ),
			)
		);
	}

	/**
	 * Remembers that the person dismissed the Dashboard's notice at the current count.
	 */
	public function dismiss(): WP_REST_Response {
		$this->dismissals->set( get_current_user_id(), (string) $this->broken() );

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * The script that reports the dismissal, where the notice is shown.
	 *
	 * @param string $hook_suffix The admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( 'index.php' !== $hook_suffix || array() === $this->shown() ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, $this->plugin_url . 'assets/admin/broken-links-notice.js', array( 'wp-api-fetch' ), $this->version, true );
	}

	/**
	 * The notice on WordPress's Dashboard (index.php).
	 */
	public function dashboard_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'dashboard' !== $screen->id ) {
			return;
		}
		foreach ( $this->shown() as $notice ) {
			$text = NoticeText::for( $notice );
			printf(
				'<div class="notice notice-warning is-dismissible" data-affibloom-broken-links><p>%s</p></div>',
				wp_kses(
					sprintf( esc_html( $text['text'] ), '<a href="' . esc_url( $notice->action_url ) . '">' . esc_html( $text['action'] ) . '</a>' ),
					array( 'a' => array( 'href' => true ) )
				)
			);
		}
	}

	/**
	 * The notices the Dashboard shows this person: none once they dismissed it at the current count.
	 *
	 * @return list<ShellNotice>
	 */
	private function shown(): array {
		$notices = $this->notices( '' );
		if ( array() === $notices || $this->dismissals->get( get_current_user_id() ) === (string) $this->broken() ) {
			return array();
		}

		return $notices;
	}

	/**
	 * The notice while products have broken links.
	 *
	 * @param string $page The Affibloom admin page slug being shown (every page shows it).
	 * @return list<ShellNotice>
	 */
	public function notices( string $page ): array {
		unset( $page );
		if ( ! current_user_can( Capabilities::PRODUCTS ) ) {
			return array();
		}
		$broken = $this->broken();
		if ( $broken < 1 ) {
			return array();
		}
		$url = add_query_arg(
			array(
				'page'    => AdminMenu::SLUG,
				'filter'  => 'broken-links',
				'orderby' => 'alert',
				'order'   => 'asc',
			),
			admin_url( 'admin.php' )
		);

		return array( new ShellNotice( self::KEY, ShellNotice::WARNING, array( $broken ), $url, false ) );
	}

	/**
	 * How many published products have a broken link, cached for an hour.
	 */
	private function broken(): int {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['broken'] ) ) {
			return (int) $cached['broken'];
		}
		$counts = $this->alerts->counts( SearchTerm::from_input( '' ), LinkKind::All );
		set_transient( self::TRANSIENT, array( 'broken' => $counts['broken'] ), HOUR_IN_SECONDS );

		return $counts['broken'];
	}
}
