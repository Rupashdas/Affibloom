<?php
/**
 * A screen's section tabs under its title (Settings, a product, a group, a field): a segmented control whose current
 * tab is marked with aria-current. A count shows when it is not 0, or always with `show_zero` (a product's Variants, as
 * Lasso's badge, F27 R4).
 * Extracted from the four screens' bands by Task MD3 (page-head.php renders it).
 *
 * @package Affibloom
 * @var array{label: string, items: list<array{label: string, url: string, current?: bool, count?: int, show_zero?: bool, key?: string}>} $view
 */

defined( 'ABSPATH' ) || exit;
?>
<nav class="affibloom-tabs" aria-label="<?php echo esc_attr( $view['label'] ); ?>">
	<?php foreach ( $view['items'] as $affibloom_tab_item ) : ?>
		<?php $affibloom_tab_current = ! empty( $affibloom_tab_item['current'] ); ?>
		<a class="affibloom-tabs__tab<?php echo $affibloom_tab_current ? ' is-active' : ''; ?>" href="<?php echo esc_url( $affibloom_tab_item['url'] ); ?>"<?php echo $affibloom_tab_current ? ' aria-current="page"' : ''; ?>>
			<?php echo esc_html( $affibloom_tab_item['label'] ); ?>
			<?php if ( ! empty( $affibloom_tab_item['count'] ) || ( isset( $affibloom_tab_item['count'] ) && ! empty( $affibloom_tab_item['show_zero'] ) ) ) : ?>
				<span class="affibloom-tabs__count"<?php echo isset( $affibloom_tab_item['key'] ) ? ' data-tab-count="' . esc_attr( $affibloom_tab_item['key'] ) . '"' : ''; ?>><?php echo esc_html( number_format_i18n( $affibloom_tab_item['count'] ) ); ?></span>
			<?php endif; ?>
		</a>
	<?php endforeach; ?>
</nav>
