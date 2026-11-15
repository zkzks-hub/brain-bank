<?php
/**
 * Tools > Brain Bank: the connection form, the test button and the families.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BBC_PAGE = 'brain-bank-connector';

add_action( 'admin_menu', 'bbc_admin_menu' );
add_action( 'admin_post_bbc_save', 'bbc_handle_save' );
add_action( 'admin_post_bbc_ping', 'bbc_handle_ping' );
add_action( 'admin_post_bbc_sync_check', 'bbc_handle_sync_check' );
add_action( 'wp_ajax_bbc_step', 'bbc_ajax_step' );
add_filter( 'plugin_action_links_' . plugin_basename( BBC_FILE ), 'bbc_action_links' );

function bbc_admin_menu() {
	$hook = add_management_page(
		__( 'Brain Bank', 'brain-bank-connector' ),
		__( 'Brain Bank', 'brain-bank-connector' ),
		BBC_CAPABILITY,
		BBC_PAGE,
		'bbc_render_page'
	);
	add_action( 'admin_print_scripts-' . $hook, 'bbc_admin_assets' );
}

function bbc_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( bbc_page_url() ) . '">' . esc_html__( 'Settings', 'brain-bank-connector' ) . '</a>' );

	return $links;
}

function bbc_page_url( array $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => BBC_PAGE ), $args ), admin_url( 'tools.php' ) );
}

function bbc_admin_assets() {
	$url = plugin_dir_url( BBC_FILE );
	wp_enqueue_style( 'bbc-admin', $url . 'assets/admin.css', array(), BBC_VERSION );
	wp_enqueue_script( 'bbc-admin', $url . 'assets/admin.js', array(), BBC_VERSION, true );
	wp_localize_script(
		'bbc-admin',
		'bbcAdmin',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'bbc_step' ),
			'text'    => array(
				'starting'  => __( 'Starting…', 'brain-bank-connector' ),
				/* translators: 1: parts sent, 2: all parts */
				'progress'  => __( 'Sending part %1$s of %2$s…', 'brain-bank-connector' ),
				'finishing' => __( 'Finishing…', 'brain-bank-connector' ),
				/* translators: 1: products done, 2: all products */
				'files'     => __( 'Sending pages and PDFs: %1$s of %2$s products…', 'brain-bank-connector' ),
				/* translators: %s: seconds */
				'waiting'   => __( 'Brain Bank is busy; trying again in %s seconds…', 'brain-bank-connector' ),
				/* translators: %s: seconds */
				'updating'  => __( 'Brain Bank is being updated; trying again in %s seconds…', 'brain-bank-connector' ),
				'stopped'   => __( 'Stopped. Press Resume to go on from where it stopped.', 'brain-bank-connector' ),
				'restart'   => __( 'Start this family again from the beginning? The send under way is dropped.', 'brain-bank-connector' ),
				/* translators: 1: products done, 2: all products */
				'applying'  => __( 'Applying: %1$s of %2$s products…', 'brain-bank-connector' ),
				/* translators: 1: products done, 2: all products */
				'undoing'   => __( 'Undoing: %1$s of %2$s products…', 'brain-bank-connector' ),
				'clearing'  => __( 'Clearing products the batch does not name…', 'brain-bank-connector' ),
				'reporting' => __( 'Telling Brain Bank…', 'brain-bank-connector' ),
				/* translators: %s: batch number */
				'confirmUndo' => __( 'Undo change batch %s? Each product gets back what it showed before, without facts that are no longer public.', 'brain-bank-connector' ),
				'syncStopped' => __( 'Stopped. Press Resume to go on from where it stopped.', 'brain-bank-connector' ),
			),
		)
	);
}

function bbc_check_access( $action ) {
	if ( ! current_user_can( BBC_CAPABILITY ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'brain-bank-connector' ), 403 );
	}
	check_admin_referer( $action );
}

