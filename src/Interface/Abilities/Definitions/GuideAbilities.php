<?php
/**
 * The guide resource.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * A guide for AI agents (Phase A design 5.8; Task AG26): what Affibloom's things are and which ability answers which
 * request, as an MCP resource. The text is `guide.md` in the plugin's own folder, read once a request.
 */
final class GuideAbilities implements AbilityDefinitions {

	/**
	 * The guide, once read in this request.
	 *
	 * @var string|null
	 */
	private ?string $text = null;

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): string $path The path of guide.md, built from the plugin's own folder (no input names it).
	 */
	public function __construct( private Closure $path ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->guide() );
	}

	/**
	 * The guide's text; empty (no warning) when the file is missing or cannot be read.
	 */
	private function text(): string {
		if ( null === $this->text ) {
			$path       = ( $this->path )();
			$read       = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the plugin's own folder, never a URL.
			$this->text = is_string( $read ) ? $read : '';
		}

		return $this->text;
	}

	/**
	 * `guide`, an MCP resource.
	 */
	private function guide(): Ability {
		return new Ability(
			'affibloom/guide',
			__( 'Affibloom guide', 'affibloom' ),
			__( 'A guide to Affibloom for AI agents, in Markdown: what products, groups, fields, tables, displays, cloaked links, opportunities, link health, the link index and Amazon are, which ability answers common requests and with which inputs, what agents cannot do yet, and the rules agents meet (the agent access switch, permissions, hidden posts, paging limits). Read it first. Read-only; it changes with the plugin, never with the site.', 'affibloom' ),
			Category::System,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'text' => array( 'type' => 'string' ),
				),
				'required'   => array( 'text' ),
			),
			Permissions::insert_boxes(),
			fn(): array => array( 'text' => $this->text() ),
			array(),
			array(
				'mcp' => array(
					'type'     => 'resource',
					'uri'      => 'affibloom://guide',
					'mimeType' => 'text/markdown',
				),
			)
		);
	}
}
