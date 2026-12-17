<?php
/**
 * A product as an agent reads it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Products;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Products\TrackingOffer;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Application\Variants\VariantUrls;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\LinkHealth\LinkIssueRepository;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\PublicLinks;
use Affibloom\Interface\ShortcodeText;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Everything the product page knows about a product, as plain data (Phase A, Task AG7): the REST fields, and beside them
 * its custom-field rows, variants, link-health bars, stored Amazon data, clicks, places and shortcodes. It lives in
 * Interface because it reads the public link and the shortcode text, like the preview builders. It only reads: no job
 * is woken and no request goes out. The time is given, so a test can fix it.
 */
final class ProductView {

	/**
	 * Builds the view.
	 *
	 * @param PublicLinks         $links    The public link.
	 * @param FieldsService       $fields   The product's field rows.
	 * @param GroupService        $groups   The product's groups.
	 * @param VariantService      $variants Its variants.
	 * @param LinkIssueQuery      $issues   The page's bars.
	 * @param AmazonDataService   $amazon   The stored Amazon row.
	 * @param ClickReport         $clicks   Its clicks.
	 * @param LocationCounts      $counts   The posts that use it.
	 * @param SettingsRepository  $settings The site's tracking ID.
	 * @param LinkIssueRepository $rows    Its link-health row.
	 * @param ProductRepository   $library  Its domain.
	 */
	public function __construct(
		private PublicLinks $links,
		private FieldsService $fields,
		private GroupService $groups,
		private VariantService $variants,
		private LinkIssueQuery $issues,
		private AmazonDataService $amazon,
		private ClickReport $clicks,
		private LocationCounts $counts,
		private SettingsRepository $settings,
		private LinkIssueRepository $rows,
		private ProductRepository $library,
	) {}

	/**
	 * Every field as stored, as REST answers it (the product's `public_link` and `groups` last); without links the
	 * public link is the destination.
	 *
	 * @param Product          $product A saved product.
	 * @param list<Group>      $groups  The groups it is in (F23).
	 * @param PublicLinks|null $links   The public link (F24, Task CL3).
	 * @return array<string, mixed>
	 */
	public static function fields( Product $product, array $groups, ?PublicLinks $links ): array {
		return array(
			'id'                   => (int) $product->id,
			'name'                 => $product->name,
			'url'                  => $product->url->value(),
			'type'                 => $product->type->value,
			'asin'                 => $product->asin,
			'button_text'          => $product->button_text,
			'new_tab'              => $product->new_tab,
			'nofollow'             => $product->nofollow,
			'buttons'              => $product->buttons->to_array(),
			'primary_position'     => $product->buttons->main_position(),
			'theme'                => null === $product->theme ? '' : $product->theme->name(),
			'image_url'            => $product->image_url,
			'image_id'             => $product->image_id,
			'badge'                => $product->badge,
			'price'                => $product->price,
			'show_price'           => $product->show_price,
			'show_features'        => $product->show_features,
			'description'          => $product->description,
			'disclosure'           => $product->disclosure,
			'sponsored'            => $product->sponsored,
			'show_disclosure'      => $product->show_disclosure,
			'prime'                => $product->prime,
			'slug'                 => $product->slug,
			'cloak'                => $product->cloak,
			'detect_opportunities' => $product->detect_opportunities,
			'public_link'          => null === $links ? $product->url->value() : $links->for( $product ),
			'groups'               => array_map(
				static fn( Group $group ): array => array(
					'id'   => $group->id,
					'name' => $group->name,
				),
				$groups
			),
		);
	}

	/**
	 * The whole product.
	 *
	 * @param Product $product A published product.
	 * @param int     $now     Now, as a Unix time.
	 * @return array<string, mixed>
	 */
	public function of( Product $product, int $now ): array {
		$id        = (int) $product->id;
		$amazon    = ProductType::Amazon === $product->type ? $this->amazon->stored( $product ) : null;
		$groups    = $this->groups->for_products( array( $id ) )[ $id ] ?? array();
		$notices   = $this->issues->notices( $id, ProductType::Amazon === $product->type );
		$field_row = $this->fields->fields( $id );

		return self::fields( $product, $groups, $this->links ) + array(
			'domain'          => $this->library->domain( $id ),
			'old_slugs'       => $product->old_slugs,
			'field_rows'      => null === $field_row ? array() : $field_row->to_array(),
			'variants'        => VariantUrls::rows( $product, $this->variants->list( $product ), home_url() ),
			'issue'           => $notices + array(
				'record'          => self::issue_row( $this->rows->get( $id ) ),
				'dismissed_until' => array(
					'broken'       => $this->issues->dismissed_until( $id, AlertDismissals::BROKEN ),
					'out_of_stock' => $this->issues->dismissed_until( $id, AlertDismissals::OUT_OF_STOCK ),
				),
			),
			'amazon'          => null === $amazon ? null : self::amazon_row( $amazon ),
			'clicks_30d'      => $this->clicks->totals_for( array( $id ), $now )[ $id ] ?? 0,
			'locations_count' => $this->counts->of( array( $id ) )[ $id ] ?? 0,
			'tracking_offer'  => TrackingOffer::for( $product, $this->settings->get()->string( 'tracking_id' ) ),
			'shortcodes'      => array(
				'shortcode' => ShortcodeText::product( $id ),
				'block'     => ShortcodeText::block( $id ),
			),
		);
	}

	/**
	 * A link-health row as the extension API gives it, UTC times as text ('' for none); null for no row.
	 *
	 * @param LinkIssue|null $issue The row.
	 * @return array{issue_type: string, checked_url: string, detection_date: string, resolved: bool, resolved_at: string, last_checked_at: string}|null
	 */
	private static function issue_row( ?LinkIssue $issue ): ?array {
		if ( null === $issue ) {
			return null;
		}
		$text = static fn( ?DateTimeImmutable $time ): string => null === $time ? '' : $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		return array(
			'issue_type'      => $issue->issue_type,
			'checked_url'     => $issue->checked_url,
			'detection_date'  => $text( $issue->detection_date ),
			'resolved'        => $issue->resolved,
			'resolved_at'     => $text( $issue->resolved_at ),
			'last_checked_at' => $text( $issue->last_checked_at ),
		);
	}

	/**
	 * The stored Amazon row, without the links it was fetched through.
	 *
	 * @param AmazonProduct $row The row.
	 * @return array<string, mixed>
	 */
	private static function amazon_row( AmazonProduct $row ): array {
		return array(
			'asin'            => $row->asin,
			'country'         => $row->country,
			'name'            => $row->name,
			'price'           => $row->price,
			'currency'        => $row->currency,
			'image'           => $row->image,
			'out_of_stock'    => $row->out_of_stock,
			'savings_amount'  => $row->savings_amount,
			'savings_percent' => $row->savings_percent,
			'features'        => $row->features,
			'is_prime'        => $row->is_prime,
			'source'          => $row->source,
			'last_updated'    => $row->last_updated,
		);
	}
}
