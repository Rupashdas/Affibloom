<?php
/**
 * A stand-in for WordPress's term, for the unit suite: the properties the group repository reads. Defined only when no
 * other test has defined one.
 *
 * @package Affibloom
 */

// phpcs:disable
if ( ! class_exists( 'WP_Term', false ) ) {
	final class WP_Term {

		public $term_id     = 0;
		public $name        = '';
		public $slug        = '';
		public $description = '';

		/** @param array<string, mixed> $properties The properties to keep. */
		public function __construct( array $properties = array() ) {
			foreach ( $properties as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
