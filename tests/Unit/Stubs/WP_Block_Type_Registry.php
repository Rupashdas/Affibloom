<?php
/**
 * A stand-in for WordPress's block type registry, for the unit suite (Phase A, Task AG15): it holds the fake block types a
 * test registers, and answers them by name as the real registry does.
 *
 * @package Affibloom
 */

// phpcs:disable
if ( ! class_exists( 'WP_Block_Type_Registry', false ) ) {
	class WP_Block_Type_Registry {

		/** @var WP_Block_Type_Registry|null */
		private static $instance = null;

		/** @var array<string, object> */
		private $types = array();

		/** @return WP_Block_Type_Registry */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * @param string $name The block's name.
		 * @return object|null
		 */
		public function get_registered( $name ) {
			return $this->types[ $name ] ?? null;
		}

		/**
		 * Test helper: registers a fake block type.
		 *
		 * @param string $name The block's name.
		 * @param object $type An object with render() and prepare_attributes_for_render().
		 */
		public function register_fake( $name, $type ) {
			$this->types[ $name ] = $type;
		}

		/** Test helper: forgets every fake. */
		public function reset() {
			$this->types = array();
		}
	}
}
