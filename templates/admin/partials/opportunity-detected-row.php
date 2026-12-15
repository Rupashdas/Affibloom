<?php
/**
 * One detected link (F22 R21; Tasks O2, O4; Lasso's rows/domain-link-row.php): the URL (a new tab), the post to its
 * editor with Filter by Content and Open in New Window, the Link (its context, which opens the preview), the Type icon
 * and the Monetize switch (R64, Task O10: on when monetized here, on and disabled when tied by its own address), with
 * Edit in post (N1-B) among the post's actions.
 *
 * @package Affibloom
 * @var array{link: \Affibloom\Domain\Opportunity\DetectedLink} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\Opportunity\AmazonDomains;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Interface\Admin\OpportunitiesScreen;

$affibloom_detected   = $view['link'];
$affibloom_place      = $affibloom_detected->place;
$affibloom_edit       = (string) get_edit_post_link( $affibloom_detected->host_id, 'raw' );
$affibloom_host_title = '' !== $affibloom_detected->host_title ? $affibloom_detected->host_title : __( '(no title)', 'affibloom' );
?>
<tr data-location-id="<?php echo esc_attr( (string) $affibloom_place->id ); ?>">
	<td class="affibloom-col-url">
		<a class="affibloom-opportunity__main" href="<?php echo esc_url( $affibloom_place->url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php echo esc_attr( $affibloom_place->url ); ?>"><?php echo esc_html( $affibloom_place->url ); ?></a>
		<?php if ( $affibloom_detected->assigned > 0 ) : ?>
			<?php /* translators: %s: the product's name. */ ?>
			<span class="affibloom-opportunity__assigned"><?php echo esc_html( sprintf( __( 'Monetized with %s', 'affibloom' ), $affibloom_detected->assigned_name ) ); ?></span>
		<?php endif; ?>
	</td>
	<td class="affibloom-col-content">
		<?php if ( '' !== $affibloom_edit ) : ?>
			<a class="affibloom-opportunity__main" href="<?php echo esc_url( $affibloom_edit ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $affibloom_host_title ); ?></a>
		<?php else : ?>
			<span class="affibloom-opportunity__main"><?php echo esc_html( $affibloom_host_title ); ?></span>
		<?php endif; ?>
		<span class="affibloom-opportunity__actions">
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( OpportunitiesScreen::url( new OpportunityQuery( '', '', '', 1, 0, OpportunityQuery::POST_LINKS ), 1, '', null, $affibloom_detected->host_id ) ); ?>"><?php esc_html_e( 'Filter by Content', 'affibloom' ); ?></a>
			<a class="affibloom-opportunity__action" href="<?php echo esc_url( $affibloom_detected->host_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in New Window', 'affibloom' ); ?></a>
			<?php $affibloom_in_post = OpportunitiesScreen::edit_in_post_url( $affibloom_detected->host_id, (int) $affibloom_place->id ); ?>
			<?php if ( '' !== $affibloom_in_post ) : ?>
				<a class="affibloom-opportunity__action" href="<?php echo esc_url( $affibloom_in_post ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Edit in post', 'affibloom' ); ?></a>
			<?php endif; ?>
		</span>
	</td>
	<td class="affibloom-col-link">
		<button type="button" class="affibloom-location__context<?php echo $affibloom_place->is_display() ? ' affibloom-location__context--code' : ''; ?>" data-location-preview="<?php echo esc_attr( (string) $affibloom_place->id ); ?>"
			title="<?php echo esc_attr( $affibloom_place->context() ); ?>"><?php echo esc_html( $affibloom_place->context() ); ?></button>
	</td>
	<td class="affibloom-col-type"><?php $this->render( 'admin/partials/location-type', array( 'place' => $affibloom_place ) ); ?></td>
	<td class="affibloom-col-monetize">
		<?php
		$this->render(
			'admin/partials/monetize-switch',
			array(
				'row'    => $affibloom_place->id,
				'url'    => $affibloom_place->url,
				'state'  => $affibloom_detected->assigned > 0 ? 'on' : ( $affibloom_detected->tied ? 'content' : 'off' ),
				'amazon' => AmazonDomains::in_url( $affibloom_place->url ),
			)
		);
		?>
	</td>
</tr>
