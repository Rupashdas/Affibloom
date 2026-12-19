<?php
/**
 * Settings → General, Google Analytics (F9 R10-R14; Task 9F): the Tracking ID, and the three switches that depend on it
 * (Click Tracking needs an ID; Pageview and IP Anonymization need Click Tracking). The rules are the page script's
 * (general-settings.js) and the server's (SettingsService), so the form is right without either. What gets printed on
 * the site is Task C3's.
 *
 * @package Affibloom
 * @var array{settings: \Affibloom\Domain\Settings\Settings} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_settings = $view['settings'];
$affibloom_has_id   = '' !== $affibloom_settings->string( 'ga_tracking_id' );
$affibloom_clicks   = $affibloom_has_id && $affibloom_settings->bool( 'ga_click_tracking' );
?>
<div class="affibloom-card" id="affibloom-card-analytics" data-ga-card>
	<div class="affibloom-card__head">
		<h2 class="affibloom-card__title"><?php esc_html_e( 'Google Analytics', 'affibloom' ); ?></h2>
		<p class="affibloom-card__intro"><?php esc_html_e( 'Send click tracking data to Google Analytics.', 'affibloom' ); ?></p>
		<p class="affibloom-card__intro"><?php esc_html_e( 'Google\'s script loads only for visitors who accept statistics cookies. Your site needs a cookie banner that supports the WP Consent API, and the WP Consent API plugin; without them, Affibloom loads nothing from Google.', 'affibloom' ); ?></p>
	</div>
	<div class="affibloom-card__body affibloom-card__body--fields">
		<div class="affibloom-field">
			<span class="affibloom-field__label-row">
				<label class="affibloom-label" for="affibloom-setting-ga_tracking_id"><?php esc_html_e( 'Tracking ID or Property ID', 'affibloom' ); ?></label>
				<?php
				$this->render(
					'admin/partials/help',
					array(
						'id'    => 'affibloom-setting-ga_tracking_id-help',
						'text'  => __( 'Enter a Tracking ID (UA-) or a Product ID (G-). Or, enter them both and separate them with a comma. You can find them in Google Analytics > Admin > Property Settings.', 'affibloom' ),
						'label' => __( 'Tracking ID or Property ID', 'affibloom' ),
					)
				);
				?>
			</span>
			<input type="text" class="affibloom-input" id="affibloom-setting-ga_tracking_id" name="settings[ga_tracking_id]"
				value="<?php echo esc_attr( $affibloom_settings->string( 'ga_tracking_id' ) ); ?>" placeholder="<?php esc_attr_e( 'Tracking ID or Property ID', 'affibloom' ); ?>"
				autocomplete="off" spellcheck="false" data-ga-id>
			<p class="affibloom-field__warning" data-ga-warning role="alert" hidden><?php esc_html_e( 'Please Enter GA Tracking ID Before Enable Click Tracking', 'affibloom' ); ?></p>
		</div>

		<?php
		$affibloom_switches = array(
			'ga_click_tracking' => array( __( 'Click Tracking', 'affibloom' ), __( 'Enable to begin tracking product clicks in Google Analytics.', 'affibloom' ), ! $affibloom_has_id, 'click' ),
			'ga_pageview'       => array( __( 'Pageview', 'affibloom' ), __( 'If you have Google Analytics installed outside of Affibloom, keep this disabled.', 'affibloom' ), ! $affibloom_clicks, 'pageview' ),
			'ga_anonymize_ip'   => array( __( 'IP Anonymization', 'affibloom' ), __( "When enabled, we won't report visitors' IP addresses for GDPR compliance.", 'affibloom' ), ! $affibloom_clicks, 'anonymize' ),
		);
		foreach ( $affibloom_switches as $affibloom_key => [ $affibloom_label, $affibloom_help, $affibloom_off, $affibloom_ga_role ] ) {
			$this->render(
				'admin/partials/switch-row',
				array(
					'id'       => 'affibloom-setting-' . $affibloom_key,
					'name'     => 'settings[' . $affibloom_key . ']',
					'label'    => $affibloom_label,
					'checked'  => $affibloom_settings->bool( $affibloom_key ) && ! $affibloom_off,
					'help'     => $affibloom_help,
					'disabled' => $affibloom_off,
					'data'     => array( 'ga' => $affibloom_ga_role ),
				)
			);
		}
		?>
	</div>
</div>