/** Show a notice once after a redirect. */
function bbc_flash( $type, $message ) {
	set_transient( 'bbc_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 60 );
}

function bbc_handle_save() {
	bbc_check_access( 'bbc_save' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in bbc_check_access().
	$post   = wp_unslash( $_POST );
	$values = array();
	$errors = array();

	if ( ! bbc_setting_locked( 'base_url' ) && isset( $post['base_url'] ) ) {
		$url = bbc_clean_base_url( $post['base_url'] );
		if ( is_wp_error( $url ) ) {
			$errors[] = $url->get_error_message();
		} else {
			$values['base_url'] = $url;
		}
	}
	if ( ! bbc_setting_locked( 'connector_id' ) && isset( $post['connector_id'] ) ) {
		$id = trim( sanitize_text_field( $post['connector_id'] ) );
		if ( '' !== $id && ! preg_match( '/^bbc_[A-Za-z0-9]{4,20}$/', $id ) ) {
			$errors[] = __( 'The connector id starts with bbc_ and has letters and digits only.', 'brain-bank-connector' );
		} else {
			$values['connector_id'] = $id;
		}
	}
	if ( ! bbc_setting_locked( 'secret' ) && isset( $post['secret'] ) && '' !== trim( $post['secret'] ) ) {
		$secret = trim( $post['secret'] );
		if ( strlen( $secret ) < 32 || preg_match( '/\s/', $secret ) ) {
			$errors[] = __( 'The secret looks incomplete. Copy it again from Brain Bank.', 'brain-bank-connector' );
		} else {
			$values['secret_enc']   = bbc_encrypt( $secret );
			$values['secret_last4'] = substr( $secret, -4 );
		}
	}
	if ( ! bbc_setting_locked( 'site_user' ) && isset( $post['site_user'] ) ) {
		$values['site_user'] = sanitize_text_field( $post['site_user'] );
	}
	if ( ! bbc_setting_locked( 'site_password' ) ) {
		if ( ! empty( $post['site_password_clear'] ) ) {
			$values['site_password_enc'] = '';
		} elseif ( isset( $post['site_password'] ) && '' !== $post['site_password'] ) {
			$values['site_password_enc'] = bbc_encrypt( (string) $post['site_password'] );
		}
	}
	$values['send_hidden'] = ! empty( $post['send_hidden'] );
	if ( isset( $post['display'] ) ) {
		$values['display'] = 'none' === $post['display'] ? 'none' : 'tab';
	}
	if ( isset( $post['tab_title'] ) ) {
		$values['tab_title'] = bbc_plain( sanitize_text_field( $post['tab_title'] ), 60 );
	}
	if ( isset( $post['family_taxonomy'] ) ) {
		$tax = sanitize_key( $post['family_taxonomy'] );
		if ( '' === $tax || ( taxonomy_exists( $tax ) && is_object_in_taxonomy( 'product', $tax ) ) ) {
			$values['family_taxonomy'] = $tax;
		}
	}
	$values = array_merge( $values, bbc_advisor_values( $post, $errors ) );
	// phpcs:enable

	if ( $errors ) {
		bbc_flash( 'error', implode( ' ', $errors ) );
	} else {
		bbc_save_settings( $values );
		delete_transient( 'bbc_family_counts' );
		bbc_advisor_schedule();
		$message = __( 'Saved. Press Test connection.', 'brain-bank-connector' );
		if ( $values['advisor_show'] && bbc_is_configured() ) {
			// Ask Brain Bank now, so the chat box shows (or says why not) without waiting for WP-Cron.
			$message .= ' ' . bbc_advisor_status_text( bbc_advisor_refresh_status( 8 ) );
		}
		bbc_flash( 'success', $message );
	}
	wp_safe_redirect( bbc_page_url() );
	exit;
}

function bbc_handle_sync_check() {
	bbc_check_access( 'bbc_sync_check' );
	$status = bbc_sync_status( true, 20 );
	if ( ! $status['ok'] ) {
		bbc_flash( 'error', bbc_error_text( $status['error'] ) );
	}
	wp_safe_redirect( bbc_page_url() . '#bbc-sync' );
	exit;
}

function bbc_handle_ping() {
	bbc_check_access( 'bbc_ping' );
	$result = bbc_ping();
	bbc_flash( $result['ok'] ? 'success' : 'error', $result['message'] );
	wp_safe_redirect( bbc_page_url() );
	exit;
}

/** One step of a family send, called by admin.js. */
function bbc_ajax_step() {
	if ( ! current_user_can( BBC_CAPABILITY ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'brain-bank-connector' ) ), 403 );
	}
	check_ajax_referer( 'bbc_step', 'nonce' );

	$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
	$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

	switch ( $op ) {
		case 'start':
			$result = bbc_job_start( $term_id, ! empty( $_POST['restart'] ) );
			break;
		case 'chunk':
			$result = bbc_job_send_chunk( $term_id, isset( $_POST['number'] ) ? absint( $_POST['number'] ) : 0 );
			break;
		case 'finish':
			$result = bbc_job_finish( $term_id );
			break;
		case 'files':
			$result = bbc_job_send_files( $term_id );
			break;
		case 'sync_start':
			$result = bbc_sync_start( isset( $_POST['number'] ) ? absint( $_POST['number'] ) : 0, isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '' );
			break;
		case 'sync_page':
			$result = bbc_sync_page();
			break;
		case 'sync_cleanup':
			$result = bbc_sync_cleanup();
			break;
		case 'sync_finish':
			$result = bbc_sync_finish();
			break;
		default:
			$result = new WP_Error( 'bbc_state', __( 'Unknown step.', 'brain-bank-connector' ) );
	}

	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		wp_send_json_error(
			array(
				'retry'    => 'bbc_retry' === $result->get_error_code(),
				// Seconds Brain Bank asked to wait (Retry-After), 0 when it did not say.
				'wait'     => is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0,
				'updating' => is_array( $data ) && isset( $data['error'] ) && 'updating' === $data['error'],
				'message'  => $result->get_error_message(),
			)
		);
	}
	wp_send_json_success( $result );
}

