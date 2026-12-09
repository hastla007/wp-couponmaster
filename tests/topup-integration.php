<?php
/**
 * Gift card top-ups: refunds (partial, full, top-up partly or fully spent), the Store API (blocks), product
 * lists, "order again" and top-up lines without a card code.
 *   wp eval-file tests/topup-integration.php
 */

use VCAP\TopUp;

function vcap_topup_assert( bool $condition, string $message, $detail = null ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message . ( null === $detail ? '' : ' – ' . wp_json_encode( $detail ) ) );
	}
	echo "PASS: {$message}\n";
}

function vcap_topup_card( float $value ): VCAP\Voucher {
	$coupon = new WC_Coupon();
	$coupon->set_code( 'vcap-topup-' . strtolower( wp_generate_password( 10, false, false ) ) );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( $value );
	$coupon->update_meta_data( '_vcap_voucher', 'yes' );
	$coupon->save();
	$v                 = new VCAP\Voucher();
	$v->code           = wc_format_coupon_code( $coupon->get_code() );
	$v->coupon_id      = $coupon->get_id();
	$v->order_item_id  = 98000000 + $coupon->get_id();
	$v->type           = 'giftcard';
	$v->usage_mode     = 'balance';
	$v->discount_type  = 'fixed_cart';
	$v->initial_amount = $value;
	$v->balance        = $value;
	$v->currency       = get_woocommerce_currency();
	$v->status         = VCAP\Voucher::STATUS_ACTIVE;
	$v->send_to        = 'buyer';
	$v->token          = VCAP\VoucherRepository::new_token();
	$v->id             = vcap()->vouchers->insert( $v );
	return $v;
}

function vcap_topup_balance( VCAP\Voucher $card ): float {
	return round( (float) vcap()->vouchers->get( $card->id )->balance, 2 );
}

update_option( 'woocommerce_calc_taxes', 'no' );
// The V7 hold sums one customer's orders (M12-23): these refund checks reuse one address, the hold is tested below.
update_option( 'vcap_hold_new_customer_above', 0 );
$topup_product = new WC_Product_Simple();
$topup_product->set_name( 'Gift card top-up' );
$topup_product->set_regular_price( '100' );
$topup_product->set_virtual( true );
$topup_product->update_meta_data( '_vcap_enabled', 'yes' );
$topup_product->update_meta_data( '_vcap_type', 'giftcard' );
$topup_product->update_meta_data( '_vcap_usage', 'balance' );
$topup_product->update_meta_data( TopUp::PRODUCT_META, 'yes' );
$topup_product->save();
$goods = new WC_Product_Simple();
$goods->set_name( 'Top-up test goods' );
$goods->set_regular_price( '50' );
$goods->set_virtual( true );
$goods->save();

/**
 * A paid order topping up the card by $amount (plus other goods of $goods_value), booked like at payment.
 *
 * @return array{0: WC_Order, 1: int} order, top-up line id
 */
function vcap_topup_order( WC_Product $topup_product, VCAP\Voucher $card, float $amount, ?WC_Product $goods = null, float $goods_value = 0, string $email = 'topup-refund@example.com' ): array {
	$order   = wc_create_order();
	$line_id = $order->add_product( $topup_product, 1, array( 'subtotal' => $amount, 'total' => $amount ) );
	$line    = $order->get_item( $line_id );
	$line->add_meta_data( TopUp::ITEM_META, $card->code, true );
	$line->save();
	if ( $goods ) {
		$order->add_product( $goods, 1, array( 'subtotal' => $goods_value, 'total' => $goods_value ) );
	}
	$order->set_billing_email( $email );
	$order->calculate_totals( false );
	$order->set_status( 'processing' );
	$order->save();
	vcap()->issuer->issue_for_order( wc_get_order( $order->get_id() ), true );
	return array( wc_get_order( $order->get_id() ), $line_id );
}

function vcap_topup_refund( WC_Order $order, float $amount, array $lines = array() ) {
	return wc_create_refund(
		array(
			'order_id'   => $order->get_id(),
			'amount'     => $amount,
			'line_items' => $lines,
		)
	);
}

/* ---- 1. Refunds of an unspent top-up: partial, then the rest ------------------------------------------ */

