<?php
/**
 * A stand-in for WordPress's post, for the unit suite (Phase A, Task AG16): the properties the plugin reads, set from the
 * object the tests give it. Defined only when no other test has defined one.
 *
 * @package Affibloom
 */

// phpcs:disable
if ( ! class_exists( 'WP_Post', false ) ) {
	final class WP_Post {

		public $ID           = 0;
		public $post_type    = 'post';
		public $post_content = '';
		public $post_author  = 0;
		public $post_title   = '';
		public $post_status  = 'publish';

		/** @param object $post The properties to keep. */
		public function __construct( $post ) {
			foreach ( array( 'ID', 'post_type', 'post_content', 'post_author', 'post_title', 'post_status' ) as $key ) {
				if ( isset( $post->$key ) ) {
					$this->$key = $post->$key;
				}
			}
		}
	}
}
