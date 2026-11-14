<?php
/**
 * Sign-in screen. The only screen a guest can see.
 *
 * @var array $xd { error: string }
 */

defined( 'ABSPATH' ) || exit;

$xd_error     = isset( $xd['error'] ) ? (string) $xd['error'] : '';
$xd_workspace = xd_workspace_name();

xd_screen_open( 'Sign in', 'xd-page xd-page--auth' );
?>
<main id="main" class="xd-auth">
	<div class="xd-auth__panel">
		<?php xd_brand(); ?>

		<h1 class="xd-auth__title">Sign in</h1>
		<?php if ( '' !== $xd_workspace ) : ?>
			<p class="xd-auth__workspace"><?php echo esc_html( $xd_workspace ); ?> workspace</p>
		<?php endif; ?>

		<?php if ( '' !== $xd_error ) : ?>
			<div class="xd-notice xd-notice--error" role="alert" id="xd-sign-in-error">
				<span class="xd-notice__icon" aria-hidden="true">!</span>
				<p><?php echo esc_html( $xd_error ); ?></p>
			</div>
		<?php endif; ?>

		<form class="xd-form" method="post" action="<?php echo esc_url( home_url( '/' ) ); ?>">
			<input type="hidden" name="xd_action" value="sign_in">
			<input type="hidden" name="xd_nonce" value="<?php echo esc_attr( wp_create_nonce( 'xd_sign_in' ) ); ?>">

			<div class="xd-field">
				<label class="xd-field__label" for="xd-login">Email or username</label>
				<input class="xd-input" id="xd-login" name="xd_login" type="text" required
					autocomplete="username" autocapitalize="none" spellcheck="false" autofocus
					value="<?php echo isset( $_POST['xd_login'] ) ? esc_attr( sanitize_text_field( wp_unslash( $_POST['xd_login'] ) ) ) : ''; ?>">
			</div>

			<div class="xd-field">
				<label class="xd-field__label" for="xd-password">Password</label>
				<input class="xd-input" id="xd-password" name="xd_password" type="password" required autocomplete="current-password">
			</div>

			<div class="xd-check">
				<input class="xd-check__box" id="xd-remember" name="xd_remember" type="checkbox" value="1">
				<label for="xd-remember">Keep me signed in on this device</label>
			</div>

			<button class="xd-button xd-button--primary xd-button--block" type="submit">Sign in</button>
		</form>

		<p class="xd-auth__note">Accounts are by invitation. If you need access, ask your administrator.</p>
	</div>
</main>
<?php
xd_screen_close();
