<?php
/**
 * An Opportunities table's header row (F22 R7, R10, R19, R21, R26; Tasks O1-O3): each column's label, a sort button
 * for the list's sortable columns (in-place-list.js reads data-list-orderby and data-list-sort; the caret shows the
 * applied order) and Lasso's tooltip. Taken out of the Link Opportunities list on its second use (Task O2).
 *
 * @package Affibloom
 * @var array{columns: list<array{0: string, 1: string, 2: string, 3: string}>, query: \Affibloom\Domain\Opportunity\OpportunityQuery} $view
 */

defined( 'ABSPATH' ) || exit;

$affibloom_query = $view['query'];
?>
<thead>
	<tr>
		<?php foreach ( $view['columns'] as $affibloom_column ) : ?>
			<?php
			$affibloom_applied = '' !== $affibloom_column[3] && $affibloom_column[3] === $affibloom_query->orderby ? $affibloom_query->order : '';
			$affibloom_aria    = '' === $affibloom_applied ? 'none' : ( 'asc' === $affibloom_applied ? 'ascending' : 'descending' );
			?>
			<th scope="col" class="affibloom-col-<?php echo esc_attr( $affibloom_column[0] ); ?>"<?php echo '' === $affibloom_column[3] ? '' : ' aria-sort="' . esc_attr( $affibloom_aria ) . '"'; ?>>
				<?php if ( '' !== $affibloom_column[3] ) : ?>
					<?php [ $affibloom_next_column, $affibloom_next_order ] = $affibloom_query->next( $affibloom_column[3] ); ?>
					<button type="button" class="affibloom-sort" data-list-orderby="<?php echo esc_attr( $affibloom_next_column ); ?>" data-list-sort="<?php echo esc_attr( $affibloom_next_order ); ?>">
						<span><?php echo esc_html( $affibloom_column[1] ); ?></span>
						<?php if ( '' !== $affibloom_applied ) : ?>
							<?php $this->render( 'admin/partials/icon', array( 'name' => 'asc' === $affibloom_applied ? 'chevron-up' : 'chevron-down' ) ); ?>
						<?php endif; ?>
					</button>
				<?php elseif ( '' !== $affibloom_column[1] ) : ?>
					<span class="affibloom-th"><?php echo esc_html( $affibloom_column[1] ); ?></span>
				<?php else : ?>
					<span class="screen-reader-text"><?php echo esc_html( $affibloom_column[2] ); ?></span>
				<?php endif; ?>
				<?php
				if ( '' !== $affibloom_column[2] && '' !== $affibloom_column[1] ) {
					$this->render(
						'admin/partials/help',
						array(
							'id'    => 'affibloom-opportunities-' . $affibloom_column[0] . '-help',
							'text'  => $affibloom_column[2],
							'label' => $affibloom_column[1],
						)
					);
				}
				?>
			</th>
		<?php endforeach; ?>
	</tr>
</thead>
