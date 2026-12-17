<?php
/**
 * Draws a location (a link in its paragraph, or a display) as it stands in its post.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Application\Display\DisplayPresentation;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Locations\LocationPreview;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\IconStyles;
use Closure;
use WP_HTML_Tag_Processor;

/**
 * The Locations tab's preview (F12 L10, D24; Task 36C): a link answers its paragraph escaped down to text and links, the
 * location's link marked, every link opening in a new tab (L10); a link the content no longer holds is rebuilt from the
 * row. A display answers its HTML drawn by Affibloom's shortcode or block, with what a preview frame needs (the
 * stylesheets, the `:root` block, the phone script). Nothing is written. The REST route and the preview-location ability
 * both call it, and the rule that a post the user may not read is never shown lives here, once.
 */
final class LocationPreviewBuilder {

	/** What a paragraph keeps: its links and the inline marks around them. */
	private const KEPT = array(
		'a'      => array(
			'href'  => true,
			'class' => true,
			'title' => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'code'   => array(),
		'br'     => array(),
	);

	/**
	 * Builds the builder.
	 *
	 * @param LocationPreview        $preview  The location and its paragraph.
	 * @param DisplaySettingsService $display  The Display settings, for the frame's styles.
	 * @param SettingsRepository     $settings The site's settings: its custom CSS.
	 * @param BoxAssets              $assets   The box's stylesheets and phone script.
	 * @param IconStyles             $icons    The site's icon CSS.
	 * @param Closure(int): bool     $can_read Whether the user may read a host post (HostAccess::can_read).
	 */
	public function __construct(
		private readonly LocationPreview $preview,
		private readonly DisplaySettingsService $display,
		private readonly SettingsRepository $settings,
		private readonly BoxAssets $assets,
		private readonly IconStyles $icons,
		private readonly Closure $can_read,
	) {}

	/**
	 * The preview of one index row, or null when the row is gone (the index was rebuilt meanwhile). A link has `kind`
	 * "link", the host's `title` and its `html`; a display has `kind` "display" and, after the `html`, `styles`, `script`
	 * and `root`.
	 *
	 * @param int $location The index row.
	 * @return array{kind: string, title: string, html: string, styles?: list<string>, script?: string, root?: string}|null
	 * @throws HostNotReadable When the user may not read the post the location is in.
	 */
	public function preview( int $location ): ?array {
		$found = $this->preview->of( $location );
		if ( null === $found ) {
			return null;
		}
		$row = $found['location'];
		if ( ! ( $this->can_read )( $row->host_id ) ) {
			throw new HostNotReadable( 'The user may not read the post this location is in.' );
		}
		$title = get_the_title( $row->host_id );

		if ( $found['display'] ) {
			$display = $this->display->current();

			return array(
				'kind'   => 'display',
				'title'  => $title,
				'html'   => self::draw( $row->url ),
				'styles' => $this->assets->stylesheets( $display->advanced() ),
				'script' => $this->assets->phone_script(),
				'root'   => BoxAssets::head_style( DisplayPresentation::root( $display->config( DisplayType::single() ), $display->columns(), true ), $this->settings->get()->string( 'custom_css' ) ) . "\n" . $this->icons->preview_css(),
			);
		}

		$html = null !== $found['snippet']
			? wp_kses( $found['snippet'], self::KEPT )
			: '<a class="affibloom-preview__hit" href="' . esc_url( $row->url ) . '">' . esc_html( $row->anchor_text ?? $row->url ) . '</a>';

		return array(
			'kind'  => 'link',
			'title' => $title,
			'html'  => self::new_tab( $html ),
		);
	}

	/**
	 * A display drawn from its markup: a shortcode, or a block as the index writes it ("<name> <attributes JSON>").
	 *
	 * @param string $markup The display's markup.
	 */
	private static function draw( string $markup ): string {
		$markup = trim( $markup );
		if ( str_starts_with( $markup, '[' ) ) {
			return do_shortcode( $markup );
		}
		if ( 1 === preg_match( '#^([a-z0-9-]+/[a-z0-9-]+)(\s+\{.*\})?$#s', $markup, $block ) ) {
			return do_blocks( '<!-- wp:' . $block[1] . ( isset( $block[2] ) ? ' ' . trim( $block[2] ) : '' ) . ' /-->' );
		}

		return '<code>' . esc_html( $markup ) . '</code>';
	}

	/**
	 * Every link opens in a new tab (Lasso's preview, view-js.php 2740-2788).
	 *
	 * @param string $html The paragraph.
	 */
	private static function new_tab( string $html ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$tags->set_attribute( 'target', '_blank' );
			$tags->set_attribute( 'rel', 'noopener noreferrer' );
		}

		return $tags->get_updated_html();
	}
}