$card = vcap_topup_card( 20 );
list( $order, $line ) = vcap_topup_order( $topup_product, $card, 100 );
vcap_topup_assert( 120.0 === vcap_topup_balance( $card ), 'a top-up of 100 is booked onto the card (20 → 120)' );
$partial = vcap_topup_refund( $order, 40, array( $line => array( 'qty' => 0, 'refund_total' => 40 ) ) );
vcap_topup_assert( ! is_wp_error( $partial ) && 80.0 === vcap_topup_balance( $card ), 'a partial refund of 40 on the top-up line takes 40 back from the card', is_wp_error( $partial ) ? $partial->get_error_message() : vcap_topup_balance( $card ) );
vcap_topup_assert( 40.0 === (float) wc_get_order( $order->get_id() )->get_item( $line )->get_meta( TopUp::REVERSED_META ), 'the line remembers what was taken back' );
do_action( 'woocommerce_order_partially_refunded', $order->get_id(), $partial->get_id() ); // As WooCommerce passes it (its own listeners need the refund).
vcap_topup_assert( 80.0 === vcap_topup_balance( $card ), 'handling the same refunds again takes nothing more back' );
$rest = vcap_topup_refund( wc_get_order( $order->get_id() ), 60, array( $line => array( 'qty' => 1, 'refund_total' => 60 ) ) );
vcap_topup_assert( ! is_wp_error( $rest ) && 'refunded' === wc_get_order( $order->get_id() )->get_status() && 20.0 === vcap_topup_balance( $card ), 'refunding the rest refunds the order and takes the remaining 60 back (card back at 20)', is_wp_error( $rest ) ? $rest->get_error_message() : vcap_topup_balance( $card ) );

/* ---- 2. Top-up partly spent ------------------------------------------------------------------------- */

$card = vcap_topup_card( 10 );
list( $order, $line ) = vcap_topup_order( $topup_product, $card, 100 );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $card->id ), -80, 'redeemed', 'spent in the shop' );
vcap_topup_assert( 30.0 === vcap_topup_balance( $card ), 'the card (10 + top-up 100) is spent down to 30' );
$too_much = vcap_topup_refund( $order, 100, array( $line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( is_wp_error( $too_much ) && 30.0 === vcap_topup_balance( $card ) && 'processing' === wc_get_order( $order->get_id() )->get_status(), 'a full refund of a partly spent top-up is refused (it would pay out spent value)', is_wp_error( $too_much ) ? $too_much->get_error_message() : 'refund created' );
vcap_topup_assert( false !== strpos( $too_much->get_error_message(), '30' ), 'the message names the maximum of 30', $too_much->get_error_message() );
$fits = vcap_topup_refund( wc_get_order( $order->get_id() ), 30, array( $line => array( 'qty' => 0, 'refund_total' => 30 ) ) );
vcap_topup_assert( ! is_wp_error( $fits ) && 0.0 === vcap_topup_balance( $card ), 'refunding what is left on the card (30) is allowed and takes it back', is_wp_error( $fits ) ? $fits->get_error_message() : vcap_topup_balance( $card ) );
$more = vcap_topup_refund( wc_get_order( $order->get_id() ), 10 );
vcap_topup_assert( is_wp_error( $more ), 'a further refund (amount only) is refused: the rest of the top-up was spent' );

/* ---- 3. Top-up fully spent -------------------------------------------------------------------------- */

$card = vcap_topup_card( 0.01 );
list( $order, $line ) = vcap_topup_order( $topup_product, $card, 50 );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $card->id ), -50.01, 'redeemed', 'spent in the shop' );
$none = vcap_topup_refund( $order, 1 );
vcap_topup_assert( is_wp_error( $none ), 'nothing of a fully spent top-up can be refunded (not even 1 as an amount)' );
$none_line = vcap_topup_refund( wc_get_order( $order->get_id() ), 5, array( $line => array( 'qty' => 0, 'refund_total' => 5 ) ) );
vcap_topup_assert( is_wp_error( $none_line ), 'nothing of a fully spent top-up can be refunded on its line' );
// SET-VC-05: the settings "Refund spent voucher value" and "Refund spent top-ups" allow it; the filter wins over them.
update_option( 'vcap_allow_refund_of_spent_vouchers', 'yes' );
update_option( 'vcap_allow_refund_of_spent_top_ups', 'yes' );
add_filter( 'vcap_allow_refund_of_spent_top_ups', '__return_false' );
$s05_refused = vcap_topup_refund( wc_get_order( $order->get_id() ), 50, array( $line => array( 'qty' => 1, 'refund_total' => 50 ) ) );
remove_filter( 'vcap_allow_refund_of_spent_top_ups', '__return_false' );
vcap_topup_assert( is_wp_error( $s05_refused ), 'SET-VC-05: setting "Refund spent top-ups" on, but the filter (false) wins: still refused' );
$knowingly = vcap_topup_refund( wc_get_order( $order->get_id() ), 50, array( $line => array( 'qty' => 1, 'refund_total' => 50 ) ) );
delete_option( 'vcap_allow_refund_of_spent_vouchers' );
delete_option( 'vcap_allow_refund_of_spent_top_ups' );
$notes = implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
vcap_topup_assert( ! is_wp_error( $knowingly ) && 0.0 === vcap_topup_balance( $card ) && false !== strpos( $notes, 'already been spent' ), 'SET-VC-05: a refund allowed knowingly (settings; before 1.3.0 only the filters) takes back nothing and notes that the top-up was spent', $notes );

