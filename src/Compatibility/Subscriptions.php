<?php

declare( strict_types=1 );

namespace Moksafowo\Compatibility;

use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta as PayuniShippingMeta;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** WCS 會把來源訂單 meta 整包複製到續訂單；本外掛的單次結果（交易序號、發票、物流單號）一律擋掉，只放行結帳選擇與續扣憑證。 */
final class Subscriptions {

	private const MEMBER_ID_USER_META = '_moksafowo_payment_member_id';

	/** 結帳選的發票買受人資料；發票號碼、開立結果、折讓不在內。 */
	private const INVOICE_BUYER = [
		Keys::INVOICE_TYPE,
		Keys::INVOICE_BUYER_UBN,
		Keys::INVOICE_BUYER_NAME,
		Keys::INVOICE_CARRIER_TYPE,
		Keys::INVOICE_CARRIER_NUM,
		Keys::INVOICE_LOVE_CODE,
	];

	private const KEEP = [
		...self::INVOICE_BUYER,
		Keys::INVOICE_PROVIDER,
		Keys::SHIPPING_CVS_STORE_ID,
		Keys::SHIPPING_CVS_STORE_NAME,
		Keys::SHIPPING_CVS_STORE_ADDRESS,
		Keys::SHIPPING_CVS_STORE_PROVIDER,
		Keys::NEWEBPAY_SHIPPING_STORE_ID,
		Keys::NEWEBPAY_SHIPPING_STORE_NAME,
		Keys::NEWEBPAY_SHIPPING_STORE_ADDR,
		Keys::NEWEBPAY_SHIPPING_LGS_TYPE,
		Keys::NEWEBPAY_SHIPPING_SHIP_TYPE,
		Keys::SMILEPAY_SHIPPING_STORE_ID,
		Keys::SMILEPAY_SHIPPING_STORE_NAME,
		Keys::SMILEPAY_SHIPPING_STORE_ADDR,
		PayuniShippingMeta::StoreId,
		PayuniShippingMeta::StoreName,
		PayuniShippingMeta::StoreAddr,
		PayuniShippingMeta::STORE_DATA_JSON,
		PayuniShippingMeta::LgsType,
		PayuniShippingMeta::ShipType,
		PayuniShippingMeta::GoodsType,
	];

	public static function active(): bool {
		return class_exists( 'WC_Subscriptions' ) && function_exists( 'wcs_get_subscriptions_for_order' );
	}

