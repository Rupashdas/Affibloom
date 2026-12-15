<?php
/**
 * One Link Opportunity (F22 R11, R12, D7; Task O1; Lasso's rows/link-opportunity-row.php): the URL (a new tab) with
 * Filter by URL and Open in New Window under it on hover or focus; the post to its editor with Filter by Content and
 * Open in New Window and Edit in post (N1-B); the Suggestion to the product's page with Filter by Link (not when the
 * list is already one product's); the Type icon, which opens the preview; the Monetize switch (R64, Task O10); the × asks "Dismiss This Opportunity" (R44, Task O7). On the product page's tab the filter links are left
 * out (R35).
 *
 * @package Affibloom
 * @var array{opportunity: \Affibloom\Domain\Opportunity\Opportunity, filtered: bool, product_page?: bool} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Interface\Admin\OpportunitiesScreen;
use Affibloom\Interface\Admin\ProductScreen;

$affibloom_opportunity = $view['opportunity'];
$affibloom_edit        = (string) get_edit_post_link( $affibloom_opportunity->host_id, 'raw' );
$affibloom_host_title  = '' !== $affibloom_opportunity->host_title ? $affibloom_opportunity->host_title : __( '(no title)', 'affibloom' );
/* translators: %s: the link's address. */
$affibloom_dismiss_label = sprintf( __( 'Dismiss %s', 'affibloom' ), $affibloom_opportunity->place->url );
?>
<tr data-location-id="<?php echo esc_attr( (string) $affibloom_opportunity->place->id ); ?>">
	<td class="affibloom-col-url">
		<a class="affibloom-opportunity__main" href="<?php echo esc_url( $affibloom_opportunity->place->url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php echo esc_attr( $affibloom_opportunity->place->url ); ?>"><?php echo esc_html( $affibloom_opportunity->place->url ); ?></a>
		<span class="affibloom-opportunity__actions">
			<?php if ( ! ( $view['product_page'] ?? false ) ) : ?>
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( OpportunitiesScreen::url( new OpportunityQuery( '', '', '', 1, 0, OpportunityQuery::DOMAIN_LINKS ), 1, $affibloom_opportunity->domain ) ); ?>"><?php esc_html_e( 'Filter by URL', 'affibloom' ); ?></a>
			<?php endif; ?>
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( $affibloom_opportunity->place->url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in New Window', 'affibloom' ); ?></a>
		</span>
	</td>
	<td class="affibloom-col-content">
		<?php if ( '' !== $affibloom_edit ) : ?>
			<a class="affibloom-opportunity__main" href="<?php echo esc_url( $affibloom_edit ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $affibloom_host_title ); ?></a>
		<?php else : ?>
			<span class="affibloom-opportunity__main"><?php echo esc_html( $affibloom_host_title ); ?></span>
		<?php endif; ?>
		<span class="affibloom-opportunity__actions">
			<?php if ( ! ( $view['product_page'] ?? false ) ) : ?>
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( OpportunitiesScreen::url( new OpportunityQuery( '', '', '', 1, 0, OpportunityQuery::POST_LINKS ), 1, '', null, $affibloom_opportunity->host_id ) ); ?>"><?php esc_html_e( 'Filter by Content', 'affibloom' ); ?></a>
			<?php endif; ?>
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( $affibloom_opportunity->host_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in New Window', 'affibloom' ); ?></a>
			<?php $affibloom_in_post = OpportunitiesScreen::edit_in_post_url( $affibloom_opportunity->host_id, (int) $affibloom_opportunity->place->id ); ?>
			<?php if ( '' !== $affibloom_in_post ) : ?>
				<a class="affibloom-opportunity__action" href="<?php echo esc_url( $affibloom_in_post ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Edit in post', 'affibloom' ); ?></a>
			<?php endif; ?>
		</span>
	</td>
	<td class="affibloom-col-suggestion">
		<a class="affibloom-opportunity__main" href="<?php echo esc_url( ProductScreen::url( $affibloom_opportunity->product_id ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $affibloom_opportunity->product_name ); ?></a>
		<?php if ( ! $view['filtered'] && ! ( $view['product_page'] ?? false ) ) : ?>
			<span class="affibloom-opportunity__actions">
				<a class="affibloom-opportunity__action" href="<?php echo esc_url( OpportunitiesScreen::url( new OpportunityQuery( '', '', '', 1, $affibloom_opportunity->product_id ) ) ); ?>"><?php esc_html_e( 'Filter by Link', 'affibloom' ); ?></a>
			</span>
		<?php endif; ?>
	</td>
	<td class="affibloom-col-type"><?php $this->render( 'admin/partials/location-type', array( 'place' => $affibloom_opportunity->place ) ); ?></td>
	<td class="affibloom-col-monetize">
		<?php
		$this->render(
			'admin/partials/monetize-switch',
			array(
				'row'   => $affibloom_opportunity->place->id,
				'url'   => $affibloom_opportunity->place->url,
				'state' => 'off',
			)
		);
		?>
	</td>
	<td class="affibloom-col-dismiss">
		<button type="button" class="affibloom-icon-button" data-affibloom-open="affibloom-dismiss-opportunity"
			data-dismiss-opportunity="<?php echo esc_attr( (string) $affibloom_opportunity->place->id ); ?>"
			aria-label="<?php echo esc_attr( $affibloom_dismiss_label ); ?>" title="<?php esc_attr_e( 'Dismiss', 'affibloom' ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'close' ) ); ?>
		</button>
	</td>
</tr>
