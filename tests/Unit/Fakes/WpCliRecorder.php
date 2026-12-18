<?php
// phpcs:ignoreFile -- a test double named after WP-CLI's own class, never loaded in production.

/**
 * What the plugin tells WP-CLI, recorded (the real class only exists inside `wp`).
 */
if ( ! class_exists( 'WP_CLI', false ) ) {
	class WP_CLI {
		/** @var list<string> */
		public static array $lines = array();

		public static function line( string $message = '' ): void {
			self::$lines[] = $message;
		}
	}
}