/** Whether the industry auto-assignment kill switch is running on this site. */
function bbc_kill_switch_status() {
	return function_exists( 'rfid_kb_disable_auto_industry_assignment' );
}

/**
 * The "RFID Knowledge Review" plugin, when it is installed on this site:
 * array( file, active ), else null. Only the RFID Canada site has it.
 */
function bbc_knowledge_review_plugin() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	foreach ( get_plugins() as $file => $data ) {
		if ( isset( $data['Name'] ) && false !== stripos( $data['Name'], 'RFID Knowledge Review' ) ) {
			return array(
				'file'   => $file,
				'active' => is_plugin_active( $file ),
			);
		}
	}

	return null;
}

/**
 * Whether the screen shows the industry auto-assignment section: only on a
 * site that has the RFID Knowledge Review plugin or its switch (quality review
 * M10). Filter bbc_show_industry_switch to force it either way.
 */
function bbc_show_industry_switch() {
	$show = bbc_kill_switch_status() || null !== bbc_knowledge_review_plugin();

	return (bool) apply_filters( 'bbc_show_industry_switch', $show );
}

/** The industry section, or nothing on sites without that plugin. */
function bbc_render_industry_switch() {
	if ( ! bbc_show_industry_switch() ) {
		return;
	}
	$plugin = bbc_knowledge_review_plugin();
	?>
	<h2><?php esc_html_e( 'Industry auto-assignment', 'brain-bank-connector' ); ?></h2>
	<?php if ( bbc_kill_switch_status() ) : ?>
		<p class="bbc-ok"><?php esc_html_e( 'Switched off by the RFID Knowledge Review plugin, as it should be.', 'brain-bank-connector' ); ?></p>
	<?php elseif ( $plugin && ! $plugin['active'] ) : ?>
		<p class="bbc-bad"><?php esc_html_e( 'The RFID Knowledge Review plugin is installed but not active, so the site may assign every industry to products again. Activate it in Plugins.', 'brain-bank-connector' ); ?></p>
	<?php else : ?>
		<p class="bbc-bad"><?php esc_html_e( 'The switch from the RFID Knowledge Review plugin is not running on this site, so the site may assign every industry to products again. Keep that plugin active and up to date.', 'brain-bank-connector' ); ?></p>
	<?php endif; ?>
	<?php
}

