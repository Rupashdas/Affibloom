<?php
/**
 * Extension contract recorder: drives the Affibloom Lasso Migrator's own adapter classes against Affibloom's real
 * Extension API and writes every answer to a JSON file, so a run before the refactors and a run after can be diffed.
 *
 * !!! WRITES TO THE SITE'S DATABASE AND DOES NOT CLEAN UP. !!!
 * Run only between `wp db export` and `wp db import` (restore the export afterwards). It creates fixtures named
 * "ecx-", changes settings (to the values they have), ends the Dashboard tour, dismisses notices and trashes and
 * retires products. Use the Local site only, never a live one.
 *
 * Environment variables:
 * - MIGRATOR_DIR  Absolute path to the extracted Migrator plugin folder (it holds vendor/autoload.php). Its code is
 *                 third-party: it is loaded, not activated.
 * - OUT           Path of the JSON file to write.
 * - CONTEXT       `cli` (default) or `cron`. `cron` defines DOING_CRON before WordPress loads, so wp_doing_cron() is true.
 *
 * Run (from the plugin folder, in Git Bash; no --user, so nobody is signed in). `eval` runs a no-op: the work is done
 * by this file's after_wp_load hook, and the affibloom_ready hook (which fires while WordPress loads, too early for
 * eval-file) hands it the Api:
 *
 *   source .local/env.sh
 *   export LOCAL_WP_CLI=.local/wp-cli/wp-cli-3.0.1.phar
 *   bash tools/local-wp.sh db export before.sql          # a path that exists on the machine
 *   MIGRATOR_DIR=/abs/path/affibloom-lasso-migrator OUT=baseline-cli.json CONTEXT=cli \
 *     bash tools/local-wp.sh --require=tools/extension-contract.php eval 'return;'
 *   bash tools/local-wp.sh db import before.sql
 *   MIGRATOR_DIR=... OUT=baseline-cron.json CONTEXT=cron \
 *     bash tools/local-wp.sh --require=tools/extension-contract.php eval 'return;'
 *   bash tools/local-wp.sh db import before.sql
 *
 * (The `--require` path is relative to the folder the command runs in; give an absolute one if in doubt. MIGRATOR_DIR
 * and OUT are read by PHP, so give Windows paths such as C:/... for them, not /tmp or /c/... ones.)
 *
 * What it records, per call: label, adapter::method, args (scalars; fixture IDs shown as "#label"), result or
 * exception. Also PHP warnings/notices, _doing_it_wrong and deprecation notices, any output a call printed, and any
 * HTTP request (all are blocked, answered with an error, and listed as warnings). settings() values are recorded as
 * a short hash, not in clear. `last_updated` is masked. Nothing contacts Amazon.
 *
 * All 58 Extension methods the Migrator uses are reached through its own adapter classes. Only version() (which the
 * Migrator does not call) is read directly, once, into "meta". A call the script makes straight on the Api would be
 * marked "direct": true; there is none.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) && ! class_exists( 'WP_CLI' ) ) {
	exit( "Run it with WP-CLI: see the docblock.\n" );
}

// A hook has to exist before WordPress loads; the work runs once it has.
$ecx_state = array( 'api' => null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A CLI tool file.

if ( 'cron' === getenv( 'CONTEXT' ) && ! defined( 'DOING_CRON' ) ) {
	define( 'DOING_CRON', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, set to mimic cron.
}

WP_CLI::add_wp_hook(
	'affibloom_ready',
	static function ( $api ) use ( &$ecx_state ): void {
		if ( null === $ecx_state['api'] ) {
			$ecx_state['api'] = $api;
		}
	}
);

WP_CLI::add_hook(
	'after_wp_load',
	static function () use ( &$ecx_state ): void {
		ecx_contract_run( $ecx_state['api'] );
	}
);

/**
 * Runs the whole recording.
 *
 * @param mixed $api Affibloom's Api, or null when affibloom_ready never fired.
 */
