<?php
namespace VCAP\Admin;

use VCAP\Delivery;
use VCAP\Voucher;
use VCAP\VoucherRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Issued vouchers: list/search/filter/export, detail view, edits, balance adjustments, resend, void.
 */
final class VoucherAdmin {
	/** Whether the last adjust() booked a change (a refused form may be sent again, see FormToken). */
	private bool $booked = false;

	public function __construct( private VoucherRepository $repo ) {}

	public function register(): void {
		add_action( 'admin_post_vcap_voucher_action', array( $this, 'handle_action' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk' ) );
		add_action( 'admin_post_vcap_export', array( $this, 'export' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		Flash::register();
		( new Onboarding() )->register();
	}

	/** Plain-text amount for notices and history notes (wc_price without markup). */
	private static function money( float $amount, string $currency ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	private function can(): bool {
		return current_user_can( 'vcap_manage_vouchers' ) || current_user_can( 'manage_woocommerce' );
	}

	/** Raising a remaining value creates value: own right "vcap_increase_balance" (shop managers always). */
	public static function can_increase(): bool {
		return current_user_can( 'vcap_increase_balance' ) || current_user_can( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by Install.
	}

	public function notices(): void {
		$schema_error = (string) get_option( \VCAP\Install::SCHEMA_ERROR_OPTION, '' );
		if ( '' !== $schema_error && current_user_can( 'manage_woocommerce' ) ) {
			/* translators: %s: technical details */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Voucher Captain could not complete its database update (%s). Vouchers may not be redeemed reliably until it succeeds; the update is retried automatically. Check the database permissions or contact your host.', 'voucher-captain' ), $schema_error ) ) . '</p></div>';
		}
		$upload_error = (string) get_option( 'vcap_upload_dir_error', '' );
		if ( '' !== $upload_error && current_user_can( 'manage_woocommerce' ) ) {
			/* translators: %s: folder path */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Voucher Captain could not create or protect its private folder %s (PDFs, fonts). Check the folder permissions; until then PDF vouchers may fail or be reachable without protection.', 'voucher-captain' ), $upload_error ) ) . '</p></div>';
		}
		$this->undelivered_notice();
		if ( empty( $_GET['vcap_msg'] ) || ! $this->can() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$messages = array(
			'saved'       => __( 'Voucher saved.', 'voucher-captain' ),
			'resent'      => __( 'Voucher email sent.', 'voucher-captain' ),
			'voided'      => __( 'Voucher voided.', 'voucher-captain' ),
			'reactivated' => __( 'Voucher reactivated.', 'voucher-captain' ),
			'adjusted'    => __( 'Balance updated.', 'voucher-captain' ),
			'adjust_failed' => __( 'Balance could not be saved. Check the database tables and try again.', 'voucher-captain' ),
			'redeemed_store' => __( 'Voucher marked as redeemed in the store.', 'voucher-captain' ),
			'redeem_failed'  => __( 'The voucher was not redeemed: it is no longer active.', 'voucher-captain' ),
			'reversed'       => __( 'Redemption cancelled; the value was booked back.', 'voucher-captain' ),
			'action_failed' => __( 'The change could not be saved completely. Check the voucher history and the WooCommerce coupon.', 'voucher-captain' ),
			'bulk'        => __( 'Bulk action completed.', 'voucher-captain' ),
			'issued'      => __( 'Vouchers generated.', 'voucher-captain' ),
			'none'        => __( 'No new vouchers were needed for this order.', 'voucher-captain' ),
		);
		/** Extra messages for connector actions (keys ending in "_failed" are shown as errors). */
		$messages = (array) apply_filters( 'vcap_voucher_admin_messages', $messages );
		$key      = sanitize_key( $_GET['vcap_msg'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $messages[ $key ] ) ) {
			$notice_class = str_ends_with( $key, '_failed' ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible"><p>' . esc_html( $messages[ $key ] ) . '</p></div>';
		}
	}

	/** Vouchers that are due but never reached anyone: shown on the voucher screens and the dashboard. */
	private function undelivered_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! $this->can() || ! ( str_contains( (string) $screen->id, 'vcap' ) || 'dashboard' === $screen->id ) ) {
			return;
		}
		if ( ! empty( $_GET['undelivered'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- the filtered list is shown already.
			return;
		}
		$count = $this->repo->undelivered_count();
		if ( $count < 1 ) {
			return;
		}
		$url      = add_query_arg( array( 'page' => 'vcap-vouchers', 'undelivered' => 'yes' ), admin_url( 'admin.php' ) );
		$given_up = min( $count, $this->repo->given_up_count() );
		$text     = sprintf(
			/* translators: %d: number of vouchers */
			_n( '%d voucher has not been delivered (email failed, no valid address or email disabled). Delivery is retried automatically with growing pauses; you can also send it again yourself.', '%d vouchers have not been delivered (email failed, no valid address or email disabled). Delivery is retried automatically with growing pauses; you can also send them again yourself.', $count, 'voucher-captain' ),
			$count
		);
		if ( $given_up > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of vouchers */
				_n( '%d of them is no longer retried after repeated failures and has to be sent again by hand.', '%d of them are no longer retried after repeated failures and have to be sent again by hand.', $given_up, 'voucher-captain' ),
				$given_up
			);
		}
		echo '<div class="notice ' . ( $given_up > 0 ? 'notice-error' : 'notice-warning' ) . '"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Show them', 'voucher-captain' ) . '</a></p></div>';
	}

	public function page(): void {
		if ( ! $this->can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'voucher-captain' ) );
		}
		$id = absint( $_GET['voucher'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $id ) {
			$this->detail( $id );
			return;
		}
		$table = new VouchersListTable( $this->repo );
		$table->prepare_items();
		echo '<div class="wrap vcap-wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Issued vouchers', 'voucher-captain' ) . '</h1>';
		if ( IssueVoucher::can() ) {
			echo ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . IssueVoucher::SLUG ) ) . '">' . esc_html__( 'New voucher', 'voucher-captain' ) . '</a>';
		}
		echo ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=vcap-scanner' ) ) . '">' . esc_html__( 'Open scanner', 'voucher-captain' ) . '</a><hr class="wp-header-end">';
		$table->views();
		// Single GET form (like core list tables): search, filters, pagination and bulk actions.
		// Bulk "Void" revokes Pass Captain tickets and cannot be undone by reactivating: ask first (assets/js/admin.js).
		echo '<form method="get" class="vcap-list-form" data-bulk-void-confirm="' . esc_attr__( 'Void the selected vouchers? They can no longer be redeemed; tickets they were exchanged for in Pass Captain are revoked and not reissued when a voucher is reactivated.', 'voucher-captain' ) . '"><input type="hidden" name="page" value="vcap-vouchers" />';
		if ( ! empty( $_GET['status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( $_GET['status'] ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( ! empty( $_GET['product'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// M12-54: the product filter of the link on the product screen stays while searching and paging.
			echo '<input type="hidden" name="product" value="' . esc_attr( (string) absint( $_GET['product'] ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		wp_nonce_field( 'vcap_bulk', 'vcap_bulk_nonce', false );
		// RV-P5-9: the search also finds the exact voucher number – said so while numbers are given.
		$table->search_box( \VCAP\VoucherNumber::enabled() && \VCAP\Install::voucher_number_ready() ? __( 'Search code, voucher no., email, name, order', 'voucher-captain' ) : __( 'Search code, email, name, order', 'voucher-captain' ), 'vcap-search' );
		$table->display();
		echo '</form></div>';
	}

	private function detail( int $id ): void {
		$v = $this->repo->get( $id );
		if ( ! $v ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Voucher not found.', 'voucher-captain' ) . '</p></div>';
			return;
		}
		$order   = $v->order();
		$product = $v->product();
		$back    = admin_url( 'admin.php?page=vcap-vouchers' );
		$form    = static function ( string $do, string $label, string $class = 'button', array $extra = array(), string $confirm = '' ) use ( $v ): void {
			if ( '' === $confirm && 'void' === $do ) {
				$confirm = __( 'Void this voucher? It can no longer be redeemed; tickets it was exchanged for in Pass Captain are revoked.', 'voucher-captain' );
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vcap-inline-form"' . ( '' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
			echo '<input type="hidden" name="action" value="vcap_voucher_action" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" /><input type="hidden" name="id" value="' . esc_attr( (string) $v->id ) . '" />';
			foreach ( $extra as $k => $val ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $val ) . '" />';
			}
			wp_nonce_field( 'vcap_voucher_' . $v->id );
			echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
		};
		?>
		<div class="wrap vcap-wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( sprintf( /* translators: %s: code */ __( 'Voucher %s', 'voucher-captain' ), $v->code ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to list', 'voucher-captain' ); ?></a>
			<hr class="wp-header-end">

			<div class="vcap-detail-grid">
				<div class="vcap-card">
					<h2><?php esc_html_e( 'Overview', 'voucher-captain' ); ?></h2>
					<table class="widefat striped" role="presentation">
						<tr><th><?php esc_html_e( 'Status', 'voucher-captain' ); ?></th><td><mark class="vcap-status vcap-status--<?php echo esc_attr( $v->status ); ?>"><span><?php echo esc_html( $v->status_label() ); ?></span></mark></td></tr>
						<tr><th><?php esc_html_e( 'Type', 'voucher-captain' ); ?></th><td><?php echo esc_html( Voucher::types()[ $v->type ] ?? $v->type ); ?></td></tr>
						<?php if ( '' !== $v->voucher_number ) : // RV-P5-9: the sequential voucher number (SET-VC-13). ?>
							<tr><th><?php esc_html_e( 'Voucher no.', 'voucher-captain' ); ?></th><td><?php echo esc_html( $v->voucher_number ); ?></td></tr>
						<?php endif; ?>
						<tr><th><?php esc_html_e( 'Product', 'voucher-captain' ); ?></th><td><?php echo $product ? '<a href="' . esc_url( get_edit_post_link( $v->product_id ) ?: '' ) . '">' . esc_html( $product->get_name() ) . '</a>' : '–'; ?></td></tr>
						<tr><th><?php esc_html_e( 'Order', 'voucher-captain' ); ?></th><td><?php echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '–'; ?></td></tr>
						<tr><th><?php esc_html_e( 'Value', 'voucher-captain' ); ?></th><td><?php echo 'percent' === $v->discount_type ? esc_html( \VCAP\Format::percent( $v->initial_amount ) ) : wp_kses_post( wc_price( $v->initial_amount, array( 'currency' => $v->currency ) ) ); ?></td></tr>
						<?php if ( $v->is_multi_use() ) : ?>
							<tr><th><?php esc_html_e( 'Balance', 'voucher-captain' ); ?></th><td><strong><?php echo wp_kses_post( wc_price( $v->balance, array( 'currency' => $v->currency ) ) ); ?></strong></td></tr>
						<?php endif; ?>
						<?php if ( $v->is_ticket() ) : ?>
							<tr><th><?php esc_html_e( 'Check-ins', 'voucher-captain' ); ?></th><td><?php echo esc_html( $v->checkins . ' / ' . $v->max_checkins ); ?></td></tr>
						<?php endif; ?>
						<tr><th><?php esc_html_e( 'Transferability', 'voucher-captain' ); ?></th><td><?php echo esc_html( $v->transferable_label() ); ?></td></tr>
						<?php if ( '' !== $v->terms ) : ?>
							<tr><th><?php esc_html_e( 'Redemption conditions', 'voucher-captain' ); ?></th><td><?php echo wp_kses_post( nl2br( esc_html( $v->terms ) ) ); ?></td></tr>
						<?php endif; ?>
						<tr><th><?php esc_html_e( 'Usage', 'voucher-captain' ); ?></th><td><?php echo esc_html( array( 'single' => __( 'Single use', 'voucher-captain' ), 'balance' => __( 'Stored balance', 'voucher-captain' ), 'unlimited' => __( 'Reusable', 'voucher-captain' ) )[ $v->usage_mode ] ?? $v->usage_mode ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Coupon', 'voucher-captain' ); ?></th><td><?php echo $v->coupon_id ? '<a href="' . esc_url( get_edit_post_link( $v->coupon_id ) ?: '' ) . '"><code>' . esc_html( strtoupper( $v->code ) ) . '</code></a>' : esc_html__( 'none (ticket)', 'voucher-captain' ); // U11: the code people know, not the internal post ID. ?></td></tr>
						<tr><th><?php esc_html_e( 'Delivered', 'voucher-captain' ); ?></th><td><?php echo $v->delivered_at ? esc_html( \VCAP\LocalDate::from_utc( $v->delivered_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) : '–'; ?></td></tr>
						<tr><th><?php esc_html_e( 'Buyer', 'voucher-captain' ); ?></th><td><?php echo esc_html( trim( $v->buyer_name . ' <' . $v->buyer_email . '>' ) ); ?></td></tr>
					</table>
					<p class="vcap-actions">
						<a class="button" target="_blank" href="<?php echo esc_url( vcap()->downloads->admin_url( $v ) ); ?>"><?php esc_html_e( 'View PDF', 'voucher-captain' ); ?></a>
						<?php
						if ( Voucher::STATUS_SCHEDULED === $v->status ) {
							// H7: a scheduled gift is not sent early by accident – only brought forward on purpose.
							$form(
								'deliver_now',
								__( 'Send now (bring delivery forward)', 'voucher-captain' ),
								'button',
								array(),
								sprintf(
									/* translators: %s: delivery date */
									__( 'This voucher is scheduled for %s. Send it now? It becomes redeemable at once and is not sent again on that date.', 'voucher-captain' ),
									$v->delivery_at ? \VCAP\LocalDate::from_utc( $v->delivery_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '–'
								)
							);
						} elseif ( '' === self::resend_refusal( $v ) ) {
							$form( 'resend_buyer', __( 'Email buyer', 'voucher-captain' ) );
							if ( is_email( $v->recipient_email ) ) {
								$form(
									'resend_recipient',
									__( 'Email recipient', 'voucher-captain' ),
									'button',
									array(),
									'buyer' === $v->send_to
										/* translators: %s: email address */
										? sprintf( __( 'This voucher is set to go to the buyer only. Send it to %s anyway? "Send to" is changed to "Recipient", so later emails go there too.', 'voucher-captain' ), $v->recipient_email )
										: ''
								);
							}
						}
						// M12-84: with several reminders the later ones can still be suppressed after the first was sent.
						$vcap_reminders = array_column( array_filter( $this->repo->events( $v->id ), static fn( $e ) => 'expiry_reminder' === $e['event'] ), 'note' );
						if ( $v->expires_at && ! array_filter( $vcap_reminders, static fn( $n ) => ! str_starts_with( (string) $n, \VCAP\Delivery::REMINDER_NOTE_PREFIX ) ) ) {
							$form( 'suppress_reminder', __( 'No expiry reminder', 'voucher-captain' ) );
						}
						if ( ! $v->is_ticket() && ! $v->is_multi_use() && Voucher::STATUS_ACTIVE === $v->status && ! $v->is_expired() ) {
							// Redeemed in the store without the scanner: booked like the scanner (redemption journal).
							$form( 'redeem_store', __( 'Mark as redeemed (store)', 'voucher-captain' ), 'button', array(), __( 'Mark this voucher as redeemed in the store? It can then no longer be used; the redemption is recorded in the history and the redemption journal.', 'voucher-captain' ) );
						}
						if ( Voucher::STATUS_VOID === $v->status ) {
							if ( self::can_increase() ) {
								$refund_void = vcap()->issuer->voided_after_refund( $v );
								$form(
									'reactivate',
									__( 'Reactivate', 'voucher-captain' ),
									'button',
									$refund_void ? array( 'after_refund' => '1' ) : array(),
									$refund_void ? __( 'This voucher was voided because its purchase was refunded or cancelled. Reactivate it only if the customer did not get the money back – otherwise the value is paid out twice. Reactivate anyway?', 'voucher-captain' ) : ''
								);
							}
						} else {
							// Voiding needs a reason: it is kept in the history and the CSV export (audit).
							echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vcap-inline-form">';
							echo '<input type="hidden" name="action" value="vcap_voucher_action" /><input type="hidden" name="do" value="void" /><input type="hidden" name="id" value="' . esc_attr( (string) $v->id ) . '" />';
							wp_nonce_field( 'vcap_voucher_' . $v->id );
							echo '<label class="screen-reader-text" for="vcap-void-reason">' . esc_html__( 'Reason', 'voucher-captain' ) . '</label>';
							echo '<input type="text" id="vcap-void-reason" name="reason" required maxlength="200" placeholder="' . esc_attr__( 'Reason (required)', 'voucher-captain' ) . '" /> ';
							echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Void voucher', 'voucher-captain' ) . '</button></form>';
						}
						$this->reissue_form( $v );
						/** Extra buttons for connectors: call $form( $do, $label, $class, $extra_fields, $confirm_text ) and handle $do in vcap_voucher_admin_action. */
						do_action( 'vcap_voucher_admin_actions', $v, $form );
						?>
					</p>
				</div>

				<div class="vcap-card">
					<h2><?php esc_html_e( 'Edit', 'voucher-captain' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="vcap_voucher_action" />
						<input type="hidden" name="do" value="save" />
						<input type="hidden" name="id" value="<?php echo esc_attr( (string) $v->id ); ?>" />
						<?php wp_nonce_field( 'vcap_voucher_' . $v->id ); ?>
						<table class="form-table" role="presentation">
							<tr><th><label for="vcap-rn"><?php esc_html_e( 'Recipient name', 'voucher-captain' ); ?></label></th><td><input class="regular-text" id="vcap-rn" name="recipient_name" value="<?php echo esc_attr( $v->recipient_name ); ?>" /></td></tr>
							<tr><th><label for="vcap-re"><?php esc_html_e( 'Recipient email', 'voucher-captain' ); ?></label></th><td><input class="regular-text" type="email" id="vcap-re" name="recipient_email" value="<?php echo esc_attr( $v->recipient_email ); ?>" /></td></tr>
							<tr><th><label for="vcap-msg"><?php esc_html_e( 'Message', 'voucher-captain' ); ?></label></th><td><textarea class="large-text" rows="3" id="vcap-msg" name="message"><?php echo esc_textarea( $v->message ); ?></textarea></td></tr>
							<tr><th><label for="vcap-send"><?php esc_html_e( 'Send to', 'voucher-captain' ); ?></label></th><td>
								<select id="vcap-send" name="send_to">
									<?php foreach ( array( 'buyer' => __( 'Buyer', 'voucher-captain' ), 'recipient' => __( 'Recipient', 'voucher-captain' ), 'both' => __( 'Both', 'voucher-captain' ) ) as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $v->send_to, $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td></tr>
							<tr><th><label for="vcap-exp"><?php esc_html_e( 'Expiry date', 'voucher-captain' ); ?></label></th><td><input type="date" id="vcap-exp" name="expires_at" min="<?php echo esc_attr( self::expiry_bounds()[0] ); ?>" max="<?php echo esc_attr( self::expiry_bounds()[1] ); ?>" value="<?php echo esc_attr( $v->expires_at ? get_date_from_gmt( $v->expires_at, 'Y-m-d' ) : '' ); ?>" /> <label><input type="checkbox" name="expires_never" value="1" <?php checked( ! $v->expires_at ); ?> /> <?php esc_html_e( 'Never expires', 'voucher-captain' ); ?></label></td></tr>
							<tr><th><label for="vcap-del"><?php esc_html_e( 'Delivery date', 'voucher-captain' ); ?></label></th><td><input type="datetime-local" id="vcap-del" name="delivery_at" value="<?php echo esc_attr( $v->delivery_at && ! $v->delivered_at ? get_date_from_gmt( $v->delivery_at, 'Y-m-d\TH:i' ) : '' ); ?>" /> <span class="description"><?php esc_html_e( 'Set a future date to (re)schedule delivery.', 'voucher-captain' ); ?></span></td></tr>
							<?php if ( $v->is_ticket() ) : ?>
								<tr><th><label for="vcap-mc"><?php esc_html_e( 'Admissions', 'voucher-captain' ); ?></label></th><td><input type="number" min="1" id="vcap-mc" name="max_checkins" value="<?php echo esc_attr( (string) $v->max_checkins ); ?>" /></td></tr>
							<?php endif; ?>
						</table>
						<?php submit_button( __( 'Save voucher', 'voucher-captain' ) ); ?>
					</form>

					<?php if ( $v->is_multi_use() || 'single' !== $v->usage_mode ) : ?>
						<h2><?php esc_html_e( 'Adjust balance', 'voucher-captain' ); ?></h2>
						<?php
						$face = 'percent' === $v->discount_type ? 0.0 : (float) $v->initial_amount;
						?>
						<p class="description">
							<?php
							/* translators: 1: remaining value, 2: face value */
							echo esc_html( sprintf( __( 'Remaining value: %1$s of %2$s.', 'voucher-captain' ), self::money( (float) $v->balance, $v->currency ), self::money( $face, $v->currency ) ) );
							$held = $v->is_multi_use() ? vcap()->coupons->open_holds( $v ) : 0.0;
							if ( $held > 0 ) {
								echo ' ' . esc_html(
									/* translators: %s: reserved amount */
									sprintf( __( 'In addition, %s is reserved for unpaid orders or external redemptions (returned to the remaining value if they are not completed).', 'voucher-captain' ), self::money( $held, $v->currency ) )
								);
							}
							?>
						</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vcap-balance-adjust"
							data-face="<?php echo esc_attr( (string) $face ); ?>"
							data-balance="<?php echo esc_attr( (string) $v->balance ); ?>"
							data-confirm-add="<?php /* translators: %s: amount entered */ echo esc_attr__( 'Add %s to the remaining value? The change is recorded in the history.', 'voucher-captain' ); ?>"
							data-confirm-set="<?php /* translators: %s: amount entered */ echo esc_attr__( 'Set the remaining value to %s? The current value is replaced and the change is recorded in the history.', 'voucher-captain' ); ?>"
							data-confirm-above="<?php /* translators: %s: face value */ echo esc_attr( sprintf( __( 'This is more than the face value of %s.', 'voucher-captain' ), self::money( $face, $v->currency ) ) ); ?>">
							<input type="hidden" name="action" value="vcap_voucher_action" />
							<input type="hidden" name="do" value="adjust" />
							<input type="hidden" name="confirm_above" value="" />
							<input type="hidden" name="id" value="<?php echo esc_attr( (string) $v->id ); ?>" />
							<?php wp_nonce_field( 'vcap_voucher_' . $v->id ); ?>
							<?php echo FormToken::field(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in field(). ?>
							<label class="screen-reader-text" for="vcap-adj-mode"><?php esc_html_e( 'Mode', 'voucher-captain' ); ?></label>
							<select name="mode" id="vcap-adj-mode">
								<option value="redeem"><?php esc_html_e( 'Redeem in store', 'voucher-captain' ); ?></option>
								<option value="subtract"><?php esc_html_e( 'Correction: deduct', 'voucher-captain' ); ?></option>
								<?php if ( self::can_increase() ) : ?>
									<option value="add"><?php esc_html_e( 'Correction: add', 'voucher-captain' ); ?></option>
								<?php endif; ?>
								<option value="set"><?php esc_html_e( 'Correction: set to', 'voucher-captain' ); ?></option>
							</select>
							<label class="screen-reader-text" for="vcap-adj-amount"><?php esc_html_e( 'Amount', 'voucher-captain' ); ?></label>
							<input type="text" class="wc_input_price short" id="vcap-adj-amount" name="amount" required />
							<label class="screen-reader-text" for="vcap-adj-note"><?php esc_html_e( 'Note', 'voucher-captain' ); ?></label>
							<input type="text" id="vcap-adj-note" name="note" placeholder="<?php esc_attr_e( 'Reason (required for corrections)', 'voucher-captain' ); ?>" maxlength="200" />
							<button type="submit" class="button"><?php esc_html_e( 'Apply', 'voucher-captain' ); ?></button>
						</form>
						<?php
						wp_add_inline_script(
							'vcap-admin',
							"document.addEventListener('submit',function(e){var f=e.target;var m=f.elements&&f.elements.mode?f.elements.mode.value:'';if(!f.classList||!f.classList.contains('vcap-balance-adjust')||('set'!==m&&'add'!==m)){return;}var raw=(f.elements.amount.value||'').replace(/[^0-9.,]/g,'');var n=parseFloat(raw.indexOf(',')>-1?raw.replace(/\\./g,'').replace(',','.'):raw);var face=parseFloat(f.getAttribute('data-face'))||0;var after='add'===m?(parseFloat(f.getAttribute('data-balance'))||0)+n:n;var msg=f.getAttribute('add'===m?'data-confirm-add':'data-confirm-set').replace('%s',f.elements.amount.value);var above=face>0&&after>face;if(above){msg+='\\n\\n'+f.getAttribute('data-confirm-above');}f.elements.confirm_above.value=above?'1':'';if(!window.confirm(msg)){e.preventDefault();f.elements.confirm_above.value='';}});"
						);
						?>
					<?php endif; ?>

					<?php if ( $v->fields ) : ?>
						<h2><?php esc_html_e( 'Personalisation', 'voucher-captain' ); ?></h2>
						<table class="widefat striped" role="presentation">
							<?php foreach ( $v->fields as $key => $field ) : ?>
								<tr><th><?php echo esc_html( $field['label'] ?? $key ); ?> <code>{field:<?php echo esc_html( $key ); ?>}</code></th><td><?php echo esc_html( $field['value'] ?? '' ); ?></td></tr>
							<?php endforeach; ?>
						</table>
					<?php endif; ?>
				</div>
			</div>

			<div class="vcap-card">
				<h2><?php esc_html_e( 'History', 'voucher-captain' ); ?></h2>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Date', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'Event', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'Amount', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'Balance after', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'Order', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'User', 'voucher-captain' ); ?></th><th><?php esc_html_e( 'Note', 'voucher-captain' ); ?></th></tr></thead>
					<tbody>
					<?php
					$labels = VoucherRepository::event_labels();
					// B15: the history in pages of HISTORY_PER_PAGE, newest first.
					$h_pages = max( 1, (int) ceil( $this->repo->event_count( $v->id ) / self::HISTORY_PER_PAGE ) );
					$h_page  = min( $h_pages, max( 1, absint( $_GET['history_page'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects a page.
					foreach ( $this->repo->events_page( $v->id, self::HISTORY_PER_PAGE, $h_page ) as $e ) :
						$user = $e['user_id'] ? get_userdata( (int) $e['user_id'] ) : null;
						// A redemption without an order (counter, admin deduction) can be cancelled with a reason.
						// DEC-D3-3: the reversal flag (an option read) only for such rows, not for every history row.
						$reversible = \VCAP\Tickets::reversal_flag_matters( $e, $v ) && '' === \VCAP\Tickets::reversal_refusal( $e, $v, get_current_user_id(), true, time(), \VCAP\Tickets::is_reversed( (int) $e['id'] ) );
						?>
						<tr>
							<td><?php echo esc_html( \VCAP\LocalDate::from_utc( $e['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
							<td><?php echo esc_html( $labels[ $e['event'] ] ?? $e['event'] ); ?></td>
							<td><?php echo null !== $e['amount'] && 'checkin' !== $e['event'] && 'checkin_undo' !== $e['event'] ? wp_kses_post( wc_price( (float) $e['amount'], array( 'currency' => $v->currency ) ) ) : esc_html( null !== $e['amount'] ? (string) (int) $e['amount'] : '' ); ?></td>
							<td><?php echo null !== $e['balance_after'] ? wp_kses_post( wc_price( (float) $e['balance_after'], array( 'currency' => $v->currency ) ) ) : ''; ?></td>
							<td><?php echo \VCAP\Format::order_link( $e['order_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in order_link(). ?></td>
							<td><?php echo $user ? esc_html( $user->display_name ) : '—'; ?><?php echo ! empty( $e['source'] ) ? ' <small>(' . esc_html( \VCAP\Source::labels()[ $e['source'] ] ?? (string) $e['source'] ) . ')</small>' : ''; ?></td>
							<td>
								<?php echo esc_html( \VCAP\Note::render( (string) $e['note'] ) ); ?>
								<?php if ( $reversible ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vcap-inline-form vcap-reverse-form" data-confirm="<?php echo esc_attr__( 'Cancel this redemption and book the value back to the voucher? This is recorded in the history and the redemption journal.', 'voucher-captain' ); ?>">
										<input type="hidden" name="action" value="vcap_voucher_action" /><input type="hidden" name="do" value="reverse_redemption" /><input type="hidden" name="id" value="<?php echo esc_attr( (string) $v->id ); ?>" /><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $e['id'] ); ?>" />
										<?php wp_nonce_field( 'vcap_voucher_' . $v->id ); ?>
										<label class="screen-reader-text" for="vcap-reverse-<?php echo esc_attr( (string) $e['id'] ); ?>"><?php esc_html_e( 'Reason', 'voucher-captain' ); ?></label>
										<input type="text" id="vcap-reverse-<?php echo esc_attr( (string) $e['id'] ); ?>" name="reason" required maxlength="200" placeholder="<?php esc_attr_e( 'Reason (required)', 'voucher-captain' ); ?>" />
										<button type="submit" class="button button-small"><?php esc_html_e( 'Cancel redemption', 'voucher-captain' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $h_pages > 1 ) : ?>
					<p class="vcap-history-pages">
						<?php if ( $h_page > 1 ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( 'history_page', $h_page - 1 ) ); ?>"><?php esc_html_e( 'Newer entries', 'voucher-captain' ); ?></a>
						<?php endif; ?>
						<?php /* translators: 1: current page, 2: number of pages */ echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'voucher-captain' ), $h_page, $h_pages ) ); ?>
						<?php if ( $h_page < $h_pages ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( 'history_page', $h_page + 1 ) ); ?>"><?php esc_html_e( 'Older entries', 'voucher-captain' ); ?></a>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/** B15: history entries per page on the voucher detail screen. */
	public const HISTORY_PER_PAGE = 50;

	private function redirect( string $msg, int $id = 0 ): void {
		$args = array( 'page' => 'vcap-vouchers', 'vcap_msg' => $msg );
		if ( $id ) {
			$args['voucher'] = $id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_action(): void {
		$id = absint( $_POST['id'] ?? 0 );
		check_admin_referer( 'vcap_voucher_' . $id );
		if ( ! $this->can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'voucher-captain' ), 403 );
		}
		$v = $this->repo->get( $id );
		if ( ! $v ) {
			wp_die( esc_html__( 'Voucher not found.', 'voucher-captain' ), 404 );
		}
		$do = sanitize_key( $_POST['do'] ?? '' );
		switch ( $do ) {
			case 'deliver_now':
				$this->deliver_now( $v );
				$this->redirect( '', $id );
				break;
			case 'resend_buyer':
			case 'resend_recipient':
				$this->resend( $v, 'resend_buyer' === $do ? 'buyer' : 'recipient' );
				$this->redirect( '', $id );
				break;
			case 'suppress_reminder':
				$this->repo->log( $v->id, 'expiry_reminder', null, null, __( 'Suppressed by admin', 'voucher-captain' ) );
				$this->redirect( 'saved', $id );
				break;
			case 'void':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
				$this->redirect( $this->void( $v, sanitize_text_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) ) ), $id );
				break;
			case 'reactivate':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
				$this->redirect( $this->reactivate( $v, ! empty( $_POST['after_refund'] ) ), $id );
				break;
			case 'adjust':
				// One booking per rendered form: a double click or a resent form must not book the amount twice.
				if ( ! FormToken::claim( 'adjust-' . $id ) ) {
					Flash::add( 'warning', __( 'This balance adjustment was already submitted and has not been booked again. Check the history below before entering it once more.', 'voucher-captain' ) );
					$this->redirect( '', $id );
				}
				$this->booked = false;
				$msg          = $this->adjust( $v );
				if ( ! $this->booked ) {
					FormToken::release( 'adjust-' . $id ); // Nothing was booked: the corrected form may be sent again.
				}
				$this->redirect( $msg, $id );
				break;
			case 'redeem_store':
				$this->redirect( $this->redeem_store( $v ), $id );
				break;
			case 'reverse_redemption':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
				$reversed = vcap()->tickets->reverse_redemption( $v, absint( $_POST['event_id'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
				if ( is_wp_error( $reversed ) ) {
					Flash::add( 'error', $reversed->get_error_message() );
					$this->redirect( '', $id );
				}
				$this->redirect( 'reversed', $id );
				break;
			case 'reissue':
				// One reissue per rendered form: a double click must not replace the new code (and mail it) again.
				if ( ! FormToken::claim( 'reissue-' . $id ) ) {
					Flash::add( 'warning', __( 'This reissue was already submitted. Check the code and the history below.', 'voucher-captain' ) );
					$this->redirect( '', $id );
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
				$this->reissue( $v, ! empty( $_POST['send'] ), sanitize_text_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) ) );
				$this->redirect( '', $id );
				break;
			case 'save':
				$this->redirect( $this->save( $v ) ? 'saved' : '', $id );
				break;
			default:
				/** Connector actions: return the message key to show ('' = not handled). */
				$msg = (string) apply_filters( 'vcap_voucher_admin_action', '', $do, $v );
				if ( '' !== $msg ) {
					$this->redirect( sanitize_key( $msg ), $id );
				}
		}
		$this->redirect( '', $id );
	}

	/**
	 * "Send now" (AP-Q2-4): an exception while delivering (PDF, mail system, a connector) is reported as a notice
	 * and logged instead of ending in a white screen; the regular retry stays scheduled.
	 */
	public function deliver_now( Voucher $v ): bool {
		try {
			$sent = (bool) vcap()->delivery->deliver_now( $v );
		} catch ( \Throwable $e ) {
			$message = \VCAP\Mask::addresses( mb_substr( $e->getMessage(), 0, 200 ) );
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Send now failed for voucher ' . $v->id . ': ' . $message, array( 'source' => 'voucher-captain' ) );
			}
			$this->repo->log( $v->id, 'delivery_failed', null, null, \VCAP\Note::make( 'delivery_error', array( $message ) ) );
			// "Send now" removed the planned delivery before the error: plan the next attempt again.
			$args = array( 'voucher_id' => $v->id );
			if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'vcap_deliver_voucher', $args, \VCAP\Delivery::GROUP ) ) {
				as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, 'vcap_deliver_voucher', $args, \VCAP\Delivery::GROUP );
			}
			Flash::add( 'error', __( 'The voucher could not be delivered now because of an error (details in the voucher history and the WooCommerce log). It is retried automatically.', 'voucher-captain' ) );
			return false;
		}
		if ( $sent ) {
			Flash::add( 'success', __( 'The voucher was sent now and is redeemable.', 'voucher-captain' ) );
		} else {
			Flash::add( 'error', Voucher::STATUS_SCHEDULED === $v->status ? __( 'The voucher could not be delivered now – see its history for the reason. It is retried automatically.', 'voucher-captain' ) : __( 'This voucher is not scheduled (any more).', 'voucher-captain' ) );
		}
		return $sent;
	}

	/**
	 * Single "Reactivate" action (AP-S2-2, AP-S2-3): only void vouchers, only with the right to raise balances, and a
	 * voucher voided because its purchase was refunded or cancelled only with the explicit confirmation $after_refund.
	 *
	 * @return string Message key for redirect() ('' when a notice was added instead).
	 */
	public function reactivate( Voucher $v, bool $after_refund = false ): string {
		if ( Voucher::STATUS_VOID !== $v->status ) {
			Flash::add( 'error', __( 'Only void vouchers can be reactivated. Nothing was changed.', 'voucher-captain' ) );
			return '';
		}
		if ( ! self::can_increase() ) {
			Flash::add( 'error', __( 'Reactivating a voucher gives its value back: you need the right to raise voucher balances. Nothing was changed.', 'voucher-captain' ) );
			return '';
		}
		if ( ! $after_refund && vcap()->issuer->voided_after_refund( $v ) ) {
			Flash::add( 'error', __( 'This voucher was voided because its purchase was refunded or cancelled. It was not reactivated: confirm the reactivation on the voucher screen only if the customer did not get the money back.', 'voucher-captain' ) );
			return '';
		}
		return vcap()->issuer->reactivate( $v, $after_refund ) ? 'reactivated' : 'action_failed';
	}

	/**
	 * Why a voucher must not be emailed by hand (H7), '' when it may: a scheduled gift would arrive early with a
	 * code that does not work yet (use "Send now" instead), a void, expired or used-up voucher is no gift any more.
	 */
	public static function resend_refusal( Voucher $v ): string {
		switch ( $v->status ) {
			case Voucher::STATUS_SCHEDULED:
				return __( 'the voucher is scheduled for later – use "Send now" to bring the delivery forward', 'voucher-captain' );
			case Voucher::STATUS_VOID:
				return __( 'the voucher is void', 'voucher-captain' );
			case Voucher::STATUS_EXPIRED:
				return __( 'the voucher has expired', 'voucher-captain' );
			case Voucher::STATUS_REDEEMED:
				return __( 'the voucher has been redeemed', 'voucher-captain' );
			case Voucher::STATUS_RESERVED:
				return __( 'the voucher is being redeemed right now', 'voucher-captain' );
		}
		return $v->is_expired() ? __( 'the voucher has expired', 'voucher-captain' ) : '';
	}

	/**
	 * Send the voucher email to the buyer or the recipient on the admin's request and report the result with
	 * its reason. Sending to the recipient of a "buyer only" voucher (the admin confirmed it) switches "Send to"
	 * to the recipient.
	 */
	public function resend( Voucher $v, string $role ): bool {
		$address = 'recipient' === $role ? $v->recipient_email : $v->buyer_email;
		$emails  = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();
		$email   = $emails[ 'recipient' === $role ? 'VCAP_Email_Voucher_Recipient' : 'VCAP_Email_Voucher_Buyer' ] ?? null;
		$reason  = self::resend_refusal( $v );
		if ( '' !== $reason ) {
			/* translators: %s: reason */
			Flash::add( 'error', sprintf( __( 'The voucher email was not sent: %s.', 'voucher-captain' ), $reason ) );
			return false;
		}
		if ( ! is_email( $address ) ) {
			$reason = 'recipient' === $role ? __( 'no valid recipient email address is stored', 'voucher-captain' ) : __( 'no valid buyer email address is stored', 'voucher-captain' );
		} elseif ( ! $email ) {
			$reason = __( 'the voucher email is not registered (another plugin may have removed it)', 'voucher-captain' );
		} elseif ( ! $email->is_enabled() ) {
			/* translators: %s: email title */
			$reason = sprintf( __( 'the email "%s" is disabled under WooCommerce → Settings → Emails', 'voucher-captain' ), $email->get_title() );
		}
		if ( '' === $reason && 'recipient' === $role && 'buyer' === $v->send_to ) {
			$v->send_to = 'recipient';
			$this->repo->update_columns( $v, array( 'send_to' ), $v->status );
		}
		if ( '' === $reason ) {
			$started = time();
			if ( method_exists( $email, 'trigger' ) && $email->trigger( $v ) ) {
				// Masked (SECURITY.md, D8): the history is seen by all staff and exported.
				$this->repo->log( $v->id, 'resent', null, null, \VCAP\Note::make( 'resent', array( $role, \VCAP\Mask::email( $address ) ) ) );
				// A first delivery by hand counts as the delivery (H7): the daily safety net does not send it again.
				vcap()->delivery->record_manual_send( $v, array( $role ) );
				/* translators: %s: email address */
				Flash::add( 'success', sprintf( __( 'Voucher email sent to %s.', 'voucher-captain' ), $address ) );
				return true;
			}
			$last   = \VCAP\Health::mail_failures()[0] ?? null;
			$reason = $last && (int) $last['time'] >= $started - 1 && '' !== (string) $last['error']
				/* translators: %s: error of the mail system */
				? sprintf( __( 'the mail system reported: %s', 'voucher-captain' ), $last['error'] )
				: __( 'the mail system did not accept the email (see Tools → Site Health)', 'voucher-captain' );
		}
		/* translators: %s: reason */
		$message = sprintf( __( 'The voucher email was not sent: %s.', 'voucher-captain' ), $reason );
		$this->repo->log( $v->id, 'delivery_failed', null, null, \VCAP\Note::make( 'resend_failed', array( \VCAP\Mask::addresses( $reason ) ) ) );
		Flash::add( 'error', $message );
		return false;
	}

	/** Addresses the voucher email goes to (as Delivery::send() routes it), for the "send the new code" checkbox. */
	private static function delivery_addresses( Voucher $v ): array {
		$to_recipient = \VCAP\Delivery::to_recipient( $v );
		$list         = array();
		if ( $to_recipient ) {
			$list[] = $v->recipient_email;
		}
		if ( ! $to_recipient || 'both' === $v->send_to ) {
			$list[] = $v->buyer_email;
		}
		return array_values( array_filter( $list, 'is_email' ) );
	}

	/**
	 * V10: "Reissue code" form on the detail page – new code and token, remaining value carried over, old code and
	 * links invalid; optionally the voucher email with the new code (default off: e.g. after a wrong address the
	 * admin corrects the recipient first).
	 */
	private function reissue_form( Voucher $v ): void {
		$reissue = new \VCAP\Reissue( vcap()->settings, $this->repo, vcap()->coupons );
		if ( '' !== $reissue->refusal( $v ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vcap-inline-form vcap-reissue-form" data-confirm="' . esc_attr__( 'Reissue this voucher with a new code? The current code and all download links sent so far stop working at once; the remaining value moves to the new code.', 'voucher-captain' ) . '">';
		echo '<input type="hidden" name="action" value="vcap_voucher_action" /><input type="hidden" name="do" value="reissue" /><input type="hidden" name="id" value="' . esc_attr( (string) $v->id ) . '" />';
		wp_nonce_field( 'vcap_voucher_' . $v->id );
		echo FormToken::field(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in field().
		echo '<label class="screen-reader-text" for="vcap-reissue-reason">' . esc_html__( 'Reason', 'voucher-captain' ) . '</label>';
		echo '<input type="text" id="vcap-reissue-reason" name="reason" maxlength="200" placeholder="' . esc_attr__( 'Reason (optional, e.g. wrong address)', 'voucher-captain' ) . '" /> ';
		$addresses = Voucher::STATUS_ACTIVE === $v->status ? self::delivery_addresses( $v ) : array();
		if ( $addresses ) {
			/* translators: %s: email address(es) */
			echo '<label><input type="checkbox" name="send" value="1" /> ' . esc_html( sprintf( __( 'Send the new code to %s', 'voucher-captain' ), implode( ', ', $addresses ) ) ) . '</label> ';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Reissue code', 'voucher-captain' ) . '</button></form>';
	}

	/**
	 * V10: reissue a voucher (Reissue::reissue()) and, if asked, send the voucher email with the new code.
	 *
	 * @return bool Whether the voucher was reissued.
	 */
	public function reissue( Voucher $v, bool $send, string $reason = '' ): bool {
		$result = ( new \VCAP\Reissue( vcap()->settings, $this->repo, vcap()->coupons ) )->reissue( $v, $reason );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: reason */
			Flash::add( 'error', sprintf( __( 'The voucher was not reissued: %s. Nothing was changed.', 'voucher-captain' ), $result->get_error_message() ) );
			return false;
		}
		/* translators: %s: new code */
		Flash::add( 'success', sprintf( __( 'The voucher was reissued with the new code %s. The old code and its download links no longer work.', 'voucher-captain' ), strtoupper( $result->code ) ) );
		if ( $send ) {
			if ( '' !== self::resend_refusal( $result ) ) {
				Flash::add( 'info', __( 'The voucher is not active yet: it is sent with the new code on its delivery date.', 'voucher-captain' ) );
				return true;
			}
			$roles     = array();
			$failures  = array();
			$addresses = vcap()->delivery->send( $result, null, $roles, $failures );
			if ( $addresses ) {
				$this->repo->log( $result->id, 'resent', null, null, \VCAP\Note::make( 'resent_bulk', array( implode( ',', $roles ) ) ) );
				vcap()->delivery->record_manual_send( $result, $roles );
				/* translators: %s: email address(es) */
				Flash::add( 'success', sprintf( __( 'The new code was sent to %s.', 'voucher-captain' ), implode( ', ', $addresses ) ) );
			} else {
				$this->repo->log( $result->id, 'delivery_failed', null, null, \VCAP\Note::make( 'delivery_not_sent', array( (string) wp_json_encode( $failures ) ) ) );
				Flash::add( 'error', __( 'The voucher email with the new code could not be sent – see the history. Use "Email buyer" or "Email recipient" to try again.', 'voucher-captain' ) );
			}
		}
		return true;
	}

	/**
	 * "Adjust balance": the amount must be positive (0 allowed for "Set to"), a deduction may not exceed the
	 * remaining value, and "Set to" above the face value needs the admin's confirmation.
	 *
	 * @return string message key for the redirect ('' when a detailed notice was queued)
	 */
	public function adjust( Voucher $v ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_action().
		$raw     = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['amount'] ?? '' ) ) ) );
		$mode    = sanitize_key( $_POST['mode'] ?? 'redeem' );
		$note    = trim( sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ) );
		$confirm = ! empty( $_POST['confirm_above'] );
		// phpcs:enable
		// "redeem": used in the store (journal: redeemed); "subtract", "add", "set": corrections (journal: adjusted).
		$mode    = in_array( $mode, array( 'redeem', 'subtract', 'add', 'set' ), true ) ? $mode : 'redeem';
		// Strict like the scanner: "2,50" is never 250, "−5" never +5, "1e3" never 13 (see \VCAP\Amount).
		$parsed = \VCAP\Amount::parse(
			$raw,
			array(
				'decimals'   => $v->decimals(),
				'strip'      => array( $v->currency, html_entity_decode( get_woocommerce_currency_symbol( $v->currency ), ENT_QUOTES, 'UTF-8' ) ),
				'allow_zero' => 'set' === $mode,
			)
		);
		if ( ! $parsed['ok'] ) {
			if ( in_array( $parsed['error'], array( 'empty', 'zero' ), true ) ) {
				Flash::add( 'error', 'set' === $mode ? __( 'Please enter the new remaining value (0 or more).', 'voucher-captain' ) : __( 'Please enter an amount greater than 0.', 'voucher-captain' ) );
			} else {
				/* translators: 1: what was entered, 2: why it was refused */
				Flash::add( 'error', sprintf( __( '"%1$s" was not accepted: %2$s Nothing was changed.', 'voucher-captain' ), $raw, \VCAP\Amount::message( $parsed['error'], $v->decimals() ) ) );
			}
			return '';
		}
		$amount = $parsed['value'];
		if ( 'redeem' !== $mode && '' === $note ) {
			Flash::add( 'error', __( 'Please enter the reason for this correction; it is kept in the history. Nothing was changed.', 'voucher-captain' ) );
			return '';
		}
		$fresh   = $this->repo->get( $v->id ) ?? $v;
		$current = (float) $fresh->balance;
		$held    = 'set' === $mode ? vcap()->coupons->open_holds( $fresh ) : 0.0;
		if ( $held > 0 ) {
			// A hold is given back on top of the balance when it is released: "Set to" would count it twice (or
			// leave it out once it is charged). Corrections by an amount work on the free balance.
			/* translators: %s: reserved amount */
			Flash::add( 'error', sprintf( __( '%s of this voucher is reserved for unpaid orders or external redemptions right now. "Set to" is possible once they are paid or released; use a correction by an amount instead. Nothing was changed.', 'voucher-captain' ), self::money( $held, $v->currency ) ) );
			return '';
		}
		if ( in_array( $mode, array( 'redeem', 'subtract' ), true ) && $amount > $current + 0.000001 ) {
			/* translators: 1: available remaining value, 2: amount entered */
			Flash::add( 'error', sprintf( __( 'Only %1$s is available – %2$s cannot be deducted. Nothing was changed.', 'voucher-captain' ), self::money( $current, $v->currency ), self::money( $amount, $v->currency ) ) );
			return '';
		}
		if ( ( 'add' === $mode || ( 'set' === $mode && $amount > $current + 0.000001 ) ) && ! self::can_increase() ) {
			Flash::add( 'error', __( 'You may lower remaining values but not raise them (this needs the right to increase balances). Nothing was changed.', 'voucher-captain' ) );
			return '';
		}
		$face = 'percent' === $v->discount_type ? 0.0 : (float) $v->initial_amount;
		if ( 'add' === $mode && $face > 0 && $current + $amount > $face + 0.000001 && ! $confirm ) {
			/* translators: 1: remaining value after adding, 2: face value */
			Flash::add( 'error', sprintf( __( '%1$s is more than the face value of %2$s. Nothing was changed; confirm the dialog to set a higher value.', 'voucher-captain' ), self::money( $current + $amount, $v->currency ), self::money( $face, $v->currency ) ) );
			return '';
		}
		if ( 'set' === $mode && $face > 0 && $amount > $face + 0.000001 && ! $confirm ) {
			/* translators: 1: amount entered, 2: face value */
			Flash::add( 'error', sprintf( __( '%1$s is more than the face value of %2$s. Nothing was changed; confirm the dialog to set a higher value.', 'voucher-captain' ), self::money( $amount, $v->currency ), self::money( $face, $v->currency ) ) );
			return '';
		}
		if ( 'single' !== $v->usage_mode && ! $v->is_multi_use() ) {
			// Reusable vouchers have no stored balance: switch to balance tracking on first adjustment.
			$v->usage_mode = 'balance';
		}
		// Add/subtract apply to the balance as it is when the row is locked, not as the form showed it.
		$ok = 'set' === $mode
			? vcap()->coupons->set_balance( $v, $amount, 'adjusted', null, $note )
			: vcap()->coupons->adjust_balance( $v, 'add' === $mode ? $amount : -$amount, 'redeem' === $mode ? 'redeemed' : 'adjusted', '' !== $note || 'redeem' !== $mode ? $note : __( 'Redeemed in the store by an admin', 'voucher-captain' ) );
		if ( ! $ok ) {
			return 'adjust_failed';
		}
		$this->booked = true;
		$after        = $this->repo->get( $v->id );
		/* translators: %s: new remaining value */
		Flash::add( 'success', sprintf( __( 'Balance updated. New remaining value: %s.', 'voucher-captain' ), self::money( $after ? (float) $after->balance : $amount, $v->currency ) ) );
		return '';
	}

	/**
	 * "Void voucher" on the detail page: only with a reason, which goes into the history (and its CSV export).
	 *
	 * @return string message key ('' when a notice was queued)
	 */
	public function void( Voucher $v, string $reason ): string {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			Flash::add( 'error', __( 'Please enter a reason for voiding the voucher. Nothing was changed.', 'voucher-captain' ) );
			return '';
		}
		/* translators: %s: reason entered by the admin */
		return vcap()->issuer->void( $v, sprintf( __( 'Voided by admin: %s', 'voucher-captain' ), mb_substr( $reason, 0, 200 ) ) ) ? 'voided' : 'action_failed';
	}

	/**
	 * "Mark as redeemed (store)": a single-use voucher redeemed in the store without the scanner, booked like
	 * the scanner's redemption (same refusal rules, redemption journal).
	 *
	 * @return string message key
	 */
	public function redeem_store( Voucher $v ): string {
		$tickets = vcap()->tickets;
		$refused = $v->is_ticket() || $v->is_multi_use() || Voucher::STATUS_ACTIVE !== $v->status || $v->is_expired() ? 'not_active' : $tickets->counter_refusal_reason( $v );
		if ( '' !== $refused ) {
			if ( 'not_active' !== $refused ) {
				Flash::add( 'error', $refused );
				return '';
			}
			return 'redeem_failed';
		}
		return $tickets->redeem_single( $v, __( 'Marked as redeemed in the store by an admin', 'voucher-captain' ) ) ? 'redeemed_store' : 'redeem_failed';
	}

	/** @return array{0:string,1:string} earliest and latest expiry date an admin may enter (Y-m-d, site time). */
	public static function expiry_bounds(): array {
		$year = (int) wp_date( 'Y' );
		return array( ( $year - 1 ) . wp_date( '-m-d' ), ( $year + 50 ) . wp_date( '-m-d' ) );
	}

	/**
	 * Expiry entered on the edit form: a real date within [today − 1 year, today + 50 years] ("0026-12-31" from a
	 * year typed as "26" is refused), "never" only via its own checkbox (an emptied field is not "never").
	 *
	 * @return array{ok:bool, date:?string, error:string} date: Y-m-d, null = never expires
	 */
	public static function parse_expiry( string $raw, bool $never, string $current ): array {
		if ( $never ) {
			return array( 'ok' => true, 'date' => null, 'error' => '' );
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '' === $current
				? array( 'ok' => true, 'date' => null, 'error' => '' ) // Unchanged: it never expired before either.
				: array( 'ok' => false, 'date' => null, 'error' => __( 'Please enter an expiry date, or tick "Never expires". The voucher was not saved.', 'voucher-captain' ) );
		}
		if ( $raw === $current ) {
			return array( 'ok' => true, 'date' => $raw, 'error' => '' ); // Unchanged (also an old date of an expired voucher).
		}
		list( $min, $max ) = self::expiry_bounds();
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $raw < $min || $raw > $max ) {
			return array(
				'ok'    => false,
				'date'  => null,
				/* translators: 1: date entered, 2: earliest allowed date, 3: latest allowed date */
				'error' => sprintf( __( 'The expiry date "%1$s" is not plausible: please enter a date between %2$s and %3$s. The voucher was not saved.', 'voucher-captain' ), $raw, $min, $max ),
			);
		}
		return array( 'ok' => true, 'date' => $raw, 'error' => '' );
	}

	/**
	 * What an edit changed, for the history (D8): before → after per field. Addresses are masked and the message
	 * is only marked as changed (the history is seen by all staff and exported, SECURITY.md).
	 *
	 * @return array<string, array{0:string, 1:string}>
	 */
	public static function edit_diff( Voucher $before, Voucher $after ): array {
		$show = static function ( Voucher $v, string $field ): string {
			switch ( $field ) {
				case 'expires_at':
					return $v->expires_at ? (string) get_date_from_gmt( $v->expires_at, 'Y-m-d' ) : '';
				case 'recipient_email':
					return \VCAP\Mask::email( (string) $v->recipient_email );
				case 'message':
					return '' !== (string) $v->message ? '…' . substr( md5( (string) $v->message ), 0, 6 ) : '';
				default:
					return (string) $v->$field;
			}
		};
		$diff = array();
		foreach ( array( 'expires_at', 'recipient_name', 'recipient_email', 'message', 'send_to', 'status', 'max_checkins' ) as $field ) {
			$from = $show( $before, $field );
			$to   = $show( $after, $field );
			if ( $from !== $to ) {
				$diff[ $field ] = array( $from, $to );
			}
		}
		return $diff;
	}

	public function save( Voucher $v ): bool {
		$from_status   = $v->status;
		$old_recipient = $v->recipient_email;
		$before        = clone $v;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_action().
		$current = $v->expires_at ? get_date_from_gmt( $v->expires_at, 'Y-m-d' ) : '';
		$expiry  = self::parse_expiry( sanitize_text_field( wp_unslash( $_POST['expires_at'] ?? '' ) ), ! empty( $_POST['expires_never'] ), $current );
		if ( ! $expiry['ok'] ) {
			Flash::add( 'error', $expiry['error'] );
			return false;
		}
		$email_raw = trim( sanitize_text_field( wp_unslash( $_POST['recipient_email'] ?? '' ) ) );
		if ( '' !== $email_raw && ! is_email( sanitize_email( $email_raw ) ) ) {
			/* translators: %s: what was entered */
			Flash::add( 'error', sprintf( __( '"%s" is not a valid email address. The voucher was not saved.', 'voucher-captain' ), $email_raw ) );
			return false;
		}
		$v->recipient_name  = sanitize_text_field( wp_unslash( $_POST['recipient_name'] ?? '' ) );
		$v->recipient_email = sanitize_email( $email_raw );
		$v->message         = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		$send_to            = sanitize_key( $_POST['send_to'] ?? 'buyer' );
		$v->send_to         = in_array( $send_to, array( 'buyer', 'recipient', 'both' ), true ) ? $send_to : 'buyer';
		foreach ( array( 'recipient_name', 'recipient_email', 'message' ) as $key ) {
			if ( isset( $v->fields[ $key ] ) ) {
				$v->fields[ $key ]['value'] = $v->$key;
			}
		}
		// AP-S2-2: more check-ins and reviving an expired voucher with a new expiry date create value.
		$new_max     = isset( $_POST['max_checkins'] ) ? max( 1, absint( $_POST['max_checkins'] ) ) : $v->max_checkins;
		$new_expires = (string) $expiry['date'] !== $current ? ( null !== $expiry['date'] ? get_gmt_from_date( $expiry['date'] . ' 23:59:59' ) : null ) : $v->expires_at;
		$revived     = ( Voucher::STATUS_EXPIRED === $v->status || ( $v->is_expired() && in_array( $v->status, array( Voucher::STATUS_ACTIVE, Voucher::STATUS_SCHEDULED ), true ) ) ) && ( ! $new_expires || strtotime( $new_expires . ' UTC' ) >= time() );
		if ( $new_expires !== $v->expires_at && ! \VCAP\ExpiryPolicy::staff_may_set( $v, $new_expires ) ) {
			// SET-VC-06: staff may extend a validity by at most the days of "vcap_expiry_staff_extension_days".
			Flash::add( 'error', self::extension_limit_message( $v ) );
			return false;
		}
		if ( ( $new_max > (int) $v->max_checkins || $revived ) && ! self::can_increase() ) {
			Flash::add(
				'error',
				$revived
					? __( 'A new expiry date makes this expired voucher usable again: you need the right to raise voucher balances. The voucher was not saved.', 'voucher-captain' )
					: __( 'More check-ins give the ticket more value: you need the right to raise voucher balances. The voucher was not saved.', 'voucher-captain' )
			);
			return false;
		}
		if ( isset( $_POST['max_checkins'] ) ) {
			$v->max_checkins = $new_max;
			if ( $v->is_ticket() && Voucher::STATUS_REDEEMED === $v->status && $v->checkins < $v->max_checkins ) {
				$v->status = Voucher::STATUS_ACTIVE;
			}
		}
		// Only touch the stored time when the date was actually changed.
		$v->expires_at = $new_expires;
		if ( Voucher::STATUS_EXPIRED === $v->status && ! $v->is_expired() ) {
			$v->status = Voucher::STATUS_ACTIVE;
		}
		$delivery = sanitize_text_field( wp_unslash( $_POST['delivery_at'] ?? '' ) );
		// phpcs:enable
		if ( ! $this->repo->update_columns( $v, array( 'recipient_name', 'recipient_email', 'message', 'send_to', 'fields', 'max_checkins', 'expires_at' ), $from_status ) ) {
			$error = \VCAP\Db::fail( 'voucher_edit', array( 'voucher_id' => $v->id ) );
			/* translators: %s: error with reference id */
			Flash::add( 'error', sprintf( __( 'The voucher was not saved. %s', 'voucher-captain' ), $error->get_error_message() ) );
			return false;
		}
		$this->repo->log( $v->id, 'edited', null, null, \VCAP\Note::make( 'edited', array( (string) wp_json_encode( self::edit_diff( $before, $v ) ) ) ) );
		if ( strtolower( $old_recipient ) !== strtolower( $v->recipient_email ) ) {
			// Personal vouchers: the coupon must accept the new address (and no longer the old one).
			vcap()->coupons->refresh_email_restrictions( $v, $old_recipient );
			if ( vcap()->coupons->restriction_kept ) {
				Flash::add( 'warning', __( 'This personal voucher has no valid buyer or recipient email, so it stays restricted to its previous address (or to none that anyone can use). Enter a valid recipient email to let the new holder redeem it.', 'voucher-captain' ) );
			}
			if ( in_array( $v->send_to, array( 'recipient', 'both' ), true ) && is_email( $v->recipient_email ) ) {
				Flash::add( 'info', __( 'The recipient email was changed. Use "Email recipient" if the new address should receive the voucher now.', 'voucher-captain' ) );
			}
		}
		if ( in_array( $v->send_to, array( 'recipient', 'both' ), true ) && ! is_email( $v->recipient_email ) ) {
			Flash::add( 'warning', __( 'There is no recipient email: emails for this voucher go to the buyer.', 'voucher-captain' ) );
		}

		\VCAP\CouponManager::sync_coupon( $v, array( 'expiry' ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $delivery ) ) {
			$utc = get_gmt_from_date( str_replace( 'T', ' ', $delivery ) . ':00' );
			if ( strtotime( $utc . ' UTC' ) > time() ) {
				vcap()->delivery->reschedule( $v, $utc );
			}
		}
		return true;
	}

	public function handle_bulk(): void {
		$ids = array_map( 'absint', (array) ( $_REQUEST['voucher_ids'] ?? array() ) );
		if ( ! isset( $_REQUEST['vcap_bulk_nonce'] ) || ! $ids ) {
			return;
		}
		check_admin_referer( 'vcap_bulk', 'vcap_bulk_nonce' );
		if ( ! $this->can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'voucher-captain' ), 403 );
		}
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '-1' ) );
		if ( '-1' === $action || '' === $action ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ?? '' ) );
		}
		if ( 'print_nup' === $action ) {
			$this->print_nup( $ids );
			return;
		}
		if ( 'export' === $action ) {
			// M12-94: the selected vouchers as CSV (same columns as "Export CSV").
			$repo     = $this->repo;
			$selected = static function () use ( $ids, $repo ): \Generator {
				foreach ( $ids as $id ) {
					$v = $repo->get( (int) $id );
					if ( $v ) {
						yield $v;
					}
				}
			};
			$this->stream_csv( $selected() );
			exit;
		}
		if ( 'extend' === $action ) {
			$this->extend_validity( $ids, absint( $_REQUEST['vcap_extend_days'] ?? 0 ), sanitize_text_field( wp_unslash( (string) ( $_REQUEST['vcap_extend_date'] ?? '' ) ) ) );
			$this->redirect( '' );
		}
		if ( 'remind' === $action ) {
			$this->send_reminders( $ids );
			$this->redirect( '' );
		}
		if ( ! in_array( $action, array( 'void', 'reactivate', 'resend', 'reissue' ), true ) ) {
			return;
		}
		$result = $this->bulk( $action, $ids );
		$this->redirect( $result['done'] || $result['failed'] || $result['skipped'] ? '' : 'bulk' );
	}

	/** Most vouchers in one N-up print (rendering time). */
	public const PRINT_NUP_MAX = 100;

	/**
	 * M12-75: the selected vouchers side by side on A4 sheets as one PDF (PdfRenderer::render_many() N-up), e.g.
	 * for printing vouchers to sell at the counter. Void vouchers are left out; vouchers whose page size differs
	 * from the first one's are left out with a notice (one PDF has one sheet layout).
	 *
	 * @param int[] $ids
	 */
	private function print_nup( array $ids ): void {
		$vouchers = array();
		foreach ( array_slice( $ids, 0, self::PRINT_NUP_MAX ) as $id ) {
			$v = $this->repo->get( (int) $id );
			if ( $v && Voucher::STATUS_VOID !== $v->status ) {
				$vouchers[] = $v;
			}
		}
		if ( ! $vouchers || ! class_exists( '\Dompdf\Dompdf' ) ) {
			Flash::add( 'error', __( 'No voucher of the selection can be printed.', 'voucher-captain' ) );
			$this->redirect( '' );
			return;
		}
		$parts = vcap()->pdf->render_many( $vouchers, true );
		$first = $parts[0];
		if ( count( $parts ) > 1 || count( $ids ) > self::PRINT_NUP_MAX ) {
			/* translators: 1: number of printed vouchers, 2: number of selected vouchers */
			Flash::add( 'warning', sprintf( __( '%1$d of %2$d selected vouchers were printed: one PDF holds vouchers of one page size, at most 100. Select the others separately.', 'voucher-captain' ), count( $first['vouchers'] ), count( $ids ) ) );
		}
		foreach ( $first['vouchers'] as $v ) {
			$this->repo->log( $v->id, 'downloaded', null, null, \VCAP\Note::make( 'printed_nup', array() ) );
		}
		\VCAP\Preview::stream( $first['pdf'], 'vouchers-a4.pdf', false );
	}

	/**
	 * Run a bulk action and report its outcome as flash notices: successes as one count, failures (U4) as an error
	 * that names the codes – a voided voucher whose WooCommerce code could not be disabled stays redeemable. A bulk
	 * resend skips vouchers that must not be mailed (H7: scheduled, void, expired, used up) with a warning.
	 *
	 * @param int[] $ids
	 * @return array{done:int, failed:string[], skipped:int} number of vouchers changed/sent, the codes that failed
	 *                                                         and the number of vouchers skipped by a resend.
	 */
	public function bulk( string $action, array $ids ): array {
		$done    = 0;
		$failed  = array();
		$skipped = 0;
		foreach ( $ids as $id ) {
			$v = $this->repo->get( (int) $id );
			if ( ! $v ) {
				continue;
			}
			if ( 'void' === $action ) {
				if ( Voucher::STATUS_VOID === $v->status ) {
					continue;
				}
				$ok = vcap()->issuer->void( $v, __( 'Voided by admin (bulk)', 'voucher-captain' ) );
			} elseif ( 'reactivate' === $action && Voucher::STATUS_VOID === $v->status ) {
				if ( ! self::can_increase() || vcap()->issuer->voided_after_refund( $v ) ) {
					++$skipped; // AP-S2-2: no right to raise values, or voided because of a refund (single action only).
					continue;
				}
				$ok = vcap()->issuer->reactivate( $v );
			} elseif ( 'reissue' === $action ) {
				// V10: new code and token for each voucher that can be reissued; no email (resend afterwards).
				if ( '' !== ( new \VCAP\Reissue( vcap()->settings, $this->repo, vcap()->coupons ) )->refusal( $v ) ) {
					++$skipped;
					continue;
				}
				$ok = ! is_wp_error( ( new \VCAP\Reissue( vcap()->settings, $this->repo, vcap()->coupons ) )->reissue( $v, __( 'Bulk action', 'voucher-captain' ) ) );
			} elseif ( 'resend' === $action ) {
				if ( '' !== self::resend_refusal( $v ) ) {
					++$skipped; // H7: scheduled, void, expired or used-up vouchers are not mailed by a bulk action.
					continue;
				}
				$roles     = array();
				$failures  = array();
				$addresses = vcap()->delivery->send( $v, null, $roles, $failures );
				$ok        = (bool) $addresses;
				if ( $addresses ) {
					$this->repo->log( $v->id, 'resent', null, null, \VCAP\Note::make( 'resent_bulk', array( implode( ',', $roles ) ) ) );
					vcap()->delivery->record_manual_send( $v, $roles );
				} else {
					$this->repo->log( $v->id, 'delivery_failed', null, null, \VCAP\Note::make( 'delivery_not_sent', array( (string) wp_json_encode( $failures ) ) ) );
				}
			} else {
				continue;
			}
			if ( $ok ) {
				++$done;
			} else {
				$failed[] = $v->code;
			}
		}
		$codes = implode( ', ', array_slice( $failed, 0, 20 ) ) . ( count( $failed ) > 20 ? ', …' : '' );
		if ( 'reissue' === $action ) {
			if ( $skipped ) {
				/* translators: %d: number of vouchers */
				Flash::add( 'warning', sprintf( _n( '%d voucher was skipped: it is void, redeemed, expired, reserved or store credit.', '%d vouchers were skipped: they are void, redeemed, expired, reserved or store credit.', $skipped, 'voucher-captain' ), $skipped ) );
			}
			if ( $done ) {
				/* translators: %d: number of vouchers */
				Flash::add( 'success', sprintf( _n( '%d voucher reissued with a new code (no email sent – use "Resend email" to send the new codes).', '%d vouchers reissued with new codes (no email sent – use "Resend email" to send the new codes).', $done, 'voucher-captain' ), $done ) );
			}
			if ( $failed ) {
				/* translators: 1: number of vouchers, 2: voucher codes */
				Flash::add( 'error', sprintf( _n( '%1$d voucher could not be reissued and keeps its code: %2$s', '%1$d vouchers could not be reissued and keep their codes: %2$s', count( $failed ), 'voucher-captain' ), count( $failed ), $codes ) );
			}
			return array( 'done' => $done, 'failed' => $failed, 'skipped' => $skipped );
		}
		if ( 'resend' === $action ) {
			if ( $skipped ) {
				/* translators: %d: number of vouchers */
				Flash::add( 'warning', sprintf( _n( '%d voucher was skipped: it is scheduled, void, expired or used up.', '%d vouchers were skipped: they are scheduled, void, expired or used up.', $skipped, 'voucher-captain' ), $skipped ) );
			}
			if ( $done ) {
				/* translators: %d: number of vouchers */
				Flash::add( 'success', sprintf( _n( '%d voucher sent again.', '%d vouchers sent again.', $done, 'voucher-captain' ), $done ) );
			}
			if ( $failed ) {
				/* translators: %d: number of vouchers */
				Flash::add( 'error', sprintf( _n( '%d voucher could not be sent (no valid address, email disabled or mail error) – see its history.', '%d vouchers could not be sent (no valid address, email disabled or mail error) – see their history.', count( $failed ), 'voucher-captain' ), count( $failed ) ) . ' ' . $codes );
			}
			return array( 'done' => $done, 'failed' => $failed, 'skipped' => $skipped );
		}
		if ( 'reactivate' === $action && $skipped ) {
			Flash::add(
				'warning',
				self::can_increase()
					/* translators: %d: number of vouchers */
					? sprintf( _n( '%d voucher was not reactivated: it was voided because its purchase was refunded or cancelled. Reactivate it on its voucher screen if the customer did not get the money back.', '%d vouchers were not reactivated: they were voided because their purchase was refunded or cancelled. Reactivate them on their voucher screens if the customer did not get the money back.', $skipped, 'voucher-captain' ), $skipped )
					/* translators: %d: number of vouchers */
					: sprintf( _n( '%d voucher was not reactivated: reactivating gives value back and needs the right to raise voucher balances.', '%d vouchers were not reactivated: reactivating gives value back and needs the right to raise voucher balances.', $skipped, 'voucher-captain' ), $skipped )
			);
		}
		if ( $done ) {
			Flash::add(
				'success',
				'void' === $action
					/* translators: %d: number of vouchers */
					? sprintf( _n( '%d voucher voided.', '%d vouchers voided.', $done, 'voucher-captain' ), $done )
					/* translators: %d: number of vouchers */
					: sprintf( _n( '%d voucher reactivated.', '%d vouchers reactivated.', $done, 'voucher-captain' ), $done )
			);
		}
		if ( $failed ) {
			Flash::add(
				'error',
				'void' === $action
					/* translators: 1: number of vouchers, 2: voucher codes */
					? sprintf( _n( '%1$d voucher is void, but its WooCommerce code could not be disabled and can still be redeemed – disable it manually: %2$s', '%1$d vouchers are void, but their WooCommerce codes could not be disabled and can still be redeemed – disable them manually: %2$s', count( $failed ), 'voucher-captain' ), count( $failed ), $codes )
					/* translators: 1: number of vouchers, 2: voucher codes */
					: sprintf( _n( '%1$d voucher could not be fully reactivated (status or WooCommerce code) – check its history: %2$s', '%1$d vouchers could not be fully reactivated (status or WooCommerce code) – check their history: %2$s', count( $failed ), 'voucher-captain' ), count( $failed ), $codes )
			);
		}
		return array( 'done' => $done, 'failed' => $failed, 'skipped' => $skipped );
	}

	/** SET-VC-06: why a new expiry date was refused (extension limit for staff), with the latest allowed date. */
	public static function extension_limit_message( Voucher $v ): string {
		$limit = \VCAP\ExpiryPolicy::staff_extension_limit( $v );
		return sprintf(
			/* translators: 1: number of days (e.g. "30 days"), 2: latest allowed date */
			__( 'Staff may extend a validity by at most %1$s from its original expiry date or today (latest date for this voucher: %2$s). The voucher was not saved.', 'voucher-captain' ),
			self::extension_days_text(),
			null !== $limit ? wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $limit ) : ''
		);
	}

	/**
	 * RV-P5-4: the extension limit for staff as "1 day" / "30 days".
	 *
	 * @since 1.3.0
	 */
	public static function extension_days_text(): string {
		$days = \VCAP\ExpiryPolicy::staff_extension_days();
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'voucher-captain' ), $days );
	}

	/**
	 * M12-94: "Extend validity…" for the selected vouchers – by a number of days from their current expiry or to a
	 * date. Vouchers without an expiry, void, redeemed or store credit are skipped; making an expired voucher usable
	 * again needs the right to raise values. Every change is logged and written to the coupon (sync_coupon).
	 *
	 * @param int[] $ids
	 * SET-VC-06: vouchers the new date would extend by more than the setting "vcap_expiry_staff_extension_days" allows
	 * are counted as "limited" and left unchanged.
	 *
	 * @return array{done:int, skipped:int, failed:int, limited:int}
	 */
	public function extend_validity( array $ids, int $days, string $date ): array {
		$result = array( 'done' => 0, 'skipped' => 0, 'failed' => 0, 'limited' => 0 );
		$target = null;
		if ( '' !== $date ) {
			$parsed = self::parse_expiry( $date, false, '' );
			if ( ! $parsed['ok'] || null === $parsed['date'] || $parsed['date'] < wp_date( 'Y-m-d' ) ) {
				/* translators: %s: date entered */
				Flash::add( 'error', sprintf( __( 'The validity was not extended: "%s" is not a future date.', 'voucher-captain' ), $date ) );
				return $result;
			}
			$target = get_gmt_from_date( $parsed['date'] . ' 23:59:59' );
		} elseif ( $days < 1 || $days > 3650 ) {
			Flash::add( 'error', __( 'The validity was not extended: enter a number of days (1–3650) or a date next to the bulk action.', 'voucher-captain' ) );
			return $result;
		}
		foreach ( $ids as $id ) {
			$v = $this->repo->get( (int) $id );
			if ( ! $v || ! $v->expires_at || 'credit' === $v->type || ! in_array( $v->status, array( Voucher::STATUS_ACTIVE, Voucher::STATUS_SCHEDULED, Voucher::STATUS_EXPIRED ), true ) ) {
				++$result['skipped'];
				continue;
			}
			$old = (string) $v->expires_at;
			$new = $target ?? gmdate( 'Y-m-d H:i:s', (int) strtotime( $old . ' UTC' ) + $days * DAY_IN_SECONDS );
			$revives = ( Voucher::STATUS_EXPIRED === $v->status || $v->is_expired() ) && strtotime( $new . ' UTC' ) >= time();
			if ( ! \VCAP\ExpiryPolicy::staff_may_set( $v, $new ) ) {
				++$result['limited']; // SET-VC-06: beyond the extension staff may grant.
				continue;
			}
			if ( strtotime( $new . ' UTC' ) <= strtotime( $old . ' UTC' ) || ( $revives && ! self::can_increase() ) ) {
				++$result['skipped']; // Never shortened; reviving value needs the right to raise it.
				continue;
			}
			$from          = $v->status;
			$v->expires_at = $new;
			if ( Voucher::STATUS_EXPIRED === $v->status ) {
				$v->status = Voucher::STATUS_ACTIVE;
			}
			if ( ! $this->repo->update_columns( $v, array( 'expires_at', 'status' ), $from ) ) {
				++$result['failed'];
				continue;
			}
			$this->repo->log( $v->id, 'edited', null, null, \VCAP\Note::make( 'validity_extended', array( get_date_from_gmt( $old, 'Y-m-d' ), get_date_from_gmt( $new, 'Y-m-d' ) ) ) );
			\VCAP\CouponManager::sync_coupon( $v, array( 'expiry', 'status' ) );
			++$result['done'];
		}
		if ( $result['done'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'success', sprintf( _n( 'Validity of %d voucher extended.', 'Validity of %d vouchers extended.', $result['done'], 'voucher-captain' ), $result['done'] ) );
		}
		if ( $result['skipped'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'warning', sprintf( _n( '%d voucher was skipped: it never expires, is void, redeemed or store credit, would not be extended, or is expired and you may not raise values.', '%d vouchers were skipped: they never expire, are void, redeemed or store credit, would not be extended, or are expired and you may not raise values.', $result['skipped'], 'voucher-captain' ), $result['skipped'] ) );
		}
		if ( $result['failed'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'error', sprintf( _n( '%d voucher could not be saved.', '%d vouchers could not be saved.', $result['failed'], 'voucher-captain' ), $result['failed'] ) );
		}
		if ( $result['limited'] ) {
			Flash::add(
				'warning',
				sprintf(
					/* translators: 1: number of vouchers, 2: number of days (e.g. "30 days") */
					_n( '%1$d voucher was not extended: staff may extend a validity by at most %2$s from its original expiry date or today.', '%1$d vouchers were not extended: staff may extend a validity by at most %2$s from their original expiry date or today.', $result['limited'], 'voucher-captain' ),
					$result['limited'],
					self::extension_days_text()
				)
			);
		}
		return $result;
	}

	/**
	 * M12-94: "Send expiry reminder" now for the selected vouchers that expire, are usable, have value left and have
	 * not reached their date yet (RV-P2-6: not in a grace period; the same email as the automatic reminder; it counts
	 * as that reminder).
	 *
	 * @param int[] $ids
	 * @return array{sent:int, skipped:int, failed:int}
	 */
	public function send_reminders( array $ids ): array {
		$result = array( 'sent' => 0, 'skipped' => 0, 'failed' => 0 );
		if ( ! \VCAP\ExpiryPolicy::reminders_enabled() ) {
			// OD-3: with the expiry behaviour "never" vouchers do not expire – no reminder is sent.
			$result['skipped'] = count( $ids );
			Flash::add( 'error', __( 'No reminder was sent: with "Never expire" (Settings → General → When the validity ends) vouchers do not expire.', 'voucher-captain' ) );
			return $result;
		}
		$emails = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();
		$email  = $emails['VCAP_Email_Voucher_Expiry'] ?? null;
		if ( ! $email instanceof \WC_Email || ! method_exists( $email, 'trigger' ) || ! $email->is_enabled() ) {
			Flash::add( 'error', __( 'No reminder was sent: the email "Voucher expiry reminder" is disabled (WooCommerce → Settings → Emails).', 'voucher-captain' ) );
			return $result;
		}
		foreach ( $ids as $id ) {
			$v = $this->repo->get( (int) $id );
			// RV-P2-6: a voucher in its grace period is past its date – "expires on <date>" would be wrong.
			$usable = $v && $v->expires_at && Voucher::STATUS_ACTIVE === $v->status && ! \VCAP\ExpiryPolicy::date_passed( $v->expires_at ) && 'credit' !== $v->type && ( $v->balance > 0 || ( $v->is_ticket() && $v->checkins < $v->max_checkins ) );
			if ( ! $usable || ! is_email( $v->delivery_email() ) ) {
				++$result['skipped'];
				continue;
			}
			try {
				$mailed = $email->trigger( $v );
			} catch ( \Throwable $e ) {
				$mailed = false;
			}
			if ( $mailed ) {
				$this->repo->log( $v->id, 'expiry_reminder', null, $v->balance, __( 'Sent by an admin (bulk action)', 'voucher-captain' ) );
				++$result['sent'];
			} else {
				$this->repo->log( $v->id, 'delivery_failed', null, null, \VCAP\Note::make( 'reminder_failed' ) );
				++$result['failed'];
			}
		}
		if ( $result['sent'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'success', sprintf( _n( '%d expiry reminder sent.', '%d expiry reminders sent.', $result['sent'], 'voucher-captain' ), $result['sent'] ) );
		}
		if ( $result['skipped'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'warning', sprintf( _n( '%d voucher was skipped: it does not expire, its expiry date has passed, it is not active, has nothing left or no valid address.', '%d vouchers were skipped: they do not expire, their expiry date has passed, they are not active, have nothing left or no valid address.', $result['skipped'], 'voucher-captain' ), $result['skipped'] ) );
		}
		if ( $result['failed'] ) {
			/* translators: %d: number of vouchers */
			Flash::add( 'error', sprintf( _n( '%d reminder could not be sent – see the voucher history.', '%d reminders could not be sent – see the voucher histories.', $result['failed'], 'voucher-captain' ), $result['failed'] ) );
		}
		return $result;
	}

	public function export(): void {
		check_admin_referer( 'vcap_export' );
		if ( ! $this->can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'voucher-captain' ), 403 );
		}
		$table = new VouchersListTable( $this->repo );
		$this->stream_csv( $this->repo->export( $table->filter_args() ) );
		exit;
	}

	/**
	 * Streams vouchers as the CSV of "Export CSV" (with the closing line that tells a complete file).
	 *
	 * @param iterable<Voucher> $vouchers
	 */
	public function stream_csv( iterable $vouchers ): void {
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 ); // A timeout would cut the file off without an error (HTTP 200 already sent).
		}
		$out   = \VCAP\Csv::open( 'vouchers-' . wp_date( 'Y-m-d' ) . '.csv' );
		$types = Voucher::types();
		\VCAP\Csv::write(
			$out,
			array(
				__( 'Code', 'voucher-captain' ),
				__( 'Type', 'voucher-captain' ),
				__( 'Status', 'voucher-captain' ),
				__( 'Product', 'voucher-captain' ),
				__( 'Value', 'voucher-captain' ),
				__( 'Balance', 'voucher-captain' ),
				__( 'Currency', 'voucher-captain' ),
				__( 'Expires', 'voucher-captain' ),
				__( 'Order number', 'voucher-captain' ),
				__( 'Order ID', 'voucher-captain' ),
				__( 'Buyer name', 'voucher-captain' ),
				__( 'Buyer email', 'voucher-captain' ),
				__( 'Recipient name', 'voucher-captain' ),
				__( 'Recipient email', 'voucher-captain' ),
				__( 'Check-ins', 'voucher-captain' ),
				__( 'Maximum check-ins', 'voucher-captain' ),
				__( 'Created', 'voucher-captain' ),
			)
		);
		$written = 0;
		foreach ( $vouchers as $v ) {
			$product = $v->product();
			\VCAP\Csv::write( $out, array( $v->code, $types[ $v->type ] ?? $v->type, $v->status_label(), $product ? $product->get_name() : '', \VCAP\Csv::number( $v->initial_amount, $v->decimals() ), \VCAP\Csv::number( $v->balance, $v->decimals() ), $v->currency, \VCAP\Csv::date( $v->expires_at, false ), \VCAP\Format::order_number( $v->order_id ), $v->order_id ?: '', $v->buyer_name, $v->buyer_email, $v->recipient_name, $v->recipient_email, $v->checkins, $v->max_checkins, \VCAP\Csv::date( $v->created_at ) ) );
			++$written;
		}
		// Closing line: a file without it was cut off (timeout, memory) and is incomplete.
		/* translators: %d: number of vouchers in the file */
		\VCAP\Csv::write( $out, array( sprintf( _n( 'End of export: %d voucher', 'End of export: %d vouchers', $written, 'voucher-captain' ), $written ) ) );
		fclose( $out ); // phpcs:ignore
	}
}