function bbc_render_page() {
	if ( ! current_user_can( BBC_CAPABILITY ) ) {
		return;
	}
	$raw   = bbc_settings_raw();
	$ping  = $raw['last_ping'];
	$flash = get_transient( 'bbc_flash_' . get_current_user_id() );
	if ( $flash ) {
		delete_transient( 'bbc_flash_' . get_current_user_id() );
	}
	$taxonomies = get_object_taxonomies( 'product', 'objects' );
	$family_tax = bbc_family_taxonomy();
	?>
	<div class="wrap bbc-wrap">
		<h1><?php esc_html_e( 'Brain Bank', 'brain-bank-connector' ); ?></h1>
		<p class="description"><?php esc_html_e( 'Sends this site\'s products to Brain Bank, one family at a time; sending only reads them. Change batches show the public facts Brain Bank prepares on product pages, only when you apply them, and the latest one can be undone. The website chat box answers visitors from those public facts.', 'brain-bank-connector' ); ?></p>

		<?php if ( $flash ) : ?>
			<div class="notice notice-<?php echo 'success' === $flash['type'] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $flash['message'] ); ?></p></div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Connection', 'brain-bank-connector' ); ?></h2>
		<p><?php esc_html_e( 'Copy these values from Brain Bank: Platform, Companies, the company, Site connection.', 'brain-bank-connector' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="bbc_save">
			<?php wp_nonce_field( 'bbc_save' ); ?>
			<table class="form-table" role="presentation">
				<?php
				bbc_field_row( 'base_url', __( 'Brain Bank address', 'brain-bank-connector' ), 'url', bbc_setting( 'base_url' ), 'https://…' );
				bbc_field_row( 'connector_id', __( 'Connector id', 'brain-bank-connector' ), 'text', bbc_setting( 'connector_id' ), 'bbc_…' );
				?>
				<tr>
					<th scope="row"><label for="bbc-secret"><?php esc_html_e( 'Secret', 'brain-bank-connector' ); ?></label></th>
					<td>
						<?php if ( bbc_setting_locked( 'secret' ) ) : ?>
							<code><?php esc_html_e( 'Set in wp-config.php', 'brain-bank-connector' ); ?></code>
						<?php else : ?>
							<input type="password" id="bbc-secret" name="secret" class="regular-text" autocomplete="new-password" value="">
							<p class="description">
								<?php
								if ( '' !== $raw['secret_enc'] && '' === bbc_setting( 'secret' ) ) {
									esc_html_e( 'The saved secret can no longer be read (the site\'s salts changed). Paste it again.', 'brain-bank-connector' );
								} elseif ( '' !== $raw['secret_last4'] ) {
									/* translators: %s: last four characters */
									echo esc_html( sprintf( __( 'Saved, ending in …%s. Leave empty to keep it.', 'brain-bank-connector' ), $raw['secret_last4'] ) );
								} else {
									esc_html_e( 'Brain Bank shows the secret only once, when it is made.', 'brain-bank-connector' );
								}
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<?php bbc_field_row( 'site_user', __( 'Site password: user', 'brain-bank-connector' ), 'text', bbc_setting( 'site_user' ), '' ); ?>
				<tr>
					<th scope="row"><label for="bbc-site-password"><?php esc_html_e( 'Site password: password', 'brain-bank-connector' ); ?></label></th>
					<td>
						<?php if ( bbc_setting_locked( 'site_password' ) ) : ?>
							<code><?php esc_html_e( 'Set in wp-config.php', 'brain-bank-connector' ); ?></code>
						<?php else : ?>
							<input type="password" id="bbc-site-password" name="site_password" class="regular-text" autocomplete="new-password" value="">
							<?php if ( '' !== $raw['site_password_enc'] ) : ?>
								<label><input type="checkbox" name="site_password_clear" value="1"> <?php esc_html_e( 'Remove', 'brain-bank-connector' ); ?></label>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Only while Brain Bank\'s address has a site password (the browser asks for it). Leave empty to keep the saved one.', 'brain-bank-connector' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="bbc-family-taxonomy"><?php esc_html_e( 'Families are', 'brain-bank-connector' ); ?></label></th>
					<td>
						<select id="bbc-family-taxonomy" name="family_taxonomy">
							<?php foreach ( $taxonomies as $tax ) : ?>
								<option value="<?php echo esc_attr( $tax->name ); ?>" <?php selected( $family_tax, $tax->name ); ?>><?php echo esc_html( $tax->labels->name . ' (' . $tax->name . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Products sent', 'brain-bank-connector' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Products sent', 'brain-bank-connector' ); ?></legend>
							<label for="bbc-send-hidden"><input type="checkbox" id="bbc-send-hidden" name="send_hidden" value="1" <?php checked( ! empty( $raw['send_hidden'] ) ); ?>> <?php esc_html_e( 'Also send products visitors cannot see (draft, pending review, private)', 'brain-bank-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off: only published and scheduled products are sent. Settings of other plugins, and anything that looks like a password, token or key, are never sent. Use "See what is sent" on a family to check one product.', 'brain-bank-connector' ); ?></p>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Public facts on product pages', 'brain-bank-connector' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Public facts on product pages', 'brain-bank-connector' ); ?></legend>
							<label for="bbc-display-tab"><input type="radio" id="bbc-display-tab" name="display" value="tab" <?php checked( 'none' !== $raw['display'] ); ?>> <?php esc_html_e( 'Show them in a product tab', 'brain-bank-connector' ); ?></label><br>
							<label for="bbc-display-none"><input type="radio" id="bbc-display-none" name="display" value="none" <?php checked( 'none', $raw['display'] ); ?>> <?php esc_html_e( 'Do not show them (keep them for the [brain_bank_details] shortcode)', 'brain-bank-connector' ); ?></label>
							<p><label for="bbc-tab-title"><?php esc_html_e( 'Tab title', 'brain-bank-connector' ); ?></label>
							<input type="text" id="bbc-tab-title" name="tab_title" class="regular-text" maxlength="60" value="<?php echo esc_attr( $raw['tab_title'] ); ?>" placeholder="<?php esc_attr_e( 'Technical details', 'brain-bank-connector' ); ?>" aria-describedby="bbc-display-help"></p>
							<p class="description" id="bbc-display-help"><?php esc_html_e( 'Only facts from change batches you applied are shown, and only on products that have some.', 'brain-bank-connector' ); ?></p>
						</fieldset>
					</td>
				</tr>
			</table>
			<?php bbc_render_advisor_fields(); ?>
			<?php submit_button( __( 'Save', 'brain-bank-connector' ), 'primary', 'submit', false ); ?>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bbc-ping">
			<input type="hidden" name="action" value="bbc_ping">
			<?php wp_nonce_field( 'bbc_ping' ); ?>
			<?php submit_button( __( 'Test connection', 'brain-bank-connector' ), 'secondary', 'submit', false, bbc_is_configured() ? array() : array( 'disabled' => 'disabled' ) ); ?>
			<?php if ( ! empty( $ping['at'] ) ) : ?>
				<span class="bbc-last-ping <?php echo $ping['ok'] ? 'is-ok' : 'is-bad'; ?>">
					<?php
					$when = sprintf( /* translators: %s: time ago */ __( '%s ago', 'brain-bank-connector' ), human_time_diff( (int) $ping['at'] ) );
					echo esc_html(
						$ping['ok']
							/* translators: 1: company, 2: time ago */
							? sprintf( __( 'Last test: connected as %1$s, %2$s.', 'brain-bank-connector' ), $ping['company'], $when )
							/* translators: 1: reason, 2: time ago */
							: sprintf( __( 'Last test failed (%1$s), %2$s.', 'brain-bank-connector' ), $ping['error'], $when )
					);
					?>
				</span>
			<?php endif; ?>
		</form>

		<?php bbc_render_advisor_state(); ?>

		<?php bbc_render_industry_switch(); ?>

		<?php bbc_render_sync(); ?>

		<h2 id="bbc-families"><?php esc_html_e( 'Families', 'brain-bank-connector' ); ?></h2>
		<?php bbc_render_preview(); ?>
		<?php bbc_render_families( $family_tax ); ?>
	</div>
	<?php
}