/* ---- 4. Top-up and other goods: an amount refund pays back the goods first --------------------------- */

$card = vcap_topup_card( 0.01 );
list( $order, $line ) = vcap_topup_order( $topup_product, $card, 100, $goods, 50 );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $card->id ), -60.01, 'redeemed', 'spent in the shop' );
vcap_topup_assert( 150.0 === (float) $order->get_total() && 40.0 === vcap_topup_balance( $card ), 'order: top-up 100 + goods 50; 60 of the top-up spent (40 left)' );
$goods_back = vcap_topup_refund( $order, 50 );
vcap_topup_assert( ! is_wp_error( $goods_back ) && 40.0 === vcap_topup_balance( $card ), 'refunding 50 as an amount pays back the goods and leaves the card alone' );
$topup_back = vcap_topup_refund( wc_get_order( $order->get_id() ), 40 );
vcap_topup_assert( ! is_wp_error( $topup_back ) && 0.0 === vcap_topup_balance( $card ), 'refunding another 40 takes the unspent 40 of the top-up back', is_wp_error( $topup_back ) ? $topup_back->get_error_message() : vcap_topup_balance( $card ) );
vcap_topup_assert( is_wp_error( vcap_topup_refund( wc_get_order( $order->get_id() ), 10 ) ), 'the spent 60 of the top-up cannot be refunded' );

/* ---- 4b. Bought, topped up and spent: purchase and top-up refunds never pay out more than the balance ----- */

$card_product = new WC_Product_Simple();
$card_product->set_name( 'Gift card 100' );
$card_product->set_regular_price( '100' );
$card_product->set_virtual( true );
$card_product->update_meta_data( '_vcap_enabled', 'yes' );
$card_product->update_meta_data( '_vcap_type', 'giftcard' );
$card_product->update_meta_data( '_vcap_usage', 'balance' );
$card_product->save();

/** @return array{0: WC_Order, 1: int, 2: ?VCAP\Voucher} paid purchase order, its line id, the gift card bought */
function vcap_topup_bought_card( WC_Product $card_product ): array {
	$order = wc_create_order();
	$line  = $order->add_product( $card_product, 1 );
	$order->set_billing_email( 'topup-bought@example.com' );
	$order->calculate_totals( false );
	$order->set_status( 'processing' );
	$order->save();
	vcap()->issuer->issue_for_order( wc_get_order( $order->get_id() ), true );
	$cards = vcap()->vouchers->for_order( $order->get_id() );
	return array( wc_get_order( $order->get_id() ), $line, $cards[0] ?? null );
}

