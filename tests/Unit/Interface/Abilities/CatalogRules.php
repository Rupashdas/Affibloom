<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Reversibility;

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

			$problems = array_merge( $problems, self::naming( $ability ), self::input_schema( $ability ), self::output_schema( $ability ), self::meta( $ability ), self::write_rules( $ability ) );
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

	/**
	 * The rules for writes (plan part 3, "Global constraints"): honest annotations, quota, no HTML in the answer, and one
	 * `confirm` and `dry_run` rule that the policy and the schema keep in step.
	 *
	 * @return list<string>
	 */
	private static function write_rules( Ability $ability ): array {
		$name        = $ability->name;
		$annotations = $ability->annotations;
		$input       = is_array( $ability->input_schema['properties'] ?? null ) ? $ability->input_schema['properties'] : array();
		$required    = is_array( $ability->input_schema['required'] ?? null ) ? $ability->input_schema['required'] : array();
		$output      = is_array( $ability->output_schema['properties'] ?? null ) ? $ability->output_schema['properties'] : array();
		$problems    = array();

		if ( $annotations->readonly && $annotations->destructive ) {
			$problems[] = "$name: a readonly ability cannot be destructive";
		}
		if ( $annotations->readonly && $ability->spends_quota ) {
			$problems[] = "$name: a readonly ability cannot spend quota";
		}
		if ( $ability->spends_quota && ! $annotations->open_world ) {
			$problems[] = "$name: an ability that spends quota must be open_world";
		}
		if ( $ability->spends_quota && ! array_key_exists( 'quota_left_today', $output ) ) {
			$problems[] = "$name: an ability that spends quota must answer quota_left_today";
		}
		if ( $ability->background && ! $ability->spends_quota ) {
			$problems[] = "$name: background work is refused at the quota reserve, so it must spend quota";
		}
		if ( ! $annotations->readonly && array_key_exists( 'html', $output ) ) {
			$problems[] = "$name: a write must not answer html (a REST concern)";
		}
		if ( array_key_exists( 'confirm', $input ) !== ( Confirm::Never !== $ability->confirm ) ) {
			$problems[] = "$name: confirm is in the input schema if and only if the confirm policy is not Never";
		}
		if ( array_key_exists( 'dry_run', $input ) !== ( null !== $ability->preview ) ) {
			$problems[] = "$name: dry_run is in the input schema if and only if the ability has a preview";
		}
		foreach ( array( 'confirm', 'dry_run' ) as $key ) {
			if ( in_array( $key, $required, true ) ) {
				$problems[] = "$name: $key must not be required";
			}
		}
		if ( $annotations->destructive && Confirm::Never === $ability->confirm ) {
			$problems[] = "$name: a destructive ability needs the confirm policy Always or When";
		}
		if ( Confirm::Always === $ability->confirm && ! $annotations->destructive ) {
			$problems[] = "$name: the confirm policy Always needs the destructive annotation";
		}
		if ( ! in_array( $ability->confirm_key, array( 'would_remove', 'would_change' ), true ) ) {
			$problems[] = "$name: confirm_key must be would_remove or would_change";
		}
		if ( null !== $ability->preview && 'boolean' !== ( $output['dry_run']['type'] ?? null ) ) {
			// Core validates the dry-run answer against the output schema, which has additionalProperties: false.
			$problems[] = "$name: the output schema must declare a dry_run boolean (the ability has a preview)";
		}
		if ( Confirm::When === $ability->confirm && null === $ability->confirm_check ) {
			$problems[] = "$name: the confirm policy When needs a confirm_check";
		}

		if ( Confirm::Never === $ability->confirm && null !== $ability->reversibility ) {
			$problems[] = "$name: only an ability with a confirm policy declares whether its change is permanent or reversible";
		}
		if ( Confirm::Never !== $ability->confirm ) {
			if ( null === $ability->reversibility ) {
				$problems[] = "$name: a confirm ability must declare reversibility (Reversibility::Permanent or Reversibility::Reversible)";
			} elseif ( ! str_starts_with( $ability->description, $ability->reversibility->sentence( $ability->confirm, null !== $ability->confirm_reads ) ) ) {
				$problems[] = "$name: the description must start with the {$ability->reversibility->name} confirm sentence";
			}
		}

		return $problems;
	}
}
