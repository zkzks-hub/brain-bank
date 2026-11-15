<?php
/**
 * Tools > Brain Bank, "Change batches": what waits for this site, its list
 * before applying, the apply or undo under way, and recent batches.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** How long the screen trusts its last check before asking Brain Bank again on its own. */
const BBC_SYNC_FRESH = 300;

function bbc_sync_preview_url( $number ) {
	return wp_nonce_url( bbc_page_url( array( 'bbc_sync_preview' => (int) $number ) ), 'bbc_sync_preview_' . (int) $number ) . '#bbc-sync-preview';
}

/** "%s ago" for a Unix time. */
function bbc_ago( $time ) {
	/* translators: %s: time ago */
	return sprintf( __( '%s ago', 'brain-bank-connector' ), human_time_diff( (int) $time ) );
}

/** A time Brain Bank gave (ISO 8601) as "%s ago", or ''. */
function bbc_ago_iso( $iso ) {
	$time = is_string( $iso ) ? strtotime( $iso ) : false;

	return $time ? bbc_ago( $time ) : '';
}

function bbc_sync_button( $label, $number, $mode, $primary = false ) {
	printf(
		'<button type="button" class="button %1$s bbc-sync-run" data-number="%2$d" data-mode="%3$s" %4$s>%5$s</button> ',
		$primary ? 'button-primary' : '',
		(int) $number,
		esc_attr( $mode ),
		disabled( ! bbc_is_configured(), true, false ),
		esc_html( $label )
	);
}