// Purchase refund first: the purchased value counts as spent first, so only the top-up can be paid back.
list( $buy, $buy_line, $bought ) = vcap_topup_bought_card( $card_product );
vcap_topup_assert( $bought instanceof VCAP\Voucher && 100.0 === vcap_topup_balance( $bought ), 'a gift card of 100 is bought' );
$vc12_ctx = array();
$vc12_cb  = static function ( ...$args ) use ( &$vc12_ctx ) {
	$vc12_ctx[] = $args[4] ?? null;
};
add_action( 'vcap_gift_card_topped_up', $vc12_cb, 10, 5 );
list( $top, $top_line ) = vcap_topup_order( $topup_product, $bought, 100 );
remove_action( 'vcap_gift_card_topped_up', $vc12_cb, 10 );
$vc12_topup = array_values( array_filter( vcap()->vouchers->events( (int) $bought->id ), static fn( $e ) => 'topup' === $e['event'] ) );
vcap_topup_assert( 1 === count( $vc12_ctx ) && isset( $vc12_topup[0]['id'] ) && (int) $vc12_topup[0]['id'] === (int) ( $vc12_ctx[0]['journal_id'] ?? -1 ), 'VC-12: vcap_gift_card_topped_up passes the ledger id of the top-up as journal_id', array( $vc12_ctx, $vc12_topup ) );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $bought->id ), -100, 'redeemed', 'spent in the shop' );
vcap_topup_assert( 100.0 === vcap_topup_balance( $bought ), 'bought 100 + topped up 100, 100 spent: 100 left on the card' );
$purchase_back = vcap_topup_refund( $buy, 100, array( $buy_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( is_wp_error( $purchase_back ) && 100.0 === vcap_topup_balance( $bought ), 'the purchase (spent first) cannot be refunded – it would pay out the 100 a second time', is_wp_error( $purchase_back ) ? null : 'refund created' );
$top_back = vcap_topup_refund( $top, 100, array( $top_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( ! is_wp_error( $top_back ) && 0.0 === vcap_topup_balance( $bought ), 'the unspent top-up (100) is refunded and taken off the card', is_wp_error( $top_back ) ? $top_back->get_error_message() : vcap_topup_balance( $bought ) );
vcap_topup_assert( is_wp_error( vcap_topup_refund( wc_get_order( $buy->get_id() ), 1 ) ), 'afterwards nothing of the purchase can be refunded (100 paid back = what was unspent)' );

// Top-up refund first (50 of 200 spent): the top-up goes back in full, the purchase only for its unspent 50.
list( $buy, $buy_line, $bought ) = vcap_topup_bought_card( $card_product );
list( $top, $top_line ) = vcap_topup_order( $topup_product, $bought, 100 );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $bought->id ), -50, 'redeemed', 'spent in the shop' );
$top_back = vcap_topup_refund( $top, 100, array( $top_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( ! is_wp_error( $top_back ) && 50.0 === vcap_topup_balance( $bought ), 'top-up first: the unspent top-up (100) is refunded, 50 stay on the card', is_wp_error( $top_back ) ? $top_back->get_error_message() : vcap_topup_balance( $bought ) );
$purchase_all = vcap_topup_refund( wc_get_order( $buy->get_id() ), 100, array( $buy_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( is_wp_error( $purchase_all ) && false !== strpos( $purchase_all->get_error_message(), '50' ), 'then the purchase cannot be refunded in full (50 of it were spent)', is_wp_error( $purchase_all ) ? $purchase_all->get_error_message() : 'refund created' );
$purchase_rest = vcap_topup_refund( wc_get_order( $buy->get_id() ), 50, array( $buy_line => array( 'qty' => 1, 'refund_total' => 50 ) ) );
vcap_topup_assert( ! is_wp_error( $purchase_rest ) && VCAP\Voucher::STATUS_VOID === vcap()->vouchers->get( $bought->id )->status, 'its unspent 50 can be refunded and the card is voided (150 paid back = the balance before)', is_wp_error( $purchase_rest ) ? $purchase_rest->get_error_message() : vcap()->vouchers->get( $bought->id )->status );

// Purchase refund first (50 of 200 spent): only the unspent purchased value is taken off, the top-up stays usable.
list( $buy, $buy_line, $bought ) = vcap_topup_bought_card( $card_product );
list( $top, $top_line ) = vcap_topup_order( $topup_product, $bought, 100 );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $bought->id ), -50, 'redeemed', 'spent in the shop' );
vcap_topup_assert( is_wp_error( vcap_topup_refund( $buy, 100, array( $buy_line => array( 'qty' => 1, 'refund_total' => 100 ) ) ) ), 'purchase first: a full refund of the purchase is refused (50 of it were spent)' );
$purchase_part = vcap_topup_refund( wc_get_order( $buy->get_id() ), 50, array( $buy_line => array( 'qty' => 1, 'refund_total' => 50 ) ) );
$after_card    = vcap()->vouchers->get( $bought->id );
vcap_topup_assert( ! is_wp_error( $purchase_part ) && 100.0 === vcap_topup_balance( $bought ) && VCAP\Voucher::STATUS_ACTIVE === $after_card->status && in_array( VCAP\Issuer::PURCHASE_REFUNDED_EVENT, array_column( vcap()->vouchers->events( $bought->id ), 'event' ), true ), 'refunding its unspent 50 takes only the purchased value off; the topped-up 100 stay usable on the card', is_wp_error( $purchase_part ) ? $purchase_part->get_error_message() : array( vcap_topup_balance( $bought ), $after_card->status ) );
$top_back = vcap_topup_refund( $top, 100, array( $top_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( ! is_wp_error( $top_back ) && 0.0 === vcap_topup_balance( $bought ), 'the top-up (100) can still be refunded and is taken off the card', is_wp_error( $top_back ) ? $top_back->get_error_message() : vcap_topup_balance( $bought ) );
vcap_topup_assert( is_wp_error( vcap_topup_refund( wc_get_order( $buy->get_id() ), 1 ) ), 'nothing more of the purchase can be refunded (150 paid back = the balance before)' );

/* ---- 5. Top-up line without a card code: no new card ------------------------------------------------- */

$no_code = wc_create_order();
$no_line = $no_code->add_product( $topup_product, 1 );
$no_code->set_billing_email( 'topup-missing@example.com' );
$no_code->calculate_totals( false );
$no_code->set_status( 'processing' );
$no_code->save();
vcap()->issuer->issue_for_order( wc_get_order( $no_code->get_id() ), true );
$no_notes = implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $no_code->get_id() ) ), 'content' ) );
vcap_topup_assert( array() === vcap()->vouchers->for_order( $no_code->get_id() ) && 'yes' === wc_get_order( $no_code->get_id() )->get_item( $no_line )->get_meta( TopUp::MISSING_META ) && false !== strpos( $no_notes, 'no gift card code' ), 'a top-up line without card code issues no new card; the line is held with an order note', $no_notes );

/* ---- 6. Product lists, Store API (blocks), order again, cart check ----------------------------------- */

$topup_product = wc_get_product( $topup_product->get_id() );
vcap_topup_assert( $topup_product->get_permalink() === $topup_product->add_to_cart_url() && ! $topup_product->supports( 'ajax_add_to_cart' ), 'product lists send top-up products to the product page (no AJAX/Store API add-to-cart button)' );

add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
wc_load_cart();
WC()->cart->empty_cart();
$store_card = vcap_topup_card( 5 );
$add        = static function ( array $params ) use ( $topup_product ) {
	$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
	$request->set_param( 'id', $topup_product->get_id() );
	$request->set_param( 'quantity', 1 );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$missing = $add( array() );
vcap_topup_assert( $missing->is_error() && 0 === count( WC()->cart->get_cart() ), 'Store API: a top-up without card code is refused' );
$unknown = $add( array( 'vcap_topup_code' => 'no-such-card-' . wp_generate_password( 6, false, false ) ) );
vcap_topup_assert( $unknown->is_error() && 0 === count( WC()->cart->get_cart() ), 'Store API: an unknown card code is refused' );
$ok = $add( array( 'vcap_topup_code' => strtoupper( $store_card->code ) ) );
$items = array_values( WC()->cart->get_cart() );
vcap_topup_assert( ! $ok->is_error() && 1 === count( $items ) && $store_card->code === ( $items[0]['vcap_topup_code'] ?? '' ), 'Store API: the top-up is added with its card code as cart item data', $ok->is_error() ? $ok->get_data() : $items );
$cart_data = wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) )->get_data()['items'][0]['item_data'] ?? array() );
vcap_topup_assert( false !== strpos( (string) $cart_data, substr( strtoupper( $store_card->code ), -4 ) ) && false === strpos( (string) $cart_data, strtoupper( $store_card->code ) ), 'the cart block shows the card only masked' );

