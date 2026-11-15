<?php
/**
 * Tools > Brain Bank: the website chat box's settings and its state.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_post_bbc_advisor_check', 'bbc_handle_advisor_check' );

/**
 * The chat box's values from the settings form.
 *
 * @param array $post   The form, unslashed.
 * @param array $errors Messages for the person, added to.
 */
function bbc_advisor_values( array $post, array &$errors ) {
	$values = array( 'advisor_show' => ! empty( $post['advisor_show'] ) );
	if ( isset( $post['advisor_page'] ) ) {
		$page                   = absint( $post['advisor_page'] );
		$values['advisor_page'] = $page && 'page' === get_post_type( $page ) ? $page : 0;
	}
	foreach ( array( 'advisor_form', 'advisor_field' ) as $key ) {
		if ( isset( $post[ $key ] ) ) {
			$selector = bbc_advisor_clean_selector( $post[ $key ] );
			if ( '' !== trim( (string) $post[ $key ] ) && '' === $selector ) {
				$errors[] = __( 'A form or message field selector has characters a CSS selector does not use. It was not saved.', 'brain-bank-connector' );
			} else {
				$values[ $key ] = $selector;
			}
		}
	}
	foreach ( array( 'advisor_label' => 40, 'advisor_title' => 60 ) as $key => $length ) {
		if ( isset( $post[ $key ] ) ) {
			$values[ $key ] = bbc_plain( sanitize_text_field( $post[ $key ] ), $length );
		}
	}
	if ( isset( $post['advisor_consent'] ) ) {
		$values['advisor_consent'] = bbc_plain( sanitize_textarea_field( $post['advisor_consent'] ), 600 );
	}
	if ( isset( $post['advisor_color'] ) ) {
		$color = bbc_advisor_clean_color( $post['advisor_color'] );
		// The colour input always sends a value: keep "the theme's colour" unless the person changed it.
		$values['advisor_color'] = empty( $post['advisor_color_theme'] ) ? $color : '';
	}
	if ( isset( $post['advisor_side'] ) ) {
		$values['advisor_side'] = 'left' === $post['advisor_side'] ? 'left' : 'right';
	}
	if ( $values['advisor_show'] && empty( $values['advisor_page'] ) ) {
		$errors[] = __( 'Choose the page with your enquiry form: visitors are sent there when our team should answer, and whenever the chat is not available.', 'brain-bank-connector' );
		$values['advisor_show'] = false;
	}

	return $values;
}

function bbc_handle_advisor_check() {
	bbc_check_access( 'bbc_advisor_check' );
	$status = bbc_advisor_refresh_status( 15 );
	bbc_flash( $status['ok'] ? 'success' : 'error', bbc_advisor_status_text( $status ) );
	wp_safe_redirect( bbc_page_url() . '#bbc-advisor' );
	exit;
}

/** What the chat box does now, in words. */
function bbc_advisor_status_text( array $status ) {
	if ( ! bbc_advisor_settings()['show'] ) {
		$text = __( 'The chat box is switched off on this site.', 'brain-bank-connector' );
	} elseif ( ! $status['ok'] && $status['ok_at'] < time() - BBC_ADVISOR_STALE ) {
		$text = __( 'Brain Bank did not answer, so visitors do not see the chat box. It comes back by itself when Brain Bank answers again.', 'brain-bank-connector' );
	} elseif ( ! $status['enabled'] ) {
		$text = __( 'Switched on here, but the advisor is off in Brain Bank (Advisor, Settings), so visitors do not see the chat box.', 'brain-bank-connector' );
	} elseif ( ! $status['available'] ) {
		$text = __( 'The advisor reached a daily limit in Brain Bank: the chat box is hidden until tomorrow (UTC).', 'brain-bank-connector' );
	} else {
		$text = __( 'Visitors see the chat box.', 'brain-bank-connector' );
	}
	if ( ! $status['ok'] && '' !== $status['error'] ) {
		$text .= ' ' . bbc_error_text( $status['error'] );
	}

	return $text;
}

