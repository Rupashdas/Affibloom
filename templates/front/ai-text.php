<?php
/**
 * A stored AI text (F30 R43): the text in three containers, through
 * `wp_kses_post` (D14).
 *
 * @package Affibloom
 * @var string $text The stored text.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="affibloom-box affibloom-ai">
	<div class="affibloom-ai-text-container">
		<div class="affibloom-ai-text">
			<?php echo wp_kses_post( $text ); ?>
		</div>
	</div>
</div>
