<?php
/**
 * DB Status (F37 R9-R11, D4, AC5; Task TL4): a hidden Settings page, reached by its address only.
 * A button that checks and repairs the tables; once pressed, every Affibloom table (all of them)
 * with what creating or updating it did.
 *
 * @package Affibloom
 * @var array{tabs: list<string>, rows: list<array{name: string, output: list<string>}>} $view
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap affibloom-admin">
	<?php $this->render( 'admin/partials/header' ); ?>

	<div class="affibloom-page">
		<?php
		$this->render(
			'admin/partials/settings-band',
			array(
				'tab'      => '',
				'tabs'     => $view['tabs'],
				'title'    => __( 'DB Status', 'affibloom' ),
				'subtitle' => __( "Check Affibloom's tables and bring them up to date.", 'affibloom' ),
			)
		);
		?>

		<div class="affibloom-page__body">
			<form method="post">
				<?php wp_nonce_field( \Affibloom\Interface\Admin\DbStatusScreen::ACTION ); ?>
				<button type="submit" class="affibloom-button affibloom-button--primary" name="<?php echo esc_attr( \Affibloom\Interface\Admin\DbStatusScreen::ACTION ); ?>" value="1"><?php esc_html_e( 'Check and repair tables', 'affibloom' ); ?></button>
			</form>
			<?php if ( array() !== $view['rows'] ) : ?>
			<div class="affibloom-card affibloom-card--list">
				<table class="affibloom-table affibloom-db-status">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Table Name', 'affibloom' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Output', 'affibloom' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $view['rows'] as $affibloom_row ) : ?>
							<tr>
								<td class="affibloom-db-status__name"><code><?php echo esc_html( $affibloom_row['name'] ); ?></code></td>
								<td class="affibloom-db-status__output">
									<?php foreach ( $affibloom_row['output'] as $affibloom_line ) : ?>
										<div><?php echo esc_html( $affibloom_line ); ?></div>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</div>
	</div>

	<?php $this->render( 'admin/partials/footer' ); ?>
</div>
