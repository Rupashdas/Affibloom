<?php
/**
 * Words for the reason codes the Domain and Application layers use.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface;

/**
 * Words for the reason codes the Domain and Application layers use.
 */
final class Messages {

	/**
	 * The message shown for a reason code.
	 *
	 * @param string $reason Code from InvalidField.
	 */
	public static function for_reason( string $reason ): string {
		return match ( $reason ) {
			// Lasso's words for an empty "Add A New Link" box.
			'empty'       => __( 'URL is incorrect.', 'affibloom' ),
			// Lasso's one refusal when the product page is saved (save_lasso_url 1133-1140).
			'required'    => __( 'Name and Primary Destination URL are required.', 'affibloom' ),
			// Lasso_Repoint_Merge::merge()'s refusals (Task 15C).
			'repoint_ids'      => __( 'Invalid link IDs for repoint.', 'affibloom' ),
			'repoint_source'   => __( 'Source link is no longer active.', 'affibloom' ),
			'repoint_target'   => __( 'Target link must be published. Refresh and pick an active link.', 'affibloom' ),
			'repoint_url'      => __( 'Target URL is required.', 'affibloom' ),
			'repoint_mismatch' => __( 'That URL no longer matches the selected link. Refresh and try again.', 'affibloom' ),
			'invalid_url' => __( 'This is not a valid link.', 'affibloom' ),
			// A Primary URL a deleted product had: that product is back, the save refused (Task 17D; Lasso's
			// save_lasso_url 1284, its grammar fixed, F1 D42).
			'already_exists' => __( 'This link already exists. Please try again with a different URL.', 'affibloom' ),
			// Lasso's words while a bulk add is still going.
			'bulk_running' => __( 'Your bulk add is still processing. Try again in a few minutes.', 'affibloom' ),
			// Lasso's words for a saved view it refuses (Dashboard_Saved_Views::upsert).
			'view_name_empty', 'view_name_too_long' => __( 'Invalid view name.', 'affibloom' ),
			'view_limit'  => __( 'Saved view limit reached.', 'affibloom' ),
			'view_not_found' => __( 'Saved view not found.', 'affibloom' ),
			// Custom fields (Task 14C). Lasso refuses an empty title without a word; these say why.
			'invalid_name' => __( 'Give the field a title of 1 to 80 characters.', 'affibloom' ),
			'invalid_type' => __( 'Choose a field type.', 'affibloom' ),
			'not_found'    => __( 'That field does not exist.', 'affibloom' ),
			'fields_exhausted' => __( 'No more fields can be created.', 'affibloom' ),
			// A built-in field takes only a new title (F26 D4); the abilities refuse the rest where the screen ignores it.
			'field_built_in_locked' => __( 'A built-in field can only be renamed.', 'affibloom' ),
			// The Fields area (Task FL2): Lasso's "Title is required." (settings.js 3191-3241), now also under the dialog's
			// title, where Lasso says nothing; and the description's 1,000 characters (F26 D8).
			'field_title_required'   => __( 'Title is required.', 'affibloom' ),
			'field_description_long' => __( 'Keep the description under 1,000 characters.', 'affibloom' ),
			// A product's field value: lasso_field_mapping holds 1,000 characters (Task FL5, F26 D9).
			'field_value_long'       => __( 'Keep this value under 1,000 characters.', 'affibloom' ),
			// Groups (Task G1): Lasso's own "Name is required." (settings.js 3100-3145), and a sentence for the name
			// WordPress refuses, where Lasso shows its generic failure bar (F23 D3).
			'group_name_required' => __( 'Name is required.', 'affibloom' ),
			// Create Table's empty name (F25 R12; Task T2).
			'table_name_required' => __( 'Please fill out "Table Name" field', 'affibloom' ),
			// The builder's Name left blank (F25 R15; Task T3).
			'table_title_blank'   => __( 'Please input table name', 'affibloom' ),
			// A table's 'Edit "<button>"' (F25 R35; Task T8): Lasso's words.
			'table_button_text'   => __( 'Missing the "Button Text" information', 'affibloom' ),
			'table_button_url'    => __( 'Missing the "Button URL" information', 'affibloom' ),
			'group_name_taken'    => __( 'A group with this name already exists.', 'affibloom' ),
			'group_name_too_long' => __( 'A group name can be at most 200 characters (an & or < counts as several).', 'affibloom' ),
			// The Product Data API card's Validate (C1 R21): Lasso's words.
			'amazon_validated'    => __( 'Amazon Creators API credentials verified successfully.', 'affibloom' ),
			'amazon_rejected'     => __( 'Invalid Amazon Creators API credentials.', 'affibloom' ),
			'amazon_unavailable'  => __( 'Service temporarily unavailable.', 'affibloom' ),
			// A product's URL variants (F27 R15, Lasso's words; N1 for the last).
			'variant_key_empty'         => __( 'Permalink and Tracking ID cannot be empty.', 'affibloom' ),
			'variant_key_twice'         => __( 'Duplicate variant slug or tracking ID in the same list.', 'affibloom' ),
			'variant_key_too_long'      => __( 'Permalink and Tracking ID can be at most 191 characters.', 'affibloom' ),
			'variant_key_own_slug'      => __( 'Variant permalink cannot match this link’s primary permalink.', 'affibloom' ),
			'variant_key_other_variant' => __( 'That permalink is already used by another link’s variant.', 'affibloom' ),
			'variant_key_reserved'      => __( 'WordPress already uses that word for its own addresses. Choose another permalink.', 'affibloom' ),
			'variant_key_post'          => __( 'That slug is already used by another page, post or link, or by a WordPress address.', 'affibloom' ),
			'variant_key_product'       => __( 'That slug is already a product\'s link.', 'affibloom' ),
			default       => __( 'This value is not valid.', 'affibloom' ),
		};
	}

	/**
	 * The Permalink's conflict warning (F24 R5, N7: the truthful wording the user accepted).
	 *
	 * @param string $slug The product's slug.
	 * @param string $type What uses it ("Page").
	 */
	public static function slug_in_use( string $slug, string $type ): string {
		/* translators: 1: a product's slug, 2: a post type's name. */
		return sprintf( __( 'Permalink %1$s is being used by %2$s. This product\'s link will not open until you change it.', 'affibloom' ), $slug, $type );
	}
}
