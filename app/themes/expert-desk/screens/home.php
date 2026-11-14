<?php
/**
 * Start page for signed-in members. Placeholder until the dashboard (S1, S2).
 */

defined( 'ABSPATH' ) || exit;

$xd_user      = wp_get_current_user();
$xd_workspace = xd_workspace_name();
$xd_labels    = array(
	'ok'   => 'OK',
	'warn' => 'Check',
	'fail' => 'Problem',
);

xd_screen_open( 'Start', 'xd-page' );
?>
<header class="xd-topbar">
	<?php xd_brand(); ?>
	<nav class="xd-topbar__nav" aria-label="Account">
		<span class="xd-topbar__user"><?php echo esc_html( $xd_user->display_name ); ?></span>
		<?php if ( xd_can_use_wp_admin() ) : ?>
			<a class="xd-link" href="<?php echo esc_url( admin_url() ); ?>">WordPress admin</a>
		<?php endif; ?>
		<a class="xd-button" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>">Sign out</a>
	</nav>
</header>

<main id="main" class="xd-shell">
	<h1>Welcome, <?php echo esc_html( $xd_user->display_name ); ?></h1>
	<?php if ( '' !== $xd_workspace ) : ?>
		<p class="xd-lead"><?php echo esc_html( $xd_workspace ); ?> workspace</p>
	<?php endif; ?>
	<p>The workspace is being set up. Screens arrive with the next releases.</p>

	<?php if ( xd_can_use_wp_admin() ) : ?>
		<section class="xd-card" aria-labelledby="xd-setup-title">
			<h2 id="xd-setup-title">Setup checks</h2>
			<ul class="xd-checks">
				<?php foreach ( xd_setup_checks() as $xd_check ) : ?>
					<li class="xd-checks__item">
						<span class="xd-chip xd-chip--<?php echo esc_attr( $xd_check['state'] ); ?>">
							<span class="xd-chip__icon" aria-hidden="true"></span>
							<?php echo esc_html( $xd_labels[ $xd_check['state'] ] ); ?>
						</span>
						<span class="xd-checks__label"><?php echo esc_html( $xd_check['label'] ); ?></span>
						<span class="xd-checks__detail"><?php echo esc_html( $xd_check['detail'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>
</main>
<?php
xd_screen_close();
