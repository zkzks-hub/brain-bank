<?php
/**
 * Shown to signed-in members for any address that is not a screen.
 */

defined( 'ABSPATH' ) || exit;

xd_screen_open( 'Not found', 'xd-page' );
?>
<main id="main" class="xd-shell">
	<?php xd_brand(); ?>
	<h1>This page does not exist</h1>
	<p><a class="xd-button" href="<?php echo esc_url( home_url( '/' ) ); ?>">Go to the start page</a></p>
</main>
<?php
xd_screen_close();
