<?php
/**
 * An element's attributes, each escaped: ` name="value"` in the given order. Addresses go through esc_url().
 *
 * @package Affibloom
 * @var array<string, string> $attributes Name => raw value.
 */

defined( 'ABSPATH' ) || exit;

foreach ( $attributes as $attribute_name => $attribute_value ) {
	if ( in_array( $attribute_name, array( 'href', 'src' ), true ) ) {
		echo ' ' . esc_attr( $attribute_name ) . '="' . esc_url( $attribute_value ) . '"';
	} else {
		echo ' ' . esc_attr( $attribute_name ) . '="' . esc_attr( $attribute_value ) . '"';
	}
}
