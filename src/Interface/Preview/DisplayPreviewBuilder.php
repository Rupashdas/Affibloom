<?php
/**
 * The Display preview's drawing: the sample box, grid or list with unsaved Display values.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\BoxView;
use Affibloom\Application\Box\GridView;
use Affibloom\Application\Box\ListView;
use Affibloom\Application\Display\DisplayPresentation;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Display\PreviewProduct;
use Affibloom\Domain\Box\ElementVisibility;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Display\Elements;
use Affibloom\Domain\Display\ListBullets;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Interface\IconStyles;

/**
 * Settings -> Display's preview (F5 R94-R97, D11; F16 AC2; Phase A Task AG23): the sample box drawn with unsaved Display
 * values, advanced rendering forced on (R96), as HTML with the stylesheets and the `:root` block its frame needs. It is
 * the one drawing behind the `POST /display-preview` route and the `preview-display` ability. Nothing is saved and no
 * state is swapped: the unsaved values live in copies (DisplaySettings and Settings are immutable), so the site's own
 * settings are the same before and after, and no real product is read (the samples are Lasso's, drawn from the plugin).
 * Grid and List draw Lasso's samples as the site's grid and list (R95).
 */
final class DisplayPreviewBuilder {

	/**
	 * Builds the preview.
	 *
	 * @param DisplaySettingsService $display  The Display settings.
	 * @param SettingsRepository     $settings The site's settings.
	 * @param BoxBuilder             $builder  The box engine.
	 * @param BoxHtml                $html     The box's printer.
	 * @param BoxAssets              $assets   The box's stylesheets.
	 * @param string                 $images   The folder of the samples' pictures, ending in `/`.
	 * @param IconStyles             $icons    The site's icon CSS.
	 * @param DisplayHtml            $displays The group displays' printer, for the Grid and List previews.
	 */
	public function __construct(
		private readonly DisplaySettingsService $display,
		private readonly SettingsRepository $settings,
		private readonly BoxBuilder $builder,
		private readonly BoxHtml $html,
		private readonly BoxAssets $assets,
		private readonly string $images,
		private readonly IconStyles $icons,
		private readonly DisplayHtml $displays,
	) {}

	/**
	 * The preview.
	 *
	 * @param DisplayType          $type                  The display type being edited.
	 * @param array<string, mixed> $display               The form's Display values for that type, as DisplaySettingsService::preview() takes them.
	 * @param array<string, mixed> $settings              The form's unsaved Disclosure values (`disclosure_text`, `show_disclosure_grid`).
	 * @param bool                 $missing_switch_is_off Whether a switch the values leave out is off (the screen's form: an unticked box posts
	 *                                                    nothing) or keeps the saved value (an agent names only what it changes).
	 * @return array{html: string, styles: list<string>, script: string, root: string}
	 */
	public function build( DisplayType $type, array $display, array $settings, bool $missing_switch_is_off ): array {
		$saved = $this->display->preview( $type, $missing_switch_is_off ? $display : $this->kept( $type, $display ) );

		// The edited type's settings, advanced rendering forced on (R96): Grid as a grid, List as a list, Single one box.
		$config  = $saved->config( $type );
		$preview = $saved->with_config( DisplayType::single(), $config )->with_advanced( true );
		if ( $type->is( DisplayType::grid() ) ) {
			$html = $this->grid( $saved->with_advanced( true ), $this->unsaved( $settings, $missing_switch_is_off ) );
		} elseif ( $type->is( DisplayType::list() ) ) {
			$html = $this->list( $saved->with_advanced( true ) );
		} else {
			$html = $this->html->render(
				$this->builder->build(
					PreviewProduct::product( $this->images ),
					$preview,
					$this->settings->get(),
					PreviewProduct::overrides( $config->theme()->name(), false )
				)
			);
		}

		// The frame's stylesheets and script are the shared ones; the `:root` block is this preview's own (the edited type's values).
		$frame = PreviewFrame::of( $this->assets, $this->icons, true );

		return array(
			'html'   => $html,
			'styles' => $frame['styles'],
			'script' => $frame['script'],
			'root'   => BoxAssets::head_style( DisplayPresentation::root( $config, $preview->columns(), true ), $this->settings->get()->string( 'custom_css' ) ) . "\n" . $this->icons->preview_css(),
		);
	}

	/**
	 * The form values with the saved ones filled in where the values say nothing, so a switch left out stays as saved: the
	 * elements named keep their say and the others keep what is saved, and a phone layout is replaced only when given.
	 *
	 * @param DisplayType          $type    The display type being edited.
	 * @param array<string, mixed> $display The values.
	 * @return array<string, mixed>
	 */
	private function kept( DisplayType $type, array $display ): array {
		unset( $display['elements_present'] );
		if ( isset( $display['elements'] ) && is_array( $display['elements'] ) ) {
			$saved  = $this->display->current()->config( $type )->elements();
			$ticked = array();
			foreach ( Elements::KEYS as $key ) {
				$ticked[ $key ] = array_key_exists( $key, $display['elements'] ) ? ! empty( $display['elements'][ $key ] ) : $saved->visible( $key );
			}
			$display['elements']         = $ticked;
			$display['elements_present'] = true;
		}
		if ( isset( $display['layout'] ) && is_array( $display['layout'] ) ) {
			unset( $display['layout']['phone_present'] );
			if ( isset( $display['layout']['phone'] ) && is_array( $display['layout']['phone'] ) ) {
				$display['layout']['phone_present'] = true;
			}
		}

		return $display;
	}