$again_order = wc_create_order();
$again_line  = $again_order->get_item( $again_order->add_product( $topup_product, 1 ) );
$again_line->add_meta_data( TopUp::ITEM_META, $store_card->code, true );
$again_line->save();
$again_data = apply_filters( 'woocommerce_order_again_cart_item_data', array(), $again_line, $again_order );
vcap_topup_assert( $store_card->code === ( $again_data['vcap_topup_code'] ?? '' ) && true === apply_filters( 'woocommerce_add_to_cart_validation', true, $topup_product->get_id(), 1, 0, array(), $again_data ), '"order again" tops up the same card again and passes validation' );

WC()->cart->empty_cart();
wc_clear_notices();
WC()->cart->add_to_cart( $topup_product->get_id(), 1 );
do_action( 'woocommerce_check_cart_items' );
vcap_topup_assert( wc_notice_count( 'error' ) > 0, 'a top-up line that got into the cart without card code cannot be ordered' );
wc_clear_notices();
WC()->cart->empty_cart();

// T11: a top-up adds its face value, also when another gift card paid for it (order total 0).
$paying_card = vcap_topup_card( 100 );
$target_card = vcap_topup_card( 10 );
$face_order  = wc_create_order();
$face_line   = $face_order->add_product( $topup_product, 1, array( 'subtotal' => 100, 'total' => 0 ) );
$face_item   = $face_order->get_item( $face_line );
$face_item->add_meta_data( TopUp::ITEM_META, $target_card->code, true );
$face_item->save();
$face_order->set_billing_email( 'topup-face@example.com' );
$face_order->calculate_totals( false );
$face_order->set_status( 'processing' );
$face_order->save();
vcap()->issuer->issue_for_order( wc_get_order( $face_order->get_id() ), true );
vcap_topup_assert( 110.0 === vcap_topup_balance( $target_card ), 'a top-up paid with another gift card (total 0) adds its face value', vcap_topup_balance( $target_card ) );
$face_notes = wc_get_order_notes( array( 'order_id' => $face_order->get_id(), 'type' => 'customer' ) );
vcap_topup_assert( (bool) array_filter( $face_notes, static fn( $n ) => false !== strpos( $n->content, substr( strtoupper( $target_card->code ), -4 ) ) ), 'E5: the customer gets a confirmation of the top-up (order note)' );