function bbc_render_sync() {
	$configured = bbc_is_configured();
	$status     = bbc_sync_status();
	// Ask Brain Bank on its own when the last check is old, but never hold the page long.
	if ( $configured && ( empty( $status['at'] ) || time() - (int) $status['at'] > BBC_SYNC_FRESH ) ) {
		$status = bbc_sync_status( true, 8 );
	}
	$data  = isset( $status['data'] ) && is_array( $status['data'] ) ? $status['data'] : array();
	$job   = bbc_get_sync_job();
	$ready = isset( $data['ready'] ) && is_array( $data['ready'] ) ? $data['ready'] : null;
	$undo  = isset( $data['undoable'] ) && is_array( $data['undoable'] ) ? $data['undoable'] : null;
	$log   = get_option( 'bbc_sync_log', array() );
	?>
	<h2 id="bbc-sync"><?php esc_html_e( 'Change batches', 'brain-bank-connector' ); ?></h2>
	<p><?php esc_html_e( 'Brain Bank prepares a change batch when the facts your company makes public change. Applying it writes those facts on the products it names, shown in the product tab; nothing else of a product changes.', 'brain-bank-connector' ); ?></p>
	<div class="bbc-sync" aria-labelledby="bbc-sync">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bbc-sync-check">
			<input type="hidden" name="action" value="bbc_sync_check">
			<?php wp_nonce_field( 'bbc_sync_check' ); ?>
			<?php submit_button( __( 'Check for changes', 'brain-bank-connector' ), 'secondary', 'submit', false, $configured ? array() : array( 'disabled' => 'disabled' ) ); ?>
			<?php if ( ! empty( $status['at'] ) ) : ?>
				<span class="bbc-last-ping <?php echo $status['ok'] ? 'is-ok' : 'is-bad'; ?>">
					<?php
					echo esc_html(
						$status['ok']
							/* translators: %s: time ago */
							? sprintf( __( 'Last checked %s.', 'brain-bank-connector' ), bbc_ago( $status['at'] ) )
							/* translators: 1: reason, 2: time ago */
							: sprintf( __( 'Last check failed (%1$s), %2$s.', 'brain-bank-connector' ), bbc_error_text( $status['error'] ), bbc_ago( $status['at'] ) )
					);
					?>
				</span>
			<?php endif; ?>
		</form>

		<p class="bbc-sync-state" id="bbc-sync-state" role="status" aria-live="polite"></p>

		<?php if ( $job ) : ?>
			<div class="bbc-sync-box is-working">
				<p><strong>
					<?php
					echo esc_html(
						sprintf(
							'undo' === $job['mode']
								/* translators: 1: batch number, 2: products done, 3: all products */
								? __( 'Undoing change batch %1$d stopped at %2$s of %3$s products.', 'brain-bank-connector' )
								/* translators: 1: batch number, 2: products done, 3: all products */
								: __( 'Applying change batch %1$d stopped at %2$s of %3$s products.', 'brain-bank-connector' ),
							(int) $job['number'],
							number_format_i18n( (int) $job['done'] ),
							number_format_i18n( (int) $job['total'] )
						)
					);
					?>
				</strong> <?php echo esc_html( bbc_ago( $job['updated_at'] ) ); ?></p>
				<p>
					<?php bbc_sync_button( __( 'Resume', 'brain-bank-connector' ), $job['number'], $job['mode'], true ); ?>
					<?php if ( 'apply' === $job['mode'] ) : ?>
						<?php bbc_sync_button( __( 'Undo instead', 'brain-bank-connector' ), $job['number'], 'undo' ); ?>
					<?php endif; ?>
				</p>
			</div>
		<?php elseif ( $ready ) : ?>
			<div class="bbc-sync-box">
				<p><strong>
					<?php
					/* translators: %d: batch number */
					echo esc_html( sprintf( __( 'Change batch %d waits to be applied.', 'brain-bank-connector' ), (int) $ready['number'] ) );
					?>
				</strong> <?php echo esc_html( bbc_sync_numbers( $ready ) ); ?></p>
				<?php if ( ! empty( $ready['facts_removed'] ) ) : ?>
					<p class="bbc-bad">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of facts */
								_n( '%s fact this site shows is no longer public, or has a new value. Apply this batch soon.', '%s facts this site shows are no longer public, or have a new value. Apply this batch soon.', (int) $ready['facts_removed'], 'brain-bank-connector' ),
								number_format_i18n( (int) $ready['facts_removed'] )
							)
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( ! empty( $ready['full'] ) ) : ?>
					<p><?php esc_html_e( 'A full batch: every product is written again, and products it does not name are cleared.', 'brain-bank-connector' ); ?></p>
				<?php endif; ?>
				<p>
					<a class="button" href="<?php echo esc_url( bbc_sync_preview_url( $ready['number'] ) ); ?>"><?php esc_html_e( 'See the list', 'brain-bank-connector' ); ?></a>
					<?php bbc_sync_button( __( 'Apply', 'brain-bank-connector' ), $ready['number'], 'apply', true ); ?>
				</p>
			</div>
		<?php elseif ( $status['ok'] ) : ?>
			<p><?php esc_html_e( 'Nothing waits: this site shows what Brain Bank publishes.', 'brain-bank-connector' ); ?></p>
		<?php endif; ?>

		<?php if ( ! $job && $undo && 'applied' === $undo['status'] ) : ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: batch number, 2: site user, 3: time ago */
						__( 'Latest applied: change batch %1$d, by %2$s, %3$s.', 'brain-bank-connector' ),
						(int) $undo['number'],
						'' !== (string) $undo['applied_by'] ? (string) $undo['applied_by'] : __( 'a site user', 'brain-bank-connector' ),
						bbc_ago_iso( $undo['applied_at'] )
					)
				);
				?>
				<?php bbc_sync_button( __( 'Undo', 'brain-bank-connector' ), $undo['number'], 'undo' ); ?>
			</p>
		<?php endif; ?>

		<?php bbc_render_sync_preview(); ?>

		<?php if ( is_array( $log ) && $log ) : ?>
			<details class="bbc-notes">
				<summary><?php esc_html_e( 'Done on this site', 'brain-bank-connector' ); ?></summary>
				<ul>
					<?php foreach ( array_slice( $log, 0, 5 ) as $entry ) : ?>
						<li>
							<?php
							echo esc_html(
								sprintf(
									'undo' === $entry['mode']
										/* translators: 1: batch number, 2: products, 3: user, 4: time ago */
										? __( 'Change batch %1$d undone (%2$s products) by %3$s, %4$s.', 'brain-bank-connector' )
										/* translators: 1: batch number, 2: products, 3: user, 4: time ago */
										: __( 'Change batch %1$d applied (%2$s products) by %3$s, %4$s.', 'brain-bank-connector' ),
									(int) $entry['number'],
									number_format_i18n( (int) $entry['done'] ),
									'' !== (string) $entry['user'] ? (string) $entry['user'] : __( 'a site user', 'brain-bank-connector' ),
									bbc_ago( $entry['at'] )
								)
							);
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * "See the list": the products of a batch with their facts now and after,
 * one page of Brain Bank's list. Nothing is written.
 */