function bbc_field_row( $key, $label, $type, $value, $placeholder ) {
	$id = 'bbc-' . str_replace( '_', '-', $key );
	?>
	<tr>
		<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
		<td>
			<?php if ( bbc_setting_locked( $key ) ) : ?>
				<code><?php echo esc_html( $value ); ?></code> <span class="description"><?php esc_html_e( '(set in wp-config.php)', 'brain-bank-connector' ); ?></span>
			<?php else : ?>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" class="regular-text" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off">
			<?php endif; ?>
		</td>
	</tr>
	<?php
}

function bbc_render_families( $family_tax ) {
	$families = bbc_families();
	if ( ! $families ) {
		echo '<p>' . esc_html(
			/* translators: %s: taxonomy name */
			sprintf( __( 'No terms in %s.', 'brain-bank-connector' ), $family_tax )
		) . '</p>';

		return;
	}
	$ready  = bbc_is_configured();
	$counts = bbc_family_counts( $families );
	?>
	<table class="widefat striped bbc-families">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Family', 'brain-bank-connector' ); ?></th>
				<th class="num"><?php esc_html_e( 'Products to send', 'brain-bank-connector' ); ?></th>
				<th><?php esc_html_e( 'Last send', 'brain-bank-connector' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'brain-bank-connector' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $families as $term ) : ?>
			<?php
			$job     = bbc_get_job( $term->term_id );
			$sending = ( $job && 'sending' === $job['status'] ) || bbc_files_pending( $job );
			?>
			<tr data-term="<?php echo esc_attr( $term->term_id ); ?>">
				<td><strong><?php echo esc_html( $term->name ); ?></strong> <code><?php echo esc_html( $term->slug ); ?></code></td>
				<td class="num"><?php echo esc_html( number_format_i18n( isset( $counts['counts'][ $term->term_id ] ) ? $counts['counts'][ $term->term_id ] : 0 ) ); ?></td>
				<td>
					<span class="bbc-state" aria-live="polite"><?php echo esc_html( bbc_job_summary( $job ) ); ?></span>
					<?php if ( ! empty( $job['files']['notes'] ) ) : ?>
						<details class="bbc-notes">
							<summary><?php esc_html_e( 'Files not sent', 'brain-bank-connector' ); ?></summary>
							<ul>
								<?php foreach ( $job['files']['notes'] as $note ) : ?>
									<li><?php echo esc_html( $note ); ?></li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>
				</td>
				<td class="bbc-actions">
					<button type="button" class="button bbc-send" data-send-label="<?php esc_attr_e( 'Send', 'brain-bank-connector' ); ?>" <?php disabled( ! $ready ); ?>>
						<?php echo $sending ? esc_html__( 'Resume', 'brain-bank-connector' ) : esc_html__( 'Send', 'brain-bank-connector' ); ?>
					</button>
					<?php if ( $sending ) : ?>
						<button type="button" class="button-link bbc-restart" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Start again', 'brain-bank-connector' ); ?></button>
					<?php endif; ?>
					<a class="bbc-preview-link" href="<?php echo esc_url( bbc_preview_url( $term->term_id ) ); ?>">
						<?php esc_html_e( 'See what is sent', 'brain-bank-connector' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( /* translators: %s: family name */ __( 'for %s', 'brain-bank-connector' ), $term->name ) ); ?></span>
					</a>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p class="description">
		<?php
		echo esc_html(
			sprintf(
				/* translators: %s: time ago */
				__( 'Product counts are refreshed every 5 minutes (last %s ago). A send always takes the products as they are when it starts.', 'brain-bank-connector' ),
				human_time_diff( (int) $counts['at'] )
			)
		);
		?>
	</p>
	<?php
}

