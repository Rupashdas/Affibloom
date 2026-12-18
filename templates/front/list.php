<?php
/**
 * A group shown as a list (F30 R21; Lasso's list.php under Affibloom's names): the `<ol>` or `<ul>` its bullets ask
 * for, one card per product (list-card.php). An empty group is the empty list.
 *
 * @package Affibloom
 * @var \Affibloom\Application\Box\ListView $group_list
 */

defined( 'ABSPATH' ) || exit;

$affibloom_attributes = $group_list->wrapper;
$affibloom_list_tag   = 'ul' === $group_list->tag ? 'ul' : 'ol';
?>
<<?php echo esc_html( $affibloom_list_tag ); ?> id="<?php echo esc_attr( $group_list->anchor ); ?>" class="<?php echo esc_attr( $group_list->classes ); ?>"<?php require __DIR__ . '/partials/attributes.php'; ?>>
<?php
// A card reads $view, as the partials it requires do, so it runs in a scope that has it.
$affibloom_card = static function ( \Affibloom\Application\Box\BoxView $view ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the included card reads $view.
	require __DIR__ . '/list-card.php';
};
foreach ( $group_list->cards as $affibloom_view ) {
	$affibloom_card( $affibloom_view );
}
?>
</<?php echo esc_html( $affibloom_list_tag ); ?>>
