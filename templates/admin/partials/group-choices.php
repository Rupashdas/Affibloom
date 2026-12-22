<?php
/**
 * The site's groups as JSON, printed once per page for every group picker on it (partials/group-picker.php). Names are
 * encoded for a script block, so nothing in a name can end it.
 *
 * @package Affibloom
 * @var array{groups: list<\Affibloom\Domain\Group\Group>} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_choices = array();
foreach ( $view['groups'] as $affibloom_choice ) {
	$affibloom_choices[] = array(
		'id'   => $affibloom_choice->id,
		'name' => wp_specialchars_decode( $affibloom_choice->name, ENT_QUOTES ),
	);
}

wp_print_inline_script_tag(
	(string) wp_json_encode( $affibloom_choices, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
	array(
		'type' => 'application/json',
		'id'   => 'affibloom-group-choices',
	)
);