// E5: card voided before the payment – the line is held, the order goes on hold, customer and shop are told.
$void_card = vcap_topup_card( 20 );
vcap()->issuer->void( $void_card, 'test' );
list( $held_order, $held_line ) = vcap_topup_order( $topup_product, $void_card, 30 );
$held_order = wc_get_order( $held_order->get_id() );
vcap_topup_assert( 20.0 === vcap_topup_balance( $void_card ) && 'yes' === wc_get_order_item_meta( $held_line, TopUp::HELD_META, true ), 'a top-up onto a voided card is not booked and the line is held' );
vcap_topup_assert( $held_order->has_status( 'on-hold' ) && VCAP\Attention::has( $held_order->get_id(), 'topup:' . $held_line ), 'the order goes on hold and the case is listed for the shop' );
vcap_topup_assert( (bool) wc_get_order_notes( array( 'order_id' => $held_order->get_id(), 'type' => 'customer' ) ), 'the customer is told that the top-up failed' );
vcap()->issuer->issue_for_order( $held_order, true );
vcap_topup_assert( 20.0 === vcap_topup_balance( $void_card ), 'a held top-up line is not retried silently' );
VCAP\Attention::resolve( $held_order->get_id(), 'topup:' . $held_line );

// DEC-D1-1: a failed top-up keeps a new card of the same order active (the plugin's own review hold is no reversal).
update_option( 'vcap_void_on_refund', 'yes' );
$d11_void = vcap_topup_card( 20 );
vcap()->issuer->void( $d11_void, 'test' );
$d11_order = wc_create_order();
$d11_order->add_product( $card_product, 1 );
$d11_line = $d11_order->add_product( $topup_product, 1, array( 'subtotal' => 30, 'total' => 30 ) );
$d11_item = $d11_order->get_item( $d11_line );
$d11_item->add_meta_data( TopUp::ITEM_META, $d11_void->code, true );
$d11_item->save();
$d11_order->set_billing_email( 'topup-bought@example.com' );
$d11_order->calculate_totals( false );
$d11_order->set_status( 'processing' );
$d11_order->save();
vcap()->issuer->issue_for_order( wc_get_order( $d11_order->get_id() ), true );
$d11_cards = array_values( array_filter( vcap()->vouchers->for_order( $d11_order->get_id() ), static fn( $v ) => (int) $v->id !== (int) $d11_void->id ) );
vcap_topup_assert(
	wc_get_order( $d11_order->get_id() )->has_status( 'on-hold' ) && 'yes' === wc_get_order_item_meta( $d11_line, TopUp::HELD_META, true )
		&& 1 === count( $d11_cards ) && VCAP\Voucher::STATUS_ACTIVE === vcap()->vouchers->get( $d11_cards[0]->id )->status,
	'DEC-D1-1: a failed top-up puts the order on hold, but the new gift card bought in the same order stays active',
	array_map( static fn( $v ) => $v->status, $d11_cards )
);
VCAP\Attention::resolve( $d11_order->get_id(), 'topup:' . $d11_line );

/* ---- AP-Q1-3: the card is reissued (new code) after the top-up ---------------------------------------- */

