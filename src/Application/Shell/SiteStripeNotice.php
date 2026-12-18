<?php
/**
 * The state of Lasso's "Migrating from Amazon SiteStripe?" notice.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shell;

/**
 * Whether the "Migrating from Amazon SiteStripe?" notice (C1N; R72) was dismissed, and dismissing it: one state for the
 * whole site, the option `affibloom_sitestripe_notice` set to "0", as Lasso's lasso_enable_auto_amazon_notification.
 * The admin notice, its × route, the Extension API, get-system-status and `dismiss-notice` all read and write it here
 * (Phase A, Task AG52). It checks no capability: the callers do.
 */
final class SiteStripeNotice {

	/** The option: "0" once dismissed. */
	public const OPTION = 'affibloom_sitestripe_notice';

	/**
	 * Whether the notice was dismissed for the whole site.
	 */
	public function dismissed(): bool {
		return '0' === (string) get_option( self::OPTION, '1' );
	}

	/**
	 * Dismisses the notice for the whole site (Lasso's lasso_disable_auto_amazon_notification); a repeat changes nothing.
	 */
	public function dismiss(): void {
		update_option( self::OPTION, '0' );
	}
}
