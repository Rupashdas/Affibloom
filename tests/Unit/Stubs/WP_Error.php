<?php
/**
 * A stand-in for WordPress's WP_Error, for the unit suite (Phase A, Task AG2).
 *
 * @package Affibloom
 */

// phpcs:disable
/**
 * The part of WP_Error the abilities' tests read: a code, a message and its data.
 */
class WP_Error {

	/** @var string */
	private $code;

	/** @var string */
	private $message;

	/** @var mixed */
	private $data;

	/**
	 * @param string|int $code    The error code.
	 * @param string     $message The message.
	 * @param mixed      $data    The data.
	 */
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = (string) $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/**
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * @return string
	 */
	public function get_error_message() {
		return $this->message;
	}

	/**
	 * @return mixed
	 */
	public function get_error_data() {
		return $this->data;
	}
}