function bbc_preview_url( $term_id ) {
	return wp_nonce_url( bbc_page_url( array( 'bbc_preview' => (int) $term_id ) ), 'bbc_preview_' . (int) $term_id ) . '#bbc-preview';
}

/**
 * "See what is sent": the exact item Brain Bank would receive for the first
 * product of a family, and the meta keys left out (names only). Nothing is
 * sent (quality review M5).
 */
function bbc_render_preview() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked below.
	if ( empty( $_GET['bbc_preview'] ) ) {
		return;
	}
	$term_id = absint( $_GET['bbc_preview'] );
	$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
	// phpcs:enable
	if ( ! wp_verify_nonce( $nonce, 'bbc_preview_' . $term_id ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'This link has expired. Press "See what is sent" again.', 'brain-bank-connector' ) . '</p></div>';

		return;
	}
	$term = get_term( $term_id, bbc_family_taxonomy() );
	if ( ! $term || is_wp_error( $term ) ) {
		return;
	}
	$id    = bbc_family_first_product( $term );
	$items = $id ? bbc_build_items( array( $id ) ) : array();
	?>
	<section id="bbc-preview" class="bbc-preview" aria-labelledby="bbc-preview-title" tabindex="-1">
		<h3 id="bbc-preview-title">
			<?php
			/* translators: %s: family name */
			echo esc_html( sprintf( __( 'What is sent for one product of %s', 'brain-bank-connector' ), $term->name ) );
			?>
		</h3>
		<?php if ( ! $items ) : ?>
			<p><?php esc_html_e( 'This family has no product that would be sent.', 'brain-bank-connector' ); ?></p>
		<?php else : ?>
			<?php
			$all     = array_keys( bbc_post_meta( $id ) );
			$left    = array_values( array_filter( $all, function ( $key ) {
				return ! bbc_meta_key_sent( $key );
			} ) );
			$encoded = wp_json_encode( $items[0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: product title, 2: product id, 3: size */
						__( '%1$s (#%2$d), %3$s. This is exactly what Brain Bank receives for it; nothing was sent now.', 'brain-bank-connector' ),
						$items[0]['title'],
						$id,
						size_format( strlen( (string) bbc_json( $items[0] ) ), 1 )
					)
				);
				?>
			</p>
			<?php if ( $left ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: list of meta keys */
							__( 'Left out (names only): %s', 'brain-bank-connector' ),
							implode( ', ', $left )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<pre class="bbc-preview-json" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Data sent for this product', 'brain-bank-connector' ); ?>"><?php echo esc_html( (string) $encoded ); ?></pre>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( bbc_page_url() . '#bbc-families' ); ?>"><?php esc_html_e( 'Close', 'brain-bank-connector' ); ?></a></p>
	</section>
	<?php
}

