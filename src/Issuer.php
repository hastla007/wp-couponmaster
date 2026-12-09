<?php
namespace VCAP;

defined( 'ABSPATH' ) || exit;

/**
 * Turns purchased voucher products into vouchers + WooCommerce coupons.
 *
 * Idempotent: every voucher occupies a unique (order_item_id, item_index) slot, so re-running for the same
 * order (status flapping, manual re-issue, concurrent webhooks) never creates duplicates.
 */
final class Issuer {
	public function __construct(
		private Settings $settings,
		private VoucherRepository $repo,
		private CouponManager $coupons,
		private CodePool $pool,
		private Delivery $delivery
	) {}

	public function register(): void {
		$statuses = array_map( 'sanitize_key', (array) $this->settings->get( 'vcap_issue_statuses' ) );
		foreach ( $statuses as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_status' ), 20, 3 );
		}
		// Offline payments (cash on delivery, bank transfer, cheque) are confirmed later: when the payment is
		// recorded or the order is completed. Both run idempotently (one voucher per item slot).
		add_action( 'woocommerce_pre_payment_complete', array( $this, 'on_pre_payment_complete' ), 5 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 20 );
		// payment_complete() on an order that is already "Processing" (cash on delivery) fires only this hook.
		add_action( 'woocommerce_payment_complete_order_status_processing', array( $this, 'on_payment_complete' ), 20 );
		if ( $statuses && ! in_array( 'completed', $statuses, true ) ) {
			add_action( 'woocommerce_order_status_completed', array( $this, 'on_completed' ), 20, 2 );
		}
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_purchase_cancelled' ), 30, 2 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_purchase_cancelled' ), 30, 2 );
		add_action( 'woocommerce_create_refund', array( $this, 'guard_refund' ), 10, 2 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partial_refund' ), 20, 2 );
		// M12-21: after every guard of "woocommerce_create_refund", before the gateway pays the refund out.
		add_action( 'woocommerce_create_refund', array( $this, 'reserve_refund' ), 99, 2 );
		add_action( 'woocommerce_refund_created', array( $this, 'confirm_refund' ), 10, 2 );
		add_action( self::REFUND_CHECK_HOOK, array( $this, 'check_refund' ), 10, 2 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'on_refund_deleted' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_payment_status' ), 25, 4 );
		add_action( self::ISSUE_RETRY_HOOK, array( $this, 'issue_async' ) );
		add_action( self::VOID_RETRY_HOOK, array( $this, 'retry_void' ), 10, 2 );
		// Vouchers that waited for the payment (e.g. "On hold" as the only issue status, bank transfer): issued
		// when the order reaches a paid status later, also by hand – once per item slot.
		foreach ( array_diff( self::paid_statuses(), $statuses ) as $status ) {
			if ( 'completed' !== $status ) {
				add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_paid_status' ), 20, 3 );
			}
		}
		add_action( 'woocommerce_order_status_changed', array( $this, 'hold_after_transition' ), 30, 4 );
	}

	/** Order meta: the order waits for an exchange rate before its vouchers can be issued (note written once). */
	public const FX_HOLD_META = '_vcap_fx_hold';
	/** Order item meta: issuing was refused because the product's discount setup is invalid (note written once). */
	public const CONFIG_REFUSED_META = '_vcap_config_refused';
	/** Ledger event: the unspent purchased value was taken off a gift card whose purchase was refunded. */
	public const PURCHASE_REFUNDED_EVENT = 'purchase_refunded';
	/** Ledger event: purchased value taken off for a refund that was not recorded after all, booked back (M12-21). */
	public const PURCHASE_REFUND_REVERSED_EVENT = 'purchase_refund_reversed';
	/** Ledger event: voucher suspended because the payment of its order was reversed or held (M12-35). */
	public const SUSPENDED_EVENT = 'suspended_payment';
	/** Order item meta: value (voucher weights, see refund_weight()) of the line written off by refunds (M12-07). */
	public const WRITTEN_OFF_META = '_vcap_refund_written_off';
	/** Order meta: write-offs of refunds not confirmed yet, refund id => bookings (M12-21). */
	public const PENDING_REFUND_META = '_vcap_refund_pending';
	/** Order meta: voucher write-offs per recorded refund, refund id => bookings (M12-37). */
	public const REFUND_BOOKINGS_META = '_vcap_refund_bookings';
	/** Action Scheduler hook: checks a refund whose write-offs were never confirmed (args: order_id, refund_id). */
	public const REFUND_CHECK_HOOK = 'vcap_refund_reservation_check';

	/** Code of the history note of a voucher voided because its purchase was refunded or cancelled (AP-S2-2). */
	public const REFUND_VOID_NOTE = 'voided_refund';
	/** Action Scheduler hook: retries voiding a voucher whose purchase was refunded or cancelled. */
	public const VOID_RETRY_HOOK = 'vcap_retry_void';
	/** Attempts of the void retry (15 minutes apart, then an hour each). */
	private const VOID_RETRIES = 5;
	/** Action Scheduler hook: issues the vouchers of an order again after a failed attempt (args: order_id). */
	public const ISSUE_RETRY_HOOK = 'vcap_issue_order';
	/** Order meta: failed issuing attempts in a row (array{attempts:int, time:int, reference:string}). */
	public const ISSUE_FAILED_META = '_vcap_issue_failed';
	/** Automatic issuing retries after a failure (15 minutes, doubled each time, at most 6 hours apart). */
	public const ISSUE_RETRIES = 8;
	/** Vouchers that could not be created in the last issue_for_order() run (database or coupon error). */
	public int $last_failures = 0;

	/** Whether issuing runs inside a status transition (status changes wait until it is through). */
	private bool $in_transition = false;
	/** @var array<int, true> Orders to put on hold after their status transition (no exchange rate). */
	private array $fx_hold = array();

	/**
	 * @param int|string     $order_id   Order id.
	 * @param \WC_Order|null $order      Order.
	 * @param array          $transition Status transition (WooCommerce: from, to, note, manual).
	 */
	public function on_status( $order_id, $order = null, $transition = array() ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// Payment being recorded right now, or the shop set the order to a paid status by hand.
		$how = self::$confirmed[ $order->get_id() ] ?? ( self::manual_paid_transition( $transition ) ? 'manual' : '' );
		if ( '' !== $how && self::offline_payment( $order ) ) {
			self::confirm_payment( $order, $how );
		}
		if ( ! self::payment_ok( $order ) ) {
			$this->await_payment( $order );
			return;
		}
		if ( ! apply_filters( 'vcap_should_issue_for_order', true, $order ) ) {
			return;
		}
		$this->in_transition = true;
		try {
			$this->issue_for_order( $order );
		} finally {
			$this->in_transition = false;
		}
	}

	/** After the status transition: an order whose vouchers wait for an exchange rate goes on hold. */
	public function hold_after_transition( $order_id, $from = '', $to = '', $order = null ): void {
		if ( ! isset( $this->fx_hold[ (int) $order_id ] ) ) {
			return;
		}
		unset( $this->fx_hold[ (int) $order_id ] );
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && ! $order->has_status( array( 'on-hold', 'cancelled', 'refunded', 'failed' ) ) ) {
			Coupons\Settlement::review_hold( $order, __( 'Vouchers wait for an exchange rate to the shop currency.', 'voucher-captain' ) );
		}
	}

	/**
	 * Whether a voucher line of the order still to be issued (or a top-up still to be booked) depends on the
	 * order currency: its value is the price paid or the amount entered, not a fixed value or a percentage.
	 */
	private function needs_conversion( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( '' !== (string) $item->get_meta( TopUp::ITEM_META ) ) {
				if ( ! $item->get_meta( TopUp::DONE_META ) ) {
					return true;
				}
				continue;
			}
			if ( ! $product || ! ProductConfig::is_voucher( $product ) || $this->repo->get_slot( (int) $item_id, 0 ) ) {
				continue;
			}
			$config = ProductConfig::get( $product );
			if ( 'percent' === $config['discount_type'] || 'fixed' === $config['amount_source'] || 'ticket' === $config['type'] ) {
				continue; // Fixed value or percentage (tickets without fixed value carry none).
			}
			return true;
		}
		return false;
	}

	/**
	 * Foreign-currency order without exchange rate: nothing is issued (never 1:1), the order goes on hold with a
	 * note and is listed in an admin notice and in Site Health until a rate is known.
	 */
	private function hold_for_rate( \WC_Order $order ): void {
		$currency = (string) $order->get_currency();
		Compat\MultiCurrency::record_unknown( $currency );
		Compat\MultiCurrency::record_held( $order );
		if ( 'yes' !== $order->get_meta( self::FX_HOLD_META ) ) {
			$order->update_meta_data( self::FX_HOLD_META, 'yes' );
			$order->save_meta_data();
			$order->add_order_note(
				sprintf(
					/* translators: 1: order currency, 2: shop base currency, 3: order meta key */
					__( 'Vouchers not issued: the order was paid in %1$s and no exchange rate to the shop currency %2$s is known (vouchers are never converted 1:1). Set up a supported currency switcher or store the rate on the order (meta "%3$s": %1$s per 1 %2$s), then issue the vouchers from this order screen – or refund the order.', 'voucher-captain' ),
					$currency,
					(string) get_option( 'woocommerce_currency' ),
					Compat\MultiCurrency::RATE_META
				)
			);
		}
		if ( $this->in_transition ) {
			$this->fx_hold[ $order->get_id() ] = true;
		} elseif ( ! $order->has_status( array( 'on-hold', 'cancelled', 'refunded', 'failed' ) ) ) {
			Coupons\Settlement::review_hold( $order, __( 'Vouchers wait for an exchange rate to the shop currency.', 'voucher-captain' ) );
		}
	}

	/** @param int|array $order_id Order id (or the action's args array). */
	public function issue_async( $order_id ): void {
		$order_id = is_array( $order_id ) ? (int) ( $order_id['order_id'] ?? 0 ) : (int) $order_id;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( is_array( $order->get_meta( self::ASYNC_META ) ) && $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			// Cancelled while its vouchers were being issued in the background: no further batches.
			$order->delete_meta_data( self::ASYNC_META );
			$order->save_meta_data();
			$order->add_order_note( __( 'Issuing vouchers in the background stopped: the order is no longer paid.', 'voucher-captain' ) );
			return;
		}
		if ( self::payment_ok( $order ) ) {
			$this->in_batch = true;
			try {
				$this->issue_for_order( $order );
			} finally {
				$this->in_batch = false;
			}
		}
	}

	/** Order meta while the vouchers of an order are issued in the background (array{total:int, started:string}). */
	public const ASYNC_META = '_vcap_issue_async';
	/** More vouchers to issue for one order than this: issued in Action Scheduler batches (filter "vcap_async_issue_threshold"). */
	public const ASYNC_THRESHOLD = 20;
	/** Vouchers issued per background batch (filter "vcap_issue_batch_size"). */
	public const BATCH_SIZE = 25;
	/** Whether the last issue_for_order() run handed the work to the background instead of issuing. */
	public bool $last_deferred = false;
	/** Whether issuing runs as a background batch (issue_async()). */
	private bool $in_batch = false;

	/** Vouchers above which an order is issued in the background. */
	public static function async_threshold( \WC_Order $order ): int {
		/**
		 * Vouchers still to be issued for an order above which they are created in Action Scheduler batches, so the
		 * payment request (gateway webhook, checkout) returns quickly (default 20). The order shows a note and its
		 * vouchers are delivered once all of them exist. A very high value issues everything right away.
		 */
		return max( 1, (int) apply_filters( 'vcap_async_issue_threshold', self::ASYNC_THRESHOLD, $order ) );
	}

	/** Vouchers created per background batch. */
	public static function batch_size( \WC_Order $order ): int {
		/** Vouchers created per Action Scheduler batch when an order is issued in the background (default 25). */
		return max( 1, (int) apply_filters( 'vcap_issue_batch_size', self::BATCH_SIZE, $order ) );
	}

	/**
	 * Plans the next issuing action of the order (the same hook and arguments as the retries: one pending action per
	 * order at a time, replaced by every plan).
	 */
	private function schedule_batch( \WC_Order $order, int $delay = 0 ): void {
		$args = array( 'order_id' => $order->get_id() );
		as_unschedule_all_actions( self::ISSUE_RETRY_HOOK, $args, Delivery::GROUP );
		as_schedule_single_action( time() + $delay, self::ISSUE_RETRY_HOOK, $args, Delivery::GROUP );
	}

	/**
	 * Every voucher of a background run exists: the vouchers it created (since it started) are delivered together,
	 * vcap_vouchers_issued fires once for all of them.
	 *
	 * @param array{total:int, started:string} $state
	 */
	private function finish_background( \WC_Order $order, array $state ): void {
		$order->delete_meta_data( self::ASYNC_META );
		$order->save_meta_data();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ISSUE_RETRY_HOOK, array( 'order_id' => $order->get_id() ), Delivery::GROUP );
		}
		$started = (string) ( $state['started'] ?? '' );
		$issued  = array_values(
			array_filter(
				$this->repo->for_order( $order->get_id() ),
				static fn( Voucher $v ) => (string) $v->created_at >= $started && ! $v->delivered_at && in_array( $v->status, array( Voucher::STATUS_ACTIVE, Voucher::STATUS_SCHEDULED ), true )
			)
		);
		/* translators: %d: number of vouchers */
		$order->add_order_note( sprintf( __( 'All vouchers of this order have been issued (%d in the background); delivery starts now.', 'voucher-captain' ), count( $issued ) ) );
		Logger::debug( 'Background issuing finished.', array( 'order_id' => $order->get_id(), 'vouchers' => count( $issued ) ) );
		if ( $issued ) {
			foreach ( $issued as $voucher ) {
				$this->delivery->schedule( $voucher );
			}
			/** Vouchers of an order were issued (args: Voucher[] $created, WC_Order $order). */
			Db::action( 'vcap_vouchers_issued', $issued, $order );
		}
	}

	/** Pause before the next issuing attempt after $attempts failed ones (filter "vcap_issue_retry_delay"). */
	public static function issue_retry_delay( int $attempts ): int {
		$delay = min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** max( 0, min( 10, $attempts - 1 ) ) ) );
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'vcap_issue_retry_delay', $delay, $attempts ) );
	}

	/**
	 * After a run in which vouchers could not be created (D3): remembers the failure on the order, lists the order
	 * for the shop (Attention: "paid order without voucher") and plans the next attempt with a growing pause – the
	 * order note promises it. After ISSUE_RETRIES attempts only the listing stays.
	 */
	private function issue_failed( \WC_Order $order, int $failed ): void {
		$state    = $order->get_meta( self::ISSUE_FAILED_META );
		$attempts = ( is_array( $state ) ? (int) ( $state['attempts'] ?? 0 ) : 0 ) + 1;
		$order->update_meta_data( self::ISSUE_FAILED_META, array( 'attempts' => $attempts, 'time' => time(), 'reference' => Db::last_reference() ) );
		$order->save_meta_data();
		Attention::add(
			$order->get_id(),
			'issue',
			/* translators: %d: number of vouchers */
			sprintf( _n( 'Paid order without voucher: %d voucher could not be created. It is retried automatically; or use "Generate vouchers" on the order.', 'Paid order without voucher: %d vouchers could not be created. They are retried automatically; or use "Generate vouchers" on the order.', $failed, 'voucher-captain' ), $failed )
		);
		Logger::error( 'Vouchers could not be issued.', array( 'order_id' => $order->get_id(), 'failed' => $failed, 'attempt' => $attempts, 'reference' => Db::last_reference() ) );
		$args = array( 'order_id' => $order->get_id() );
		if ( $attempts > self::ISSUE_RETRIES || ! function_exists( 'as_schedule_single_action' ) ) {
			// Given up (AP-Q2-1): the safety net a background batch planned before it ran goes as well, otherwise
			// it retried every 10 minutes for ever. The listing and "Generate vouchers" stay.
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::ISSUE_RETRY_HOOK, $args, Delivery::GROUP );
			}
			return;
		}
		as_unschedule_all_actions( self::ISSUE_RETRY_HOOK, $args, Delivery::GROUP );
		as_schedule_single_action( time() + self::issue_retry_delay( $attempts ), self::ISSUE_RETRY_HOOK, $args, Delivery::GROUP );
	}

	/** All vouchers of the order exist now: the failure state and the listing are cleared. */
	private function issue_recovered( \WC_Order $order ): void {
		if ( '' === $order->get_meta( self::ISSUE_FAILED_META ) && ! Attention::has( $order->get_id(), 'issue' ) ) {
			return;
		}
		$order->delete_meta_data( self::ISSUE_FAILED_META );
		$order->save_meta_data();
		Attention::resolve( $order->get_id(), 'issue' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ISSUE_RETRY_HOOK, array( 'order_id' => $order->get_id() ), Delivery::GROUP );
		}
	}

	/** payment_complete() starts: the status hooks it fires already count the order as paid. */
	public function on_pre_payment_complete( $order_id ): void {
		self::$confirmed[ (int) $order_id ] = 'payment_complete';
	}

	/** WooCommerce recorded the payment (also for an offline payment method, e.g. by a bank import). */
	public function on_payment_complete( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( self::offline_payment( $order ) ) {
			self::confirm_payment( $order, 'payment_complete' );
		}
		$this->issue_when_confirmed( $order );
	}

	/** Completed while "Completed" is not an issue status: issues what waited for an offline payment. */
	public function on_completed( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->in_transition = true; // A status hook: an exchange-rate hold waits until the transition is through.
			try {
				$this->issue_when_confirmed( $order );
			} finally {
				$this->in_transition = false;
			}
		}
	}

	/**
	 * Paid status (e.g. "Processing") that is not an issue status: issues what waited for the payment – an order
	 * that reached an unpaid issue status first (e.g. only "On hold" selected, bank transfer) and is paid now.
	 *
	 * @param array $transition Status transition (WooCommerce: from, to, note, manual).
	 */
	public function on_paid_status( $order_id, $order = null, $transition = array() ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::AWAITING_PAYMENT ) ) {
			// Orders from before the payment was remembered: coming straight from an (unpaid) issue status.
			$statuses = array_map( 'sanitize_key', (array) $this->settings->get( 'vcap_issue_statuses' ) );
			if ( ! is_array( $transition ) || ! in_array( (string) ( $transition['from'] ?? '' ), $statuses, true ) || ! $this->has_voucher_items( $order ) ) {
				return;
			}
			$order->update_meta_data( self::AWAITING_PAYMENT, (string) time() );
			$order->save_meta_data();
		}
		if ( self::offline_payment( $order ) && ( isset( self::$confirmed[ $order->get_id() ] ) || self::manual_paid_transition( $transition ) ) ) {
			self::confirm_payment( $order, self::$confirmed[ $order->get_id() ] ?? 'manual' );
		}
		$this->in_transition = true;
		try {
			$this->issue_when_confirmed( $order );
		} finally {
			$this->in_transition = false;
		}
	}

	/** Paid order statuses (WooCommerce default: processing, completed). */
	private static function paid_statuses(): array {
		return function_exists( 'wc_get_is_paid_statuses' ) ? array_map( 'sanitize_key', (array) wc_get_is_paid_statuses() ) : array( 'processing', 'completed' );
	}

	/** Issues when automatic issuing applies to the order: it has an issue status or waited for its payment. */
	private function issue_when_confirmed( \WC_Order $order ): void {
		$statuses = array_map( 'sanitize_key', (array) $this->settings->get( 'vcap_issue_statuses' ) );
		if ( ! $statuses || ( ! $order->has_status( $statuses ) && '' === (string) $order->get_meta( self::AWAITING_PAYMENT ) ) ) {
			return;
		}
		if ( ! self::payment_ok( $order ) || ! apply_filters( 'vcap_should_issue_for_order', true, $order ) ) {
			return;
		}
		$this->issue_for_order( $order );
	}

	/** Order meta: how an offline payment was confirmed ("manual", "payment_complete"). */
	public const PAYMENT_CONFIRMED = '_vcap_payment_confirmed';
	/** Order meta: the order reached an issue status, its vouchers wait for the offline payment. */
	public const AWAITING_PAYMENT = '_vcap_awaiting_payment';

	/** @var array<int, string> Offline payments confirmed in this request (order id => how). */
	private static array $confirmed = array();

	/**
	 * Payment methods that set an order to "Processing" (or let the shop do it) before any money arrived: the
	 * setting "Payment methods paid later" (SET-VC-19, default cash on delivery, bank transfer, cheque). The filter
	 * "vcap_offline_payment_methods" (gateway ids) wins, e.g. to add invoice or pay-at-pickup gateways in code.
	 */
	public static function offline_payment( \WC_Order $order ): bool {
		$methods = array_map( 'strval', (array) apply_filters( 'vcap_offline_payment_methods', PaymentMethods::offline(), $order ) );
		return '' !== $order->get_payment_method() && in_array( $order->get_payment_method(), $methods, true );
	}

	/** Whether a status transition was made by hand (order screen, bulk action, REST) to a paid status. */
	public static function manual_paid_transition( $transition ): bool {
		return is_array( $transition ) && ! empty( $transition['manual'] ) && in_array( (string) ( $transition['to'] ?? '' ), wc_get_is_paid_statuses(), true );
	}

	public static function confirm_payment( \WC_Order $order, string $how ): void {
		self::$confirmed[ $order->get_id() ] = $how;
		if ( '' === (string) $order->get_meta( self::PAYMENT_CONFIRMED ) ) {
			$order->update_meta_data( self::PAYMENT_CONFIRMED, $how );
			$order->save_meta_data();
		}
	}

	/**
	 * Remembers (once, with an order note) that the vouchers of an order wait for its payment: an offline payment
	 * method, or an unpaid issue status such as "On hold". They are issued when the payment is recorded or the
	 * order reaches a paid status (on_payment_complete(), on_paid_status(), on_completed()).
	 */
	private function await_payment( \WC_Order $order ): void {
		if ( '' !== (string) $order->get_meta( self::AWAITING_PAYMENT ) || ! $this->has_voucher_items( $order ) ) {
			return;
		}
		$order->update_meta_data( self::AWAITING_PAYMENT, (string) time() );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: %s: payment method title, e.g. "Cash on delivery" */
				__( 'Vouchers are not issued yet: the payment (%s) has not been received. Once the money has arrived, mark the order as completed (or set a paid status by hand) and the vouchers are issued – or issue them now with the order action "Generate vouchers".', 'voucher-captain' ),
				$order->get_payment_method_title() ? $order->get_payment_method_title() : $order->get_payment_method()
			)
		);
	}

	private function has_voucher_items( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && ProductConfig::is_voucher( $product ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Automatic issuing waits for the payment: an order counts as paid when its status is a paid status
	 * (processing, completed, or one a plugin adds via "woocommerce_order_is_paid_statuses") or WooCommerce
	 * recorded a payment date. So an issue status such as "On hold" (bank transfer) never sends vouchers before
	 * the money arrived. Filter "vcap_issue_requires_payment" (default true; false = issue on the status alone).
	 *
	 * Offline payment methods (see offline_payment()) are different: cash on delivery sets "Processing" at
	 * checkout and WooCommerce then records a payment date as well, although nothing was paid. Their orders count
	 * as paid only when completed, when WooCommerce recorded the payment ("woocommerce_payment_complete"), or when
	 * the shop set a paid status by hand ($transition, or remembered in the order meta). Bonus vouchers follow
	 * the same rule.
	 *
	 * @param array $transition Status transition of the current hook (WooCommerce: from, to, note, manual).
	 */
	public static function payment_ok( \WC_Order $order, $transition = array() ): bool {
		if ( ! apply_filters( 'vcap_issue_requires_payment', true, $order ) ) {
			return true;
		}
		if ( self::offline_payment( $order ) ) {
			return $order->has_status( 'completed' ) || self::manual_paid_transition( $transition ) || isset( self::$confirmed[ $order->get_id() ] ) || '' !== (string) $order->get_meta( self::PAYMENT_CONFIRMED );
		}
		return $order->is_paid() || null !== $order->get_date_paid();
	}

	/** Whether cash on delivery is offered for virtual products (vouchers would wait for the delivery). */
	public static function cod_for_virtual(): bool {
		$cod = get_option( 'woocommerce_cod_settings', array() );
		return is_array( $cod ) && 'yes' === ( $cod['enabled'] ?? 'no' ) && 'no' !== ( $cod['enable_for_virtual'] ?? 'yes' );
	}

	/**
	 * Creates the missing vouchers of an order (one per free item slot, so every run is idempotent).
	 *
	 * B4: more than async_threshold() missing vouchers are created in the background, batch_size() per Action
	 * Scheduler action (hook ISSUE_RETRY_HOOK, like the retries), so the payment request returns quickly. The run
	 * that hands them over adds an order note and returns no vouchers ($last_deferred); every batch notes the
	 * vouchers it created; the vouchers are delivered together when the last batch is through (finish_background()).
	 *
	 * @param bool $allow_async False: create everything in this request (e.g. WP-CLI), finishing a background run.
	 * @return Voucher[] newly created vouchers
	 */
	public function issue_for_order( \WC_Order $order, bool $manual = false, bool $allow_async = true ): array {
		$created             = array();
		$this->last_failures = 0;
		$this->last_deferred = false;
		if ( ! Compat\MultiCurrency::can_convert( (string) $order->get_currency(), $order ) && $this->needs_conversion( $order ) ) {
			$this->hold_for_rate( $order );
			return $created;
		}
		// Plan: the voucher lines and their free slots (one query per line).
		$lines   = array();
		$missing = 0;
		foreach ( $order->get_items() as $item_id => $item ) {
			/** @var \WC_Order_Item_Product $item */
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product || ! ProductConfig::is_voucher( $product ) ) {
				continue;
			}
			$config = ProductConfig::get( $product );
			$qty    = max( 0, (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id ) );
			$count  = (int) apply_filters( 'vcap_vouchers_per_item', $qty * $config['per_item'], $item, $config );
			$errors = ProductConfig::discount_errors( $config );
			if ( $count > 0 && $errors && ! $this->repo->get_slot( (int) $item_id, $count - 1 ) ) {
				// Invalid discount setup (e.g. a percentage from the price): never insert a voucher for it.
				$this->refuse_line( $order, $item, $errors );
				continue;
			}
			if ( $count <= 0 ) {
				continue;
			}
			$this->record_line( $order, $item, $config, $count );
			$taken = $this->repo->taken_slots( (int) $item_id );
			$free  = array_values( array_diff( range( 0, $count - 1 ), array_keys( $taken ) ) );
			if ( $free ) {
				$lines[]  = array( $item, $product, $config, $free );
				$missing += count( $free );
			}
		}

		$state = $order->get_meta( self::ASYNC_META );
		$state = is_array( $state ) ? $state : null;
		$async = $allow_async && function_exists( 'as_schedule_single_action' );
		if ( ! $state && $async && $missing > self::async_threshold( $order ) ) {
			$state = array(
				'total'   => $missing,
				'started' => $this->repo->now(),
			);
			$order->update_meta_data( self::ASYNC_META, $state );
			$order->save_meta_data();
			$order->add_order_note(
				/* translators: %d: number of vouchers */
				sprintf( __( '%d vouchers are being issued in the background. They are delivered once all of them have been issued; this order shows a note when that is done.', 'voucher-captain' ), $missing )
			);
			Logger::debug( 'Issuing handed to the background.', array( 'order_id' => $order->get_id(), 'missing' => $missing ) );
		}
		if ( $state && $async && ! $this->in_batch ) {
			// A status hook, the payment callback or "Generate vouchers" while the batches run: they carry on.
			if ( ! as_has_scheduled_action( self::ISSUE_RETRY_HOOK, array( 'order_id' => $order->get_id() ), Delivery::GROUP ) ) {
				$this->schedule_batch( $order );
			}
			$this->last_deferred = true;
			return $created;
		}
		$limit = $state && $async ? self::batch_size( $order ) : PHP_INT_MAX;
		if ( $state && $async ) {
			// Safety net: should this batch be cut off (time limit, fatal error), the next one still runs.
			$this->schedule_batch( $order, 10 * MINUTE_IN_SECONDS );
		}

		$attempts = 0;
		$more     = false;
		foreach ( $lines as list( $item, $product, $config, $free ) ) {
			foreach ( $free as $index ) {
				if ( $attempts >= $limit ) {
					$more = true;
					break 2;
				}
				if ( $this->repo->get_slot( (int) $item->get_id(), $index ) ) {
					continue; // Taken by a concurrent request since the plan.
				}
				++$attempts;
				$voucher = $this->create_voucher( $order, $item, $product, $config, $index );
				if ( $voucher ) {
					$created[] = $voucher;
				} elseif ( ! $this->repo->get_slot( (int) $item->get_id(), $index ) ) {
					++$this->last_failures; // Not a concurrent request that took the slot: really missing.
				}
			}
		}
		Logger::debug( 'Issuing run.', array( 'order_id' => $order->get_id(), 'created' => count( $created ), 'failed' => $this->last_failures, 'manual' => $manual, 'more' => $more ) );
		if ( $this->last_failures ) {
			$this->issue_failed( $order, $this->last_failures ); // Plans the next attempt (also of a background run).
		} else {
			$this->issue_recovered( $order );
			if ( $more ) {
				$this->schedule_batch( $order ); // The next background batch, right away.
			}
		}

		if ( $created ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: count, 2: masked codes (last four characters) */
					_n( '%1$d voucher issued: %2$s', '%1$d vouchers issued: %2$s', count( $created ), 'voucher-captain' ),
					count( $created ),
					// Masked: order notes reach ERP/CRM/shipping connectors (REST) and every member of staff; the
					// full code is shown on the voucher's detail page only.
					implode( ', ', array_map( static fn( $v ) => Mask::code( (string) $v->code ), $created ) )
				) . ( $manual ? ' ' . __( '(manual)', 'voucher-captain' ) : '' )
			);
		}
		if ( $state ) {
			// Background run: delivery waits until every voucher of the order exists.
			if ( ! $more && ! $this->last_failures ) {
				$this->finish_background( $order, $state );
			}
			return $created;
		}
		if ( $created ) {
			foreach ( $created as $voucher ) {
				$this->delivery->schedule( $voucher );
			}
			/** Vouchers of an order were issued (args: Voucher[] $created, WC_Order $order). */
			Db::action( 'vcap_vouchers_issued', $created, $order );
		}
		return $created;
	}

	/** Order note (once per line) for a voucher line that is not issued because of its product's discount setup. */
	private function refuse_line( \WC_Order $order, \WC_Order_Item_Product $item, array $errors ): void {
		if ( 'yes' === $item->get_meta( self::CONFIG_REFUSED_META ) ) {
			return;
		}
		$item->update_meta_data( self::CONFIG_REFUSED_META, 'yes' );
		$item->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: 1: product name, 2: reasons */
				__( 'No voucher issued for "%1$s": the product\'s discount setup is invalid (%2$s). Correct the product and issue the vouchers from this order screen, or refund the line.', 'voucher-captain' ),
				wp_strip_all_tags( $item->get_name() ),
				implode( ' ', $errors )
			)
		);
	}

	public const LINE_META = '_vcap_line';

	/**
	 * Snapshot of the voucher line at issue time: face value and currency of the vouchers, what was paid for the
	 * line (net, tax, after discounts) in the order currency, and the tax setup. Written once per line, so later
	 * product or tax changes never alter what was sold.
	 */
	private function record_line( \WC_Order $order, \WC_Order_Item_Product $item, array $config, int $count ): void {
		if ( is_array( $item->get_meta( self::LINE_META ) ) ) {
			return;
		}
		$product  = $item->get_product();
		$sale_tax = ProductConfig::line_tax( $order, $item );
		$core     = array(
			'version'            => 1,
			'voucher_type'       => (string) $config['type'],
			'discount_type'      => (string) $config['discount_type'],
			'amount_source'      => (string) $config['amount_source'],
			'face_value'         => $this->voucher_amount( $order, $item, $config ),
			// Base currency: switchers (WCML, Aelia, …) change get_woocommerce_currency() during the request.
			'voucher_currency'   => (string) get_option( 'woocommerce_currency' ),
			'vouchers'           => $count,
			'quantity'           => (int) $item->get_quantity(),
			'order_currency'     => $order->get_currency(),
			'subtotal'           => (float) $item->get_subtotal(),
			'subtotal_tax'       => (float) $item->get_subtotal_tax(),
			'total'              => (float) $item->get_total(),
			'total_tax'          => (float) $item->get_total_tax(),
			'tax_class'          => (string) $item->get_tax_class(),
			'tax_status'         => $product ? (string) $product->get_tax_status() : '',
			'prices_include_tax' => (bool) $order->get_prices_include_tax(),
			// VAT of the sale (single-purpose vouchers: Pass Captain compares it with the goods it is redeemed for).
			'tax_rate_bp'        => $sale_tax['rate_bp'],
			'tax_country'        => $sale_tax['country'],
			// Kept as configured, even for channels whose plugin is not active right now (never widen access).
			'channels'           => array_values( array_filter( array_map( 'sanitize_key', (array) ( $config['channels'] ?? array() ) ) ) ),
			'recorded_at'        => time(),
		);
		/** Extra snapshot keys of connectors (e.g. the ticket a voucher is exchanged for); core keys always win. */
		$item->update_meta_data( self::LINE_META, $core + (array) apply_filters( 'vcap_line_snapshot', array(), $item, $config, $order ) );
		$item->save_meta_data();
	}

	/**
	 * The stored line snapshot (empty array for lines without vouchers).
	 */
	public static function line_data( \WC_Order_Item_Product $item ): array {
		$data = $item->get_meta( self::LINE_META );
		return is_array( $data ) ? $data : array();
	}

	private function voucher_amount( \WC_Order $order, \WC_Order_Item_Product $item, array $config ): float {
		if ( 'ticket' === $config['type'] && 'fixed' !== $config['amount_source'] ) {
			// Tickets are admission passes; they only carry a cash value when one is set explicitly.
			return 0.0;
		}
		$qty  = max( 1, (int) $item->get_quantity() );
		// Coupon amounts follow the shop's price mode: gross where prices include tax, net otherwise.
		$paid = (float) $item->get_subtotal() + ( wc_prices_include_tax() ? (float) $item->get_subtotal_tax() : 0.0 );
		switch ( $config['amount_source'] ) {
			case 'fixed':
				$amount = (float) wc_format_decimal( $config['amount'] );
				break;
			case 'custom':
				// S4: the entered amount, never more than was paid per voucher, and only in the currency it was entered in.
				list( $amount, $capped ) = self::custom_face_value(
					(string) $item->get_meta( '_vcap_custom_amount' ),
					(string) $item->get_meta( CustomAmount::CURRENCY_META ),
					(string) $order->get_currency(),
					$paid / $qty / max( 1, (int) $config['per_item'] ),
					API\V1\RedemptionService::decimals( (string) $order->get_currency() )
				);
				if ( $capped ) {
					$this->note_custom_capped( $order, $item, $amount );
				}
				break;
			default:
				$amount = $paid / $qty / max( 1, (int) $config['per_item'] );
		}
		// T7: a stored balance sold WITH VAT (single-purpose, not a multi-purpose voucher) in a tax-exclusive shop is
		// worth what the customer paid, gross: 50 + 19 % VAT = 59.50, and as a stored balance it pays 59.50 of the
		// gross price (CouponManager::prepare_gross_balance()), not only 50. Same rule for top-ups (M12-12).
		$amount = self::sold_with_vat_value( $amount, $config, (float) $item->get_subtotal(), (float) $item->get_subtotal_tax(), self::line_treatment( $item, $config ), wc_prices_include_tax() );
		if ( 'percent' !== $config['discount_type'] && 'fixed' !== $config['amount_source'] ) {
			// Paid / entered in the order currency; coupons are stored in the shop base currency.
			$amount = (float) apply_filters( 'vcap_amount_to_base_currency', $amount, $order->get_currency(), $order );
		}
		// Vouchers are kept in the shop base currency, booked with its ISO 4217 decimals.
		return round( (float) apply_filters( 'vcap_voucher_amount', $amount, $item, $config, $order ), API\V1\RedemptionService::decimals( (string) get_option( 'woocommerce_currency' ) ) );
	}

	/** Marks a line whose entered amount was limited to the amount paid (the order note is written once). */
	public const CUSTOM_CAPPED_META = '_vcap_custom_amount_capped';

	/**
	 * S4: face value of a customer-chosen amount, in the order currency, and whether it was limited. The entered
	 * amount counts only up to what was paid per voucher (a currency switcher that converts the price, a third-party
	 * discount or a price filter must never make the voucher worth more than its payment), and only when it was
	 * entered in the order currency (else the amount paid counts). Lines without an entered amount use the amount paid.
	 *
	 * @return array{0: float, 1: bool} Face value and whether the entered amount was limited.
	 */
	public static function custom_face_value( string $custom, string $custom_currency, string $order_currency, float $paid_per_voucher, int $decimals ): array {
		$paid_per_voucher = max( 0.0, $paid_per_voucher );
		if ( '' === trim( $custom ) ) {
			return array( $paid_per_voucher, false );
		}
		if ( '' !== $custom_currency && '' !== $order_currency && strtoupper( $custom_currency ) !== strtoupper( $order_currency ) ) {
			return array( $paid_per_voucher, true ); // Entered in another currency than the order was paid in.
		}
		$entered = (float) $custom;
		if ( $entered > $paid_per_voucher + 0.5 * 10 ** -max( 0, $decimals ) ) {
			return array( $paid_per_voucher, true );
		}
		return array( $entered, false );
	}

	private function note_custom_capped( \WC_Order $order, \WC_Order_Item_Product $item, float $amount ): void {
		if ( 'yes' === $item->get_meta( self::CUSTOM_CAPPED_META ) ) {
			return;
		}
		$item->update_meta_data( self::CUSTOM_CAPPED_META, 'yes' );
		$item->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: 1: product name, 2: amount entered, 3: face value used */
				__( 'The voucher amount chosen for "%1$s" (%2$s) does not match the amount paid for it; the voucher is issued with the amount paid per voucher (%3$s).', 'voucher-captain' ),
				wp_strip_all_tags( $item->get_name() ),
				wp_strip_all_tags( wc_price( (float) $item->get_meta( '_vcap_custom_amount' ), array( 'currency' => (string) ( $item->get_meta( CustomAmount::CURRENCY_META ) ?: $order->get_currency() ) ) ) ),
				wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) )
			)
		);
	}

	/**
	 * T7: a stored-value voucher (balance) whose sale was taxed in a tax-exclusive shop and that is not classified as
	 * a multi-purpose voucher (VAT on redemption): its value is the gross amount paid. Multi-purpose vouchers keep
	 * the net value (they are sold without VAT when set up correctly, TAX.md 3). Single-use vouchers are not
	 * affected: their fixed amount reduces net prices and the VAT on top, i.e. they already pay net + VAT.
	 */
	public static function balance_sold_with_vat( \WC_Order_Item_Product $item, array $config ): bool {
		if ( wc_prices_include_tax() || 'percent' === ( $config['discount_type'] ?? '' ) || 'balance' !== ( $config['usage'] ?? '' ) ) {
			return false;
		}
		if ( (float) $item->get_subtotal() <= 0 || (float) $item->get_subtotal_tax() <= 0 ) {
			return false; // Not taxed at sale (multi-purpose set up as "not taxable", small business, exempt buyer).
		}
		return 'payment' !== self::line_treatment( $item, $config );
	}

	/**
	 * VAT treatment of the stored balance a voucher line sells (a new gift card or a top-up of one): the treatment
	 * a balance voucher of the line's product gets (ProductConfig::tax_treatment(), filter included).
	 */
	public static function line_treatment( \WC_Order_Item_Product $item, array $config ): string {
		$probe                = new Voucher();
		$probe->product_id    = (int) $item->get_product_id();
		$probe->variation_id  = (int) $item->get_variation_id();
		$probe->order_id      = (int) $item->get_order_id();
		$probe->order_item_id = (int) $item->get_id();
		$probe->type          = (string) ( $config['type'] ?? 'voucher' );
		$probe->usage_mode    = 'balance';
		$probe->discount_type = 'fixed_cart';
		return ProductConfig::tax_treatment( $probe );
	}

	/**
	 * T7 / M12-12, shared by Issuer::voucher_amount() (new card) and TopUp::line_value() (top-up): the value of a
	 * stored balance whose sale was taxed in a tax-exclusive shop and that is not a multi-purpose voucher is the
	 * gross amount paid ($amount × (net + VAT) / net). Unchanged for fixed amounts (the stated face value),
	 * percentages, single-use vouchers, untaxed sales, tax-inclusive shops and multi-purpose vouchers.
	 */
	public static function sold_with_vat_value( float $amount, array $config, float $subtotal, float $subtotal_tax, string $treatment, bool $prices_include_tax ): float {
		if ( $prices_include_tax || 'fixed' === ( $config['amount_source'] ?? '' ) || 'percent' === ( $config['discount_type'] ?? '' ) || 'balance' !== ( $config['usage'] ?? '' ) ) {
			return $amount;
		}
		if ( $subtotal <= 0 || $subtotal_tax <= 0 || 'payment' === $treatment ) {
			return $amount;
		}
		return $amount * ( $subtotal + $subtotal_tax ) / $subtotal;
	}

	private function create_voucher( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $product, array $config, int $index ): ?Voucher {
		$voucher                = new Voucher();
		$voucher->type          = isset( Voucher::types()[ $config['type'] ] ) && 'credit' !== $config['type'] ? $config['type'] : 'voucher';
		$voucher->order_id      = $order->get_id();
		$voucher->order_item_id = (int) $item->get_id();
		$voucher->item_index    = $index;
		$voucher->product_id    = (int) $item->get_product_id();
		$voucher->variation_id  = (int) $item->get_variation_id();
		$voucher->template_id   = DesignGallery::template_for_item( $item, $config ); // M12-96: the customer's design.
		$voucher->discount_type = $config['discount_type'];
		$voucher->usage_mode    = 'percent' === $config['discount_type'] && 'balance' === $config['usage'] ? 'single' : $config['usage'];
		if ( 'balance' === $voucher->usage_mode ) {
			$voucher->discount_type = 'fixed_cart';
		}
		$voucher->currency      = (string) get_option( 'woocommerce_currency' ); // Amounts are in base currency.
		$voucher->initial_amount = $this->voucher_amount( $order, $item, $config );
		$voucher->balance       = $voucher->initial_amount;
		// Statutory default validity by the buyer's country (consumer contract), not the shop's.
		$voucher->expires_at    = ProductConfig::expiry_for( $config, $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time(), ProductConfig::country_of( $order ) );
		/** Expiry (UTC "Y-m-d H:i:s" or null) of a voucher being issued, e.g. no later than the event it is for. */
		$voucher->expires_at    = apply_filters( 'vcap_voucher_expires_at', $voucher->expires_at, $item, $config, $order );
		$voucher->buyer_name    = trim( $order->get_formatted_billing_full_name() ); // Name order of the shop language.
		$voucher->buyer_email   = (string) $order->get_billing_email();
		$voucher->max_checkins  = (int) $config['max_checkins'];
		$voucher->transferable  = 'no' !== $config['transferable'];
		// In the order language: the payment may be confirmed in another one (admin, gateway callback).
		$voucher->terms         = Compat\Multilingual::in_order_language( $order, static fn() => ProductConfig::terms( $config, ProductConfig::country_of( $order ) ) );

		$fields                   = is_array( $item->get_meta( '_vcap_fields' ) ) ? $item->get_meta( '_vcap_fields' ) : array();
		$voucher->recipient_name  = (string) ( $fields['recipient_name']['value'] ?? '' );
		$voucher->recipient_email = sanitize_email( (string) ( $fields['recipient_email']['value'] ?? '' ) );
		$voucher->message         = (string) ( $fields['message']['value'] ?? '' );
		$voucher->fields          = $fields;

		$voucher->send_to     = $voucher->recipient_email && 'buyer' !== $config['send_to'] ? $config['send_to'] : 'buyer';
		// V7: a new customer's first order above the hold value is delivered (and redeemable) after the hold.
		$voucher->delivery_at = Delivery::with_hold( Delivery::compute_time( $config, $fields, $order ), $order, true );
		$voucher->status      = $voucher->delivery_at && strtotime( $voucher->delivery_at . ' UTC' ) > time() ? Voucher::STATUS_SCHEDULED : Voucher::STATUS_ACTIVE;
		// M12-97: a physical card is handed over by shipping it (no email) and stays inactive until then.
		PhysicalCards::prepare( $voucher, $config, $order, $this->repo->now() );

		// Code: imported batch first, generated fallback.
		$code      = '';
		$from_pool = false;
		if ( '' !== (string) $config['code_batch'] ) {
			$code      = (string) $this->pool->claim( (string) $config['code_batch'] );
			$from_pool = '' !== $code;
			if ( ! $from_pool ) {
				$order->add_order_note(
					/* translators: %s: batch name */
					sprintf( __( 'Voucher code batch "%s" is empty, a random code was generated instead.', 'voucher-captain' ), $config['code_batch'] )
				);
			}
		}
		if ( '' === $code ) {
			$code = CodeIndex::unique(
				array(
					'prefix'    => '' !== (string) $config['code_prefix'] ? $config['code_prefix'] : $this->settings->get( 'vcap_code_prefix' ),
					'suffix'    => '' !== (string) $config['code_suffix'] ? $config['code_suffix'] : $this->settings->get( 'vcap_code_suffix' ),
					'length'    => (int) ( $config['code_length'] ?: $this->settings->get( 'vcap_code_length' ) ),
					'charset'   => $this->settings->get( 'vcap_code_charset' ),
					'separator' => $this->settings->get( 'vcap_code_separator' ),
					'order_ref' => $this->settings->yes( 'vcap_code_order_ref' ) ? $order->get_order_number() : '',
					/** Minimum guessing space of generated voucher codes in bits (default 50: 10 letters/digits or 16 digits). */
					'min_bits'  => (int) apply_filters( 'vcap_min_code_bits', CodeGenerator::MIN_BITS ),
				)
			);
		}
		$voucher->code = (string) apply_filters( 'vcap_voucher_code', $code, $order, $item, $index );

		if ( ! $this->repo->insert( $voucher ) ) {
			// Slot taken by a concurrent request or code collision – or a database error (logged with a reference).
			if ( $from_pool ) {
				$this->pool->release( $code );
			}
			if ( 'db_error' === $this->repo->last_insert_error ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: product name, 2: reference id in the WooCommerce log */
						__( 'A voucher for "%1$s" could not be saved (database error, reference %2$s). It is retried automatically.', 'voucher-captain' ),
						wp_strip_all_tags( $item->get_name() ),
						Db::last_reference()
					)
				);
			}
			return null;
		}
		if ( $from_pool && ! $this->pool->attach( $code, $voucher->id ) ) {
			// The code is taken (used_at set) but not linked: the pool list would show it unassigned. Say so.
			$this->repo->log( $voucher->id, 'note', null, null, __( 'Imported code could not be linked to this voucher in the code pool.', 'voucher-captain' ) );
		}

		$create_coupon = 'ticket' !== $voucher->type || $voucher->initial_amount > 0;
		if ( apply_filters( 'vcap_create_coupon', $create_coupon, $voucher, $config ) ) {
			$error = '';
			try {
				$voucher->coupon_id = $this->coupons->create_coupon( $voucher, $config );
			} catch ( \Throwable $e ) {
				// E.g. WC_Data_Exception for an amount WooCommerce refuses: roll the voucher back like a failed save.
				$voucher->coupon_id = 0;
				$error              = wp_strip_all_tags( $e->getMessage() );
			}
			if ( '' !== $error ) {
				/* translators: 1: product name, 2: error message */
				$order->add_order_note( sprintf( __( 'WooCommerce refused the coupon of a voucher for "%1$s": %2$s', 'voucher-captain' ), $item->get_name(), $error ) );
			}
			if ( ! $voucher->coupon_id || ! $this->repo->update( $voucher ) ) {
				// Never leave a voucher without its WooCommerce coupon (the code would be sent but not work): undo
				// this slot so the next issuing run creates it again, and tell the shop.
				if ( $voucher->coupon_id ) {
					wp_delete_post( $voucher->coupon_id, true );
				}
				$this->repo->delete( $voucher->id );
				if ( $from_pool && ! $this->pool->release( $code ) ) {
					/* translators: %s: code */
					$order->add_order_note( sprintf( __( 'Imported code %s could not be returned to the code pool.', 'voucher-captain' ), Mask::code( $code ) ) );
				}
				/* translators: %s: product name */
				$order->add_order_note( sprintf( __( 'A voucher for "%s" could not be created (WooCommerce coupon not saved). It will be issued on the next attempt.', 'voucher-captain' ), $item->get_name() ) );
				return null;
			}
			if ( Voucher::STATUS_SCHEDULED === $voucher->status ) {
				// Not redeemable before the gift is delivered.
				$this->coupons->set_coupon_enabled( $voucher, false );
			}
		}
		// SET-VC-13: the sequential voucher number (when switched on) – only now, so an undone slot never uses one.
		VoucherNumber::assign( $voucher );
		// M12-29: the VAT treatment at issue is kept with the "issued" entry (journal column, never changed later).
		$treatment = ProductConfig::tax_treatment( $voucher );
		ProductConfig::remember_sold( $voucher, true, $treatment );
		if ( ! $this->repo->log( $voucher->id, 'issued', $voucher->initial_amount, $voucher->balance, Note::make( ProductConfig::SNAPSHOT_NOTE, array( $treatment, 1 ) ), $order->get_id() ) ) {
			Db::fail( 'log_issued', array( 'voucher_id' => $voucher->id, 'order_id' => $order->get_id() ) );
			$order->add_order_note( sprintf( /* translators: %s: code */ __( 'Voucher %s was issued, but its history entry could not be written.', 'voucher-captain' ), Mask::code( (string) $voucher->code ) ) );
		}
		Consent::log( $this->repo, $voucher, $order->get_id() ); // SET-VC-12: history entry of a consent given with the order.
		return $voucher;
	}

	/* ---- Vouchers without an order (R6) ------------------------------------------------------------- */

	/** Ledger note code of a voucher issued without an order (args: source, reference). */
	public const STANDALONE_NOTE = 'issued_standalone';
	/** First slot index of vouchers without an order (order item 0; store credit uses the user id below it). */
	private const STANDALONE_SLOT_BASE = 2147483648;

	/**
	 * Issues one voucher without a WooCommerce order – e.g. a company order with a list of recipients, a goodwill
	 * voucher or a prize – with the same code generation, WooCommerce coupon, "issued" ledger entry and email
	 * delivery as a purchased one. Public PHP API (see API.md, "Issuing vouchers without an order").
	 *
	 * The caller is responsible for the permission and the context: this method checks no capability (it is
	 * also meant for background tasks), so call it only from code that has checked who asked for it (e.g.
	 * current_user_can( 'vcap_manage_vouchers' ) and a nonce for an admin form).
	 *
	 * @param array $args {
	 *     @type int         $product_id      Voucher product whose settings to use (type, usage, template, validity,
	 *                                        restrictions, terms). Optional.
	 *     @type float       $amount          Value (percent for percentage vouchers). Default: the product's fixed
	 *                                        value or price. Required without a product.
	 *     @type string      $type            voucher|giftcard|ticket (default: the product's, else "voucher").
	 *     @type string      $usage           single|balance|unlimited (default: the product's, else "single").
	 *     @type string      $discount_type   fixed_cart|percent (default: the product's, else "fixed_cart").
	 *     @type int         $template_id     PDF template (default: the product's, else the default template).
	 *     @type string|null $expires_at      Expiry, UTC "Y-m-d H:i:s"; '' or null = never. Default: the product's
	 *                                        validity rule, else the global default.
	 *     @type int         $expiry_days     Alternative to expires_at: valid for this many days.
	 *     @type string      $recipient_name  Recipient name (on the PDF and in the email).
	 *     @type string      $recipient_email Recipient address: the voucher is mailed there.
	 *     @type string      $buyer_name      Name of the ordering party (e.g. the company).
	 *     @type string      $buyer_email     Address of the ordering party (gets the voucher when there is no
	 *                                        recipient address, or a copy with buyer_copy).
	 *     @type bool        $buyer_copy      Also mail the ordering party (default false).
	 *     @type string      $message         Personal message.
	 *     @type bool        $send            Deliver by email now (default true). false: the voucher counts as
	 *                                        handed over (no email; "Send again" in the admin still works).
	 *     @type string      $delivery_at     Deliver (and activate) later, UTC "Y-m-d H:i:s".
	 *     @type string      $code            Own code (must be unused and as hard to guess as a generated one,
	 *                                        CodeGenerator::analyse_batch(), else "vcap_weak_code"); default: a
	 *                                        generated code.
	 *     @type bool        $allow_weak      Accept an own code below the minimum strength (default false).
	 *     @type string      $source          Free label of the caller, e.g. "company-order" (in the history).
	 *     @type bool        $paid            Whether the voucher was sold, i.e. paid for outside WooCommerce (e.g. a
	 *                                        company order invoiced separately). Default false: a voucher without a
	 *                                        sale (goodwill, prize) is a price reduction for VAT (treatment
	 *                                        "discount", M12-42) and is listed as free in the liability report.
	 *     @type string      $reference       Idempotency key (up to 100 characters), e.g. "order-4711/3": a
	 *                                        second call with the same reference issues nothing and returns
	 *                                        the error "vcap_reference_used" with the voucher id in its data.
	 *     @type string      $reason          Why it was issued (e.g. "goodwill"), shown in the history (M12-19).
	 *     @type float       $balance         Remaining value below the value (stored balance only), e.g. a card
	 *                                        imported with what is left of it (M12-56). Default: the value.
	 *     @type bool        $paid            Whether the voucher was sold (money received). Admin issues pass
	 *                                        false (goodwill, prize), imports of sold cards true. Read by the
	 *                                        tax logic of sold/unsold vouchers; stored by it, not here.
	 * }
	 * @return Voucher|\WP_Error
	 */
	public function issue_standalone( array $args ) {
		$product = null;
		$config  = ProductConfig::DEFAULTS;
		if ( ! empty( $args['product_id'] ) ) {
			$product = wc_get_product( (int) $args['product_id'] );
			if ( ! $product || ! ProductConfig::is_voucher( $product ) ) {
				return new \WP_Error( 'vcap_invalid_product', __( 'This product is not a voucher product.', 'voucher-captain' ), array( 'status' => 400 ) );
			}
			$config = ProductConfig::get( $product );
		}
		foreach ( array( 'type' => 'type', 'usage' => 'usage', 'discount_type' => 'discount_type', 'template_id' => 'template' ) as $arg => $key ) {
			if ( isset( $args[ $arg ] ) && '' !== (string) $args[ $arg ] ) {
				$config[ $key ] = 'template' === $key ? (int) $args[ $arg ] : sanitize_key( (string) $args[ $arg ] );
			}
		}
		if ( ! isset( Voucher::types()[ $config['type'] ] ) || 'credit' === $config['type'] || ! in_array( $config['usage'], array( 'single', 'balance', 'unlimited' ), true ) || ! in_array( $config['discount_type'], array( 'fixed_cart', 'percent', 'fixed_product' ), true ) ) {
			return new \WP_Error( 'vcap_invalid_args', __( 'Unknown voucher type, usage or discount type.', 'voucher-captain' ), array( 'status' => 400 ) );
		}
		if ( isset( $args['amount'] ) ) {
			$amount = (float) $args['amount'];
		} elseif ( $product ) {
			$amount = 'fixed' === $config['amount_source'] && '' !== (string) $config['amount'] ? (float) wc_format_decimal( (string) $config['amount'] ) : (float) $product->get_price();
		} else {
			$amount = 0.0;
		}
		$currency = (string) get_option( 'woocommerce_currency' );
		$amount   = round( $amount, API\V1\RedemptionService::decimals( $currency ) );
		if ( ! is_finite( $amount ) || $amount < 0 || ( $amount <= 0 && 'ticket' !== $config['type'] ) ) {
			return new \WP_Error( 'vcap_invalid_amount', __( 'Please give a voucher value greater than zero.', 'voucher-captain' ), array( 'status' => 400 ) );
		}
		// Same discount rules as for products: the value is a fixed value here.
		$errors = ProductConfig::discount_errors( array_merge( $config, array( 'amount_source' => 'fixed', 'amount' => (string) $amount ) ) );
		if ( $errors ) {
			return new \WP_Error( 'vcap_invalid_args', esc_html( implode( ' ', $errors ) ), array( 'status' => 400 ) );
		}
		$recipient_email = sanitize_email( (string) ( $args['recipient_email'] ?? '' ) );
		$buyer_email     = sanitize_email( (string) ( $args['buyer_email'] ?? '' ) );
		$send            = ! array_key_exists( 'send', $args ) || (bool) $args['send'];
		if ( $send && '' === $recipient_email && '' === $buyer_email ) {
			return new \WP_Error( 'vcap_no_address', __( 'An email address of the recipient or the ordering party is needed to send the voucher.', 'voucher-captain' ), array( 'status' => 400 ) );
		}
		$code = isset( $args['code'] ) ? wc_format_coupon_code( (string) $args['code'] ) : '';
		if ( '' !== $code && $this->coupons->code_exists( $code ) ) {
			return new \WP_Error( 'vcap_code_taken', __( 'This code is already used by another voucher or coupon.', 'voucher-captain' ), array( 'status' => 409 ) );
		}
		// M12-64: an own code must be as hard to guess as a generated one, unless the caller accepts it knowingly.
		$min_bits = (int) apply_filters( 'vcap_min_code_bits', CodeGenerator::MIN_BITS );
		$strength = '' !== $code && empty( $args['allow_weak'] ) ? CodeGenerator::analyse_batch( array( $code ), array(), $min_bits )['bits'][0] : null;
		if ( null !== $strength && $strength < $min_bits ) {
			return new \WP_Error(
				'vcap_weak_code',
				sprintf(
					/* translators: 1: estimated bits of the code, 2: minimum bits */
					__( 'This code is too easy to guess (about %1$d bits, at least %2$d needed). Use a longer random code, or pass allow_weak to accept it knowingly.', 'voucher-captain' ),
					(int) floor( $strength ),
					$min_bits
				),
				array( 'status' => 400 )
			);
		}
		$source    = mb_substr( sanitize_text_field( (string) ( $args['source'] ?? '' ) ), 0, 60 );
		$reference = mb_substr( sanitize_text_field( (string) ( $args['reference'] ?? '' ) ), 0, 100 );
		$reason    = mb_substr( sanitize_text_field( (string) ( $args['reason'] ?? '' ) ), 0, 200 );
		$note      = Note::make( self::STANDALONE_NOTE, array( $source, $reference ) ); // Idempotency key (standalone_by_note()).
		$sold      = ! empty( $args['paid'] );
		if ( '' !== $reference && ! Claim::take( 'standalone:' . md5( $reference ) ) ) {
			// AP-P1-3: the claim (kept for good, released only when the insert failed) decides; every reference
			// issued since standalone issuing exists holds one. Only a used reference looks up its voucher, from
			// the time the claim was taken on (created_at index) instead of reading every "issued" entry per call.
			$existing = $this->standalone_by_note( $note, Claim::taken_at( 'standalone:' . md5( $reference ) ) );
			return new \WP_Error( 'vcap_reference_used', __( 'A voucher was already issued for this reference.', 'voucher-captain' ), array( 'status' => 409, 'voucher_id' => $existing ) );
		}
		$voucher = $this->insert_standalone( $args, $config, $amount, $currency, $code, $send, $product );
		if ( is_wp_error( $voucher ) ) {
			if ( '' !== $reference ) {
				Claim::release( 'standalone:' . md5( $reference ) );
			}
			return $voucher;
		}
		// SET-VC-13: the sequential voucher number (when switched on), also for imports and admin issues.
		VoucherNumber::assign( $voucher );
		// M12-42/M12-29: whether it was sold and its VAT treatment at issue, kept with the "issued" entry.
		$treatment = ProductConfig::tax_treatment( $voucher );
		ProductConfig::remember_sold( $voucher, $sold, $treatment );
		if ( ! $this->repo->log( $voucher->id, 'issued', $voucher->initial_amount, $voucher->balance, Note::make( self::STANDALONE_NOTE, array( $source, $reference, $treatment, $sold ? 1 : 0, $reason ) ) ) ) {
			Db::fail( 'log_issued', array( 'voucher_id' => $voucher->id ) );
		}
		if ( $send ) {
			$this->delivery->schedule( $voucher );
		}
		/** A voucher was issued without an order (args: Voucher, the arguments of Issuer::issue_standalone()). */
		Db::action( 'vcap_voucher_issued_standalone', $voucher, $args );
		return $voucher;
	}

	/**
	 * Id of the voucher whose "issued" entry carries this standalone note (0 = none). With $since (when the
	 * reference was claimed) only entries written from then on are read, by the created_at index.
	 */
	private function standalone_by_note( string $note, ?string $since = null ): int {
		global $wpdb;
		$events = Install::tables()['events'];
		// M12-42: entries since the tax snapshot carry two more arguments (treatment, sold): '…["src","ref",…]}'.
		$like = $wpdb->esc_like( substr( $note, 0, -2 ) . ',' ) . '%';
		if ( null !== $since && false !== strtotime( $since . ' UTC' ) ) {
			$from = gmdate( 'Y-m-d H:i:s', (int) strtotime( $since . ' UTC' ) - MINUTE_IN_SECONDS );
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT voucher_id FROM %i WHERE created_at >= %s AND event = 'issued' AND order_id = 0 AND ( note = %s OR note LIKE %s ) ORDER BY created_at, id LIMIT 1", $events, $from, $note, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT voucher_id FROM %i WHERE event = 'issued' AND order_id = 0 AND ( note = %s OR note LIKE %s ) ORDER BY id LIMIT 1", $events, $note, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Voucher row and WooCommerce coupon of issue_standalone() (nothing is left behind on failure).
	 *
	 * @return Voucher|\WP_Error
	 */
	private function insert_standalone( array $args, array $config, float $amount, string $currency, string $code, bool $send, ?\WC_Product $product ) {
		$voucher                 = new Voucher();
		$voucher->type           = $config['type'];
		$voucher->product_id     = $product ? (int) ( $product->get_parent_id() ?: $product->get_id() ) : 0;
		$voucher->variation_id   = $product && $product->get_parent_id() ? (int) $product->get_id() : 0;
		$voucher->template_id    = (int) $config['template'] ?: (int) $this->settings->get( 'vcap_default_template' );
		$voucher->discount_type  = $config['discount_type'];
		$voucher->usage_mode     = 'percent' === $config['discount_type'] && 'balance' === $config['usage'] ? 'single' : $config['usage'];
		if ( 'balance' === $voucher->usage_mode ) {
			$voucher->discount_type = 'fixed_cart';
		}
		$voucher->currency       = $currency;
		$voucher->initial_amount = $amount;
		$voucher->balance        = $amount;
		if ( isset( $args['balance'] ) && 'balance' === $voucher->usage_mode ) {
			// M12-56: a card taken over with what is left of it (never more than its value, never negative).
			$voucher->balance = round( max( 0.0, min( $amount, (float) $args['balance'] ) ), API\V1\RedemptionService::decimals( $currency ) );
		}
		if ( array_key_exists( 'expires_at', $args ) ) {
			$ts                  = '' !== (string) $args['expires_at'] ? strtotime( (string) $args['expires_at'] . ' UTC' ) : false;
			$voucher->expires_at = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
		} elseif ( ! empty( $args['expiry_days'] ) ) {
			$voucher->expires_at = ProductConfig::expiry_for( array_merge( $config, array( 'expiry_mode' => 'days', 'expiry_days' => (int) $args['expiry_days'] ) ) );
		} else {
			$voucher->expires_at = ProductConfig::expiry_for( $config );
		}
		$voucher->recipient_name  = sanitize_text_field( (string) ( $args['recipient_name'] ?? '' ) );
		$voucher->recipient_email = sanitize_email( (string) ( $args['recipient_email'] ?? '' ) );
		$voucher->buyer_name      = sanitize_text_field( (string) ( $args['buyer_name'] ?? '' ) );
		$voucher->buyer_email     = sanitize_email( (string) ( $args['buyer_email'] ?? '' ) );
		$voucher->message         = sanitize_textarea_field( (string) ( $args['message'] ?? '' ) );
		$voucher->fields          = array();
		if ( '' !== $voucher->recipient_email ) {
			$voucher->send_to = ! empty( $args['buyer_copy'] ) && '' !== $voucher->buyer_email ? 'both' : 'recipient';
		} else {
			$voucher->send_to = 'buyer';
		}
		$voucher->max_checkins = max( 1, (int) $config['max_checkins'] );
		$voucher->transferable = 'no' !== $config['transferable'];
		$voucher->terms        = ProductConfig::terms( $config );
		$delivery              = ! empty( $args['delivery_at'] ) ? strtotime( (string) $args['delivery_at'] . ' UTC' ) : false;
		$voucher->delivery_at  = $delivery && $delivery > time() ? gmdate( 'Y-m-d H:i:s', $delivery ) : null;
		$voucher->status       = $voucher->delivery_at ? Voucher::STATUS_SCHEDULED : Voucher::STATUS_ACTIVE;
		if ( ! $send && ! $voucher->delivery_at ) {
			$voucher->delivered_at = $this->repo->now(); // Handed over by the caller: no email, no safety-net delivery.
		}
		$voucher->code = '' !== $code ? $code : CodeGenerator::unique(
			array(
				'prefix'    => '' !== (string) $config['code_prefix'] ? $config['code_prefix'] : $this->settings->get( 'vcap_code_prefix' ),
				'suffix'    => '' !== (string) $config['code_suffix'] ? $config['code_suffix'] : $this->settings->get( 'vcap_code_suffix' ),
				'length'    => (int) ( $config['code_length'] ?: $this->settings->get( 'vcap_code_length' ) ),
				'charset'   => $this->settings->get( 'vcap_code_charset' ),
				'separator' => $this->settings->get( 'vcap_code_separator' ),
				'min_bits'  => (int) apply_filters( 'vcap_min_code_bits', CodeGenerator::MIN_BITS ),
			),
			array( $this->coupons, 'code_exists' )
		);
		// Unique slot: order item 0 with an index above every user id (store credit accounts use the user id).
		$voucher->order_item_id = 0;
		for ( $try = 0; $try < 5 && ! $voucher->id; $try++ ) {
			$voucher->item_index = self::STANDALONE_SLOT_BASE + wp_rand( 0, 2147483646 );
			$this->repo->insert( $voucher );
			if ( 'duplicate' !== $this->repo->last_insert_error ) {
				break;
			}
		}
		if ( ! $voucher->id ) {
			return new \WP_Error( 'vcap_issue_failed', __( 'The voucher could not be saved. Please try again.', 'voucher-captain' ), array( 'status' => 500 ) );
		}
		ProductConfig::remember_sold( $voucher, ! empty( $args['paid'] ) ); // M12-42: known before the coupon is created.
		$create_coupon = 'ticket' !== $voucher->type || $voucher->initial_amount > 0;
		if ( apply_filters( 'vcap_create_coupon', $create_coupon, $voucher, $config ) ) {
			/* translators: %s: voucher type */
			$description = sprintf( __( '%s issued without order (Voucher Captain)', 'voucher-captain' ), Voucher::types()[ $voucher->type ] ?? $voucher->type );
			try {
				$voucher->coupon_id = $this->coupons->create_coupon( $voucher, $config, $description );
			} catch ( \Throwable $e ) {
				$voucher->coupon_id = 0;
			}
			if ( ! $voucher->coupon_id || ! $this->repo->update( $voucher ) ) {
				if ( $voucher->coupon_id ) {
					wp_delete_post( $voucher->coupon_id, true );
				}
				$this->repo->delete( $voucher->id );
				return new \WP_Error( 'vcap_issue_failed', __( 'The voucher could not be created (WooCommerce coupon not saved). Please try again.', 'voucher-captain' ), array( 'status' => 500 ) );
			}
			if ( Voucher::STATUS_SCHEDULED === $voucher->status ) {
				$this->coupons->set_coupon_enabled( $voucher, false );
			}
		}
		return $voucher;
	}

	/**
	 * Purchase order cancelled/refunded → void its vouchers.
	 *
	 * "Refunded": the money went back (refunds of value already spent are refused, guard_refund()), so every
	 * voucher is voided. "Cancelled" by hand records no refund: only unused vouchers are voided; vouchers already
	 * used (redeemed in the shop or by a connector, partly spent, being redeemed) stay valid, and an order note
	 * names them so the shop decides (void by hand after refunding the rest).
	 */
	public function on_purchase_cancelled( $order_id, $order = null ): void {
		if ( ! $this->settings->yes( 'vcap_void_on_refund' ) ) {
			return;
		}
		$order    = wc_get_order( (int) $order_id );
		$order    = $order instanceof \WC_Order ? $order : null;
		$refunded = $order && $order->has_status( 'refunded' ) && self::fully_refunded( $order );
		if ( $order && $order->has_status( 'refunded' ) && ! $refunded ) {
			// M12-34: "Refunded" set by hand while WooCommerce recorded no refund of the whole total (e.g. the refund
			// of value already spent was refused): handled like a cancellation, used vouchers stay valid.
			$text = __( 'The order was set to "Refunded", but less than its total was refunded: it is handled as a cancellation – unused vouchers are voided, used ones stay valid.', 'voucher-captain' );
			$order->add_order_note( $text );
			Attention::add( $order->get_id(), 'refunded-status', $text );
		}
		$kept     = array();
		foreach ( $this->repo->for_order( (int) $order_id ) as $voucher ) {
			if ( ! $refunded && Voucher::STATUS_VOID !== $voucher->status && $this->in_use( $voucher ) ) {
				$kept[] = Mask::code( $voucher->code ); // AP-S3-3: order notes show codes masked.
				continue;
			}
			$this->void_purchase( $voucher, __( 'Purchase order cancelled or refunded', 'voucher-captain' ), $order );
		}
		if ( $kept && $order ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: voucher codes */
					__( 'Order cancelled without a refund: vouchers already used (%s) stay valid, the unused ones were voided. If money is paid back for them, void them by hand on the voucher screen.', 'voucher-captain' ),
					implode( ', ', $kept )
				)
			);
		}
	}

	/** M12-34: whether WooCommerce recorded refunds of the order's whole total (only then it counts as refunded). */
	public static function fully_refunded( \WC_Order $order ): bool {
		$refunded = 0.0;
		foreach ( wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => -1 ) ) as $refund ) {
			$refunded += $refund instanceof \WC_Order_Refund ? abs( (float) $refund->get_amount() ) : 0.0;
		}
		return $refunded + 0.5 / ( 10 ** wc_get_price_decimals() ) >= (float) $order->get_total();
	}

	/** Whether a voucher was (partly) used or is being redeemed right now. */
	private function in_use( Voucher $voucher ): bool {
		return self::spent_value( $voucher, $this->repo ) > 0 || Voucher::STATUS_RESERVED === $voucher->status;
	}

	/**
	 * Purchased value of a voucher that was already used (base currency) – what a refund of its purchase can no
	 * longer pay back.
	 *  - Gift cards: spent = purchased value + net top-ups − balance (ledger), spent from the purchased value first
	 *    (TopUp::shares()); so a refund of the purchase and refunds of top-ups together never pay out more than
	 *    the balance. Purchased value already taken off the card by a refund does not count again.
	 *  - Single-use vouchers: the whole value once redeemed, or while an unpaid order (pending, failed, on hold)
	 *    still carries the code – it can be paid later with the discount (CouponManager::open_orders_with()).
	 */
	public static function spent_value( Voucher $voucher, ?VoucherRepository $repo = null ): float {
		if ( $voucher->is_multi_use() ) {
			return TopUp::card_shares( $voucher, $repo ?? vcap()->vouchers )['purchase_spent'];
		}
		if ( Voucher::STATUS_VOID === $voucher->status ) {
			return 0.0;
		}
		if ( Voucher::STATUS_REDEEMED === $voucher->status ) {
			return (float) $voucher->initial_amount;
		}
		return CouponManager::open_orders_with( $voucher ) ? (float) $voucher->initial_amount : 0.0;
	}

	/**
	 * Before a refund of a voucher purchase is saved: refunding more than the order minus the value already
	 * spent from its vouchers would pay back goods the customer already received. Such refunds are refused
	 * with the maximum amount (filter "vcap_allow_refund_of_spent_vouchers" to allow them knowingly).
	 * Gift card top-ups of the order count as well (always, also without "void on refund"): what was spent from
	 * the card since cannot be taken back (TopUp::spent_value(); the limit per top-up line is in TopUp).
	 *
	 * @param \WC_Order_Refund $refund Refund about to be saved.
	 * @param array            $args   wc_create_refund() arguments.
	 * @throws \Exception To stop the refund (WooCommerce shows the message).
	 */
	public function guard_refund( $refund, $args ): void {
		$order = wc_get_order( (int) ( $args['order_id'] ?? ( $refund instanceof \WC_Order_Refund ? $refund->get_parent_id() : 0 ) ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$spent = 0.0;
		$codes = array();
		if ( $this->settings->yes( 'vcap_void_on_refund' ) ) {
			foreach ( $this->repo->for_order( $order->get_id() ) as $voucher ) {
				$used = self::spent_value( $voucher, $this->repo );
				if ( $used > 0 ) {
					$spent  += $used;
					$codes[] = $voucher->code;
				}
			}
		}
		list( $topup_spent, $topup_codes ) = TopUp::spent_value( $order, $this->repo );
		$spent += $topup_spent;
		$codes  = array_merge( $codes, $topup_codes );
		if ( $spent <= 0 ) {
			return;
		}
		// Balances are kept in the shop base currency: compare in the base currency, report in the order currency.
		// WooCommerce has already saved this refund (wc_create_refund() recalculates its taxes before the hook),
		// so only earlier refunds count as refunded.
		$current_id = $refund instanceof \WC_Order_Refund ? (int) $refund->get_id() : 0;
		$refunded   = 0.0;
		foreach ( wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => -1 ) ) as $earlier ) {
			if ( (int) $earlier->get_id() !== $current_id && method_exists( $earlier, 'get_amount' ) ) {
				$refunded += abs( (float) $earlier->get_amount() );
			}
		}
		$remaining = (float) $order->get_total() - $refunded;
		$amount    = (float) ( $args['amount'] ?? 0 );
		$to_base   = static function ( float $value ) use ( $order ): ?float {
			return Compat\MultiCurrency::to_base( $value, (string) $order->get_currency(), $order );
		};
		$remaining_base = $to_base( $remaining );
		if ( null === $remaining_base || null === $to_base( $amount ) ) {
			// Foreign currency without exchange rate: the spent base-currency value cannot be compared (never 1:1).
			if ( apply_filters( 'vcap_allow_refund_of_spent_vouchers', $this->settings->yes( 'vcap_allow_refund_of_spent_vouchers' ), $order, $amount, $spent ) ) {
				return;
			}
			throw new \Exception(
				sprintf(
					/* translators: 1: voucher codes, 2: order currency */
					esc_html__( 'Value from this order was already spent (%1$s), and no exchange rate for %2$s is known to work out how much can still be refunded. Set up the exchange rate first.', 'voucher-captain' ),
					esc_html( implode( ', ', $codes ) ),
					esc_html( (string) $order->get_currency() )
				)
			);
		}
		$max_base       = $remaining_base - $spent;
		$decimals       = API\V1\RedemptionService::decimals( (string) $order->get_currency() );
		$tolerance      = 0.5 / ( 10 ** $decimals );
		if ( $to_base( $amount ) <= $max_base + $tolerance || apply_filters( 'vcap_allow_refund_of_spent_vouchers', $this->settings->yes( 'vcap_allow_refund_of_spent_vouchers' ), $order, $amount, $spent ) ) {
			return;
		}
		$max   = $remaining_base > 0 ? round( $remaining * max( 0.0, $max_base ) / $remaining_base, $decimals ) : 0.0;
		$spent = $remaining_base > 0 ? $remaining * $spent / $remaining_base : $spent;
		throw new \Exception(
			sprintf(
				$topup_spent > 0
					/* translators: 1: voucher codes and masked gift card codes, 2: spent value, 3: maximum refund */
					? esc_html__( 'Value from this order was already spent (%1$s, value used: %2$s). At most %3$s can be refunded; unused vouchers are voided and unspent top-ups are taken back from the gift card.', 'voucher-captain' )
					/* translators: 1: voucher codes, 2: spent value, 3: maximum refund */
					: esc_html__( 'Vouchers from this order were already used (%1$s, value used: %2$s). At most %3$s can be refunded; the unused vouchers are voided.', 'voucher-captain' ),
				esc_html( implode( ', ', $codes ) ),
				esc_html( html_entity_decode( wp_strip_all_tags( wc_price( $spent, array( 'currency' => $order->get_currency() ) ) ) ) ),
				esc_html( html_entity_decode( wp_strip_all_tags( wc_price( max( 0, $max ), array( 'currency' => $order->get_currency() ) ) ) ) )
			)
		);
	}

	/**
	 * Partial refund of voucher lines: what the refunds pay back of a line is written off its vouchers by value
	 * (M12-07, write_off_refunds()). Normally reserve_refund() did so already before the gateway paid the refund
	 * out; this catches refunds saved without that step.
	 */
	public function on_partial_refund( $order_id, $refund_id = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->settings->yes( 'vcap_void_on_refund' ) ) {
			return;
		}
		$this->write_off_refunds( $order, (int) $refund_id );
	}

	/** Weight of a voucher in its line: its value (base currency), or 1 for vouchers without a value (tickets, %). */
	private static function refund_weight( Voucher $voucher ): float {
		return (float) $voucher->initial_amount > 0 && 'percent' !== $voucher->discount_type ? (float) $voucher->initial_amount : 1.0;
	}

	/**
	 * M12-07: writes off what the order's refunds pay back of each voucher line, by value – like the top-ups
	 * (TopUp::refund_shares()): refund lines count for their line, an amount refunded without lines (gateway
	 * dashboard, "refund as store credit" of older versions) first for the rest of the order, the part beyond it
	 * for the voucher and top-up lines. Of a line's vouchers the unused ones are written off first (newest first).
	 *  - Gift cards (stored value): the refunded value comes off the unspent purchased value (ledger
	 *    "purchase_refunded"); the card is voided only once nothing is left on it (no unspent purchased value, no
	 *    topped-up value).
	 *  - Single-use vouchers and vouchers without a value: voided once the refunded value covers the voucher's value;
	 *    a smaller amount waits for the next refund of the line.
	 * What a line had written off is kept in WRITTEN_OFF_META, so every refund books only the difference. Used-up
	 * vouchers are never voided (their value was not refundable, guard_refund()); an order note names them.
	 *
	 * @return array<int, array{v:int, i:int, w:float, a:float, x:bool}> bookings: voucher, line, weight written
	 *                                                                    off, balance taken off, voided
	 */
	private function write_off_refunds( \WC_Order $order, int $refund_id ): array {
		$by_item = array();
		foreach ( $this->repo->for_order( $order->get_id() ) as $voucher ) {
			$by_item[ (int) $voucher->order_item_id ][] = $voucher;
		}
		if ( ! $by_item ) {
			return array();
		}
		$shares   = TopUp::refund_shares( $order, array_keys( $by_item ) );
		$bookings = array();
		foreach ( $by_item as $item_id => $vouchers ) {
			$share = min( 1.0, (float) ( $shares[ $item_id ] ?? 0.0 ) );
			if ( $share <= 0 || ! $order->get_item( $item_id ) instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$total = 0.0;
			foreach ( $vouchers as $voucher ) {
				$total += self::refund_weight( $voucher );
			}
			$tolerance = 0.5 / ( 10 ** $vouchers[0]->decimals() );
			$done      = (float) wc_get_order_item_meta( $item_id, self::WRITTEN_OFF_META, true );
			$want      = $total * $share - $done;
			if ( $want <= $tolerance ) {
				continue;
			}
			usort(
				$vouchers,
				fn( Voucher $a, Voucher $b ) => array( $this->in_use( $a ) ? 1 : 0, -$a->item_index ) <=> array( $this->in_use( $b ) ? 1 : 0, -$b->item_index )
			);
			$left = $want;
			foreach ( $vouchers as $voucher ) {
				if ( $left <= $tolerance ) {
					break;
				}
				$fresh = $this->repo->get( $voucher->id ) ?? $voucher;
				if ( Voucher::STATUS_VOID === $fresh->status ) {
					continue;
				}
				$partial = false;
				$booking = $fresh->is_multi_use() && (float) $fresh->initial_amount > 0
					? $this->write_off_card( $order, $fresh, $left, $refund_id )
					: $this->write_off_unit( $order, $fresh, $left, $refund_id, $partial );
				if ( $partial ) {
					break; // Not enough refunded for the next voucher: it waits for the next refund of the line.
				}
				if ( $booking ) {
					$booking['i'] = (int) $item_id;
					$bookings[]   = $booking;
					$left        -= $booking['w'];
				}
			}
			if ( $want - $left > 0 ) {
				wc_update_order_item_meta( $item_id, self::WRITTEN_OFF_META, round( $done + $want - $left, 6 ) );
			}
		}
		return $bookings;
	}

	/**
	 * Takes up to $left of the unspent purchased value off a gift card (M12-07); voids it when nothing is left on it.
	 *
	 * @return array{v:int, i:int, w:float, a:float, x:bool}|null
	 */
	private function write_off_card( \WC_Order $order, Voucher $card, float $left, int $refund_id ): ?array {
		$shares = TopUp::card_shares( $card, $this->repo );
		$take   = round( min( $left, $shares['purchase_unspent'] ), $card->decimals() );
		if ( $take <= 0 ) {
			$this->note_used_up( $order, $card );
			return null;
		}
		/* translators: %d: refund id */
		$note   = sprintf( __( 'Partial refund #%d of the purchase order', 'voucher-captain' ), $refund_id );
		$booked = 0.0;
		if ( ! $this->coupons->adjust_balance( $card, -$take, self::PURCHASE_REFUNDED_EVENT, $note, $order->get_id(), $booked ) ) {
			// The balance could not be changed: lock the whole card rather than pay out the purchased value twice.
			$this->void_or_retry( $card, $note, $order );
			return array( 'v' => (int) $card->id, 'i' => 0, 'w' => $take, 'a' => 0.0, 'x' => true );
		}
		$taken = abs( $booked ); // M12-60: what the locked booking really took.
		$after = $this->repo->get( $card->id ) ?? $card;
		// Voided once nothing is left on it: no purchased value (refunded or spent) and no topped-up value.
		$void  = (float) $after->balance <= 0.5 / ( 10 ** $card->decimals() );
		if ( $void && $this->void_or_retry( $after, $note, $order ) ) {
			/* translators: %s: voucher code */
			$order->add_order_note( sprintf( __( 'Voucher %s voided (refunded).', 'voucher-captain' ), Mask::code( $card->code ) ) );
		} elseif ( ! $void ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: gift card code, 2: amount taken off, 3: remaining balance */
					__( 'Gift card %1$s: %2$s of the purchased value taken off the card (refunded), remaining balance %3$s.', 'voucher-captain' ),
					Mask::code( $card->code ),
					wp_strip_all_tags( wc_price( $taken, array( 'currency' => $card->currency ) ) ),
					wp_strip_all_tags( wc_price( (float) $after->balance, array( 'currency' => $card->currency ) ) )
				)
			);
		}
		return array( 'v' => (int) $card->id, 'i' => 0, 'w' => $taken, 'a' => $taken, 'x' => $void );
	}

	/**
	 * Voids a voucher without stored value once the refunded value $left covers its value (M12-07); a used-up
	 * voucher stays as it is (order note).
	 *
	 * @param bool $partial Set when $left does not cover the voucher.
	 * @return array{v:int, i:int, w:float, a:float, x:bool}|null
	 */
	private function write_off_unit( \WC_Order $order, Voucher $voucher, float $left, int $refund_id, bool &$partial ): ?array {
		if ( $this->in_use( $voucher ) ) {
			$this->note_used_up( $order, $voucher );
			return null;
		}
		$weight = self::refund_weight( $voucher );
		if ( $left + 0.5 / ( 10 ** $voucher->decimals() ) < $weight ) {
			$partial = true;
			return null;
		}
		/* translators: %d: refund id */
		if ( $this->void_or_retry( $voucher, sprintf( __( 'Partial refund #%d of the purchase order', 'voucher-captain' ), $refund_id ), $order ) ) {
			/* translators: %s: voucher code */
			$order->add_order_note( sprintf( __( 'Voucher %s voided (refunded).', 'voucher-captain' ), Mask::code( $voucher->code ) ) );
		}
		// A void that failed is retried (void_or_retry()): its value counts as written off all the same.
		return array( 'v' => (int) $voucher->id, 'i' => 0, 'w' => $weight, 'a' => 0.0, 'x' => true );
	}

	/** Order note (once per voucher): a used voucher stays as it is although its line was refunded. */
	private function note_used_up( \WC_Order $order, Voucher $voucher ): void {
		if ( 'yes' === (string) $order->get_meta( '_vcap_used_kept_' . $voucher->id ) ) {
			return;
		}
		$order->update_meta_data( '_vcap_used_kept_' . $voucher->id, 'yes' );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: %s: voucher code */
				__( 'Voucher %s was already used up and stays as it is (partial refund): its value was not refundable. Void it by hand only if the service it was used for is cancelled as well.', 'voucher-captain' ),
				Mask::code( $voucher->code )
			)
		);
	}

	/** @var array<int, int> Refunds written off in this request and not confirmed yet (refund id => order id). */
	private array $pending = array();

	/**
	 * M12-21: after the guards (priority 99 of "woocommerce_create_refund"), before the gateway pays the refund out:
	 * the vouchers and top-ups the refund pays back are written off now, under the card's row lock – a card spent
	 * during the gateway call can no longer be paid out a second time. Until WooCommerce confirms the refund
	 * ("woocommerce_refund_created") the bookings are kept on the order (PENDING_REFUND_META); a refund that is not
	 * recorded after all (gateway error, a later hook stopped it) is booked back at the end of the request, and by
	 * an Action Scheduler check if the request died (check_refund()).
	 *
	 * @param \WC_Order_Refund $refund Refund about to be saved (already stored with its lines).
	 * @param array            $args   wc_create_refund() arguments.
	 */
	public function reserve_refund( $refund, $args ): void {
		if ( ! $refund instanceof \WC_Order_Refund || ! $refund->get_id() ) {
			return; // Not stored yet: the partial-refund hook writes off after the save.
		}
		$order = wc_get_order( (int) ( $args['order_id'] ?? $refund->get_parent_id() ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$vouchers = $this->settings->yes( 'vcap_void_on_refund' ) ? $this->write_off_refunds( $order, (int) $refund->get_id() ) : array();
		$topups   = ( new TopUp( $this->repo, $this->coupons ) )->reverse_for_refund( $order );
		if ( ! $vouchers && ! $topups ) {
			return;
		}
		$lines = false;
		foreach ( (array) ( $args['line_items'] ?? array() ) as $line ) {
			$lines = $lines || ( is_array( $line ) && ( ! empty( $line['qty'] ) || ! empty( $line['refund_total'] ) || ! empty( $line['refund_tax'] ) ) );
		}
		$pending                       = self::refund_map( $order, self::PENDING_REFUND_META );
		$pending[ $refund->get_id() ] = array(
			'v'     => $vouchers,
			't'     => $topups,
			'lines' => $lines,
		);
		$order->update_meta_data( self::PENDING_REFUND_META, $pending );
		$order->save_meta_data();
		if ( ! $this->pending ) {
			add_action( 'shutdown', array( $this, 'check_pending_refunds' ) );
		}
		$this->pending[ (int) $refund->get_id() ] = $order->get_id();
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, self::REFUND_CHECK_HOOK, array( 'order_id' => $order->get_id(), 'refund_id' => (int) $refund->get_id() ), 'vcap' );
		}
	}

	/** Order meta map keyed by refund id (PENDING_REFUND_META, REFUND_BOOKINGS_META). */
	private static function refund_map( \WC_Order $order, string $key ): array {
		$map = $order->get_meta( $key );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * WooCommerce recorded the refund ("woocommerce_refund_created"): its write-offs stay (kept per refund in
	 * REFUND_BOOKINGS_META for a later deletion of the refund, M12-37). A refund without lines that wrote off
	 * vouchers (e.g. booked by a gateway webhook) is listed for the shop: which voucher it was meant for is a guess.
	 *
	 * @param int   $refund_id Refund id.
	 * @param array $args      wc_create_refund() arguments.
	 */
	public function confirm_refund( $refund_id, $args = array() ): void {
		$order_id = (int) ( is_array( $args ) ? ( $args['order_id'] ?? 0 ) : 0 );
		unset( $this->pending[ (int) $refund_id ] );
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$pending = self::refund_map( $order, self::PENDING_REFUND_META );
		if ( ! isset( $pending[ $refund_id ] ) ) {
			return;
		}
		$this->keep_bookings( $order, (int) $refund_id, (array) $pending[ $refund_id ] );
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( self::REFUND_CHECK_HOOK, array( 'order_id' => $order->get_id(), 'refund_id' => (int) $refund_id ), 'vcap' );
		}
		if ( ! empty( $pending[ $refund_id ]['v'] ) && empty( $pending[ $refund_id ]['lines'] ) ) {
			$codes = array();
			foreach ( (array) $pending[ $refund_id ]['v'] as $booking ) {
				$voucher = $this->repo->get( (int) $booking['v'] );
				$codes[] = $voucher ? Mask::code( $voucher->code ) : '#' . (int) $booking['v'];
			}
			$text = sprintf(
				/* translators: 1: refund id, 2: voucher codes */
				__( 'Refund #%1$d was recorded without order lines (e.g. by the payment provider). Vouchers bought with this order were written off by its value: %2$s. Check that this matches what was refunded.', 'voucher-captain' ),
				(int) $refund_id,
				implode( ', ', array_unique( $codes ) )
			);
			$order->add_order_note( $text );
			Attention::add( $order->get_id(), 'refund-value:' . (int) $refund_id, $text );
		}
	}

	/** Moves the bookings of a recorded refund from PENDING_REFUND_META to REFUND_BOOKINGS_META. */
	private function keep_bookings( \WC_Order $order, int $refund_id, array $entry ): void {
		$pending = self::refund_map( $order, self::PENDING_REFUND_META );
		unset( $pending[ $refund_id ] );
		$pending ? $order->update_meta_data( self::PENDING_REFUND_META, $pending ) : $order->delete_meta_data( self::PENDING_REFUND_META );
		if ( ! empty( $entry['v'] ) ) {
			$kept               = self::refund_map( $order, self::REFUND_BOOKINGS_META );
			$kept[ $refund_id ] = array( 'v' => $entry['v'] );
			$order->update_meta_data( self::REFUND_BOOKINGS_META, $kept );
		}
		$order->save_meta_data();
	}

	/** End of the request: refunds written off by reserve_refund() and never confirmed are checked (M12-21). */
	public function check_pending_refunds(): void {
		foreach ( $this->pending as $refund_id => $order_id ) {
			$this->check_refund( $order_id, $refund_id );
		}
		$this->pending = array();
	}

	/**
	 * Action Scheduler (REFUND_CHECK_HOOK) and end of request: a refund whose write-offs are still pending is kept
	 * when it exists, otherwise its write-offs are booked back (M12-21).
	 */
	public function check_refund( $order_id, $refund_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$pending = self::refund_map( $order, self::PENDING_REFUND_META );
		if ( ! isset( $pending[ $refund_id ] ) ) {
			return;
		}
		$refund = wc_get_order( (int) $refund_id );
		if ( $refund instanceof \WC_Order_Refund ) {
			$this->keep_bookings( $order, (int) $refund_id, (array) $pending[ $refund_id ] );
			return;
		}
		$failed = $this->undo_bookings( $order, (array) $pending[ $refund_id ] );
		unset( $pending[ $refund_id ] );
		$pending ? $order->update_meta_data( self::PENDING_REFUND_META, $pending ) : $order->delete_meta_data( self::PENDING_REFUND_META );
		$order->save_meta_data();
		if ( $failed ) {
			$text = sprintf(
				/* translators: 1: refund id, 2: voucher codes */
				__( 'The refund was not recorded, but what it had written off could not be booked back completely (%2$s). Check these vouchers and gift cards (refund #%1$d).', 'voucher-captain' ),
				(int) $refund_id,
				implode( ', ', $failed )
			);
			$order->add_order_note( $text );
			Attention::add( $order->get_id(), 'refund-undo:' . (int) $refund_id, $text );
			return;
		}
		/* translators: %d: refund id */
		$order->add_order_note( sprintf( __( 'Refund #%d was not recorded: the vouchers and gift card top-ups it had written off were booked back.', 'voucher-captain' ), (int) $refund_id ) );
	}

	/**
	 * Books the write-offs of a refund back (M12-21): balances are given back (ledger "purchase_refund_reversed"),
	 * vouchers voided by it are reactivated, top-ups booked again, the line counters set back.
	 *
	 * @return string[] masked codes that could not be booked back
	 */
	private function undo_bookings( \WC_Order $order, array $entry ): array {
		$failed = array();
		$topup  = new TopUp( $this->repo, $this->coupons );
		foreach ( array_reverse( (array) ( $entry['t'] ?? array() ) ) as $booking ) {
			if ( ! $topup->undo_reversal( $order, (array) $booking ) ) {
				$failed[] = '#' . (int) ( $booking['t'] ?? 0 );
			}
		}
		/* translators: %s: order number */
		$note = sprintf( __( 'Refund of order #%s not recorded', 'voucher-captain' ), $order->get_order_number() );
		foreach ( array_reverse( (array) ( $entry['v'] ?? array() ) ) as $booking ) {
			$voucher = $this->repo->get( (int) $booking['v'] );
			if ( ! $voucher ) {
				continue;
			}
			$ok = (float) $booking['a'] <= 0 || $this->coupons->adjust_balance( $voucher, (float) $booking['a'], self::PURCHASE_REFUND_REVERSED_EVENT, $note, $order->get_id() );
			if ( $ok && ! empty( $booking['x'] ) ) {
				$voucher = $this->repo->get( $voucher->id ) ?? $voucher;
				$ok      = Voucher::STATUS_VOID !== $voucher->status || $this->restore_status( $voucher, $note );
			}
			if ( ! $ok ) {
				$failed[] = Mask::code( $voucher->code );
				continue;
			}
			$item_id = (int) $booking['i'];
			$done    = (float) wc_get_order_item_meta( $item_id, self::WRITTEN_OFF_META, true );
			wc_update_order_item_meta( $item_id, self::WRITTEN_OFF_META, max( 0.0, round( $done - (float) $booking['w'], 6 ) ) );
		}
		return $failed;
	}

	/**
	 * Makes a voucher voided or suspended by the plugin itself usable again (refund not recorded, payment back):
	 * no value is given that the buyer was paid back, so no right to raise balances is needed (unlike reactivate()).
	 */
	private function restore_status( Voucher $voucher, string $note ): bool {
		$coupon  = $voucher->coupon_id ? new \WC_Coupon( $voucher->coupon_id ) : null;
		$used_up = $voucher->is_multi_use()
			? (float) $voucher->balance <= 0
			: ( $coupon && $coupon->get_id() && $coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit() );
		$status  = $used_up ? Voucher::STATUS_REDEEMED : Voucher::STATUS_ACTIVE;
		if ( ! $this->repo->update_status( $voucher->id, $status ) ) {
			return false;
		}
		$voucher->status = $status;
		$enabled         = $this->coupons->set_coupon_enabled( $voucher, true );
		$this->repo->log( $voucher->id, 'reactivated', null, $voucher->balance, $enabled ? $note : trim( $note . ' ' . __( '(WooCommerce coupon could not be enabled – enable it manually)', 'voucher-captain' ) ) );
		return $enabled;
	}

	/**
	 * M12-37: a refund was deleted on the order screen. Its money may not have gone back, but what it wrote off
	 * stays as it is (a voucher could have been handed on meanwhile): the shop gets a notice with the vouchers to
	 * reactivate by hand. Top-ups taken back for it are booked again (TopUp::rebook()); store credit or a gift card
	 * it paid out is taken back (StoreCredit::reverse_refund()).
	 *
	 * @param int $refund_id Deleted refund.
	 * @param int $order_id  Its order.
	 */
	public function on_refund_deleted( $refund_id, $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$kept = self::refund_map( $order, self::REFUND_BOOKINGS_META );
		if ( ! empty( $kept[ $refund_id ]['v'] ) ) {
			$codes = array();
			foreach ( (array) $kept[ $refund_id ]['v'] as $booking ) {
				$voucher = $this->repo->get( (int) $booking['v'] );
				if ( $voucher ) {
					$codes[] = Mask::code( $voucher->code );
				}
			}
			unset( $kept[ $refund_id ] );
			$kept ? $order->update_meta_data( self::REFUND_BOOKINGS_META, $kept ) : $order->delete_meta_data( self::REFUND_BOOKINGS_META );
			$order->save_meta_data();
			if ( $codes ) {
				$text = sprintf(
					/* translators: 1: refund id, 2: voucher codes */
					__( 'Refund #%1$d was deleted. The vouchers it voided or took value off stay as they are: %2$s. If the money was not paid back, reactivate them or book the value back on the voucher screen.', 'voucher-captain' ),
					(int) $refund_id,
					implode( ', ', array_unique( $codes ) )
				);
				$order->add_order_note( $text );
				Attention::add( $order->get_id(), 'refund-deleted:' . (int) $refund_id, $text );
			}
		}
		( new TopUp( $this->repo, $this->coupons ) )->rebook( $order, __( 'refund deleted', 'voucher-captain' ) );
		vcap()->store_credit->reverse_refund( $order, (int) $refund_id );
	}

	/**
	 * Payment reversed or paid again (status hook, priority 25):
	 *  - M12-35: paid → on hold or failed (dispute, chargeback, reversal): unused vouchers of the order are
	 *    suspended (status void, coupon disabled, ledger "suspended_payment"), used ones listed for the shop.
	 *  - Back to a paid status: suspended vouchers are made usable again.
	 *  - M12-36: paid again after a cancellation or refund: vouchers voided for it are listed with a link to
	 *    reactivate them (only the shop knows whether money went back), top-ups taken back are booked again.
	 */
	public function on_payment_status( $order_id, $from = '', $to = '', $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		if ( 'on-hold' === $to && Coupons\Settlement::is_review_hold( (int) $order->get_id() ) ) {
			// DEC-D1-1: the plugin's own review hold (top-up not booked, shortfall, exchange rate) is no payment
			// reversal: the vouchers just bought in the same order stay usable.
			return;
		}
		$paid = self::paid_statuses();
		if ( in_array( $from, $paid, true ) && in_array( $to, array( 'on-hold', 'failed' ), true ) ) {
			/** Whether vouchers of an order are suspended when its payment is reversed or held (default: "void on refund"). */
			if ( apply_filters( 'vcap_suspend_on_payment_reversal', $this->settings->yes( 'vcap_void_on_refund' ), $order ) ) {
				$this->suspend_for_payment( $order );
			}
			return;
		}
		if ( ! in_array( $to, $paid, true ) || in_array( $from, $paid, true ) ) {
			return;
		}
		$this->resume_after_payment( $order );
		if ( in_array( $from, array( 'cancelled', 'refunded' ), true ) ) {
			$this->paid_again( $order );
		}
	}

	/** M12-35: suspends the unused vouchers of an order whose payment was reversed or held. */
	private function suspend_for_payment( \WC_Order $order ): void {
		$done = array();
		$kept = array();
		/* translators: %s: order status */
		$note = sprintf( __( 'Payment of the purchase order reversed or held (status %s)', 'voucher-captain' ), wc_get_order_status_name( $order->get_status() ) );
		foreach ( $this->repo->for_order( $order->get_id() ) as $voucher ) {
			if ( Voucher::STATUS_ACTIVE !== $voucher->status ) {
				continue; // Scheduled ones wait anyway: their delivery checks the order (Delivery::deliver()).
			}
			if ( $this->in_use( $voucher ) || ! $this->repo->update_status( $voucher->id, Voucher::STATUS_VOID ) ) {
				$kept[] = Mask::code( $voucher->code );
				continue;
			}
			$voucher->status = Voucher::STATUS_VOID;
			$this->coupons->set_coupon_enabled( $voucher, false );
			$this->repo->log( $voucher->id, self::SUSPENDED_EVENT, null, $voucher->balance, $note );
			$done[] = Mask::code( $voucher->code );
		}
		if ( ! $done && ! $kept ) {
			return;
		}
		$text = trim(
			( $done
				/* translators: %s: voucher codes */
				? sprintf( __( 'The payment of this order was reversed or is held: its unused vouchers were suspended (%s). They become usable again when the order is paid.', 'voucher-captain' ), implode( ', ', $done ) )
				: '' )
			. ' ' . ( $kept
				/* translators: %s: voucher codes */
				? sprintf( __( 'Vouchers already used stay valid (%s): check them.', 'voucher-captain' ), implode( ', ', $kept ) )
				: '' )
		);
		$order->add_order_note( $text );
		Attention::add( $order->get_id(), 'suspended', $text );
	}

	/** Whether the newest status entry of a void voucher is a suspension (M12-35). */
	private function suspended( Voucher $voucher ): bool {
		foreach ( array_reverse( $this->repo->events( $voucher->id ) ) as $event ) {
			$name = (string) ( $event['event'] ?? '' );
			if ( in_array( $name, array( 'voided', 'reactivated', self::SUSPENDED_EVENT ), true ) ) {
				return self::SUSPENDED_EVENT === $name;
			}
		}
		return false;
	}

	/** Paid again: vouchers suspended for the payment are usable again (M12-35). */
	private function resume_after_payment( \WC_Order $order ): void {
		$codes = array();
		foreach ( $this->repo->for_order( $order->get_id() ) as $voucher ) {
			if ( Voucher::STATUS_VOID === $voucher->status && $this->suspended( $voucher ) && $this->restore_status( $voucher, __( 'Purchase order paid again', 'voucher-captain' ) ) ) {
				$codes[] = Mask::code( $voucher->code );
			}
		}
		if ( $codes ) {
			Attention::resolve( $order->get_id(), 'suspended' );
			/* translators: %s: voucher codes */
			$order->add_order_note( sprintf( __( 'The order is paid again: the suspended vouchers are usable again (%s).', 'voucher-captain' ), implode( ', ', $codes ) ) );
		}
	}

	/** M12-36: paid again after a cancellation or refund. */
	private function paid_again( \WC_Order $order ): void {
		$links = array();
		$codes = array();
		foreach ( $this->repo->for_order( $order->get_id() ) as $voucher ) {
			if ( $this->voided_after_refund( $voucher ) ) {
				$codes[] = Mask::code( $voucher->code );
				$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=vcap-vouchers&voucher=' . $voucher->id ) ) . '">' . esc_html( Mask::code( $voucher->code ) ) . '</a>';
			}
		}
		if ( $codes ) {
			/* translators: %s: links to the vouchers */
			$order->add_order_note( sprintf( __( 'The order is paid again, but its vouchers were voided when it was cancelled or refunded: %s. If the customer did not get the money back, reactivate them on the voucher screen.', 'voucher-captain' ), implode( ', ', $links ) ) );
			Attention::add(
				$order->get_id(),
				'paid-again',
				/* translators: %s: voucher codes */
				sprintf( __( 'The order is paid again, but its vouchers stay voided from the cancellation or refund (%s). Reactivate them on the voucher screen (links in the order notes) if the customer did not get the money back.', 'voucher-captain' ), implode( ', ', $codes ) )
			);
		}
		( new TopUp( $this->repo, $this->coupons ) )->rebook( $order, __( 'order paid again', 'voucher-captain' ) );
	}

	/** Whether the purchase of this voucher was refunded already (voided, or its purchased value taken off). */
	private function purchase_handled( Voucher $voucher ): bool {
		if ( Voucher::STATUS_VOID === $voucher->status ) {
			return true;
		}
		if ( ! $voucher->is_multi_use() ) {
			return false;
		}
		foreach ( $this->repo->events( $voucher->id ) as $event ) {
			if ( self::PURCHASE_REFUNDED_EVENT === ( $event['event'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The purchase of a voucher was refunded (cancelled, fully or by quantity). A gift card that was topped up
	 * keeps its topped-up value: only the unspent purchased value is taken off the balance (ledger event
	 * "purchase_refunded") and the card stays usable. Without top-up value left the voucher is voided as before.
	 *
	 * @return float Topped-up value that stays on the card (0 when the voucher was voided or nothing changed).
	 */
	public function void_purchase( Voucher $voucher, string $note = '', ?\WC_Order $order = null, ?bool &$ok = null ): float {
		$ok = true;
		if ( Voucher::STATUS_VOID === $voucher->status || ! $voucher->is_multi_use() ) {
			$ok = $this->void_or_retry( $voucher, $note, $order );
			return 0.0;
		}
		$fresh  = $this->repo->get( $voucher->id ) ?? $voucher;
		$shares = TopUp::card_shares( $fresh, $this->repo );
		if ( $shares['topup_unspent'] <= 0.5 / ( 10 ** $fresh->decimals() ) ) {
			$ok = $this->void_or_retry( $voucher, $note, $order );
			return 0.0;
		}
		$take     = round( $shares['purchase_unspent'], $fresh->decimals() );
		if ( $take <= 0 && $this->purchase_handled( $fresh ) ) {
			return (float) $fresh->balance; // Purchased value already taken off (M12-07); the rest is topped-up value.
		}
		$order_id = $order ? $order->get_id() : (int) $voucher->order_id;
		$text     = trim( $note . ' ' . __( '(purchased value taken off, topped-up value kept)', 'voucher-captain' ) );
		$done     = $take > 0
			? $this->coupons->adjust_balance( $fresh, -$take, self::PURCHASE_REFUNDED_EVENT, $text, $order_id )
			: $this->repo->log( $fresh->id, self::PURCHASE_REFUNDED_EVENT, 0.0, (float) $fresh->balance, $text, $order_id );
		if ( ! $done ) {
			// The balance could not be changed: lock the whole card rather than pay out the purchased value twice.
			$ok = $this->void_or_retry( $voucher, $note, $order );
			return 0.0;
		}
		$after            = $this->repo->get( $voucher->id ) ?? $fresh;
		$voucher->balance = $after->balance;
		$voucher->status  = $after->status;
		return (float) $after->balance;
	}

	/**
	 * Voids the voucher of a refunded or cancelled purchase. When that fails (database error, coupon not saved),
	 * the refund is not undone: the order gets a note, the case is listed for the shop (Attention) and the void is
	 * retried in the background until it works.
	 */
	private function void_or_retry( Voucher $voucher, string $note, ?\WC_Order $order, int $attempt = 0 ): bool {
		if ( $this->void( $voucher, $note, true ) ) {
			return true;
		}
		$order_id = $order ? $order->get_id() : (int) $voucher->order_id;
		$order    = $order ?? ( $order_id ? wc_get_order( $order_id ) : null );
		if ( 0 === $attempt && $order instanceof \WC_Order ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: voucher code */
					__( 'Voucher %s could NOT be voided after the refund or cancellation – it may still be redeemable. It is tried again automatically; until then disable it by hand on the voucher screen.', 'voucher-captain' ),
					Mask::code( $voucher->code )
				)
			);
		}
		Attention::add(
			$order_id,
			'void:' . $voucher->id,
			/* translators: %s: voucher code */
			sprintf( __( 'Voucher %s could not be voided after its purchase was refunded or cancelled. Disable it on the voucher screen.', 'voucher-captain' ), Mask::code( $voucher->code ) )
		);
		if ( $attempt < self::VOID_RETRIES && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + ( $attempt < 2 ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ), self::VOID_RETRY_HOOK, array( 'voucher_id' => (int) $voucher->id, 'attempt' => $attempt + 1 ), 'vcap' );
		}
		return false;
	}

	/** Action Scheduler: void a voucher again whose void failed after a refund (void_or_retry()). */
	public function retry_void( $voucher_id, $attempt = 1 ): void {
		$voucher = $this->repo->get( (int) $voucher_id );
		if ( ! $voucher || ! Attention::has( (int) $voucher->order_id, 'void:' . $voucher->id ) ) {
			return; // Gone, or the shop marked the case as done (e.g. decided to keep the voucher).
		}
		if ( Voucher::STATUS_VOID === $voucher->status ) {
			// Voided, but its coupon stayed enabled: disable it now (shop checkout refuses void vouchers anyway).
			if ( ! $this->coupons->set_coupon_enabled( $voucher, false ) ) {
				if ( (int) $attempt < self::VOID_RETRIES && function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( time() + HOUR_IN_SECONDS, self::VOID_RETRY_HOOK, array( 'voucher_id' => (int) $voucher->id, 'attempt' => (int) $attempt + 1 ), 'vcap' );
				}
				return;
			}
		} elseif ( ! $this->void_or_retry( $voucher, __( 'Purchase order cancelled or refunded (retried)', 'voucher-captain' ), null, max( 1, (int) $attempt ) ) ) {
			return;
		}
		Attention::resolve( (int) $voucher->order_id, 'void:' . $voucher->id );
		$order = wc_get_order( (int) $voucher->order_id );
		if ( $order instanceof \WC_Order ) {
			/* translators: %s: voucher code */
			$order->add_order_note( sprintf( __( 'Voucher %s voided (retried after the refund or cancellation).', 'voucher-captain' ), Mask::code( (string) $voucher->code ) ) );
		}
	}

	/**
	 * @param bool $refund Voided because its purchase was refunded or cancelled: the history note is stored as coded
	 *                     note "voided_refund" so that a later reactivation can tell (voided_after_refund()).
	 * @return bool False when the voucher could not be voided (nothing logged, the coupon stays as it was).
	 */
	public function void( Voucher $voucher, string $note = '', bool $refund = false ): bool {
		// Voided for a refund or cancellation of its purchase: the history entry (and so the event "voided") names that
		// order, so integrations can link the void to the one refund of the shop (E2E suite, T87).
		$order_id = $refund ? max( 0, (int) $voucher->order_id ) : 0;
		if ( Voucher::STATUS_VOID === $voucher->status ) {
			if ( $refund && $this->suspended( $voucher ) ) {
				// Suspended for its payment (M12-35), now refunded or cancelled: no longer resumed when paid again.
				$this->repo->log( $voucher->id, 'voided', null, $voucher->balance, Note::make( self::REFUND_VOID_NOTE, array( $note ) ), $order_id );
			}
			return true;
		}
		if ( ! $this->repo->update_status( $voucher->id, Voucher::STATUS_VOID ) ) {
			return false;
		}
		$voucher->status = Voucher::STATUS_VOID;
		$text            = static fn( string $t ): string => $refund ? Note::make( self::REFUND_VOID_NOTE, array( $t ) ) : $t;
		if ( ! $this->coupons->set_coupon_enabled( $voucher, false ) ) {
			// The voucher is void but its coupon still works: say so loudly instead of pretending success.
			$this->repo->log( $voucher->id, 'voided', null, $voucher->balance, $text( trim( $note . ' ' . __( '(WooCommerce coupon could not be disabled – disable it manually)', 'voucher-captain' ) ) ), $order_id );
			return false;
		}
		$this->repo->log( $voucher->id, 'voided', null, $voucher->balance, $text( $note ), $order_id );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'vcap_deliver_voucher', array( 'voucher_id' => $voucher->id ), 'vcap' );
		}
		return true;
	}

	/**
	 * AP-S2-2: whether the voucher was voided because its purchase was refunded or cancelled – reactivating it gives
	 * back value the buyer got paid back. The newest "voided" entry decides (coded note "voided_refund"); for entries
	 * written before that note existed, a purchase order that is refunded or cancelled counts as well.
	 */
	public function voided_after_refund( Voucher $voucher ): bool {
		if ( Voucher::STATUS_VOID !== $voucher->status ) {
			return false;
		}
		$voided = null;
		foreach ( array_reverse( $this->repo->events( $voucher->id ) ) as $event ) {
			if ( 'voided' === ( $event['event'] ?? '' ) ) {
				$voided = $event;
				break;
			}
		}
		$decoded = $voided ? Note::decode( (string) $voided['note'] ) : null;
		if ( $decoded && self::REFUND_VOID_NOTE === $decoded['code'] ) {
			return true;
		}
		if ( $decoded || (int) $voucher->order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		$order = wc_get_order( (int) $voucher->order_id );
		return $order instanceof \WC_Order && $order->has_status( array( 'refunded', 'cancelled' ) );
	}

	/**
	 * Makes a void voucher usable again. Restoring value needs the right to raise balances (AP-S2-2,
	 * VoucherAdmin::can_increase()) when a user is logged in; system contexts (cron, WP-CLI) are not limited. A
	 * voucher voided because of a refund or cancellation is only reactivated with $after_refund (explicit confirmation).
	 *
	 * @return bool False when the voucher is not void, the right or confirmation is missing, or the status or the
	 *              coupon could not be restored.
	 */
	public function reactivate( Voucher $voucher, bool $after_refund = false ): bool {
		$fresh = $this->repo->get( $voucher->id ) ?? $voucher;
		if ( Voucher::STATUS_VOID !== $fresh->status ) {
			return false;
		}
		if ( is_user_logged_in() && ! Admin\VoucherAdmin::can_increase() ) {
			return false;
		}
		if ( ! $after_refund && $this->voided_after_refund( $fresh ) ) {
			return false;
		}
		$coupon  = $fresh->coupon_id ? new \WC_Coupon( $fresh->coupon_id ) : null;
		$used_up = $fresh->is_multi_use()
			? $fresh->balance <= 0
			: ( $coupon && $coupon->get_id() && $coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit() );
		// A single-use voucher that was already redeemed (shop or externally) stays redeemed.
		$status = $used_up ? Voucher::STATUS_REDEEMED : Voucher::STATUS_ACTIVE;
		if ( ! $this->repo->update_status( $voucher->id, $status ) ) {
			return false;
		}
		$voucher->status  = $status;
		$voucher->balance = $fresh->balance;
		$enabled          = $this->coupons->set_coupon_enabled( $voucher, true );
		$this->repo->log( $voucher->id, 'reactivated', null, $voucher->balance, $enabled ? '' : __( 'WooCommerce coupon could not be enabled – enable it manually', 'voucher-captain' ) );
		return $enabled;
	}
}
