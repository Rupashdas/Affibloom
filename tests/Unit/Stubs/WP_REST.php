<?php
/**
 * Stand-ins for WordPress's REST classes, for the unit suite (Phase A, Task AG5): a request that reads like an array,
 * a response that holds data and a status, and the server's method names.
 *
 * @package Affibloom
 */

// phpcs:disable
if ( ! class_exists( 'WP_REST_Request', false ) ) {
	class WP_REST_Request implements ArrayAccess {

		/** @var array<string, mixed> */
		private $params;

		/** @param array<string, mixed> $params */
		public function __construct( array $params = array() ) {
			$this->params = $params;
		}

		/** @return array<string, mixed> */
		public function get_params() {
			return $this->params;
		}

		/**
		 * @param string $key The parameter's name.
		 * @return mixed
		 */
		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		#[\ReturnTypeWillChange]
		public function offsetExists( $offset ) {
			return isset( $this->params[ $offset ] );
		}

		#[\ReturnTypeWillChange]
		public function offsetGet( $offset ) {
			return $this->params[ $offset ] ?? null;
		}

		#[\ReturnTypeWillChange]
		public function offsetSet( $offset, $value ) {
			$this->params[ $offset ] = $value;
		}

		#[\ReturnTypeWillChange]
		public function offsetUnset( $offset ) {
			unset( $this->params[ $offset ] );
		}
	}
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	class WP_REST_Response {

		/** @var mixed */
		public $data;

		/** @var int */
		public $status;

		/**
		 * @param mixed $data   The data.
		 * @param int   $status The HTTP status.
		 */
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		/** @return mixed */
		public function get_data() {
			return $this->data;
		}

		/** @return int */
		public function get_status() {
			return $this->status;
		}

		/** @var array<string, string> */
		public $headers = array();

		/**
		 * @param string $key   The header.
		 * @param string $value Its value.
		 * @return void
		 */
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}

		/** @return array<string, string> */
		public function get_headers() {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server', false ) ) {
	class WP_REST_Server {
		const READABLE   = 'GET';
		const CREATABLE  = 'POST';
		const EDITABLE   = 'POST, PUT, PATCH';
		const DELETABLE  = 'DELETE';
	}
}