$q13_reissue = new VCAP\Reissue( vcap()->settings, vcap()->vouchers, vcap()->coupons );
$q13_card    = vcap_topup_card( 20 );
list( $q13_order, $q13_line ) = vcap_topup_order( $topup_product, $q13_card, 100 );
vcap_topup_assert( 120.0 === vcap_topup_balance( $q13_card ) && (int) $q13_card->id === (int) wc_get_order( $q13_order->get_id() )->get_item( $q13_line )->get_meta( TopUp::CARD_META ), 'AP-Q1-3: the top-up line stores the id of the card it topped up' );
$q13_new = $q13_reissue->reissue( vcap()->vouchers->get( $q13_card->id ), 'AP-Q1-3' );
vcap_topup_assert( $q13_new instanceof VCAP\Voucher && $q13_new->code !== $q13_card->code && null === vcap()->vouchers->get_by_code( $q13_card->code ), 'AP-Q1-3: (setup) the card got a new code, the code on the top-up line is gone', is_wp_error( $q13_new ) ? $q13_new->get_error_message() : null );
$q13_partial = vcap_topup_refund( wc_get_order( $q13_order->get_id() ), 40, array( $q13_line => array( 'qty' => 0, 'refund_total' => 40 ) ) );
vcap_topup_assert( ! is_wp_error( $q13_partial ) && 80.0 === vcap_topup_balance( $q13_card ), 'AP-Q1-3: after a reissue a refund of 40 on the top-up line still takes 40 back from the card (by its id)', is_wp_error( $q13_partial ) ? $q13_partial->get_error_message() : vcap_topup_balance( $q13_card ) );
vcap()->coupons->adjust_balance( vcap()->vouchers->get( $q13_card->id ), -70, 'redeemed', 'spent after the reissue' );
$q13_spent = vcap_topup_refund( wc_get_order( $q13_order->get_id() ), 60, array( $q13_line => array( 'qty' => 1, 'refund_total' => 60 ) ) );
vcap_topup_assert( is_wp_error( $q13_spent ) && 10.0 === vcap_topup_balance( $q13_card ) && str_contains( $q13_spent->get_error_message(), '10' ), 'AP-Q1-3: after a reissue the guard still refuses refunding top-up value spent from the card (at most 10)', is_wp_error( $q13_spent ) ? $q13_spent->get_error_message() : 'refund created' );

