<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

/**
 * Checks an ability's answer against its own output schema (Phase A plan, part 2: "Output schemas are checked"): type
 * by type, every required key present, and no key the schema does not name.
 */
final class OutputSchema {

	/**
	 * Every way a value departs from a schema; none when it matches.
	 *
	 * @param array<string, mixed> $schema The output schema, or a part of it.
	 * @param mixed                $value  What the ability answered.
	 * @param string               $path   Where the value sits, for the message ('$' at the root).
	 * @return list<string>
	 */
	public static function violations( array $schema, mixed $value, string $path = '$' ): array {
		$errors = array();
		$types  = array(
			'string'  => 'is_string',
			'boolean' => 'is_bool',
			'integer' => 'is_int',
			'number'  => 'is_numeric',
			'array'   => 'is_array',
			'object'  => 'is_array',
			'null'    => 'is_null',
		);
		// An empty map answered as an object (\stdClass) encodes as {}; an empty PHP array encodes as [].
		$is_object = $value instanceof \stdClass;
		if ( $is_object ) {
			$value = (array) $value;
		}
		$type = $schema['type'];
		if ( is_array( $type ) ) {
			// A nullable value: ['object', 'null'] and the like.
			if ( null === $value && in_array( 'null', $type, true ) ) {
				return array();
			}
			// A value of one of several types (a setting's value): the first type it matches.
			$options = array_values( array_diff( $type, array( 'null' ) ) );
			$type    = $options[0];
			foreach ( $options as $option ) {
				if ( $types[ $option ]( $value ) ) {
					$type = $option;
					break;
				}
			}
		}
		if ( 'object' === $type && ! $is_object && array() === $value ) {
			return array( "{$path}: an empty array encodes as [], not {} (answer an empty object as a \\stdClass; see Schemas::map)" );
		}
		if ( $is_object && 'object' !== $type ) {
			return array( "{$path}: expected {$type}, got an object" );
		}
		if ( ! $types[ $type ]( $value ) ) {
			return array( "{$path}: expected {$type}, got " . get_debug_type( $value ) );
		}
		if ( 'object' === $type ) {
			foreach ( $schema['required'] ?? array() as $key ) {
				if ( ! array_key_exists( $key, $value ) ) {
					$errors[] = "{$path}.{$key}: missing";
				}
			}
			foreach ( $value as $key => $item ) {
				if ( ! isset( $schema['properties'][ $key ] ) && is_array( $schema['additionalProperties'] ?? null ) ) {
					// A map by id: every value follows the one schema.
					$errors = array_merge( $errors, self::violations( $schema['additionalProperties'], $item, "{$path}.{$key}" ) );
					continue;
				}
				if ( ! isset( $schema['properties'][ $key ] ) ) {
					$errors[] = "{$path}.{$key}: not in the schema";
					continue;
				}
				$errors = array_merge( $errors, self::violations( $schema['properties'][ $key ], $item, "{$path}.{$key}" ) );
			}
		}
		if ( 'array' === $type ) {
			if ( ! array_is_list( $value ) ) {
				$errors[] = "{$path}: not a list";
			}
			foreach ( $value as $i => $item ) {
				$errors = array_merge( $errors, self::violations( $schema['items'], $item, "{$path}[{$i}]" ) );
			}
		}

		return $errors;
	}
}