function bbc_render_sync_preview() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked below.
	if ( empty( $_GET['bbc_sync_preview'] ) ) {
		return;
	}
	$number = absint( $_GET['bbc_sync_preview'] );
	$after  = isset( $_GET['bbc_after'] ) ? absint( $_GET['bbc_after'] ) : 0;
	$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
	// phpcs:enable
	if ( ! wp_verify_nonce( $nonce, 'bbc_sync_preview_' . $number ) ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This link has expired. Press "See the list" again.', 'brain-bank-connector' ) . '</p></div>';

		return;
	}
	$result = bbc_api( 'POST', '/site-batches/' . $number . '/items', array( 'for' => 'preview', 'after' => $after, 'limit' => 50 ), 20 );
	?>
	<section id="bbc-sync-preview" class="bbc-preview" aria-labelledby="bbc-sync-preview-title" tabindex="-1">
		<h3 id="bbc-sync-preview-title">
			<?php
			/* translators: %d: batch number */
			echo esc_html( sprintf( __( 'Change batch %d, product by product', 'brain-bank-connector' ), $number ) );
			?>
		</h3>
		<?php if ( 200 !== $result['code'] || ! isset( $result['data']['items'] ) || ! is_array( $result['data']['items'] ) ) : ?>
			<p class="bbc-bad"><?php echo esc_html( bbc_error_text( $result['error'] ? $result['error'] : 'invalid', $result['detail'] ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Nothing was written. Each product gets the list on the right; facts no longer public are left out when you apply.', 'brain-bank-connector' ); ?></p>
			<table class="widefat striped bbc-sync-list">
				<caption class="screen-reader-text"><?php esc_html_e( 'Products in this change batch', 'brain-bank-connector' ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Product', 'brain-bank-connector' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Shows now', 'brain-bank-connector' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Shows after', 'brain-bank-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $result['data']['items'] as $item ) : ?>
					<?php
					$id    = isset( $item['site_id'] ) ? absint( $item['site_id'] ) : 0;
					$post  = $id ? get_post( $id ) : null;
					$now   = bbc_product_facts( $id );
					$after_facts = isset( $item['facts'] ) && is_array( $item['facts'] ) ? bbc_clean_facts( $item['facts'] ) : array();
					?>
					<tr>
						<th scope="row">
							<?php if ( $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) : ?>
								<a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
							<?php else : ?>
								<?php
								/* translators: %d: product id */
								echo esc_html( sprintf( __( 'Product #%d (not on this site)', 'brain-bank-connector' ), $id ) );
								?>
							<?php endif; ?>
						</th>
						<td><?php bbc_render_fact_list( $now ); ?></td>
						<td><?php bbc_render_fact_list( $after_facts ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( null !== $result['data']['next'] ) : ?>
				<p><a href="<?php echo esc_url( add_query_arg( 'bbc_after', absint( $result['data']['next'] ), bbc_sync_preview_url( $number ) ) ); ?>"><?php esc_html_e( 'Next products', 'brain-bank-connector' ); ?></a></p>
			<?php endif; ?>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( bbc_page_url() . '#bbc-sync' ); ?>"><?php esc_html_e( 'Close', 'brain-bank-connector' ); ?></a></p>
	</section>
	<?php
}

function bbc_render_fact_list( array $facts ) {
	if ( ! $facts ) {
		echo '<span class="description">' . esc_html__( 'Nothing', 'brain-bank-connector' ) . '</span>';

		return;
	}
	echo '<ul class="bbc-fact-list">';
	foreach ( $facts as $fact ) {
		$value = $fact['value'] . ( $fact['unit'] ? ' ' . $fact['unit'] : '' );
		echo '<li>' . esc_html( $fact['attribute'] . ': ' . $value ) . '</li>';
	}
	echo '</ul>';
}
