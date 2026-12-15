<?php
/**
 * Settings → General, the support view's cards (`&support=1`; F9 R55-R62, Task 9L): Keep Original URL, Cron, Cronjob
 * Manually and Optional Settings. They are maintenance settings that other features read (F18/F1, F11, F24, F28, C1);
 * the page marks that it showed them (`_support`) so a save from the ordinary view never switches them off. Segment
 * Analytics is Lasso's own cloud and is not built; Restrict Prefix and Disable AAWP Description were read by nothing
 * (removed 2026-11-25). Rebuild Database is in the Link Index card's support view (Task 35G).
 *
 * @package Affibloom
 * @var array{settings: \Affibloom\Domain\Settings\Settings} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_settings = $view['settings'];
$affibloom_optional = array(
	'process_limit'   => array( __( 'Processes Execute Limit', 'affibloom' ), __( 'When enabled, a background job waits in the queue while too many are running.', 'affibloom' ) ),
	'fontawesome_svg' => array( __( 'Font Awesome JS Render SVG', 'affibloom' ), __( 'Render Font Awesome icons as SVG on the front end.', 'affibloom' ) ),
);
?>
<input type="hidden" name="settings[_support]" value="1">

<div class="affibloom-card" id="affibloom-card-keep-original">
	<div class="affibloom-card__head">
		<h2 class="affibloom-card__title"><?php esc_html_e( 'Keep Original URL', 'affibloom' ); ?></h2>
		<p class="affibloom-card__intro"><?php esc_html_e( "We don't convert the affiliate URLs to destination URLs", 'affibloom' ); ?></p>
	</div>
	<div class="affibloom-card__body affibloom-card__body--fields">
		<div class="affibloom-field">
			<label class="affibloom-label" for="affibloom-setting-keep_original_domains"><?php esc_html_e( 'Domains', 'affibloom' ); ?></label>
			<textarea class="affibloom-input" id="affibloom-setting-keep_original_domains" name="settings[keep_original_domains]" rows="4"
				spellcheck="false" aria-describedby="affibloom-setting-keep_original_domains-hint"><?php echo esc_textarea( implode( "\n", $affibloom_settings->list( 'keep_original_domains' ) ) ); ?></textarea>
			<p class="affibloom-field__hint" id="affibloom-setting-keep_original_domains-hint"><?php esc_html_e( 'One domain a line. Example: domain.com, not https://domain.com/', 'affibloom' ); ?></p>
		</div>
	</div>
</div>

<div class="affibloom-card" id="affibloom-card-cron">
	<div class="affibloom-card__head">
		<h2 class="affibloom-card__title"><?php esc_html_e( 'Cron', 'affibloom' ); ?></h2>
	</div>
	<div class="affibloom-card__body affibloom-card__body--fields">
		<div class="affibloom-field">
			<label class="affibloom-label" for="affibloom-setting-cron_interval"><?php esc_html_e( 'Time interval (hours)', 'affibloom' ); ?></label>
			<input type="number" class="affibloom-input affibloom-input--number" id="affibloom-setting-cron_interval" name="settings[cron_interval]"
				value="<?php echo esc_attr( (string) $affibloom_settings->int( 'cron_interval' ) ); ?>" min="0" max="3" step="1">
		</div>
	</div>
</div>

<div class="affibloom-card" id="affibloom-card-manual-cron">
	<div class="affibloom-card__head">
		<h2 class="affibloom-card__title"><?php esc_html_e( 'Cronjob Manually', 'affibloom' ); ?></h2>
		<p class="affibloom-card__intro"><?php esc_html_e( 'Maximum Affibloom cronjob at a time.', 'affibloom' ); ?></p>
	</div>
	<div class="affibloom-card__body affibloom-card__body--fields">
		<div class="affibloom-field">
			<span class="affibloom-field__label-row">
				<label class="affibloom-label" for="affibloom-setting-manual_process_limit"><?php esc_html_e( 'Maximum cronjobs', 'affibloom' ); ?></label>
				<?php
				$this->render(
					'admin/partials/help',
					array(
						'id'    => 'affibloom-setting-manual_process_limit-help',
						'text'  => __( "This feature runs only when the system's cronjob does not work.", 'affibloom' ),
						'label' => __( 'Maximum cronjobs', 'affibloom' ),
					)
				);
				?>
			</span>
			<input type="number" class="affibloom-input affibloom-input--number" id="affibloom-setting-manual_process_limit" name="settings[manual_process_limit]"
				value="<?php echo esc_attr( (string) $affibloom_settings->int( 'manual_process_limit' ) ); ?>" min="1" max="3" step="1">
		</div>
	</div>
</div>

<div class="affibloom-card" id="affibloom-card-optional">
	<div class="affibloom-card__head">
		<h2 class="affibloom-card__title"><?php esc_html_e( 'Optional Settings', 'affibloom' ); ?></h2>
	</div>
	<div class="affibloom-card__body affibloom-card__body--fields">
		<?php
		foreach ( $affibloom_optional as $affibloom_key => [ $affibloom_label, $affibloom_help ] ) {
			$this->render(
				'admin/partials/switch-row',
				array(
					'id'      => 'affibloom-setting-' . $affibloom_key,
					'name'    => 'settings[' . $affibloom_key . ']',
					'label'   => $affibloom_label,
					'checked' => $affibloom_settings->bool( $affibloom_key ),
					'help'    => $affibloom_help,
				)
			);
		}
		?>
	</div>
</div>
