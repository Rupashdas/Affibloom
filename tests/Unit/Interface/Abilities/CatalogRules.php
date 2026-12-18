<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\Ability;

/**
 * The rules every ability follows (Phase A plan, "Global constraints"), checked over the whole catalog. One message a
 * problem, naming the ability, so a failing run says what to fix.
 */
final class CatalogRules {

	/** `affibloom/<verb>-<noun>`, lower-case words joined by single hyphens. */
	public const NAME = '/^affibloom\/[a-z0-9]+(-[a-z0-9]+)*$/';

	/** A connector names a tool `wp_ability_<name with / and - as _>`; clients drop tool names past 64 characters. */
	private const TOOL_NAME_LIMIT = 64;

	/** Outside core's JSON Schema subset, or dropped by MCP clients, anywhere in an input schema. */
	private const FORBIDDEN_KEYWORDS = array( '$ref', 'allOf', 'not', 'const' );

	/** Keywords whose value maps property names to schemas: the names are not keywords. */
	private const NAME_MAPS = array( 'properties', 'patternProperties' );

	/**
	 * Every problem with the given abilities.
	 *
	 * @param list<Ability> $abilities
	 * @return list<string>
	 */
	public static function problems( array $abilities ): array {
		$problems = array();
		$seen     = array();
		foreach ( $abilities as $ability ) {
			$name = $ability->name;
			if ( isset( $seen[ $name ] ) ) {
				$problems[] = "$name: the name is used more than once";
			}
			$seen[ $name ] = true;

			$problems = array_merge( $problems, self::naming( $ability ), self::input_schema( $ability ), self::output_schema( $ability ), self::meta( $ability ) );
		}

		return $problems;
	}

	/** @return list<string> */
	private static function naming( Ability $ability ): array {
		$name     = $ability->name;
		$problems = array();
		if ( 1 !== preg_match( self::NAME, $name ) ) {
			$problems[] = "$name: the name must match affibloom/<verb>-<noun> in lower case";
		}
		$tool = 'wp_ability_' . str_replace( array( '/', '-' ), '_', $name );
		if ( strlen( $tool ) > self::TOOL_NAME_LIMIT ) {
			$problems[] = "$name: the tool name $tool is " . strlen( $tool ) . ' characters, more than ' . self::TOOL_NAME_LIMIT;
		}
		if ( '' === trim( $ability->label ) ) {
			$problems[] = "$name: the label is empty";
		}
		if ( '' === trim( $ability->description ) ) {
			$problems[] = "$name: the description is empty";
		}

		return $problems;
	}

	/** @return list<string> */
	private static function input_schema( Ability $ability ): array {
		$name     = $ability->name;
		$schema   = $ability->input_schema;
		$problems = array();
		if ( 'object' !== ( $schema['type'] ?? null ) ) {
			$problems[] = "$name: the input schema's root type must be object";
		}
		if ( false !== ( $schema['additionalProperties'] ?? null ) ) {
			$problems[] = "$name: the input schema needs additionalProperties: false";
		}
		if ( ! array_key_exists( 'default', $schema ) || array() !== $schema['default'] ) {
			$problems[] = "$name: the input schema needs default: [] so a call with no input validates";
		}
		foreach ( array( 'anyOf', 'oneOf' ) as $keyword ) {
			if ( array_key_exists( $keyword, $schema ) ) {
				$problems[] = "$name: $keyword at the input schema's root (MCP clients drop such tools)";
			}
		}
		if ( array_key_exists( 'properties', $schema ) && array() === $schema['properties'] ) {
			$problems[] = "$name: leave out empty properties (they encode as [], not {})";
		}
		foreach ( self::forbidden( $schema, 'input' ) as $path ) {
			$problems[] = "$name: $path is outside core's JSON Schema subset";
		}
		if ( $ability->annotations->destructive && ! self::requires_confirm( $schema ) ) {
			$problems[] = "$name: a destructive ability needs a required boolean confirm";
		}

		return $problems;
	}

	/**
	 * What a connector sees: the ability shown in REST and public to MCP, a plain tool, with the annotations the
	 * Annotations object says whatever its own meta holds.
	 *
	 * @return list<string>
	 */
	private static function meta( Ability $ability ): array {
		$name     = $ability->name;
		$meta     = AbilitiesModule::meta( $ability );
		$problems = array();
		if ( true !== ( $meta['public'] ?? null ) ) {
			$problems[] = "$name: meta.public must be true";
		}
		if ( true !== ( $meta['show_in_rest'] ?? null ) ) {
			$problems[] = "$name: meta.show_in_rest must be true";
		}
		$mcp = is_array( $meta['mcp'] ?? null ) ? $meta['mcp'] : array();
		if ( true !== ( $mcp['public'] ?? null ) ) {
			$problems[] = "$name: meta.mcp.public must be true";
		}
		if ( array_key_exists( 'type', $mcp ) && 'tool' !== $mcp['type'] ) {
			$problems[] = "$name: meta.mcp.type must be tool or absent";
		}
		if ( $ability->annotations->to_array() !== ( $meta['annotations'] ?? null ) ) {
			$problems[] = "$name: meta.annotations must be the Annotations object's";
		}

		return $problems;
	}

	/** @return list<string> */
	private static function output_schema( Ability $ability ): array {
		$problems = array();
		foreach ( self::forbidden( $ability->output_schema, 'output' ) as $path ) {
			$problems[] = "{$ability->name}: $path is outside core's JSON Schema subset";
		}

		return $problems;
	}

	/**
	 * The paths of forbidden keywords anywhere in a schema.
	 *
	 * @param array<mixed> $schema
	 * @return list<string>
	 */
	private static function forbidden( array $schema, string $path ): array {
		$found = array();
		foreach ( $schema as $key => $value ) {
			if ( in_array( $key, self::FORBIDDEN_KEYWORDS, true ) ) {
				$found[] = "$path.$key";
			}
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( in_array( $key, self::NAME_MAPS, true ) ) {
				foreach ( $value as $property => $subschema ) {
					if ( is_array( $subschema ) ) {
						$found = array_merge( $found, self::forbidden( $subschema, "$path.$key.$property" ) );
					}
				}
			} else {
				$found = array_merge( $found, self::forbidden( $value, "$path.$key" ) );
			}
		}

		return $found;
	}

	/** @param array<string, mixed> $schema */
	private static function requires_confirm( array $schema ): bool {
		$confirm  = $schema['properties']['confirm'] ?? null;
		$required = $schema['required'] ?? array();

		return is_array( $confirm ) && 'boolean' === ( $confirm['type'] ?? null ) && is_array( $required ) && in_array( 'confirm', $required, true );
	}
}
