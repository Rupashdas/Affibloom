<?php
/**
 * One of Affibloom's 20×20 outline icons, inline and hidden from screen readers (the text next to it carries
 * the meaning). Drawn for Affibloom (docs/ui/design-system.md, "Icons").
 *
 * @package Affibloom
 * @var array{name: string} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_icon_paths = array(
	'home'          => '<path d="M3.5 9 10 3.5 16.5 9M5.5 7.5V16h9V7.5"/>',
	'settings'      => '<circle cx="10" cy="10" r="2.5"/><path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M4.7 15.3l1.4-1.4M13.9 6.1l1.4-1.4"/>',
	'new-tab'       => '<path d="M11 4h5v5M16 4l-7 7M14 12v3a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h3"/>',
	'nofollow'      => '<path d="M8.5 11.5a3 3 0 0 0 4.2 0l2.6-2.6a3 3 0 0 0-4.2-4.2l-.8.8M11.5 8.5a3 3 0 0 0-4.2 0L4.7 11.1a3 3 0 0 0 4.2 4.2l.8-.8M4 4l12 12"/>',
	'tag'           => '<path d="M3.5 10.2V4.5a1 1 0 0 1 1-1h5.7l6.3 6.3a1 1 0 0 1 0 1.4l-5.7 5.7a1 1 0 0 1-1.4 0z"/><circle cx="7.2" cy="7.2" r="1.2"/>',
	'info'          => '<circle cx="10" cy="10" r="7"/><path d="M10 9v4.5M10 6.5v.01"/>',
	'link'          => '<path d="M8.5 11.5a3 3 0 0 0 4.2 0l2.6-2.6a3 3 0 0 0-4.2-4.2l-.8.8M11.5 8.5a3 3 0 0 0-4.2 0L4.7 11.1a3 3 0 0 0 4.2 4.2l.8-.8"/>',
	'star'          => '<path d="m10 3.2 2.1 4.3 4.7.7-3.4 3.3.8 4.7-4.2-2.2-4.2 2.2.8-4.7-3.4-3.3 4.7-.7z"/>',
	'desktop'       => '<path d="M3 4.5h14v9H3zM7.5 16.5h5M10 13.5v3"/>',
	'phone'         => '<path d="M6.5 2.5h7v15h-7zM9.2 15h1.6"/>',
	'plus'          => '<path d="M10 4v12M4 10h12"/>',
	'check'         => '<path d="M5 10.5 8.5 14 15 6.5"/>',
	'close'         => '<path d="M5.5 5.5l9 9M14.5 5.5l-9 9"/>',
	'chevron-down'  => '<path d="M6 8l4 4 4-4"/>',
	'chevron-up'    => '<path d="M6 12l4-4 4 4"/>',
	// A group's rows drag by it (Task G4): two columns of three dots.
	'grip'          => '<circle cx="7.5" cy="5" r="1.2"/><circle cx="12.5" cy="5" r="1.2"/><circle cx="7.5" cy="10" r="1.2"/><circle cx="12.5" cy="10" r="1.2"/><circle cx="7.5" cy="15" r="1.2"/><circle cx="12.5" cy="15" r="1.2"/>',
	'layers'        => '<path d="M10 3.5 3.5 7 10 10.5 16.5 7z"/><path d="M3.5 10 10 13.5 16.5 10M3.5 13 10 16.5 16.5 13"/>',
	'pencil'        => '<path d="M12.5 4.5l3 3L7 16H4v-3z"/><path d="M11 6l3 3"/>',
	'refresh'       => '<path d="M15.5 8A6 6 0 0 0 4.7 6.5M4.5 12a6 6 0 0 0 10.8 1.5"/><path d="M15.5 3.5V8H11M4.5 16.5V12H9"/>',
	// The Dashboard's table, tiles and selection bar (Task 13C).
	'image'         => '<path d="M4.5 4h11A1.5 1.5 0 0 1 17 5.5v9a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 3 14.5v-9A1.5 1.5 0 0 1 4.5 4z"/><circle cx="7.5" cy="8.5" r="1.5"/><path d="M17 12.5 13.5 9 6 16"/>',
	'unlink'        => '<path d="M8.5 11.5l-1.6 1.6a2.6 2.6 0 0 1-3.7-3.7l1.6-1.6M11.5 8.5l1.6-1.6a2.6 2.6 0 0 1 3.7 3.7l-1.6 1.6M7 3v2M3 7h2M13 17v-2M17 13h-2"/>',
	'box'           => '<path d="M3.5 6.5 10 3l6.5 3.5v7L10 17l-6.5-3.5z"/><path d="M3.5 6.5 10 10l6.5-3.5M10 10v7"/>',
	'download'      => '<path d="M10 3.5v9M6 9l4 4 4-4M4 15.5h12"/>',
	'clock'         => '<circle cx="10" cy="10" r="7"/><path d="M10 6v4.2l2.8 1.8"/>',
	'bulb'          => '<path d="M7.5 14.5h5M8.3 17h3.4M10 3a5 5 0 0 0-3 9c.6.5 1 1.2 1 2h4c0-.8.4-1.5 1-2a5 5 0 0 0-3-9z"/>',
	'cursor'        => '<path d="M5 4l10.5 5-4.7 1.2L9.6 15z"/><path d="M11.2 11.2 15 15"/>',
	'copy'          => '<path d="M8.5 7h7A1.5 1.5 0 0 1 17 8.5v7a1.5 1.5 0 0 1-1.5 1.5h-7A1.5 1.5 0 0 1 7 15.5v-7A1.5 1.5 0 0 1 8.5 7z"/><path d="M13 7V4.5A1.5 1.5 0 0 0 11.5 3h-7A1.5 1.5 0 0 0 3 4.5v7A1.5 1.5 0 0 0 4.5 13H7"/>',
	'trash'         => '<path d="M4 6h12M8 6V4.5h4V6M5.5 6l.8 10h7.4l.8-10M8.5 9v4.5M11.5 9v4.5"/>',
	'folder'        => '<path d="M3 5.5a1 1 0 0 1 1-1h4l1.5 2H16a1 1 0 0 1 1 1V15a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/>',
	// The Dashboard's Filters button (Task 13E).
	'warning'       => '<path d="M10 3.5 17.2 16H2.8z"/><path d="M10 8.5v3.2M10 13.9v.1"/>',
	'filter'        => '<path d="M3.5 4.5h13l-5 6v5l-3 1.5v-6.5z"/>',
	// The Fields list's Type column (Task FL1): one icon per field type.
	'text'          => '<path d="M4.5 6V4.5h11V6M10 4.5v11M8 15.5h4"/>',
	'paragraph'     => '<path d="M4 5.5h12M4 9h12M4 12.5h12M4 16h7"/>',
	'hash'          => '<path d="M7.8 3.5 6.6 16.5M13.4 3.5l-1.2 13M4 7.5h12.5M3.5 12.5H16"/>',
	'dollar'        => '<path d="M10 3v14M13 6.6C12.6 5.6 11.5 5 10 5 8 5 6.8 6 6.8 7.4c0 3.2 6.4 1.6 6.4 5 0 1.4-1.2 2.6-3.2 2.6-1.6 0-2.8-.6-3.3-1.7"/>',
	'list'          => '<circle cx="5" cy="6" r="1"/><circle cx="5" cy="10" r="1"/><circle cx="5" cy="14" r="1"/><path d="M8.5 6H16M8.5 10H16M8.5 14H16"/>',
	'list-ordered'  => '<path d="M8.5 6H16M8.5 10H16M8.5 14H16M4.5 4.5l1-.5v4M4 12.5h2l-2 3h2"/>',
	'menu'          => '<path d="M3.5 5.5h13M3.5 10h13M3.5 14.5h13"/>',
	// The display types in the editor's "Choose a Display Type" (Task 23A); Single, List and Image use box, list, image.
	'grid'          => '<path d="M3.5 3.5h5v5h-5zM11.5 3.5h5v5h-5zM3.5 11.5h5v5h-5zM11.5 11.5h5v5h-5z"/>',
	'table'         => '<path d="M3.5 4.5h13v11h-13zM3.5 8h13M3.5 11.75h13M8 8v7.5"/>',
	// Preview Table (F25 R16, Task T3).
	'eye'           => '<path d="M2.5 10s2.75-5 7.5-5 7.5 5 7.5 5-2.75 5-7.5 5-7.5-5-7.5-5z"/><circle cx="10" cy="10" r="2.25"/>',
	// Create Table's style tiles (F25 R12, Task T2): products in columns, products in rows.
	'table-columns' => '<path d="M3.5 4.5h13v11h-13zM7.83 4.5v11M12.17 4.5v11"/>',
	'table-rows'    => '<path d="M3.5 4.5h13v11h-13zM3.5 8.17h13M3.5 11.83h13"/>',
	'button'        => '<path d="M5 6.5h10a3.5 3.5 0 0 1 0 7H5a3.5 3.5 0 0 1 0-7zM7 10h6"/>',
	'gallery'       => '<path d="M6.5 6.5h10v10h-10z"/><path d="M3.5 13.5v-10h10"/><circle cx="10" cy="10" r="1.3"/><path d="m16.5 14-3-3-5 5.5"/>',
);

if ( ! isset( $affibloom_icon_paths[ $view['name'] ] ) ) {
	return;
}

// The <svg> goes through wp_kses() with its shapes: WordPress 7.2 drops a shape's self-closing slash outside one.
echo wp_kses(
	'<svg class="affibloom-icon" viewBox="0 0 20 20" aria-hidden="true" focusable="false">' . "\n" . $affibloom_icon_paths[ $view['name'] ] . "</svg>\n",
	array(
		'svg'    => array(
			'class'       => true,
			'viewbox'     => true,
			'aria-hidden' => true,
			'focusable'   => true,
		),
		'path'   => array( 'd' => true ),
		'circle' => array(
			'cx' => true,
			'cy' => true,
			'r'  => true,
		),
	)
);
