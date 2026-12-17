<?php
/**
 * A host post on the Locations tab (F12 L7, AC26; Task 36B): its title to its editor (new tab), its status when it is
 * not published, a group row's "(N locations)" beside them, and its permalink. Shared by the single row and the group
 * row. A post the user may not read (LocationHost::$readable) is only the words "A post you cannot view": no title,
 * status, link or edit link.
 *
 * @package Affibloom
 * @var array{host: \Affibloom\Domain\LinkIndex\LocationHost, places?: int} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_host = $view['host'];
if ( ! $affibloom_host->readable ) {
	?>
	<span class="affibloom-location__title">
		<?php esc_html_e( 'A post you cannot view', 'affibloom' ); ?>
		<?php if ( isset( $view['places'] ) ) : ?>
			<span class="affibloom-location__places">
				<?php
				/* translators: %s: how many places in this post use the product. */
				echo esc_html( sprintf( _n( '(%s location)', '(%s locations)', $view['places'], 'affibloom' ), number_format_i18n( $view['places'] ) ) );
				?>
			</span>
		<?php endif; ?>
	</span>
	<?php
	return;
}
$affibloom_edit        = (string) get_edit_post_link( $affibloom_host->id, 'raw' );
$affibloom_host_title  = '' !== $affibloom_host->title ? $affibloom_host->title : __( '(no title)', 'affibloom' );
$affibloom_host_status = $affibloom_host->is_published() ? null : get_post_status_object( $affibloom_host->status );
?>
<span class="affibloom-location__title">
	<?php if ( '' !== $affibloom_edit ) : ?>
		<a href="<?php echo esc_url( $affibloom_edit ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $affibloom_host_title ); ?></a>
	<?php else : ?>
		<?php echo esc_html( $affibloom_host_title ); ?>
	<?php endif; ?>
	<?php if ( ! $affibloom_host->is_published() ) : ?>
		<span class="affibloom-location__status"><?php echo esc_html( null !== $affibloom_host_status ? (string) $affibloom_host_status->label : $affibloom_host->status ); ?></span>
	<?php endif; ?>
	<?php if ( isset( $view['places'] ) ) : ?>
		<span class="affibloom-location__places">
			<?php
			/* translators: %s: how many places in this post use the product. */
			echo esc_html( sprintf( _n( '(%s location)', '(%s locations)', $view['places'], 'affibloom' ), number_format_i18n( $view['places'] ) ) );
			?>
		</span>
	<?php endif; ?>
</span>
<a class="affibloom-location__permalink" href="<?php echo esc_url( $affibloom_host->url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $affibloom_host->url ); ?></a>