/** One line for the Last send column. */
function bbc_job_summary( $job ) {
	if ( ! $job ) {
		return __( 'Never sent', 'brain-bank-connector' );
	}
	$when = sprintf( /* translators: %s: time ago */ __( '%s ago', 'brain-bank-connector' ), human_time_diff( (int) $job['updated_at'] ) );
	if ( 'complete' === $job['status'] ) {
		/* translators: 1: number of products, 2: time ago */
		$text = sprintf( _n( 'Received: %1$s product, %2$s.', 'Received: %1$s products, %2$s.', (int) $job['items'], 'brain-bank-connector' ), number_format_i18n( $job['items'] ), $when );
		$more = isset( $job['files'] ) ? bbc_files_text( $job['files'] ) : '';
		if ( bbc_files_pending( $job ) ) {
			$more .= ' ' . __( 'Press Resume to send the rest.', 'brain-bank-connector' );
		}

		return trim( $text . ' ' . $more );
	}
	$view = bbc_job_view( $job );
	if ( 'failed' === $job['status'] ) {
		/* translators: 1: reason, 2: time ago */
		return sprintf( __( 'Failed: %1$s (%2$s)', 'brain-bank-connector' ), $job['message'], $when );
	}

	/* translators: 1: parts sent, 2: all parts, 3: time ago */
	return sprintf( __( 'Stopped at part %1$s of %2$s, %3$s', 'brain-bank-connector' ), $view['sent'], $view['chunks'], $when );
}