	/**
	 * The Grid preview (R95; Lasso's Html_Helper::render_view_by_display_type): one sample per column (at most 3) as the
	 * grid's cards in the Grid settings, in the site's grid wrapper, then the grid's one disclosure, as a group's grid
	 * prints them (ShortcodeRenderer::grid).
	 *
	 * @param DisplaySettings $display  The unsaved Display settings, advanced rendering on.
	 * @param Settings        $settings The site's settings with the screen's unsaved Disclosure values.
	 */
	private function grid( DisplaySettings $display, Settings $settings ): string {
		$cards = array_map(
			static fn( BoxView $card ): BoxView => $card->as_card(),
			$this->samples( $display, $settings, DisplayType::grid(), PreviewProduct::in_grid( $display->columns() ) )
		);
		$shows = $settings->bool( 'show_disclosure_grid' );
		$text  = $settings->string( 'disclosure_text' );

		return $this->displays->grid(
			new GridView(
				anchor: 'affibloom-preview-grid',
				classes: 'affibloom-grid-wrap affibloom-advanced',
				wrapper: DisplayPresentation::wrapper( $display->config( DisplayType::grid() ), $display->columns(), $shows, self::hidden( $display, DisplayType::grid() ) ),
				cards: $cards,
				disclosure: $shows && '' !== trim( $text ) ? $text : null,
			)
		);
	}

	/**
	 * The List preview (R95; Lasso's Html_Helper::render_view_by_display_type): the three samples as list cards in the
	 * List settings, in Lasso's numbered list, each with its own disclosure, as a group's list prints them
	 * (ShortcodeRenderer::list).
	 *
	 * @param DisplaySettings $display The unsaved Display settings, advanced rendering on.
	 */
	private function list( DisplaySettings $display ): string {
		$bullets = ListBullets::of( '' );

		return $this->displays->list(
			new ListView(
				anchor: 'affibloom-preview-list',
				tag: $bullets->tag,
				classes: $bullets->classes . ' affibloom-advanced',
				wrapper: DisplayPresentation::wrapper( $display->config( DisplayType::list() ), $display->columns(), true, self::hidden( $display, DisplayType::list() ) ),
				cards: $this->samples( $display, $this->settings->get(), DisplayType::list(), PreviewProduct::in_list() ),
			)
		);
	}

	/**
	 * The first `$count` samples, each built in a display type's settings, as a group's cards are.
	 *
	 * @param DisplaySettings $display  The unsaved Display settings, advanced rendering on.
	 * @param Settings        $settings The site's settings.
	 * @param DisplayType     $type     Grid or List.
	 * @param int             $count    How many samples.
	 * @return list<BoxView>
	 */
	private function samples( DisplaySettings $display, Settings $settings, DisplayType $type, int $count ): array {
		$theme = $display->config( $type )->theme()->name();
		$grid  = $type->is( DisplayType::grid() );

		$cards = array();
		for ( $sample = 0; $sample < $count; $sample++ ) {
			$cards[] = $this->builder->build(
				PreviewProduct::product( $this->images, $sample ),
				$display,
				$settings,
				PreviewProduct::overrides( $theme, $grid, $sample ),
				0,
				null,
				null,
				$type
			);
		}

		return $cards;
	}

	/**
	 * The elements a group's wrapper hides (F30 R16, R22): the type's switches and the sample's hides, without the price
	 * flag, which each card carries.
	 *
	 * @param DisplaySettings $display The Display settings.
	 * @param DisplayType     $type    Grid or List.
	 * @return list<string>
	 */
	private static function hidden( DisplaySettings $display, DisplayType $type ): array {
		$config    = $display->config( $type );
		$overrides = PreviewProduct::overrides( $config->theme()->name(), $type->is( DisplayType::grid() ) );

		return array_values( array_diff( ElementVisibility::of( $config->elements(), $overrides )->hidden(), array( 'price' ) ) );
	}

	/**
	 * The site's settings with the screen's unsaved Disclosure text and Disclosure in Grids, which the whole form posts
	 * as `settings[…]`, so the grid's disclosure follows them as Lasso's does. The screen posts nothing for an unticked
	 * switch and sends no text when it is not on that tab, so there the switch is read only with the text and a missing
	 * one is off; the other way each value changes only what it names.
	 *
	 * @param array<string, mixed> $posted                The unsaved values.
	 * @param bool                 $missing_switch_is_off Whether a switch left out is off.
	 */
	private function unsaved( array $posted, bool $missing_switch_is_off ): Settings {
		$settings = $this->settings->get();
		$changes  = array();
		if ( isset( $posted['disclosure_text'] ) && is_string( $posted['disclosure_text'] ) ) {
			$changes['disclosure_text'] = sanitize_textarea_field( $posted['disclosure_text'] );
			if ( $missing_switch_is_off ) {
				$changes['show_disclosure_grid'] = ! empty( $posted['show_disclosure_grid'] );
			}
		}
		if ( ! $missing_switch_is_off && array_key_exists( 'show_disclosure_grid', $posted ) ) {
			$changes['show_disclosure_grid'] = ! empty( $posted['show_disclosure_grid'] );
		}

		return array() === $changes ? $settings : $settings->with( $changes );
	}
}
