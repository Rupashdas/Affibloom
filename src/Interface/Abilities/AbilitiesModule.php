<?php
/**
 * Registers Affibloom's abilities with WordPress.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Module;
use Closure;

/**
 * Registers the catalog's categories and abilities with WordPress's Abilities API (Phase A design 4.1; Task AG2), which
 * REST, WP-CLI and any MCP connector then expose. WordPress before the API exists registers nothing.
 */
final class AbilitiesModule implements Module {

	/**
	 * Whether the Abilities API exists.
	 *
	 * @var Closure(): bool
	 */
	private Closure $available;

	/**
	 * Builds the module.
	 *
	 * @param Catalog              $catalog   Every ability.
	 * @param Runner               $runner    Wraps each ability's closures.
	 * @param Closure(): bool|null $available Defaults to whether `wp_register_ability` exists.
	 */
	public function __construct( private Catalog $catalog, private Runner $runner, ?Closure $available = null ) {
		$this->available = $available ?? static fn(): bool => function_exists( 'wp_register_ability' );
	}

	/**
	 * Hooks the registrations.
	 */
	public function register(): void {
		if ( ! ( $this->available )() ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', $this->register_categories( ... ) );
		add_action( 'wp_abilities_api_init', $this->register_abilities( ... ) );
	}

	/**
	 * Registers each category the abilities use.
	 */
	public function register_categories(): void {
		foreach ( $this->catalog->categories() as $category ) {
			wp_register_ability_category(
				$category->value,
				array(
					'label'       => $category->label(),
					'description' => $category->description(),
				)
			);
		}
	}

	/**
	 * The meta an ability is registered with: public (WordPress 7.2's high-level flag, which connectors such as the MCP
	 * Adapter fall back to), shown in REST and public to every MCP connector, with its own `meta`
	 * merged over those defaults. Its annotations always come from its `Annotations` object, whatever `meta` says, so
	 * what a connector is told about an ability can never differ from what the Runner enforces.
	 *
	 * @param Ability $ability The ability.
	 * @return array<string, mixed>
	 */
	public static function meta( Ability $ability ): array {
		$meta                = array_replace_recursive(
			array(
				'public'       => true,
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			),
			$ability->meta
		);
		$meta['annotations'] = $ability->annotations->to_array();

		return $meta;
	}

	/**
	 * Registers each ability.
	 */
	public function register_abilities(): void {
		foreach ( $this->catalog->all() as $ability ) {
			wp_register_ability(
				$ability->name,
				array(
					'label'               => $ability->label,
					'description'         => $ability->description,
					'category'            => $ability->category->value,
					'input_schema'        => $ability->input_schema,
					'output_schema'       => $ability->output_schema,
					'execute_callback'    => $this->runner->execute( $ability ),
					'permission_callback' => $this->runner->permit( $ability ),
					'meta'                => self::meta( $ability ),
				)
			);
		}
	}
}
