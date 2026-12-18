<?php
/**
 * What a comparison table's cell, button and badge may hold, cleaned.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Tables;

use Affibloom\Application\Products\ProductInput;
use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\PriceHtml;

/**
 * F25 D11 (Tasks T6-T8) and Phase A Task AG38: values are cleaned on save where Lasso stores them as sent (R30). The table
 * screen's REST routes and the AI agents' abilities clean through here, so both store the same bytes.
 *
 * A rating is a number from 1 to 5 with one decimal; Price keeps F1's price allow-list; an image is an address; long text and
 * lists lose their empty lines; every other value keeps the HTML a post may hold (the site's `<span class="medal-icon">`
 * icons). A button's text keeps the HTML a post may hold and its address is an address. A badge is icon markup: icon spans and
 * nothing else.
 */
final class TableCellInput {

	/**
	 * The most characters a badge may have in an ability call. Neither the screen nor REST limits it, and the table is stored
	 * in one post meta row (a LONGTEXT), so storage sets no limit either; this one keeps a table's row small.
	 */
	public const BADGE_MAX = 10000;

	/**
	 * The most characters a cell's value may have in an ability call. Neither the screen nor REST limits it, and the table is
	 * stored in one post meta row (a LONGTEXT), so storage sets none either; this keeps a table's row small, and leaves room
	 * for what a cell can copy from a product (its description).
	 */
	public const VALUE_MAX = 10000;

	/** The most characters a button's text may have in an ability call: the ability's own limit, as the screen sets none. */
	public const BUTTON_TEXT_MAX = 1000;

	/** The most characters a button's address may have in an ability call: that of a product's link. */
	public const BUTTON_URL_MAX = 2000;

	/**
	 * A cell's value to store.
	 *
	 * @param Field $field The cell's field.
	 * @param mixed $value What the builder sent.
	 */
	public static function value( Field $field, mixed $value ): string {
		$value = is_scalar( $value ) && ! is_bool( $value ) ? trim( (string) $value ) : '';

		return match ( $field->type ) {
			FieldType::Rating   => '' === $value || ! is_numeric( $value ) ? '' : (string) round( min( 5.0, max( 1.0, (float) $value ) ), 1 ),
			FieldType::Number   => sanitize_text_field( $value ),
			FieldType::Image    => esc_url_raw( $value ),
			FieldType::Label    => wp_kses( PriceHtml::normalised( $value ), ProductInput::PRICE_TAGS ),
			FieldType::Textarea, FieldType::BulletedList, FieldType::NumberedList => wp_kses_post( implode( "\n", array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', $value ) ) ), static fn( string $line ): bool => '' !== $line ) ) ),
			default             => wp_kses_post( $value ),
		};
	}

	/**
	 * A button's text and address from Lasso's JSON (`{"button_text", "url"}`), as the builder sends it. Text that is not
	 * JSON, or a part that is not text, is empty.
	 *
	 * @param mixed $json What the builder sent.
	 * @return array{text: string, url: string}
	 */
	public static function button( mixed $json ): array {
		$button = json_decode( is_scalar( $json ) && ! is_bool( $json ) ? (string) $json : '', true );
		$button = is_array( $button ) ? $button : array();

		return self::button_of( $button['button_text'] ?? null, $button['url'] ?? null );
	}

	/**
	 * A button's text and address, each cleaned; one that is not text is empty.
	 *
	 * @param mixed $text    The button's text.
	 * @param mixed $address The button's address.
	 * @return array{text: string, url: string}
	 */
	public static function button_of( mixed $text, mixed $address ): array {
		return array(
			'text' => wp_kses_post( is_string( $text ) ? $text : '' ),
			'url'  => esc_url_raw( is_string( $address ) ? $address : '' ),
		);
	}

	/**
	 * A product's badge in a table, as the screen's badge box saves it: `<script>` and `<style>` blocks go with their
	 * content, then only icon spans stay.
	 *
	 * @param mixed $badge What was sent.
	 */
	public static function badge( mixed $badge ): string {
		return ProductInput::icon_markup( $badge );
	}
}
