<?php
/**
 * One row of the Groups list, in Lasso's order (`admin/views/rows/group-row.php`): Name, Description, Links. Lasso makes
 * the whole row a link to the group; here the name is the link and stretches over the row, so the row is clickable and a
 * keyboard or screen reader finds one link.
 *
 * The row opens the group on its Links tab (Task G4).
 *
 * @package Affibloom
 * @var array{group: \Affibloom\Domain\Group\Group} $view
 */

defined( 'ABSPATH' ) || exit;

use Affibloom\Interface\Admin\GroupScreen;

$affibloom_group = $view['group'];
?>
<tr data-group-id="<?php echo esc_attr( (string) $affibloom_group->id ); ?>">
	<td class="affibloom-col-name">
		<a class="affibloom-row__name affibloom-row__link" href="<?php echo esc_url( GroupScreen::url( $affibloom_group->id ) ); ?>" title="<?php echo esc_attr( $affibloom_group->name ); ?>"><?php echo esc_html( $affibloom_group->name ); ?></a>
	</td>
	<td class="affibloom-col-description"><?php echo esc_html( $affibloom_group->list_description() ); ?></td>
	<td class="affibloom-col-links"><?php echo esc_html( number_format_i18n( $affibloom_group->count ) ); ?></td>
</tr>
