<?php
/**
 * The media library image an icon is made from (F28; Phase A, Task AG48).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Icons;

use Affibloom\Domain\Icons\Icon;

/**
 * The media library image an icon is made from: the checks the Display screen's REST route and the add-icon ability share,
 * so neither takes an image the other would refuse. The image must be one the acting user may read (`read_post`), an image,
 * and an SVG, PNG or WebP. Only its link is kept: Affibloom never reads an image's content, and an icon is drawn by the CSS
 * `content: url("…")`, which shows an SVG as a picture and never runs it. Whether WordPress accepts an SVG upload at all is
 * the site's own setting, as it is for any other use of the image.
 */
final class IconUpload {

	/** The image types an icon may be. */
	public const TYPES = array( 'image/svg+xml', 'image/png', 'image/webp' );

	/**
	 * Whether the acting user may read the media library item: the first check of {@see url()}, and what the add-icon
	 * ability's permission asks before anything is built.
	 *
	 * @param int $attachment The media library item's ID.
	 */
	public static function readable( int $attachment ): bool {
		return $attachment > 0 && current_user_can( 'read_post', $attachment );
	}

	/**
	 * The link of an image an icon may be made from, cleaned as a link is for storing, or '' when the item may not be used: it
	 * is not there or not readable by the acting user, not an image, or not an SVG, PNG or WebP.
	 *
	 * @param int $attachment The media library item's ID.
	 */
	public function url( int $attachment ): string {
		if ( ! self::readable( $attachment ) || ! wp_attachment_is_image( $attachment ) || ! in_array( get_post_mime_type( $attachment ), self::TYPES, true ) ) {
			return '';
		}

		return esc_url_raw( (string) wp_get_attachment_url( $attachment ) );
	}

	/**
	 * A name for an icon whose caller gave none: the media item's raw title (what the Display screen's popover shows, not the
	 * display-filtered one that has curly quotes, `&#038;` or a "Private: " prefix), cleaned and cut to the longest name an icon has.
	 *
	 * @param int $attachment The media library item's ID.
	 */
	public function title( int $attachment ): string {
		return trim( mb_substr( sanitize_text_field( wp_specialchars_decode( (string) get_post_field( 'post_title', $attachment, 'raw' ), ENT_QUOTES ) ), 0, Icon::NAME_MAX ) );
	}
}