/** The settings rows, inside the connection form. */
function bbc_render_advisor_fields() {
	$s       = bbc_advisor_settings();
	$texts   = bbc_advisor_texts();
	$colors  = bbc_advisor_colors();
	$theme   = '' === bbc_advisor_clean_color( $s['color'] );
	?>
	<h2 id="bbc-advisor"><?php esc_html_e( 'Website chat box', 'brain-bank-connector' ); ?></h2>
	<p class="description bbc-measure"><?php esc_html_e( 'A chat box on your pages where visitors ask about your products. Answers come from the public facts Brain Bank publishes. Visitors\' questions go through this site to Brain Bank; their contact details stay in your own enquiry form.', 'brain-bank-connector' ); ?></p>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Chat box', 'brain-bank-connector' ); ?></th>
			<td>
				<label for="bbc-advisor-show"><input type="checkbox" id="bbc-advisor-show" name="advisor_show" value="1" <?php checked( $s['show'] ); ?> aria-describedby="bbc-advisor-show-help"> <?php esc_html_e( 'Show the chat box on this site', 'brain-bank-connector' ); ?></label>
				<p class="description" id="bbc-advisor-show-help"><?php esc_html_e( 'It shows only while the advisor is also switched on in Brain Bank, and never on the cart, checkout and account pages.', 'brain-bank-connector' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bbc-advisor-page"><?php esc_html_e( 'Enquiry form page', 'brain-bank-connector' ); ?></label></th>
			<td>
				<?php
				wp_dropdown_pages(
					array(
						'name'              => 'advisor_page',
						'id'                => 'bbc-advisor-page',
						'selected'          => (int) $s['page'],
						'show_option_none'  => __( 'Choose a page', 'brain-bank-connector' ),
						'option_none_value' => '0',
						'post_status'       => 'publish',
					)
				);
				?>
				<p class="description bbc-measure" id="bbc-advisor-page-help"><?php esc_html_e( 'The page with your contact or quote form (Elementor, Contact Form 7, WPForms or Gravity Forms). When our team should answer, or the chat is not available, visitors go there; their questions are put in the form\'s message field, and the form is sent the usual way, so your emails, CRM and campaign tracking keep working.', 'brain-bank-connector' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bbc-advisor-form"><?php esc_html_e( 'Form and message field', 'brain-bank-connector' ); ?></label></th>
			<td>
				<input type="text" id="bbc-advisor-form" name="advisor_form" class="regular-text code" maxlength="200" value="<?php echo esc_attr( $s['form'] ); ?>" placeholder=".elementor-form" aria-describedby="bbc-advisor-form-help">
				<label class="screen-reader-text" for="bbc-advisor-field"><?php esc_html_e( 'Message field', 'brain-bank-connector' ); ?></label>
				<input type="text" id="bbc-advisor-field" name="advisor_field" class="regular-text code" maxlength="200" value="<?php echo esc_attr( $s['field'] ); ?>" placeholder="textarea[name*=message]" aria-describedby="bbc-advisor-form-help">
				<p class="description bbc-measure" id="bbc-advisor-form-help"><?php esc_html_e( 'Optional CSS selectors. Leave them empty to use the first form on the page and its message box. Fill them in when the page has more than one form.', 'brain-bank-connector' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bbc-advisor-label"><?php esc_html_e( 'Button and title', 'brain-bank-connector' ); ?></label></th>
			<td>
				<input type="text" id="bbc-advisor-label" name="advisor_label" class="regular-text" maxlength="40" value="<?php echo esc_attr( $s['label'] ); ?>" placeholder="<?php esc_attr_e( 'Ask about our products', 'brain-bank-connector' ); ?>">
				<label class="screen-reader-text" for="bbc-advisor-title"><?php esc_html_e( 'Panel title', 'brain-bank-connector' ); ?></label>
				<input type="text" id="bbc-advisor-title" name="advisor_title" class="regular-text" maxlength="60" value="<?php echo esc_attr( $s['title'] ); ?>" placeholder="<?php esc_attr_e( 'Product questions', 'brain-bank-connector' ); ?>">
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Look', 'brain-bank-connector' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Look', 'brain-bank-connector' ); ?></legend>
					<label for="bbc-advisor-color"><?php esc_html_e( 'Colour', 'brain-bank-connector' ); ?></label>
					<input type="color" id="bbc-advisor-color" name="advisor_color" value="<?php echo esc_attr( $colors['accent'] ); ?>">
					<label for="bbc-advisor-color-theme"><input type="checkbox" id="bbc-advisor-color-theme" name="advisor_color_theme" value="1" <?php checked( $theme ); ?>> <?php esc_html_e( 'Use the theme\'s main colour', 'brain-bank-connector' ); ?></label>
					<p>
						<label for="bbc-advisor-side-right"><input type="radio" id="bbc-advisor-side-right" name="advisor_side" value="right" <?php checked( 'right', $s['side'] ); ?>> <?php esc_html_e( 'Bottom right', 'brain-bank-connector' ); ?></label>
						&nbsp; <label for="bbc-advisor-side-left"><input type="radio" id="bbc-advisor-side-left" name="advisor_side" value="left" <?php checked( 'left', $s['side'] ); ?>> <?php esc_html_e( 'Bottom left', 'brain-bank-connector' ); ?></label>
					</p>
					<p class="description"><?php esc_html_e( 'The chat box uses your site\'s font. Text on the colour is white or black, whichever reads better.', 'brain-bank-connector' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bbc-advisor-consent"><?php esc_html_e( 'Consent line', 'brain-bank-connector' ); ?></label></th>
			<td>
				<textarea id="bbc-advisor-consent" name="advisor_consent" class="large-text" rows="4" maxlength="600" aria-describedby="bbc-advisor-consent-help" placeholder="<?php echo esc_attr( $texts['consent'] ); ?>"><?php echo esc_textarea( $s['consent'] ); ?></textarea>
				<p class="description bbc-measure" id="bbc-advisor-consent-help"><?php esc_html_e( 'Visitors read it and press Start before their first question. Leave it empty for the text shown, which names the retention days set in Brain Bank. Your privacy policy page (Settings, Privacy) is linked under it. Have your privacy adviser check the wording for your country.', 'brain-bank-connector' ); ?></p>
			</td>
		</tr>
	</table>
	<?php
}

/** The chat box's state, with Check now (outside the settings form). */
function bbc_render_advisor_state() {
	$status = bbc_advisor_status();
	$live   = bbc_advisor_live();
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bbc-ping bbc-advisor-state">
		<input type="hidden" name="action" value="bbc_advisor_check">
		<?php wp_nonce_field( 'bbc_advisor_check' ); ?>
		<p class="bbc-last-ping <?php echo $live ? 'is-ok' : 'is-bad'; ?>">
			<strong><?php esc_html_e( 'Chat box:', 'brain-bank-connector' ); ?></strong>
			<?php echo esc_html( bbc_advisor_status_text( $status ) ); ?>
			<?php if ( $status['at'] ) : ?>
				<?php /* translators: %s: time ago */ echo esc_html( sprintf( __( 'Checked %s ago.', 'brain-bank-connector' ), human_time_diff( (int) $status['at'] ) ) ); ?>
			<?php endif; ?>
		</p>
		<?php submit_button( __( 'Check now', 'brain-bank-connector' ), 'secondary', 'submit', false, bbc_is_configured() ? array() : array( 'disabled' => 'disabled' ) ); ?>
	</form>
	<?php
}
