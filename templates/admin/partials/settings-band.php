<?php
/**
 * The Settings head: the page title, its subtitle (U10) and General / Display / Amazon as a segmented control under
 * them (Meadow, Task MD3; it was a gradient band, the name stays for its three callers).
 *
 * Shared by the Settings tabs and the Display screen (extracted on its second use).
 *
 * @package Affibloom
 * @var array{tab: string, tabs: list<string>, title?: string, subtitle?: string} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_labels = array(
	'general' => __( 'General', 'affibloom' ),
	'display' => __( 'Display', 'affibloom' ),
	'amazon'  => __( 'Amazon', 'affibloom' ),
);
$affibloom_items  = array();
foreach ( $view['tabs'] as $affibloom_tab_key ) {
	$affibloom_items[] = array(
		'label'   => $affibloom_labels[ $affibloom_tab_key ] ?? $affibloom_tab_key,
		'url'     => admin_url( 'admin.php?page=affibloom-settings&tab=' . $affibloom_tab_key ),
		'current' => $affibloom_tab_key === $view['tab'],
	);
}

$this->render(
	'admin/partials/page-head',
	array(
		// A hidden Settings page (Logs, DB Status: F37 R1, R9) gives its own title and subtitle, with no tab current.
		'title'    => $view['title'] ?? __( 'Settings', 'affibloom' ),
		'subtitle' => $view['subtitle'] ?? __( 'Defaults for new links, the product box and Amazon.', 'affibloom' ),
		'tabs'     => array(
			'label' => __( 'Settings sections', 'affibloom' ),
			'items' => $affibloom_items,
		),
	)
);
