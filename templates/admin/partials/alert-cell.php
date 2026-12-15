<?php
/**
 * A Dashboard row's Alert cell (F11 R22, D13; Lasso's url-row.php 112-158; Task 31A), in Affibloom's look: the red
 * unlink "Broken since {date}" and the orange box "Out of stock since {date}" link to the product, with the days line
 * under them; the green tick "Link status checked. No alert issues detected."; the grey clock "Processing. Please
 * check back in 24 hours."; or nothing. Each icon carries its tooltip as visible-on-focus text, so the keyboard reaches
 * it too (the links are focusable; the tick and the clock take the focus as well). F22's green lightbulb (R54, Task O8)
 * "This URL has N possible opportunities." links to the product's Opportunities tab; it comes after a broken or
 * out-of-stock icon and before the tick or the clock, as in Lasso's row.
 *
 * @package Affibloom
 * @var array{alert?: \Affibloom\Domain\LinkHealth\AlertState|null, product_page: string, opportunities?: int} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Domain\LinkHealth\AlertState;

$affibloom_alert = $view['alert'] ?? null;
/* translators: %d: days since the issue was found, the first day counting as 1. */
$affibloom_days = null === $affibloom_alert ? '' : sprintf( _n( '%d day', '%d days', $affibloom_alert->days, 'affibloom' ), $affibloom_alert->days );
$affibloom_bulb = array(
	'count'        => $view['opportunities'] ?? 0,
	'product_page' => $view['product_page'],
);

switch ( $affibloom_alert?->kind ) {
	case AlertState::BROKEN:
	case AlertState::OUT_OF_STOCK:
		$affibloom_broken = AlertState::BROKEN === $affibloom_alert->kind;
		$affibloom_tip    = $affibloom_broken
			/* translators: %s: date, e.g. "Nov 16, 2026". */
			? sprintf( __( 'Broken since %s', 'affibloom' ), $affibloom_alert->since() )
			/* translators: %s: date, e.g. "Nov 16, 2026". */
			: sprintf( __( 'Out of stock since %s', 'affibloom' ), $affibloom_alert->since() );
		?>
		<a class="affibloom-alert affibloom-alert--<?php echo esc_attr( $affibloom_alert->kind ); ?>" href="<?php echo esc_url( $view['product_page'] ); ?>" data-tip="<?php echo esc_attr( $affibloom_tip ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => $affibloom_broken ? 'unlink' : 'box' ) ); ?>
			<span class="screen-reader-text"><?php echo esc_html( $affibloom_tip ); ?></span>
		</a>
		<?php $this->render( 'admin/partials/opportunity-bulb', $affibloom_bulb ); ?>
		<span class="affibloom-alert__days"><?php echo esc_html( $affibloom_days ); ?></span>
		<?php
		break;
	case AlertState::CHECKED:
		$this->render( 'admin/partials/opportunity-bulb', $affibloom_bulb );
		$affibloom_tip = __( 'Link status checked. No alert issues detected.', 'affibloom' );
		?>
		<span class="affibloom-alert affibloom-alert--checked" role="status" tabindex="0" data-tip="<?php echo esc_attr( $affibloom_tip ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'check' ) ); ?>
			<span class="screen-reader-text"><?php echo esc_html( $affibloom_tip ); ?></span>
		</span>
		<?php
		break;
	case AlertState::PENDING:
		$this->render( 'admin/partials/opportunity-bulb', $affibloom_bulb );
		$affibloom_tip = __( 'Processing. Please check back in 24 hours.', 'affibloom' );
		?>
		<span class="affibloom-alert affibloom-alert--pending" tabindex="0" data-tip="<?php echo esc_attr( $affibloom_tip ); ?>">
			<?php $this->render( 'admin/partials/icon', array( 'name' => 'clock' ) ); ?>
			<span class="screen-reader-text"><?php echo esc_html( $affibloom_tip ); ?></span>
		</span>
		<?php
		break;
	default:
		$this->render( 'admin/partials/opportunity-bulb', $affibloom_bulb );
}