function ecx_contract_run( $api ): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.Metrics.CyclomaticComplexity.TooHigh, Generic.Metrics.NestingLevel.MaxExceeded -- A linear script.
	$out_path = (string) getenv( 'OUT' );
	$dir      = rtrim( (string) getenv( 'MIGRATOR_DIR' ), '/\\' );
	$context  = 'cron' === getenv( 'CONTEXT' ) ? 'cron' : 'cli';
	if ( '' === $out_path || '' === $dir || ! is_file( $dir . '/vendor/autoload.php' ) ) {
		WP_CLI::error( 'Set OUT and MIGRATOR_DIR (the folder that holds vendor/autoload.php).' );
	}
	if ( ! is_object( $api ) || ! class_exists( '\Affibloom\Extension\Api' ) || ! $api instanceof \Affibloom\Extension\Api ) {
		WP_CLI::error( 'affibloom_ready did not give an Api. Is Affibloom active?' );
	}
	require_once $dir . '/vendor/autoload.php'; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingCustomConstant -- Third-party code under test.

	wp_set_current_user( 0 );

	$ids      = array(); // Label => ID.
	$calls    = array();
	$warnings = array();
	$current  = '';
	$adapters = array();
	$until    = 4102444800; // 2100-01-01: a fixed time, so two runs agree.
	$ns       = 'AffibloomLassoMigrator\\Infrastructure\\Affibloom\\';

	// Placeholder for a fixture ID in an argument: "\0ref:label".
	$ref = static fn ( string $label ): string => "\0ref:" . $label;

	$small_keys = array( 'id', 'field', 'fields', 'product', 'assigned', 'to', 'products' );

	// Replaces fixture IDs by labels in a value.
	$scrub_string = static function ( string $text ) use ( &$ids ): string {
		$map = array_flip( $ids );
		return (string) preg_replace_callback(
			'/\b(No \w+ )?(\d+)\b/',
			static function ( array $m ) use ( $map ): string {
				$id = (int) $m[2];
				if ( isset( $map[ $id ] ) && ( $id >= 100 || '' !== $m[1] ) ) {
					return $m[1] . '#' . $map[ $id ];
				}
				return $m[0];
			},
			$text
		);
	};

	$scrub = static function ( $value, string $key = '' ) use ( &$scrub, &$ids, $scrub_string, $small_keys ) {
		if ( is_int( $value ) ) {
			$label = array_search( $value, $ids, true );
			if ( false !== $label && ( $value >= 100 || in_array( $key, $small_keys, true ) ) ) {
				return '#' . $label;
			}
			return $value;
		}
		if ( is_string( $value ) ) {
			if ( str_starts_with( $value, "\0ref:" ) ) {
				return '#' . substr( $value, 5 );
			}
			return 'last_updated' === $key ? '<masked>' : $scrub_string( $value );
		}
		if ( is_array( $value ) ) {
			$copy = array();
			foreach ( $value as $k => $v ) {
				$new_key = is_string( $k ) ? ( str_starts_with( $k, "\0ref:" ) ? '#' . substr( $k, 5 ) : $scrub_string( $k ) ) : $k;
				if ( is_int( $k ) && ! array_is_list( $value ) ) {
					$label = array_search( $k, $ids, true );
					if ( false !== $label && $k >= 100 ) {
						$new_key = '#' . $label;
					}
				}
				$copy[ $new_key ] = $scrub( $v, is_string( $k ) ? $k : $key );
			}
			return $copy;
		}
		if ( null === $value || is_bool( $value ) || is_float( $value ) ) {
			return $value;
		}
		return '<' . get_debug_type( $value ) . '>';
	};

	// Turns "\0ref:label" (as a value or a key) into the real ID.
	$resolve = static function ( $value ) use ( &$resolve, &$ids ) {
		if ( is_string( $value ) && str_starts_with( $value, "\0ref:" ) ) {
			return $ids[ substr( $value, 5 ) ] ?? 0;
		}
		if ( is_array( $value ) ) {
			$copy = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && str_starts_with( $k, "\0ref:" ) ) {
					$k = $ids[ substr( $k, 5 ) ] ?? 0;
				}
				$copy[ $k ] = $resolve( $v );
			}
			return $copy;
		}
		return $value;
	};

	// PHP warnings and notices, WordPress's doing-it-wrong and deprecation notices, and blocked HTTP.
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- A test recorder.
		static function ( int $errno, string $message, string $file ) use ( &$warnings, &$current, $scrub_string ): bool {
			$warnings[] = array(
				'during'  => $current,
				'type'    => $errno,
				'message' => $scrub_string( $message ),
				'file'    => basename( $file ),
			);
			return true;
		}
	);
	$note_hook = static function ( string $kind ) use ( &$warnings, &$current, $scrub_string ): Closure {
		return static function ( ...$args ) use ( $kind, &$warnings, &$current, $scrub_string ): void {
			$warnings[] = array(
				'during'  => $current,
				'type'    => $kind,
				'message' => $scrub_string( implode( ' | ', array_map( static fn ( $a ): string => is_scalar( $a ) ? (string) $a : get_debug_type( $a ), array_slice( $args, 0, 3 ) ) ) ),
			);
		};
	};
	add_action( 'doing_it_wrong_run', $note_hook( 'doing_it_wrong' ), 10, 3 );
	add_action( 'deprecated_function_run', $note_hook( 'deprecated_function' ), 10, 3 );
	add_action( 'deprecated_argument_run', $note_hook( 'deprecated_argument' ), 10, 3 );
	add_action( 'deprecated_hook_run', $note_hook( 'deprecated_hook' ), 10, 4 );
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, string $url ) use ( &$warnings, &$current ) {
			$warnings[] = array(
				'during'  => $current,
				'type'    => 'http_blocked',
				'message' => $url,
			);
			return new WP_Error( 'ecx_blocked', 'The contract recorder allows no HTTP request.' );
		},
		1,
		3
	);

	// Calls one adapter method (or the Api, with an empty adapter '') and records the answer. Returns the raw result, or null.
	$call = static function ( string $label, string $adapter, string $method, array $args = array() ) use ( &$calls, &$adapters, &$current, $api, $ns, $resolve, $scrub, $scrub_string ) {
		$current = $label;
		$record  = array(
			'label'  => $label,
			'method' => ( '' === $adapter ? 'Api' : $adapter ) . '::' . $method,
		);
		if ( '' === $adapter ) {
			$record['direct'] = true;
		}
		$record['args'] = $scrub( $args );
		$result         = null;
		ob_start();
		try {
			if ( '' === $adapter ) {
				$target = $api;
			} else {
				$fqcn = $ns . $adapter;
				if ( ! isset( $adapters[ $adapter ] ) ) {
					$adapters[ $adapter ] = new $fqcn( $api );
				}
				$target = $adapters[ $adapter ];
			}
			$result           = $target->{$method}( ...$resolve( $args ) );
			$record['result'] = $scrub( $result );
		} catch ( Throwable $e ) {
			$record['exception'] = array(
				'class'   => get_class( $e ),
				'message' => $scrub_string( $e->getMessage() ),
			);
		}
		$printed = (string) ob_get_clean();
		if ( '' !== $printed ) {
			$record['output'] = $scrub_string( $printed );
		}
		$calls[] = $record;
		$current = '';
		return $result;
	};

	// A secret-safe view of settings(): each key with its type and a short hash of its value.
	$hash_settings = static function ( $values ): array {
		$out = array();
		foreach ( (array) $values as $key => $value ) {
			$out[ (string) $key ] = get_debug_type( $value ) . ':' . substr( sha1( (string) wp_json_encode( $value ) ), 0, 8 );
		}
		return $out;
	};

	$reg = static function ( string $label, $id ) use ( &$ids ): void {
		if ( is_int( $id ) && $id > 0 ) {
			$ids[ $label ] = $id;
		}
	};

	/*
	 * Fixtures.
	 */
	$notes = array( 'The Api cannot make a draft product: the draft is made with wp_insert_post.' );

	$base_fields = static fn ( string $name ): array => array(
		'name'        => $name,
		'url'         => 'https://example.com/' . $name,
		'description' => $name . ' description',
	);
	foreach ( array( 'product_a', 'product_b', 'product_d', 'product_e', 'product_f', 'product_g', 'product_h' ) as $key ) {
		$name = 'ecx-' . str_replace( '_', '-', $key );
		$id   = $call( 'fixture ' . $key, 'ApiProducts', 'import', array( $base_fields( $name ), '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) );
		$reg( $key, is_int( $id ) ? $id : 0 );
	}
	// A product that is deleted for good, so its ID points at nothing.
	$gone = $call( 'fixture product_gone', 'ApiProducts', 'import', array( $base_fields( 'ecx-product-gone' ), '', '' ) );
	if ( is_int( $gone ) && $gone > 0 ) {
		$reg( 'product_gone', $gone );
		wp_delete_post( $gone, true );
	}

	$type = class_exists( '\Affibloom\Infrastructure\WordPress\ProductPostType' ) ? \Affibloom\Infrastructure\WordPress\ProductPostType::NAME : 'affibloom_product';
	$reg(
		'product_draft',
		(int) wp_insert_post(
			array(
				'post_type'   => $type,
				'post_status' => 'draft',
				'post_title'  => 'ecx-product-draft',
			)
		)
	);
	$reg(
		'page',
		(int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'ecx-page',
				'post_content' => 'ecx page, not a product.',
			)
		)
	);
	$link_url = 'https://example.com/ecx-product-a';
	$reg(
		'post',
		(int) wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'ecx-post',
				'post_content' => '<p><a href="' . $link_url . '">ecx link</a> and <a href="https://example.com/ecx-other">other</a></p>',
			)
		)
	);

	$group = $call( 'fixture group', 'ApiGroups', 'create', array( 'ecx-group', 'ecx group description' ) );
	$reg( 'group', is_int( $group ) ? $group : 0 );
	$group2 = $call( 'fixture group_2', 'ApiGroups', 'create', array( 'ecx-group-two', '' ) );
	$reg( 'group_2', is_int( $group2 ) ? $group2 : 0 );
	$field = $call( 'fixture field', 'ApiFields', 'create', array( 'ecx-field', 'text', 'ecx field description' ) );
	$reg( 'field', is_int( $field ) ? $field : 0 );
	$field2 = $call( 'fixture field_2', 'ApiFields', 'create', array( 'ecx-field-two', 'number', '' ) );
	$reg( 'field_2', is_int( $field2 ) ? $field2 : 0 );
	$table = $call(
		'fixture table',
		'ApiTables',
		'put',
		array(
			0,
			array(
				'name'            => 'ecx-table',
				'show_headers'    => true,
				'show_field_name' => true,
				'products'        => array(
					array(
						'id'    => $ref( 'product_a' ),
						'badge' => 'ecx badge',
					),
					array(
						'id'    => $ref( 'product_b' ),
						'badge' => '',
					),
				),
				'groups'          => array(
					array(
						'id'     => 'ecx-g1',
						'fields' => array( $ref( 'field' ) ),
					),
				),
				'values'          => array(
					$ref( 'product_a' ) => array( $ref( 'field' ) => 'ecx value' ),
				),
			),
		)
	);
	$reg( 'table', is_int( $table ) ? $table : 0 );
	$call(
		'fixture view (user 1)',
		'ApiViews',
		'save',
		array(
			1,
			array(
				'id'      => 'ecx-view',
				'name'    => 'ecx view',
				'filters' => array(
					's'        => 'ecx',
					'per_page' => '20',
				),
			),
		)
	);

	/*
	 * Products: rules, reads, writes.
	 */
	$a = $ref( 'product_a' );
	$b = $ref( 'product_b' );

	$call( 'refusals: valid fields', 'ApiProducts', 'refusals', array( $base_fields( 'ecx-valid' ) ) );
	$call(
		'refusals: blank name and bad url',
		'ApiProducts',
		'refusals',
		array(
			array(
				'name' => '',
				'url'  => 'not a url',
			),
		)
	);
	$call(
		'import: refused url',
		'ApiProducts',
		'import',
		array(
			array(
				'name' => 'ecx-bad',
				'url'  => 'nope',
			),
			'',
			'',
		)
	);
	$call( 'fields: product a', 'ApiProducts', 'fields', array( $a ) );
	$call( 'fields: draft product', 'ApiProducts', 'fields', array( $ref( 'product_draft' ) ) );
	$call( 'fields: deleted product', 'ApiProducts', 'fields', array( $ref( 'product_gone' ) ) );
	$call( 'fields: page', 'ApiProducts', 'fields', array( $ref( 'page' ) ) );
	$call( 'update: product a description', 'ApiProducts', 'update', array( $a, array( 'description' => 'ecx a, changed' ) ) );
	$call( 'update: product a refused url', 'ApiProducts', 'update', array( $a, array( 'url' => 'nope' ) ) );
	$call( 'update: draft product', 'ApiProducts', 'update', array( $ref( 'product_draft' ), array( 'description' => 'x' ) ) );
	$call( 'update: page', 'ApiProducts', 'update', array( $ref( 'page' ), array( 'description' => 'x' ) ) );
	$call( 'fields: product a after update', 'ApiProducts', 'fields', array( $a ) );
	$call( 'with_link: product a url', 'ApiProducts', 'with_link', array( 'https://example.com/ecx-product-a' ) );
	$call( 'with_link: no such url', 'ApiProducts', 'with_link', array( 'https://example.com/ecx-nothing' ) );
	$call( 'domain: before', 'ApiProducts', 'domain', array( $a ) );
	$call( 'set_domain: product a', 'ApiProducts', 'set_domain', array( $a, 'ecx.example.com' ) );
	$call( 'domain: after', 'ApiProducts', 'domain', array( $a ) );
	$call( 'domain: page', 'ApiProducts', 'domain', array( $ref( 'page' ) ) );
	$call( 'set_domain: empty', 'ApiProducts', 'set_domain', array( $a, '' ) );

	// Addresses.
	$call( 'address: before', 'ApiAddresses', 'address', array( $a ) );
	$call( 'address: page', 'ApiAddresses', 'address', array( $ref( 'page' ) ) );
	$call( 'holder: slug free', 'ApiAddresses', 'holder', array( 'ecx-free-slug' ) );
	$call( 'set address: product a', 'ApiAddresses', 'set', array( $a, 'ecx-a-slug', array( 'ecx-a-old' ), true ) );
	$call( 'address: after', 'ApiAddresses', 'address', array( $a ) );
	$call( 'holder: slug', 'ApiAddresses', 'holder', array( 'ecx-a-slug' ) );
	$call( 'holder: old slug', 'ApiAddresses', 'holder', array( 'ecx-a-old' ) );
	$call( 'set address: slug taken by a', 'ApiAddresses', 'set', array( $b, 'ecx-a-slug', array(), false ) );
	$call( 'set address: draft product', 'ApiAddresses', 'set', array( $ref( 'product_draft' ), 'ecx-draft-slug', array(), false ) );

	// Clicks.
	$call( 'clicks: imported before', 'ApiClicks', 'imported', array( $a ) );
	$call( 'clicks: import 7', 'ApiClicks', 'import', array( $a, 7 ) );
	$call( 'clicks: imported after', 'ApiClicks', 'imported', array( $a ) );
	$call( 'clicks: import negative', 'ApiClicks', 'import', array( $a, -1 ) );
	$call( 'clicks: import 0', 'ApiClicks', 'import', array( $a, 0 ) );

	// Variants.
	$call( 'variants: before', 'ApiVariants', 'variants', array( $a ) );
	$call(
		'variants: set two',
		'ApiVariants',
		'set',
		array(
			$a,
			array(
				array(
					'name' => 'ecx v1',
					'key'  => 'ecx-v1',
				),
				array(
					'name' => 'ecx v2',
					'key'  => 'ecx-v2',
				),
			),
		)
	);
	$call( 'variants: after set two', 'ApiVariants', 'variants', array( $a ) );
	$call(
		'variants: set one (removes one)',
		'ApiVariants',
		'set',
		array(
			$a,
			array(
				array(
					'name' => 'ecx v1',
					'key'  => 'ecx-v1',
				),
			),
		)
	);
	$call( 'variants: after set one', 'ApiVariants', 'variants', array( $a ) );
	$call( 'variants: set none (removes all)', 'ApiVariants', 'set', array( $a, array() ) );
	$call( 'variants: after set none', 'ApiVariants', 'variants', array( $a ) );
	$call( 'variants: page', 'ApiVariants', 'variants', array( $ref( 'page' ) ) );
	$call( 'variants: set on draft', 'ApiVariants', 'set', array( $ref( 'product_draft' ), array() ) );

	// Fields.
	$call( 'fields: definitions', 'ApiFields', 'definitions' );
	$call( 'fields: rename', 'ApiFields', 'rename', array( $ref( 'field' ), 'ecx-field-renamed' ) );
	$call( 'fields: rename missing', 'ApiFields', 'rename', array( 999999999, 'ecx-x' ) );
	$call( 'fields: create refused (blank name)', 'ApiFields', 'create', array( '', 'text', '' ) );
	$call( 'fields: rows before', 'ApiFields', 'rows', array( $a ) );
	$call(
		'fields: set two rows',
		'ApiFields',
		'set_rows',
		array(
			$a,
			array(
				array(
					'field'     => $ref( 'field' ),
					'value'     => 'ecx text',
					'visible'   => true,
					'show_name' => true,
				),
				array(
					'field' => $ref( 'field_2' ),
					'value' => '4',
				),
			),
		)
	);
	$call( 'fields: rows after two', 'ApiFields', 'rows', array( $a ) );
	$call(
		'fields: set one row (removes one)',
		'ApiFields',
		'set_rows',
		array(
			$a,
			array(
				array(
					'field' => $ref( 'field' ),
					'value' => 'ecx text',
				),
			),
		)
	);
	$call( 'fields: rows after one', 'ApiFields', 'rows', array( $a ) );
	$call( 'fields: set no rows (removes all)', 'ApiFields', 'set_rows', array( $a, array() ) );
	$call( 'fields: rows after none', 'ApiFields', 'rows', array( $a ) );
	$call( 'fields: set rows on draft', 'ApiFields', 'set_rows', array( $ref( 'product_draft' ), array() ) );
	$call(
		'fields: set rows, missing field',
		'ApiFields',
		'set_rows',
		array(
			$a,
			array(
				array(
					'field' => 999999999,
					'value' => 'x',
				),
			),
		)
	);
	$call( 'fields: rows page', 'ApiFields', 'rows', array( $ref( 'page' ) ) );

	// Groups.
	$gid = $ref( 'group' );
	$call( 'groups: all', 'ApiGroups', 'all' );
	$call( 'groups: update', 'ApiGroups', 'update', array( $gid, 'ecx-group-renamed', 'ecx changed' ) );
	$call( 'groups: update missing', 'ApiGroups', 'update', array( 999999999, 'ecx-x', '' ) );
	$call( 'groups: create duplicate name', 'ApiGroups', 'create', array( 'ecx-group-renamed', '' ) );
	$call( 'groups: members before', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members a, b', 'ApiGroups', 'set_members', array( $gid, array( $a, $b ) ) );
	$call( 'groups: members after a, b', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members b only (removes a)', 'ApiGroups', 'set_members', array( $gid, array( $b ) ) );
	$call( 'groups: members after b only', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members published and unpublished', 'ApiGroups', 'set_members', array( $gid, array( $a, $ref( 'product_draft' ) ) ) );
	$call( 'groups: members after published and unpublished', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members, page', 'ApiGroups', 'set_members', array( $gid, array( $ref( 'page' ) ) ) );
	$call( 'groups: members after page', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members, none (removes all)', 'ApiGroups', 'set_members', array( $gid, array() ) );
	$call( 'groups: members after none', 'ApiGroups', 'members', array( $gid ) );
	$call( 'groups: set members, missing group', 'ApiGroups', 'set_members', array( 999999999, array( $a ) ) );
	$call( 'groups: members of missing group', 'ApiGroups', 'members', array( 999999999 ) );
	$call( 'groups: set members a, b again (for the table and views)', 'ApiGroups', 'set_members', array( $gid, array( $a, $b ) ) );

	// Tables.
	$tid = $ref( 'table' );
	$call( 'tables: get', 'ApiTables', 'table', array( $tid ) );
	$call( 'tables: get missing', 'ApiTables', 'table', array( 999999999 ) );
	$call(
		'tables: replace in place',
		'ApiTables',
		'put',
		array(
			$tid,
			array(
				'name'            => 'ecx-table',
				'show_headers'    => false,
				'show_field_name' => true,
				'products'        => array(
					array(
						'id'    => $b,
						'badge' => 'ecx badge two',
					),
				),
				'groups'          => array(
					array(
						'id'     => 'ecx-g1',
						'fields' => array( $ref( 'field' ), $ref( 'field_2' ) ),
					),
				),
				'values'          => array(
					$b => array( $ref( 'field' ) => 'ecx value b' ),
				),
			),
		)
	);
	$call( 'tables: get after replace', 'ApiTables', 'table', array( $tid ) );
	$call( 'tables: put blank name', 'ApiTables', 'put', array( 0, array( 'name' => '' ) ) );
	$call(
		'tables: put missing product',
		'ApiTables',
		'put',
		array(
			0,
			array(
				'name'     => 'ecx-table-bad',
				'products' => array( array( 'id' => 999999999 ) ),
			),
		)
	);
	$call( 'tables: put missing table', 'ApiTables', 'put', array( 999999999, array( 'name' => 'ecx-table-x' ) ) );

	// Views, tour, banners.
	$call( 'views: user 1', 'ApiViews', 'views', array( 1 ) );
	$call(
		'views: save second view',
		'ApiViews',
		'save',
		array(
			1,
			array(
				'id'      => 'ecx-view-2',
				'name'    => 'ecx view two',
				'filters' => array(
					'orderby' => 'no-such-column',
					'group'   => $gid,
				),
			),
		)
	);
	$call(
		'views: save blank name',
		'ApiViews',
		'save',
		array(
			1,
			array(
				'id'   => 'ecx-view-3',
				'name' => '',
			),
		)
	);
	$call( 'views: save not a view', 'ApiViews', 'save', array( 1, array( 'x' => 'y' ) ) );
	$call( 'views: user 1 after', 'ApiViews', 'views', array( 1 ) );
	$call( 'views: user 0', 'ApiViews', 'views', array( 0 ) );
	$call( 'tour_done: before', 'ApiViews', 'tour_done' );
	$call( 'finish_tour', 'ApiViews', 'finish_tour' );
	$call( 'tour_done: after', 'ApiViews', 'tour_done' );
	$call( 'bulk_sync_pending', 'ApiViews', 'bulk_sync_pending' );
	$call( 'bulk_sync_dismissed: before (user 1)', 'ApiViews', 'bulk_sync_dismissed', array( 1 ) );
	$call( 'dismiss_bulk_sync (user 1)', 'ApiViews', 'dismiss_bulk_sync', array( 1 ) );
	$call( 'bulk_sync_dismissed: after (user 1)', 'ApiViews', 'bulk_sync_dismissed', array( 1 ) );
	$call( 'bulk_sync_dismissed: user 0', 'ApiViews', 'bulk_sync_dismissed', array( 0 ) );
	$call( 'dismiss_bulk_sync (user 0)', 'ApiViews', 'dismiss_bulk_sync', array( 0 ) );
	$call( 'sitestripe_notice_dismissed: before', 'ApiViews', 'sitestripe_notice_dismissed' );
	$call( 'dismiss_sitestripe_notice', 'ApiViews', 'dismiss_sitestripe_notice' );
	$call( 'sitestripe_notice_dismissed: after', 'ApiViews', 'sitestripe_notice_dismissed' );
	$closed = $call( 'closed_boxes', 'ApiViews', 'closed_boxes' );
	$call( 'close_boxes: the same boxes', 'ApiViews', 'close_boxes', array( is_array( $closed ) ? $closed : array() ) );
	$call( 'closed_boxes: after', 'ApiViews', 'closed_boxes' );

	// Settings (values are recorded as hashes).
	$values                                 = $call( 'settings: values (hashed below)', 'ApiSettings', 'values' );
	$calls[ count( $calls ) - 1 ]['result'] = $hash_settings( $values );
	$permission                             = is_array( $values ) && array_key_exists( 'permission', $values ) ? $values['permission'] : null;
	if ( null === $permission ) {
		$notes[] = 'settings() has no "permission" key: save_settings(general, permission) was skipped.';
	} else {
		$call( 'settings: save general permission (same value)', 'ApiSettings', 'save', array( 'general', array( 'permission' => $permission ) ) );
	}
	$call( 'settings: save unknown tab', 'ApiSettings', 'save', array( 'no-such-tab', array( 'x' => 'y' ) ) );
	$call( 'settings: save general, unknown key', 'ApiSettings', 'save', array( 'general', array( 'ecx_no_such_setting' => 'y' ) ) );
	$values_after                           = $call( 'settings: values after (hashed below)', 'ApiSettings', 'values' );
	$calls[ count( $calls ) - 1 ]['result'] = $hash_settings( $values_after );

	// Display.
	$display = $call( 'display: values', 'ApiDisplay', 'values' );
	$theme   = is_array( $display ) && isset( $display['single']['theme'] ) ? $display['single']['theme'] : null;
	if ( null === $theme ) {
		$notes[] = 'display_settings() has no single.theme: the same-value save_display was skipped.';
	} else {
		$call( 'display: save single theme (same value)', 'ApiDisplay', 'save', array( 'single', array( 'theme' => $theme ) ) );
	}
	$call( 'display: save unknown type', 'ApiDisplay', 'save', array( 'no-such-type', array() ) );

	// Amazon cache (nothing is fetched).
	$call( 'amazon: product before', 'ApiAmazon', 'product', array( 'B0ECX00001', 'us' ) );
	$call(
		'amazon: import',
		'ApiAmazon',
		'import',
		array(
			'B0ECX00001',
			'us',
			array(
				'name'          => 'ecx amazon product',
				'price'         => '12.34',
				'currency'      => 'USD',
				'base_url'      => 'https://example.com/ecx-amazon',
				'monetized_url' => 'https://example.com/ecx-amazon?tag=ecx-20',
				'image'         => 'https://example.com/ecx-amazon.jpg',
				'out_of_stock'  => false,
				'features'      => array( 'ecx feature' ),
				'is_prime'      => false,
				'last_updated'  => '2024-01-01 00:00:00',
			),
		)
	);
	$call( 'amazon: product after', 'ApiAmazon', 'product', array( 'B0ECX00001', 'us' ) );
	$call( 'amazon: import bad asin', 'ApiAmazon', 'import', array( 'not an asin', 'us', array() ) );
	$call( 'amazon: import bad store', 'ApiAmazon', 'import', array( 'B0ECX00002', 'zz', array() ) );

	// Issues.
	$call( 'issue: before', 'ApiIssues', 'issue', array( $a ) );
	$call(
		'issue: import',
		'ApiIssues',
		'import',
		array(
			$a,
			array(
				'issue_type'      => '404',
				'checked_url'     => 'https://example.com/ecx-product-a',
				'detection_date'  => '2024-03-01 00:00:00',
				'resolved'        => false,
				'resolved_at'     => '',
				'last_checked_at' => '2024-03-02 00:00:00',
			),
		)
	);
	$call( 'issue: after', 'ApiIssues', 'issue', array( $a ) );
	$call(
		'issue: import bad code',
		'ApiIssues',
		'import',
		array(
			$a,
			array(
				'issue_type'      => 'oops',
				'last_checked_at' => '2024-03-02 00:00:00',
			),
		)
	);
	$call(
		'issue: import on draft',
		'ApiIssues',
		'import',
		array(
			$ref( 'product_draft' ),
			array(
				'issue_type'      => '404',
				'last_checked_at' => '2024-03-02 00:00:00',
			),
		)
	);
	$call( 'issue: dismissed_until before (broken)', 'ApiIssues', 'dismissed_until', array( $a, 'broken' ) );
	$call( 'issue: dismiss broken', 'ApiIssues', 'dismiss', array( $a, 'broken', $until ) );
	$call( 'issue: dismissed_until after (broken)', 'ApiIssues', 'dismissed_until', array( $a, 'broken' ) );
	$call( 'issue: dismiss out-of-stock', 'ApiIssues', 'dismiss', array( $a, 'out-of-stock', $until ) );
	$call( 'issue: dismiss unknown bar', 'ApiIssues', 'dismiss', array( $a, 'no-such-bar', $until ) );
	$call( 'issue: dismiss, product b, until 0 (reopen)', 'ApiIssues', 'dismiss', array( $b, 'broken', 0 ) );

	// AI texts.
	$call( 'ai: affibloom before', 'ApiAiTexts', 'affibloom', array( 'ecx prompt', 'html' ) );
	$call( 'ai: store', 'ApiAiTexts', 'store', array( 'ecx prompt', 'html', '<p>ecx text</p>' ) );
	$call( 'ai: affibloom after', 'ApiAiTexts', 'affibloom', array( 'ecx prompt', 'html' ) );
	$call( 'ai: affibloom, empty format', 'ApiAiTexts', 'affibloom', array( 'ecx prompt', '' ) );
	$call( 'ai: affibloom text format', 'ApiAiTexts', 'affibloom', array( 'ecx prompt', 'text' ) );
	$call( 'ai: lasso transient (not the Api)', 'ApiAiTexts', 'lasso', array( 'ecx prompt', 'html' ) );

	// Blocks.
	$call(
		'blocks: for_shortcode product a',
		'ApiBlocks',
		'for_shortcode',
		array(
			array(
				'type'      => 'single',
				'productId' => $a,
			),
		)
	);
	$call(
		'blocks: for_shortcode group',
		'ApiBlocks',
		'for_shortcode',
		array(
			array(
				'type'    => 'grid',
				'groupId' => $gid,
			),
		)
	);
	$call( 'blocks: for_shortcode table', 'ApiBlocks', 'for_shortcode', array( array( 'tableId' => $tid ) ) );
	$call( 'blocks: for_shortcode names nothing', 'ApiBlocks', 'for_shortcode', array( array( 'type' => 'single' ) ) );
	$call( 'blocks: for_shortcode page id', 'ApiBlocks', 'for_shortcode', array( array( 'productId' => $ref( 'page' ) ) ) );
	$call( 'blocks: markup (no Api call)', 'ApiBlocks', 'markup', array( array( 'productId' => $a ) ) );

	// Records.
	$call( 'records: product a', 'ApiRecords', 'exists', array( 'product', (string) $resolve( $a ) ) );
	$call( 'records: draft product', 'ApiRecords', 'exists', array( 'product', (string) $resolve( $ref( 'product_draft' ) ) ) );
	$call( 'records: page', 'ApiRecords', 'exists', array( 'product', (string) $resolve( $ref( 'page' ) ) ) );
	$call( 'records: table', 'ApiRecords', 'exists', array( 'table', (string) $resolve( $tid ) ) );
	$call( 'records: group by slug', 'ApiRecords', 'exists', array( 'group', 'ecx-group' ) );
	$call( 'records: group missing', 'ApiRecords', 'exists', array( 'group', 'ecx-no-such-group' ) );
	$call( 'records: product not a number', 'ApiRecords', 'exists', array( 'product', 'abc' ) );

	// Links in a post (the link index fills on save_post; null/0/empty answers mean it did not).
	$post = $ref( 'post' );
	$call( 'opportunity: dismissed before', 'ApiOpportunities', 'dismissed', array( $post, $link_url ) );
	$call( 'opportunity: dismiss', 'ApiOpportunities', 'dismiss', array( $post, $link_url ) );
	$call( 'opportunity: dismissed after', 'ApiOpportunities', 'dismissed', array( $post, $link_url ) );
	$call( 'opportunity: dismissed, unknown link', 'ApiOpportunities', 'dismissed', array( $post, 'https://example.com/ecx-unknown' ) );
	$call( 'opportunity: dismiss, page', 'ApiOpportunities', 'dismiss', array( $ref( 'page' ), $link_url ) );
	$call( 'original link: before', 'ApiOriginalLinks', 'original', array( $post, $link_url ) );
	$call( 'original link: set', 'ApiOriginalLinks', 'set', array( $post, $link_url, 'https://example.com/ecx-original' ) );
	$call( 'original link: after', 'ApiOriginalLinks', 'original', array( $post, $link_url ) );
	$call( 'original link: set again (keeps the first)', 'ApiOriginalLinks', 'set', array( $post, $link_url, 'https://example.com/ecx-original-2' ) );
	$call( 'original link: after again', 'ApiOriginalLinks', 'original', array( $post, $link_url ) );
	$call( 'ties: places before', 'ApiLinkTies', 'places', array( $post, $link_url ) );
	$call( 'ties: tie to product b', 'ApiLinkTies', 'tie', array( $post, $link_url, $b ) );
	$call( 'ties: places after tie', 'ApiLinkTies', 'places', array( $post, $link_url ) );
	$call( 'ties: tie to page id (not a product)', 'ApiLinkTies', 'tie', array( $post, $link_url, $ref( 'page' ) ) );
	$call( 'ties: tie to draft product', 'ApiLinkTies', 'tie', array( $post, $link_url, $ref( 'product_draft' ) ) );
	$call( 'ties: tie to deleted product', 'ApiLinkTies', 'tie', array( $post, $link_url, $ref( 'product_gone' ) ) );
	$call( 'ties: places after more ties', 'ApiLinkTies', 'places', array( $post, $link_url ) );
	$call( 'ties: untie product b', 'ApiLinkTies', 'untie', array( $post, $link_url, $b ) );
	$call( 'ties: places after untie', 'ApiLinkTies', 'places', array( $post, $link_url ) );

	/*
	 * Retire, date and trash, last: they change products the calls above used.
	 */
	$page = $ref( 'page' );
	$call( 'date_product: product a', 'ApiProducts', 'date', array( $a, '2023-05-06 07:08:09', '2023-06-07 08:09:10' ) );
	$call( 'date_product: PAGE ID (not a product)', 'ApiProducts', 'date', array( $page, '2023-05-06 07:08:09', '2023-06-07 08:09:10' ) );
	$call( 'date_product: deleted product', 'ApiProducts', 'date', array( $ref( 'product_gone' ), '2023-05-06 07:08:09', '2023-06-07 08:09:10' ) );
	$call( 'dismiss_issue: PAGE ID (not a product)', 'ApiIssues', 'dismiss', array( $page, 'broken', $until ) );
	$call( 'import_clicks: PAGE ID (not a product)', 'ApiClicks', 'import', array( $page, 5 ) );
	$call( 'imported_clicks: PAGE ID', 'ApiClicks', 'imported', array( $page ) );
	$call( 'issue_dismissed_until: PAGE ID', 'ApiIssues', 'dismissed_until', array( $page, 'broken' ) );
	$call( 'trash_product: PAGE ID (not a product)', 'ApiProducts', 'trash', array( $page ) );
	$call( 'trash_product: deleted product', 'ApiProducts', 'trash', array( $ref( 'product_gone' ) ) );
	$call( 'trash_product: draft product', 'ApiProducts', 'trash', array( $ref( 'product_draft' ) ) );
	$call( 'trash_product: product g', 'ApiProducts', 'trash', array( $ref( 'product_g' ) ) );
	$call( 'fields: product g after trash', 'ApiProducts', 'fields', array( $ref( 'product_g' ) ) );

	$call( 'retire_product: product f to product a', 'ApiProducts', 'retire', array( $ref( 'product_f' ), $a ) );
	$call( 'address: retired product f', 'ApiAddresses', 'address', array( $ref( 'product_f' ) ) );
	$call( 'retire_product: product d to a DELETED product', 'ApiProducts', 'retire', array( $ref( 'product_d' ), $ref( 'product_gone' ) ) );
	$call( 'address: retired product d', 'ApiAddresses', 'address', array( $ref( 'product_d' ) ) );
	$call( 'retire_product: product e to 0', 'ApiProducts', 'retire', array( $ref( 'product_e' ), 0 ) );
	$call( 'address: retired product e', 'ApiAddresses', 'address', array( $ref( 'product_e' ) ) );
	$call( 'retire_product: product h to PAGE ID', 'ApiProducts', 'retire', array( $ref( 'product_h' ), $page ) );
	$call( 'retire_product: PAGE ID to product a', 'ApiProducts', 'retire', array( $page, $a ) );
	$call( 'retire_product: deleted product to a', 'ApiProducts', 'retire', array( $ref( 'product_gone' ), $a ) );
	$call( 'retire_product: product b to itself', 'ApiProducts', 'retire', array( $b, $b ) );

	// The page and the post must still be what they were: record their status.
	$page_status = get_post_status( $ids['page'] ?? 0 );
	$post_status = get_post_status( $ids['post'] ?? 0 );

	/*
	 * Api methods the adapters above do not reach, directly: none of the 58 is missing; version() is meta.
	 */
	$meta = array(
		'context'        => $context,
		'doing_cron'     => wp_doing_cron(),
		'current_user'   => get_current_user_id(),
		'user_1_exists'  => false !== get_user_by( 'id', 1 ),
		'affibloom'      => $api->version(),
		'php'            => PHP_VERSION,
		'calls'          => count( $calls ),
		'fixtures'       => array_keys( $ids ),
		'page_status'    => $page_status,
		'post_status'    => $post_status,
		'notes'          => $notes,
		'does_not_clean' => 'Restore the database export afterwards.',
	);

	restore_error_handler();

	$json = wp_json_encode(
		array(
			'meta'     => $meta,
			'calls'    => $calls,
			'warnings' => $warnings,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
	);
	file_put_contents( $out_path, $json . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI tool.
	WP_CLI::success( sprintf( '%d calls, %d warnings written to %s. Restore the database export now.', count( $calls ), count( $warnings ), $out_path ) );
}
