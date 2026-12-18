<?php
/**
 * An element's attributes, each escaped: ` name="value"` in the given order. Addresses go through esc_url().
 *
 * @package Affibloom
 * @var array<string, string> $affibloom_attributes Name => raw value.
 */

defined( 'ABSPATH' ) || exit;

foreach ( $affibloom_attributes as $affibloom_attribute_name => $affibloom_attribute_value ) {
	if ( in_array( $affibloom_attribute_name, array( 'href', 'src' ), true ) ) {
		echo ' ' . esc_attr( $affibloom_attribute_name ) . '="' . esc_url( $affibloom_attribute_value ) . '"';
	} else {
		echo ' ' . esc_attr( $affibloom_attribute_name ) . '="' . esc_attr( $affibloom_attribute_value ) . '"';
	}
}