// Orders from before the card id was stored: the card is found by the code it had before the reissue.
$q13_old_card = vcap_topup_card( 20 );
list( $q13_old_order, $q13_old_line ) = vcap_topup_order( $topup_product, $q13_old_card, 100 );
$q13_item = wc_get_order( $q13_old_order->get_id() )->get_item( $q13_old_line );
$q13_item->delete_meta_data( TopUp::CARD_META );
$q13_item->save();
vcap_topup_assert( ! is_wp_error( $q13_reissue->reissue( vcap()->vouchers->get( $q13_old_card->id ), 'AP-Q1-3 legacy' ) ), 'AP-Q1-3: (setup) a card topped up before the fix is reissued' );
$q13_item = wc_get_order( $q13_old_order->get_id() )->get_item( $q13_old_line );
vcap_topup_assert( (int) $q13_old_card->id === (int) TopUp::card_of_item( $q13_item, vcap()->vouchers )?->id, 'AP-Q1-3: without a stored id the card is found by its previous code (Reissue::voucher_of_previous_code)' );
$q13_old_all = vcap_topup_refund( wc_get_order( $q13_old_order->get_id() ), 100, array( $q13_old_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( ! is_wp_error( $q13_old_all ) && 'refunded' === wc_get_order( $q13_old_order->get_id() )->get_status() && 20.0 === vcap_topup_balance( $q13_old_card ), 'AP-Q1-3: refunding the whole top-up of a reissued card (no stored id) reverses it (card back at 20)', is_wp_error( $q13_old_all ) ? $q13_old_all->get_error_message() : vcap_topup_balance( $q13_old_card ) );

// A card nobody finds any more: the refund of its top-up is refused (it could not be taken back).
$q13_lost_card = vcap_topup_card( 20 );
list( $q13_lost_order, $q13_lost_line ) = vcap_topup_order( $topup_product, $q13_lost_card, 100 );
$q13_item = wc_get_order( $q13_lost_order->get_id() )->get_item( $q13_lost_line );
$q13_item->update_meta_data( TopUp::CARD_META, 2000000000 );
$q13_item->update_meta_data( TopUp::ITEM_META, 'VCAP-NO-SUCH-CARD-' . wp_generate_password( 6, false, false ) );
$q13_item->save();
$q13_lost = vcap_topup_refund( wc_get_order( $q13_lost_order->get_id() ), 100, array( $q13_lost_line => array( 'qty' => 1, 'refund_total' => 100 ) ) );
vcap_topup_assert( is_wp_error( $q13_lost ) && 'processing' === wc_get_order( $q13_lost_order->get_id() )->get_status() && str_contains( $q13_lost->get_error_message(), 'cannot be found' ), 'AP-Q1-3: a refund of a top-up whose card cannot be found is refused', is_wp_error( $q13_lost ) ? $q13_lost->get_error_message() : 'refund created' );

/* ---- M12-09: top-ups respect the V7 security hold of a new customer's first order ---------------------- */

update_option( 'vcap_hold_new_customer_above', 250 );
update_option( 'vcap_hold_hours', 24 );
$m09_book = static function ( WC_Order $order, int $line ) {
	$order = wc_get_order( $order->get_id() );
	$order->update_meta_data( VCAP\Delivery::HOLD_META, (string) ( time() - 5 ) ); // The hold is over.
	$order->save();
	do_action( TopUp::AFTER_HOLD_HOOK, $order->get_id(), $line );
	return wc_get_order( $order->get_id() );
};
$m09_notes = static fn( WC_Order $o ) => implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), 'content' ) );
$m09_card  = vcap_topup_card( 20 );
list( $m09_order, $m09_line ) = vcap_topup_order( $topup_product, $m09_card, 300, null, 0, 'm09-a-' . wp_generate_password( 6, false, false ) . '@example.com' );
$m09_item = $m09_order->get_item( $m09_line );
vcap_topup_assert( 20.0 === vcap_topup_balance( $m09_card ) && (int) $m09_item->get_meta( TopUp::PENDING_META ) > time() && ! $m09_item->get_meta( TopUp::DONE_META ), 'M12-09: a first order topping up 300 (above the hold limit) is not booked at payment' );
vcap_topup_assert( as_has_scheduled_action( TopUp::AFTER_HOLD_HOOK, array( 'order_id' => $m09_order->get_id(), 'item_id' => $m09_line ), VCAP\Delivery::GROUP ) && str_contains( $m09_notes( $m09_order ), 'Security hold: the top-up of gift card' ), 'M12-09: the booking is scheduled for the end of the hold (vcap_topup_after_hold) and noted on the order' );
$m09_steps = wp_json_encode( VCAP\NextSteps::for_order( $m09_order ) );
vcap_topup_assert( str_contains( $m09_steps, 'top-up of your gift card' ) && str_contains( $m09_steps, 'waiting period' ), 'M12-09: "What happens next" tells the customer when the held top-up is booked', $m09_steps );
vcap()->issuer->issue_for_order( wc_get_order( $m09_order->get_id() ), true );
vcap_topup_assert( 20.0 === vcap_topup_balance( $m09_card ) && 1 === substr_count( $m09_notes( $m09_order ), 'Security hold: the top-up' ), 'M12-09: processing the order again during the hold books nothing and notes nothing twice' );
$m09_order = $m09_book( $m09_order, $m09_line );
vcap_topup_assert( 320.0 === vcap_topup_balance( $m09_card ) && 300.0 === (float) $m09_order->get_item( $m09_line )->get_meta( TopUp::DONE_META ) && '' === (string) $m09_order->get_item( $m09_line )->get_meta( TopUp::PENDING_META ), 'M12-09: when the hold is over the top-up is booked (20 → 320)' );
do_action( TopUp::AFTER_HOLD_HOOK, $m09_order->get_id(), $m09_line );
vcap_topup_assert( 320.0 === vcap_topup_balance( $m09_card ), 'M12-09: the scheduled booking runs once' );
// Cancelled during the hold: never booked.
$m09_card2 = vcap_topup_card( 20 );
list( $m09_order2, $m09_line2 ) = vcap_topup_order( $topup_product, $m09_card2, 300, null, 0, 'm09-b-' . wp_generate_password( 6, false, false ) . '@example.com' );
$m09_order2->update_status( 'cancelled' );
$m09_order2 = $m09_book( $m09_order2, $m09_line2 );
vcap_topup_assert( 20.0 === vcap_topup_balance( $m09_card2 ) && str_contains( $m09_notes( $m09_order2 ), 'cancelled or refunded during the security hold' ), 'M12-09: an order cancelled during the hold is checked again and never booked' );
// Partly refunded during the hold: booked, the refunded share taken back.
$m09_card3 = vcap_topup_card( 20 );
list( $m09_order3, $m09_line3 ) = vcap_topup_order( $topup_product, $m09_card3, 300, null, 0, 'm09-c-' . wp_generate_password( 6, false, false ) . '@example.com' );
$m09_refund = vcap_topup_refund( $m09_order3, 100, array( $m09_line3 => array( 'qty' => 0, 'refund_total' => 100 ) ) );
vcap_topup_assert( ! is_wp_error( $m09_refund ) && 20.0 === vcap_topup_balance( $m09_card3 ), 'M12-09: (setup) a partial refund of 100 during the hold', is_wp_error( $m09_refund ) ? $m09_refund->get_error_message() : null );
$m09_book( $m09_order3, $m09_line3 );
vcap_topup_assert( 220.0 === vcap_topup_balance( $m09_card3 ), 'M12-09: a top-up partly refunded during the hold is booked without the refunded share (20 + 300 − 100)', vcap_topup_balance( $m09_card3 ) );
delete_option( 'vcap_hold_new_customer_above' );
delete_option( 'vcap_hold_hours' );

echo "Voucher Captain top-up checks passed.\n";
