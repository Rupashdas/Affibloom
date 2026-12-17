<?php
/**
 * `[affibloom]` text, read as a display and written from one.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shortcode;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Display\OverrideCatalog;
use Affibloom\Domain\Display\ShortcodeFormat;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Domain\Shortcode\ShortcodeAttributes;
use InvalidArgumentException;

/**
 * The one place `[affibloom …]` becomes a display and a display becomes text (Phase A design 4.2, Task AG14). `read()` is
 * what the block's shortcode box (`POST /editor/shortcode`) and the extension API's `block_for_shortcode` always did; `build()`
 * is its inverse, for the agents: a kind, a target and attributes become the shortcode, the block that draws the same
 * when the block can, and the Shortcode block when it cannot, saying which and why. A value holding `"`, `]` or a backslash is
 * refused: WordPress's shortcode parser has no way to escape the first two and unescapes the third.
 */
final class ShortcodeCodec {

	/** The names the target fields (`kind`, `product`, `group`, `table`) write; an agent does not give them as attributes. */
	private const TARGET_NAMES = array( 'type', 'id', 'group', 'categories', 'category', 'table_id' );

	/** What a shortcode value cannot hold (WordPress's parser has no escape for `"` or `]`, and strips a backslash's escape: `\t` reads back as a tab), or what would end the block comment it travels in. */
	private const FORBIDDEN = array( '"', ']', '\\', '<!--', '-->' );

	/** The name core gives the Product box block. */
	private const BLOCK = 'affibloom/product-box';

	/**
	 * Builds the codec.
	 *
	 * @param GroupService $groups The groups, between the shortcode's slug and the block's ID.
	 */
	public function __construct( private GroupService $groups ) {}

	/**
	 * The attributes of typed `[affibloom …]` text, repaired as Lasso reads them; null for text that is not one such shortcode.
	 *
	 * @param string $text What was typed.
	 * @return array<string, string>|null
	 */
	public function attributes( string $text ): ?array {
		if ( 1 !== preg_match( '/^\[affibloom(\s[^\]]*)?\]$/', trim( $text ), $inner ) ) {
			return null;
		}

		return ShortcodeAttributes::repaired( shortcode_parse_atts( $inner[1] ?? '' ) );
	}

	/**
	 * Typed `[affibloom …]` as the block's display: its type, product, group's ID, table and overrides, the schema panel's
	 * values, and the names the block would lose. Null for text that names no product, group or table, a kind the block
	 * does not draw, or a group that does not exist.
	 *
	 * @param string $text What was typed.
	 * @return array{type: string, product: int, group_id: int, table: int, overrides: array<string, string>, schema: array<string, bool|string>, lost: list<string>}|null
	 */
	public function read( string $text ): ?array {
		$attributes = $this->attributes( $text );

		return null === $attributes ? null : $this->display( $attributes );
	}

	/**
	 * The same for attributes WordPress already parsed (the extension API's).
	 *
	 * @param array<int|string, mixed> $attributes The shortcode's attributes, as WordPress parses them.
	 * @return array{type: string, product: int, group_id: int, table: int, overrides: array<string, string>, schema: array<string, bool|string>, lost: list<string>}|null
	 */
	public function read_attributes( array $attributes ): ?array {
		return $this->display( ShortcodeAttributes::repaired( $attributes ) );
	}

	/**
	 * What typed `[affibloom …]` draws and how the block would hold it: its kind, every attribute as typed, and the block's
	 * display, which is null for a kind or a target the block cannot draw. Null for text that is not one `[affibloom]`.
	 *
	 * @param string $text What was typed.
	 * @return array{kind: string, attributes: array<string, string>, block: array{type: string, product: int, group_id: int, table: int, overrides: array<string, string>, schema: array<string, bool|string>, lost: list<string>}|null}|null
	 */
	public function inspect( string $text ): ?array {
		$attributes = $this->attributes( $text );
		if ( null === $attributes ) {
			return null;
		}

		return array(
			'kind'       => DisplayKind::of( $attributes )->value,
			'attributes' => $attributes,
			'block'      => $this->display( $attributes ),
		);
	}

	/**
	 * The Product box block's attributes for a display `read()` gave: only what differs from its defaults (block.json: IDs 0,
	 * no overrides), as the editor saves it, then the schema panel's.
	 *
	 * @param array{type: string, product: int, group_id: int, table: int, overrides: array<string, string>, schema: array<string, bool|string>, lost: list<string>} $display A read display.
	 * @return array<string, mixed>
	 */
	public function block_attributes( array $display ): array {
		$block = array_filter(
			array(
				'type'      => $display['type'],
				'productId' => $display['product'],
				'groupId'   => $display['group_id'],
				'tableId'   => $display['table'],
				'overrides' => $display['overrides'],
			),
			static fn ( mixed $value ): bool => 0 !== $value && array() !== $value
		);

		return $block + $display['schema'];
	}