	public static function init(): void {
		if ( ! self::active() ) {
			return;
		}
		add_filter( 'wc_subscriptions_object_data', [ self::class, 'filter_copied_meta' ], 10, 4 );
		add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ self::class, 'delay_payment_method_change' ], 10, 3 );
		CardRevocation::init();
	}

	/** WCS 綁卡前就切換付款方式，綁卡失敗會留下沒卡的訂閱；改由 finish_payment_method_change() 在綁卡成功後切換。 */
	public static function delay_payment_method_change( $update, $new_payment_method, $subscription = null ) {
		/** 綁卡成功才切換付款方式的金流。 */
		$delayed = (array) apply_filters( 'moksafowo_subscription_delayed_change_gateways', [] );
		return in_array( (string) $new_payment_method, $delayed, true ) ? false : $update;
	}

	/** 換卡要等下一頁驗卡成功才算，先拿掉 WCS 過早顯示的「付款方式已更新」。 */
	public static function drop_premature_change_notice(): void {
		$on_form = '1' === \Moksafowo\Http\Input::get( 'moksafowo_ecpay_card_change' ) || '1' === \Moksafowo\Http\Input::get( 'moksafowo_slp_card_change' );
		if ( ! $on_form || ! function_exists( 'wc_get_notices' ) || ! WC()->session ) {
			return;
		}
		$notices = wc_get_notices();
		if ( empty( $notices['success'] ) ) {
			return;
		}
		$notices['success'] = [];
		wc_set_notices( $notices );
	}

	/** 續扣憑證要先用 store_payment_meta 寫好。 */
	public static function finish_payment_method_change( \WC_Order $subscription, string $gateway_id ): void {
		if ( ! self::active() || ! wcs_is_subscription( $subscription ) || ! class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			return;
		}
		$fresh = wcs_get_subscription( $subscription->get_id() );
		if ( ! $fresh ) {
			return;
		}
		if ( $fresh->get_payment_method() === $gateway_id ) {
			return;
		}
		\WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $fresh, $gateway_id );
		// 不在結帳頁時 WCS 會把標題寫成 ID，補成正式名稱。
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
		if ( isset( $gateways[ $gateway_id ] ) ) {
			$fresh->set_payment_method_title( $gateways[ $gateway_id ]->get_title() );
		}
		$fresh->save();
	}

	/** 綠界回傳不在顧客的 WC session 裡，改帶網址參數回前台再加訊息。 */
	public static function card_change_result_notice(): void {
		$result = \Moksafowo\Http\Input::get( 'moksafowo_card_change_result' );
		if ( '' === $result || ! function_exists( 'wc_add_notice' ) || ! WC()->session ) {
			return;
		}
		if ( 'done' === $result ) {
			wc_add_notice( __( 'Your new card was saved. Your subscription will renew with it.', 'moksa-for-woocommerce' ) );
		} elseif ( 'pending' === $result ) {
			wc_add_notice( __( 'ECPay is still confirming the new card. Check this page again in a few minutes.', 'moksa-for-woocommerce' ), 'notice' );
		} else {
			wc_add_notice( __( 'The new card was not saved, so your subscription keeps using the current payment method. Please try again or contact the store.', 'moksa-for-woocommerce' ), 'error' );
		}
		wp_safe_redirect( remove_query_arg( 'moksafowo_card_change_result' ) );
		exit;
	}

	public static function filter_copied_meta( $data, $to, $from, $copy_type ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		/** 各金流的續扣憑證 meta key，才會被帶到訂閱與續訂單。 */
		$keep = array_merge( self::KEEP, (array) apply_filters( 'moksafowo_subscription_copied_meta_keys', [] ) );
		foreach ( array_keys( $data ) as $key ) {
			if ( str_starts_with( (string) $key, '_moksafowo_' ) && ! in_array( $key, $keep, true ) ) {
				unset( $data[ $key ] );
			}
		}
		return $data;
	}

	/** 發票買受人資料整組照抄，不和原本的混用。 */
	public static function copy_invoice_buyer( \WC_Order $from, \WC_Order $to ): void {
		foreach ( self::INVOICE_BUYER as $key ) {
			$to->update_meta_data( $key, (string) $from->get_meta( $key ) );
		}
		$to->save_meta_data();
	}

	/** 續扣單是從訂閱複製的；訂閱上沒有發票類型時，用上一張已付款的續扣單，店家補過一次就會一直沿用。 */
	public static function fill_invoice_buyer( \WC_Order $renewal ): void {
		if ( ! self::active() || '' !== (string) $renewal->get_meta( Keys::INVOICE_TYPE ) ) {
			return;
		}
		foreach ( wcs_get_subscriptions_for_renewal_order( $renewal ) as $subscription ) {
			$ids = array_filter( array_map( 'intval', $subscription->get_related_orders( 'ids', 'renewal' ) ), static fn( int $id ): bool => $id < $renewal->get_id() );
			rsort( $ids );
			foreach ( $ids as $id ) {
				$order = wc_get_order( $id );
				if ( ! $order instanceof \WC_Order || ! $order->is_paid() ) {
					continue;
				}
				if ( '' !== (string) $order->get_meta( Keys::INVOICE_TYPE ) ) {
					self::copy_invoice_buyer( $order, $renewal );
					return;
				}
				break;
			}
		}
	}

	/** @return \WC_Order[] 續扣單所屬訂閱的首期訂單；不是續扣單就是空陣列。 */
	public static function first_orders( \WC_Order $renewal ): array {
		$ids = [];
		if ( self::active() ) {
			foreach ( wcs_get_subscriptions_for_renewal_order( $renewal ) as $subscription ) {
				$ids[] = (int) $subscription->get_parent_id();
			}
		}
		$orders = array_map( 'wc_get_order', array_filter( $ids ) );
		foreach ( WpSubscription::subscription_ids( $renewal->get_id(), [ 'renew', 'early-renew' ] ) as $id ) {
			$orders[] = WpSubscription::parent_order( $id );
		}
		return array_values( array_filter( $orders, static fn( $order ): bool => $order instanceof \WC_Order ) );
	}

	public static function order_has_subscription( \WC_Order $order ): bool {
		if ( ! self::active() ) {
			return false;
		}
		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
			return true;
		}
		return function_exists( 'wcs_order_contains_subscription' )
			&& wcs_order_contains_subscription( $order, [ 'parent', 'renewal', 'resubscribe', 'switch' ] );
	}

	/**
	 * 這張訂單的付款結果要寫進哪些訂閱。
	 * 不含 resubscribe：那個關聯指向顧客原本的訂閱，新的訂閱用 parent 就拿得到。
	 * order_has_subscription() 只判斷是不是訂閱的訂單，所以要含 resubscribe。
	 */
	public static function subscriptions_for( \WC_Order $order ): array {
		if ( ! self::active() ) {
			return [];
		}
		if ( wcs_is_subscription( $order ) ) {
			return [ $order ];
		}
		return array_values( wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent', 'renewal', 'switch' ] ] ) );
	}

	/** 不能看 $is_request_to_change_payment：網址帶 change_payment_method 就會被設起來；只有變更付款方式時 WCS 才傳訂閱進來。 */
	public static function is_changing_payment_method( \WC_Order $order ): bool {
		return self::active() && wcs_is_subscription( $order );
	}

	/** 不能直接用使用者編號：兩站共用金流帳號時同號會員會看到對方的卡，所以每位會員產生一組隨機值。 */
	public static function member_id( \WC_Order $order ): string {
		return self::member_id_for_user( (int) $order->get_customer_id() );
	}

	public static function member_id_for_user( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$existing = (string) get_user_meta( $user_id, self::MEMBER_ID_USER_META, true );
		if ( preg_match( '/^mowp[0-9a-f]{24}$/', $existing ) ) {
			return $existing;
		}
		$id = 'mowp' . bin2hex( random_bytes( 12 ) );
		update_user_meta( $user_id, self::MEMBER_ID_USER_META, $id );
		return $id;
	}

	/** 續訂單建立時 WCS 會再從訂閱複製憑證。 */
	public static function store_payment_meta( \WC_Order $order, array $meta ): void {
		$targets = [ $order->get_id() => $order ];
		foreach ( self::subscriptions_for( $order ) as $subscription ) {
			$targets[ $subscription->get_id() ] = $subscription;
		}
		foreach ( $targets as $target ) {
			$old = [];
			if ( self::active() && wcs_is_subscription( $target ) ) {
				foreach ( $meta as $key => $value ) {
					$previous = (string) $target->get_meta( $key );
					if ( '' !== $previous && $previous !== (string) $value ) {
						$old[ $key ] = $previous;
					}
				}
			}
			foreach ( $meta as $key => $value ) {
				$target->update_meta_data( $key, $value );
			}
			$target->save();
			if ( $old ) {
				/** 訂閱的續扣憑證被換掉了。 */
				do_action( 'moksafowo_subscription_credentials_replaced', $target, $old );
			}
		}
	}

	/** 同一張卡可能被多個訂閱共用，撤銷前要檢查。 */
	public static function credential_in_use( string $meta_key, string $value, int $exclude_id = 0 ): bool {
		if ( ! self::active() || '' === $value ) {
			return false;
		}
		$ids = \Moksafowo\Order\Lookup::orders(
			[
				'type'                             => 'shop_subscription',
				'status'                           => [ 'wc-active', 'wc-on-hold', 'wc-pending', 'wc-pending-cancel' ],
				'limit'                            => 5,
				'return'                           => 'ids',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					[
						'key'   => $meta_key,
						'value' => $value,
					],
				],
			]
		);
		foreach ( (array) $ids as $id ) {
			if ( (int) $id !== $exclude_id ) {
				return true;
			}
		}
		return false;
	}

	public static function is_ended( \WC_Order $subscription ): bool {
		return $subscription->has_status( [ 'cancelled', 'expired', 'trash' ] );
	}

	/** 付款結果可能從三個方向同時進來，用 add_option 當互斥鎖；值固定 '1'，因為值不同時 ON DUPLICATE KEY UPDATE 也算成功。 */
	public static function lock( string $name, int $ttl = 60 ): bool {
		$option = 'moksafowo_lock_' . md5( $name );
		if ( add_option( $option, '1', '', false ) ) {
			update_option( $option . '_t', (string) time(), false );
			return true;
		}
		$since = (int) get_option( $option . '_t', 0 );
		if ( 0 === $since ) {
			// 時間還沒寫入不能當逾時搶走，補寫讓鎖仍會照 TTL 逾時。
			add_option( $option . '_t', (string) time(), '', false );
			return false;
		}
		if ( time() - $since > $ttl ) {
			// 持有者當掉沒解鎖：清掉重搶。
			delete_option( $option );
			if ( add_option( $option, '1', '', false ) ) {
				update_option( $option . '_t', (string) time(), false );
				return true;
			}
		}
		return false;
	}

	/** 換卡會向發卡行驗卡，不限次數就能被拿來試盜刷卡號。 */
	public static function take_card_change_slot( int $user_id, string $gateway, int $per_day = 3 ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		for ( $n = 1; $n <= $per_day; $n++ ) {
			if ( self::lock( 'card-change-' . $gateway . '-' . $user_id . '-' . $n, DAY_IN_SECONDS ) ) {
				return true;
			}
		}
		return false;
	}

	public static function unlock( string $name ): void {
		$option = 'moksafowo_lock_' . md5( $name );
		delete_option( $option );
		delete_option( $option . '_t' );
	}
}
