<?php
/**
 * The list's footer, as Lasso's (admin/views/dashboard/dashboard.php, lasso-dashboard-pager): the page-size
 * select and the "1-10 of 263" range on the left, the page links on the right. The select is a form, so the
 * screen needs no JavaScript; without JavaScript its Apply button submits it, with the list's other arguments.
 *
 * @package Affibloom
 * @var array{products: \Affibloom\Domain\Product\ProductPage, term: string, url: string, args: array<string, string>} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Application\Products\ProductService;

$affibloom_products = $view['products'];
$affibloom_links    = paginate_links(
	array(
		// The list's own address (DashboardUrl), never the current request's: inside the REST route of Task 13D that
		// would be the API's.
		'base'      => add_query_arg( 'paged', '%#%', $view['url'] ),
		'format'    => '',
		'current'   => $affibloom_products->current(),
		'total'     => $affibloom_products->pages(),
		'end_size'  => 2,
		'mid_size'  => 1,
		'prev_text' => '<span class="screen-reader-text">' . esc_html__( 'Previous page', 'affibloom' ) . '</span>',
		'next_text' => '<span class="screen-reader-text">' . esc_html__( 'Next page', 'affibloom' ) . '</span>',
	)
);
?>
<div class="affibloom-pager">
	<form class="affibloom-pager__size" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<?php
		$this->render(
			'admin/partials/list-args',
			array(
				'args'   => $view['args'],
				'except' => array( 'per_page' ),
			)
		);
		?>
		<label class="screen-reader-text" for="affibloom-per-page"><?php esc_html_e( 'Links per page', 'affibloom' ); ?></label>
		<select id="affibloom-per-page" class="affibloom-select" name="per_page">
			<?php foreach ( ProductService::PER_PAGE_OPTIONS as $affibloom_option ) : ?>
				<option value="<?php echo esc_attr( (string) $affibloom_option ); ?>" <?php selected( $affibloom_option, $affibloom_products->per_page ); ?>>
					<?php echo esc_html( number_format_i18n( $affibloom_option ) ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<noscript>
			<button type="submit" class="affibloom-button affibloom-button--secondary"><?php esc_html_e( 'Apply', 'affibloom' ); ?></button>
		</noscript>
		<span class="affibloom-pager__per-page"><?php esc_html_e( 'per page', 'affibloom' ); ?></span>
		<span class="affibloom-pager__sep" aria-hidden="true">·</span>
		<span class="affibloom-pager__range">
			<?php
			echo esc_html(
				0 === $affibloom_products->total
					/* translators: %s: the number of products, which is 0. */
					? sprintf( __( '%s of 0', 'affibloom' ), number_format_i18n( 0 ) )
					: sprintf(
						/* translators: 1: first product shown, 2: last product shown, 3: products in the whole list. */
						__( '%1$s-%2$s of %3$s', 'affibloom' ),
						number_format_i18n( $affibloom_products->first() ),
						number_format_i18n( $affibloom_products->last() ),
						number_format_i18n( $affibloom_products->total )
					)
			);
			?>
		</span>
	</form>
	<?php if ( $affibloom_links ) : ?>
		<nav class="affibloom-pagination" aria-label="<?php esc_attr_e( 'Products', 'affibloom' ); ?>">
			<?php echo wp_kses_post( $affibloom_links ); ?>
		</nav>
	<?php endif; ?>
</div>
