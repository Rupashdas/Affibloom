<?php
/**
 * The DB Status page (Task TL4).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Admin;

use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Shell\TableSetup;
use Affibloom\Interface\Template;

/**
 * The DB Status page (F37 R9-R11, D4, AC5; Task TL4): `admin.php?page=affibloom-db-status`, hidden, in the Settings
 * band with no tab current. Its "Check and repair tables" button (a nonce-checked POST; opening the page changes
 * nothing) creates or brings up to date every Affibloom table, and lists each
 * with what happened: "Table already exists." or dbDelta's lines.
 */
final class DbStatusScreen {

	/** The page's slug. */
	public const SLUG = 'affibloom-db-status';

	/** The repair's nonce action, and the button's name. */
	public const ACTION = 'affibloom_repair_tables';

	/**
	 * Builds the screen.
	 *
	 * @param Template        $template The templates.
	 * @param SettingsService $settings The settings, for the band's tabs.
	 * @param TableSetup      $setup    The tables, repaired when the button is pressed.
	 */
	public function __construct( private Template $template, private SettingsService $settings, private TableSetup $setup ) {}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		$rows = array();
		if ( isset( $_POST[ self::ACTION ] ) && current_user_can( Capabilities::SETTINGS ) ) {
			check_admin_referer( self::ACTION );
			foreach ( $this->setup->repair() as $table ) {
				$rows[] = array(
					'name'   => $table['table'],
					'output' => TableSetup::UNCHANGED === $table['result'] ? array( __( 'Table already exists.', 'affibloom' ) ) : $table['lines'],
				);
			}
		}

		$this->template->render(
			'admin/db-status',
			array(
				'tabs' => $this->settings->tabs(),
				'rows' => $rows,
			)
		);
	}
}
