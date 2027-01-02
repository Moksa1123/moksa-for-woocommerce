<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Api;

use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;
use Moksafowo\Modules\Shipping\Webhook\ReturnedToSeller;
use Moksafowo\Modules\Smilepay\Api\VerifyCode;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	/** 超商貨態 6：退貨已由賣家領回。 */
	private const CVS_RETURNED = 6;

	public static function handle(): void {
		// 外部伺服器帶不了 nonce；改狀態前先驗來源。
		$payload = array_merge( Input::all_get(), Input::all_post() );

		// 回傳 BIG5，轉 UTF-8。
		foreach ( $payload as $k => $v ) {
			if ( is_string( $v ) && mb_detect_encoding( urldecode( $v ), 'BIG5', true ) ) {
				$payload[ $k ] = mb_convert_encoding( urldecode( $v ), 'UTF-8', 'BIG5' );
			}
		}

		// 通知不帶 Verify_key、且一律要回 200：改驗回呼網址上的每單 key，再要求 Smseid 是這張單建過的。
		$order_id = isset( $payload['Data_id'] ) ? absint( $payload['Data_id'] ) : 0;
		$smseid   = isset( $payload['Smseid'] ) ? sanitize_text_field( (string) $payload['Smseid'] ) : '';
		$mfk      = isset( $payload['mfk'] ) ? sanitize_text_field( (string) $payload['mfk'] ) : '';
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof \WC_Order ) {
			Helper::log(
				'IPN order not found',
				[
					'order_id' => $order_id,
					'smseid'   => $smseid,
				]
			);
			status_header( 200 );
			exit( '<Roturlstatus>order not found</Roturlstatus>' );
		}

		if ( 'yes' === $order->get_meta( Keys::SMILEPAY_SHIPPING_KEYED ) && ! Helper::key_matches( $order, $mfk ) ) {
			Helper::warn( 'IPN callback key mismatch', [ 'order_id' => $order_id ] );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'SmilePay' );
			status_header( 200 );
			exit( '<Roturlstatus>key mismatch</Roturlstatus>' );
		}
		// 沒有 key 的物流單只靠 Smseid 辨識，超過 60 天的不接受。
		$created = $order->get_date_created();
		if ( 'yes' !== $order->get_meta( Keys::SMILEPAY_SHIPPING_KEYED ) && ( ! $created || $created->getTimestamp() < time() - 60 * DAY_IN_SECONDS ) ) {
			Helper::warn( 'IPN without callback key for an old order — rejected', [ 'order_id' => $order_id ] );
			status_header( 200 );
			exit( '<Roturlstatus>key mismatch</Roturlstatus>' );
		}

		// 黑貓多溫層各有自己的 Smseid，單一 meta 只存最後一件。
		$known = [ (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_NO ) ];
		foreach ( (array) $order->get_meta( Keys::SMILEPAY_SHIPPING_RECORDS ) as $record ) {
			if ( is_array( $record ) && ! empty( $record['smseid'] ) ) {
				$known[] = (string) $record['smseid'];
			}
		}
		$known = array_values( array_filter( array_unique( $known ) ) );
		if ( '' === $smseid || ! in_array( $smseid, $known, true ) ) {
			Helper::log(
				'IPN smseid mismatch',
				[
					'order_id' => $order_id,
					'got'      => $smseid,
				]
			);
			status_header( 200 );
			exit( '<Roturlstatus>smseid mismatch</Roturlstatus>' );
		}

		$ship_status = isset( $payload['Shipstatus'] ) ? (int) $payload['Shipstatus'] : 0;
		$paymentno   = isset( $payload['Payment_no'] ) ? sanitize_text_field( (string) $payload['Payment_no'] ) : '';

		$is_tcat = false;
		$is_711  = false;
		foreach ( $order->get_shipping_methods() as $m ) {
			if ( str_contains( (string) $m->get_method_id(), 'smilepay_shipping_tcat' ) ) {
				$is_tcat = true;
				break;
			}
			$is_711 = $is_711 || str_contains( (string) $m->get_method_id(), 'smilepay_shipping_cvs_711' );
		}
		if ( 'yes' === $order->get_meta( Keys::SMILEPAY_SHIPPING_KEYED ) ) {
			VerifyCode::note( $is_tcat ? 'tcat' : ( $is_711 ? '711' : 'cvs' ), $order, $payload, $smseid, true, self::sent_amount( $order, $smseid ) );
		}
		// 黑貓的貨態碼跟超商不同。
		[ $label, $wc_status ] = $is_tcat ? self::map_tcat_status( $ship_status ) : self::map_status( $ship_status );
		$detail                = isset( $payload['DetailStatus'] ) ? sanitize_text_field( (string) $payload['DetailStatus'] ) : '';
		if ( $is_tcat && '' !== $detail ) {
			/* translators: 1: shipping status, 2: T-Cat exception */
			$label = sprintf( __( '%1$s (exception: %2$s)', 'moksa-for-woocommerce' ), $label, self::tcat_detail_label( $detail ) );
		}

		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STATUS, $label );
		if ( '' !== $paymentno ) {
			$order->update_meta_data( Keys::SMILEPAY_SHIPPING_PAY_NO, $paymentno );
		}
		[ $returned, $codes ] = self::record_status( $order, $smseid, $ship_status, $is_tcat );
		if ( $is_tcat ) {
			$returned = [];
		}
		$wc_status = self::slowest( $wc_status, $codes, $is_tcat );
		$order->save();

		// 沒有 key 的舊單只記貨態，不轉訂單狀態、不寄信。
		$keyed     = 'yes' === $order->get_meta( Keys::SMILEPAY_SHIPPING_KEYED );
		$cancelled = $keyed && ! $is_tcat && self::CVS_RETURNED === $ship_status && ReturnedToSeller::handle( $order, (string) $ship_status, $returned );
		if ( ! $cancelled
			&& '' !== $wc_status
			&& $keyed
			&& \Moksafowo\Modules\Shipping\Statuses\StatusGuard::may_transition( $order->get_status(), $wc_status )
			&& ! \Moksafowo\Modules\Shipping\Statuses\StatusHistory::is_past( $order, $wc_status )
			&& \Moksafowo\Modules\Shipping\Statuses\Registrar::is_usable( $wc_status ) ) {
			\Moksafowo\Modules\Shipping\Statuses\StatusHistory::record( $order, $wc_status );
			$order->update_status(
				$wc_status,
				sprintf(
				/* translators: %s: SmilePay status label */
					__( 'SmilePay shipping status: %s', 'moksa-for-woocommerce' ),
					$label
				)
			);
			if ( str_starts_with( $wc_status, 'moksa-' ) ) {
				do_action( 'moksafowo_shipping_status_' . $wc_status . '_notification', $order->get_id(), $order );
			}
		} else {
			$order->add_order_note(
				sprintf(
				/* translators: %s: SmilePay status label */
					__( 'SmilePay shipping status: %s', 'moksa-for-woocommerce' ),
					$label
				)
			);
		}

		Helper::log(
			'IPN processed',
			[
				'order_id'    => $order_id,
				'ship_status' => $ship_status,
				'label'       => $label,
			]
		);

		status_header( 200 );
		exit( '<Roturlstatus>mowp1.0</Roturlstatus>' );
	}


	/** 黑貓退貨與集貨失敗改成保留中，不轉取消（包裹還在路上 WC 就會先加回庫存）。 */
	private static function map_tcat_status( int $code ): array {
		switch ( $code ) {
			case 1:
				return [ __( 'Shipped', 'moksa-for-woocommerce' ), 'moksa-shipped' ];
			case 3:
				return [ __( 'Delivered', 'moksa-for-woocommerce' ), 'completed' ];
			case 5:
				return [ __( 'Being returned to you', 'moksa-for-woocommerce' ), 'on-hold' ];
			case 7:
				return [ __( 'Returned to you', 'moksa-for-woocommerce' ), 'on-hold' ];
			case 8:
				return [ __( 'Pickup by T-Cat failed', 'moksa-for-woocommerce' ), 'on-hold' ];
			default:
				/* translators: %d: SmilePay status code */
				return [ sprintf( __( 'Status code %d', 'moksa-for-woocommerce' ), $code ), '' ];
		}
	}

	private static function tcat_detail_label( string $code ): string {
		$map = [
			'00002' => __( 'recipient not home', 'moksa-for-woocommerce' ),
			'00007' => __( 'damaged', 'moksa-for-woocommerce' ),
			'00009' => __( 'address unclear', 'moksa-for-woocommerce' ),
			'00010' => __( 'recipient moved', 'moksa-for-woocommerce' ),
			'00011' => __( 'refused by the recipient', 'moksa-for-woocommerce' ),
			'00014' => __( 'lost', 'moksa-for-woocommerce' ),
			'00023' => __( 'wrong address', 'moksa-for-woocommerce' ),
		];
		return $map[ $code ] ?? $code;
	}

	/**
	 * 把貨態記到那一包上。
	 *
	 * @return array{0:bool[],1:int[]} 每一包是否已由賣家領回、每一包的貨態碼；只有一包時都是空陣列。
	 */
	private static function record_status( \WC_Order $order, string $smseid, int $status, bool $is_tcat ): array {
		$records = array_filter( (array) $order->get_meta( Keys::SMILEPAY_SHIPPING_RECORDS ), 'is_array' );
		if ( count( $records ) < 2 ) {
			return [ [], [] ];
		}
		$returned = [];
		$codes    = [];
		foreach ( $records as $i => $record ) {
			if ( (string) ( $record['smseid'] ?? '' ) === $smseid ) {
				$records[ $i ]['ship_status'] = $status;
			}
			$code       = $records[ $i ]['ship_status'] ?? null;
			$returned[] = self::CVS_RETURNED === (int) $code;
			// 黑貓建單時就會記 0；連欄位都沒有的是沒記過貨態的舊單，不知道進度，不拿來比。
			if ( null !== $code || ! $is_tcat ) {
				$codes[] = (int) $code;
			}
		}
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_RECORDS, $records );
		return [ $returned, $codes ];
	}

	/**
	 * 多包時整單只走到最慢那一包的進度；有一包還沒出貨或停在異常就不往前推。
	 *
	 * @param string $target  這次通知對應的訂單狀態。
	 * @param int[]  $codes   每一包的貨態碼；空陣列表示單一包裹。
	 * @param bool   $is_tcat 黑貓的貨態碼和超商不同。
	 */
	private static function slowest( string $target, array $codes, bool $is_tcat ): string {
		$progress = [ 'moksa-shipped', 'moksa-cvs-arrived', 'completed' ];
		$step     = array_search( $target, $progress, true );
		if ( false === $step ) {
			return $target;
		}
		foreach ( $codes as $code ) {
			$at = array_search( ( $is_tcat ? self::map_tcat_status( $code ) : self::map_status( $code ) )[1], $progress, true );
			if ( false === $at ) {
				return '';
			}
			$step = min( $step, $at );
		}
		return $progress[ $step ];
	}

	/** 這一件取號時送給速買配的金額；沒有記錄的回空字串。 */
	private static function sent_amount( \WC_Order $order, string $smseid ): string {
		foreach ( (array) $order->get_meta( Keys::SMILEPAY_SHIPPING_RECORDS ) as $record ) {
			if ( is_array( $record ) && isset( $record['amount'] ) && (string) ( $record['smseid'] ?? '' ) === $smseid ) {
				return (string) max( 1, (int) $record['amount'] );
			}
		}
		return (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_NO ) === $smseid ? (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_SENT_AMT ) : '';
	}

	private static function map_status( int $code ): array {
		switch ( $code ) {
			case 1:
				return [ __( 'Shipped', 'moksa-for-woocommerce' ), 'moksa-shipped' ];
			case 2:
				return [ __( 'Arrived at the store', 'moksa-for-woocommerce' ), 'moksa-cvs-arrived' ];
			case 3:
				return [ __( 'Collected by the customer', 'moksa-for-woocommerce' ), 'completed' ];
			// 4~7 是未取件退回的同一條鏈；4 不能對到 cancelled，否則包裹還在路上就回補庫存。
			case 4:
				return [ __( 'Returned by the customer', 'moksa-for-woocommerce' ), 'moksa-unclaimed' ];
			case 5:
				return [ __( 'Arrived at the return store', 'moksa-for-woocommerce' ), 'moksa-unclaimed' ];
			case self::CVS_RETURNED:
				return [ __( 'Return collected', 'moksa-for-woocommerce' ), 'moksa-unclaimed' ];
			case 7:
				return [ __( 'Return arrived at the distribution center', 'moksa-for-woocommerce' ), 'moksa-unclaimed' ];
			default:
				/* translators: %d: SmilePay status code */
				return [ sprintf( __( 'Status code %d', 'moksa-for-woocommerce' ), $code ), '' ];
		}
	}
}