	/**
	 * A block's display as shortcode text: its group by slug; '' when it names nothing.
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 */
	public function text( array $attributes ): string {
		$type  = is_string( $attributes['type'] ?? null ) ? $attributes['type'] : '';
		$group = is_numeric( $attributes['groupId'] ?? null ) ? $this->groups->get( (int) $attributes['groupId'] ) : null;

		return ShortcodeFormat::format(
			$type,
			is_numeric( $attributes['productId'] ?? null ) ? (int) $attributes['productId'] : 0,
			null === $group ? '' : $group->slug,
			is_array( $attributes['overrides'] ?? null ) ? $attributes['overrides'] : array(),
			is_numeric( $attributes['tableId'] ?? null ) ? (int) $attributes['tableId'] : 0
		);
	}

	/**
	 * A display as `[affibloom …]` text and as the block markup that draws it: the Product box block when it can hold every
	 * attribute, else a Shortcode block, with the reason.
	 *
	 * @param array<string, mixed> $spec `kind` (a DisplayKind's value), the target (`product` an ID, `group` a slug or
	 *                                   `table` an ID) and `attributes` (name => value).
	 * @return array{shortcode: string, block_markup: string, form: 'block'|'shortcode', reason: string, dropped: list<string>}
	 * @throws InvalidArgumentException For a kind, target or attribute the shortcode cannot hold; the message says what to change.
	 */
	public function build( array $spec ): array {
		$kind = DisplayKind::tryFrom( is_string( $spec['kind'] ?? null ) ? $spec['kind'] : '' );
		if ( null === $kind ) {
			throw new InvalidArgumentException( __( 'The kind is not one Affibloom draws. See shortcode-reference for the kinds.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		$target   = ShortcodeSpec::target( $kind->value );
		$given    = is_array( $spec['attributes'] ?? null ) ? $spec['attributes'] : array();
		$values   = array();
		$dropped  = array();
		$unknown  = array();
		$reserved = array();
		foreach ( $given as $name => $value ) {
			$name = (string) $name;
			$row  = ShortcodeSpec::find( $name );
			if ( in_array( $name, self::TARGET_NAMES, true ) ) {
				$reserved[] = $name;
				continue;
			}
			if ( null === $row ) {
				$unknown[] = $name;
				continue;
			}
			$text = $this->value( $name, $value );
			if ( ! in_array( $kind->value, $row['kinds'], true ) ) {
				$dropped[] = $name;
				continue;
			}
			$text = OverrideCatalog::clean( $name, $text );
			if ( '' === $text ) {
				continue;
			}
			$this->check( $row, $text );
			$values[ $name ] = $text;
		}
		if ( array() !== $unknown ) {
			throw new InvalidArgumentException( sprintf( /* translators: %s: attribute names */ __( 'Unknown attributes: %s. See shortcode-reference for every attribute the shortcode reads.', 'affibloom' ), implode( ', ', $unknown ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( array() !== $reserved ) {
			throw new InvalidArgumentException( sprintf( /* translators: %s: attribute names */ __( 'Give %s as kind, product, group or table, not as attributes.', 'affibloom' ), implode( ', ', $reserved ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		$front = $this->target( $spec, $kind, $target, $values );
		if ( 'single' !== $kind->value && 'ai-text' !== $kind->value ) {
			$front['type'] = $kind->value;
		}
		if ( 'group' === $target ) {
			$front['group'] = trim( (string) ( $spec['group'] ?? '' ) );
		}
		$ordered = $this->ordered( $kind->value, $front, $values );
		$text    = '[affibloom';
		foreach ( $ordered as $name => $value ) {
			$text .= ' ' . $name . '="' . $value . '"';
		}
		$text .= ']';

		$drawn = DisplayKind::of( ShortcodeAttributes::repaired( $ordered ) );
		if ( $drawn !== $kind ) {
			throw new InvalidArgumentException( sprintf( /* translators: 1: the kind asked for, 2: the kind the attributes draw */ __( 'These attributes draw a %2$s display, not a %1$s one. Remove the attribute that changes the kind (such as a style of image or a prompt).', 'affibloom' ), $kind->value, $drawn->value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		$display = $this->display( ShortcodeAttributes::repaired( $ordered ) );
		$reason  = $this->reason( $kind, $display, $front );
		if ( '' === $reason && null !== $display ) {
			return array(
				'shortcode'    => $text,
				'block_markup' => '<!-- wp:' . self::BLOCK . ' ' . self::comment( $this->block_attributes( $display ) ) . ' /-->',
				'form'         => 'block',
				'reason'       => '',
				'dropped'      => $dropped,
			);
		}

		return array(
			'shortcode'    => $text,
			'block_markup' => "<!-- wp:shortcode -->\n" . $text . "\n<!-- /wp:shortcode -->",
			'form'         => 'shortcode',
			'reason'       => $reason,
			'dropped'      => $dropped,
		);
	}

	/**
	 * The repaired attributes as the block's display.
	 *
	 * @param array<string, string> $repaired The repaired attributes.
	 * @return array{type: string, product: int, group_id: int, table: int, overrides: array<string, string>, schema: array<string, bool|string>, lost: list<string>}|null
	 */
	private function display( array $repaired ): ?array {
		$display = ShortcodeFormat::read( $repaired );
		if ( null === $display ) {
			return null;
		}
		$group = '' === $display['group'] ? 0 : $this->groups->id_by_slug( $display['group'] );
		if ( null === $group ) {
			return null;
		}

		return array(
			'type'      => $display['type'],
			'product'   => $display['product'],
			'group_id'  => $group,
			'table'     => $display['table'],
			'overrides' => $display['overrides'],
			'schema'    => ShortcodeFormat::schema( $repaired ),
			'lost'      => ShortcodeFormat::lost( $display['type'], $repaired ),
		);
	}

	/**
	 * One attribute's value as text; a value a shortcode cannot hold is refused, not escaped.
	 *
	 * @param string $name  The attribute.
	 * @param mixed  $value What was given.
	 * @throws InvalidArgumentException For a value that is not text or a number, or that holds `"`, `]`, a backslash or a comment's end.
	 */
	private function value( string $name, mixed $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			throw new InvalidArgumentException( sprintf( /* translators: %s: attribute name */ __( 'The value of %s must be text or a whole number.', 'affibloom' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		$text = trim( (string) $value );
		foreach ( self::FORBIDDEN as $bad ) {
			if ( str_contains( $text, $bad ) ) {
				throw new InvalidArgumentException( sprintf( /* translators: %s: attribute name */ __( 'The value of %s holds a double quote, a closing bracket, a backslash or an HTML comment mark, which a shortcode cannot carry. Leave it out or reword it.', 'affibloom' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		}

		return $text;
	}

	/**
	 * Refuses a value the attribute does not take.
	 *
	 * @param array{name: string, kinds: list<string>, type: string, values: list<string>, block: bool, block_kinds: list<string>} $row  The attribute.
	 * @param string                                                                                                               $text The cleaned, non-empty value.
	 * @throws InvalidArgumentException For a value outside a closed list, or text where a number is wanted.
	 */
	private function check( array $row, string $text ): void {
		if ( 'enum' === $row['type'] && ! in_array( strtolower( $text ), array_map( 'strtolower', $row['values'] ), true ) ) {
			throw new InvalidArgumentException( sprintf( /* translators: 1: attribute name, 2: allowed values */ __( 'The value of %1$s must be one of: %2$s.', 'affibloom' ), $row['name'], implode( ', ', $row['values'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( 'integer' === $row['type'] && ! ctype_digit( $text ) ) {
			throw new InvalidArgumentException( sprintf( /* translators: %s: attribute name */ __( 'The value of %s must be a whole number.', 'affibloom' ), $row['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
	}

	/**
	 * The attributes that name the display's target, checked: a product by ID (or by slug, Amazon or destination address, given
	 * as attributes), a group by slug that exists, a table by ID, an AI text by its prompt.
	 *
	 * @param array<string, mixed>  $spec   The build spec.
	 * @param DisplayKind           $kind   The kind.
	 * @param string                $target What the kind's target is.
	 * @param array<string, string> $values The cleaned attributes.
	 * @return array<string, string> The shortcode attributes that name the target, in the order they are written.
	 * @throws InvalidArgumentException For a missing, surplus or unknown target.
	 */
	private function target( array $spec, DisplayKind $kind, string $target, array $values ): array {
		foreach ( array( 'product', 'group', 'table' ) as $field ) {
			if ( $field !== $target && array_key_exists( $field, $spec ) && null !== $spec[ $field ] && '' !== $spec[ $field ] ) {
				throw new InvalidArgumentException( sprintf( /* translators: 1: kind, 2: what it takes, 3: what was given */ __( 'A %1$s display takes a %2$s, not a %3$s.', 'affibloom' ), $kind->value, $target, $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		}
		$front = array();
		if ( 'product' === $target || 'table' === $target ) {
			$id = is_int( $spec[ $target ] ?? null ) ? $spec[ $target ] : 0;
			if ( $id > 0 ) {
				$front['id'] = (string) $id;
			} elseif ( 'table' === $target || ! $this->names_product( $values ) ) {
				throw new InvalidArgumentException( sprintf( /* translators: %s: product or table */ __( 'Give the %s (its id, from the matching list ability).', 'affibloom' ), $target ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		} elseif ( 'group' === $target ) {
			$slug = trim( (string) ( $spec['group'] ?? '' ) );
			foreach ( self::FORBIDDEN as $bad ) {
				if ( str_contains( $slug, $bad ) ) {
					throw new InvalidArgumentException( __( 'The group holds a double quote, a closing bracket, a backslash or an HTML comment mark, which a shortcode cannot carry.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
			}
			if ( '' === $slug || null === $this->groups->id_by_slug( $slug ) ) {
				throw new InvalidArgumentException( __( 'Give the group by a slug that exists (from list-groups).', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		} elseif ( '' === ( $values['prompt'] ?? '' ) ) {
			throw new InvalidArgumentException( __( 'An AI text display needs its prompt as an attribute.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		return $front;
	}

	/**
	 * Whether the attributes name a product by slug, Amazon address or destination address.
	 *
	 * @param array<string, string> $values The cleaned attributes.
	 */
	private function names_product( array $values ): bool {
		return isset( $values['slug'] ) || isset( $values['amazon_url'] ) || isset( $values['geni_url'] );
	}

	/**
	 * The attributes in the order the editor writes them: the target (`id`, `type`, `group`), then the kind's overrides in
	 * Lasso's order, then the rest as the reference lists them.
	 *
	 * @param string                $kind   The kind.
	 * @param array<string, string> $front  The target's attributes.
	 * @param array<string, string> $values The cleaned attributes.
	 * @return array<string, string>
	 */
	private function ordered( string $kind, array $front, array $values ): array {
		$out = array();
		// A table is written as the editor copies it: `type` before its `id`.
		$first = 'table' === $kind
			? array( 'type', 'id' )
			: array_merge( array( 'id' ), array_intersect( array( 'slug', 'amazon_url', 'geni_url' ), array_keys( $values ) ), array( 'type', 'group' ) );
		foreach ( $first as $name ) {
			if ( isset( $front[ $name ] ) ) {
				$out[ $name ] = $front[ $name ];
			} elseif ( isset( $values[ $name ] ) ) {
				$out[ $name ] = $values[ $name ];
			}
		}
		foreach ( array_merge( OverrideCatalog::fields( $kind ), ShortcodeSpec::names() ) as $name ) {
			if ( isset( $values[ $name ] ) && ! isset( $out[ $name ] ) ) {
				$out[ $name ] = $values[ $name ];
			}
		}

		return $out;
	}

	/**
	 * Why the block cannot hold the display; '' when it can.
	 *
	 * @param DisplayKind               $kind    The kind.
	 * @param array<string, mixed>|null $display The block's display, or null when it cannot draw it.
	 * @param array<string, string>     $front   The target's attributes.
	 */
	private function reason( DisplayKind $kind, ?array $display, array $front ): string {
		if ( ! array_key_exists( $kind->value, OverrideCatalog::all() ) ) {
			return sprintf( /* translators: %s: display kind */ __( 'The Product box block cannot draw a %s display, so it is added as a Shortcode block.', 'affibloom' ), $kind->value );
		}
		if ( null === $display ) {
			return isset( $front['id'] )
				? __( 'The Product box block cannot hold this display, so it is added as a Shortcode block.', 'affibloom' )
				: __( 'The Product box block holds a product by its id only, so a display that names it another way is added as a Shortcode block.', 'affibloom' );
		}
		if ( array() !== $display['lost'] ) {
			return sprintf( /* translators: %s: attribute names */ __( 'The Product box block would lose these attributes, so the display is added as a Shortcode block: %s.', 'affibloom' ), implode( ', ', $display['lost'] ) );
		}

		return '';
	}

	/**
	 * Block attributes as the comment holds them: core's `serialize_block_attributes` escaping, so no `--`, `<`, `>`, `&` or
	 * quote can end the comment or break the page.
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 */
	private static function comment( array $attributes ): string {
		$json = (string) wp_json_encode( $attributes, JSON_UNESCAPED_SLASHES );

		return str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
	}
}
