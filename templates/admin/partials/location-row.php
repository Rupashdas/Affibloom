<?php
/**
 * One place on the Locations tab (F12 L7; Lasso's link-display-row.php; Task 36B): Content (the host, left empty in a
 * group's nested rows), Link with Context and Type, both opening the preview (Task 36C), and Clicks.
 *
 * @package Affibloom
 * @var array{host: \Affibloom\Domain\LinkIndex\LocationHost, place: \Affibloom\Domain\LinkIndex\ProductLocation, nested: bool, clicks?: int} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_host  = $view['host'];
$affibloom_place = $view['place'];
?>
<tr class="affibloom-location<?php echo $view['nested'] ? ' affibloom-location--nested' : ''; ?>"
	<?php echo $view['nested'] ? 'data-location-of="' . esc_attr( (string) $affibloom_host->id ) . '" hidden' : ''; ?>>
	<td class="affibloom-col-content">
		<?php
		if ( ! $view['nested'] ) {
			$this->render( 'admin/partials/location-host', array( 'host' => $affibloom_host ) );
		}
		?>
	</td>
	<td class="affibloom-col-link">
		<?php // A post the user may not read has no preview and no context: its text is the post's. ?>
		<?php if ( $affibloom_host->readable ) : ?>
			<button type="button" class="affibloom-location__context<?php echo $affibloom_place->is_display() ? ' affibloom-location__context--code' : ''; ?>" data-location-preview="<?php echo esc_attr( (string) $affibloom_place->id ); ?>"
				title="<?php echo esc_attr( $affibloom_place->context() ); ?>"><?php echo esc_html( $affibloom_place->context() ); ?></button>
		<?php endif; ?>
	</td>
	<td class="affibloom-col-type">
	<?php
	$this->render(
		'admin/partials/location-type',
		array(
			'place'   => $affibloom_place,
			'preview' => $affibloom_host->readable,
		)
	);
	?>
	</td>
	<?php // Clicks in the last 30 days (L11, D25; Task 34C). ?>
	<td class="affibloom-col-clicks"><?php echo esc_html( number_format_i18n( $view['clicks'] ?? 0 ) ); ?></td>
</tr>
