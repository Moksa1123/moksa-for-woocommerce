<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Smilepay\Api;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\SmilepayShipping\Api\Helper as ShippingHelper;

defined( 'ABSPATH' ) || exit;

/**
 * 速買配通知的 SmilePay_VerifyCode：只比對並記錄結果，不影響訂單和回應。
 *
 * 速買配的算法：付款用實付金額，刷卡失敗用 0，物流用建立物流單時送出的金額；物流通知不帶金額和日期，日期是發送當天。
 * 跨午夜才收到時日期會差一天，所以昨天也算；每種可能各算一次，記下是哪一種對上。
 * 紀錄不寫驗證碼、金鑰、驗證參數，也不受設定頁的除錯記錄開關影響。
 */
final class VerifyCode {

	private const FIELD  = 'SmilePay_VerifyCode';
	private const SOURCE = 'smilepay-verify-code';
	/** 同一種結果一天最多記幾筆。 */
	private const PER_DAY = 3;

	/** 日期是八碼，例如 20261222。 */
	public static function compute( string $verify_key, string $mid, string $smseid, string $amount, string $date ): string {
		return strtoupper( hash_hmac( 'md5', '["' . $smseid . '","' . $amount . '","' . $date . '"]', $verify_key . ':' . $mid ) );
	}

	/**
	 * 比對並記錄。現有的驗證都通過後才呼叫，外人不能靠亂送製造紀錄。
	 *
	 * @param string              $kind     通知種類。
	 * @param \WC_Order           $order    訂單。
	 * @param array<string,mixed> $req      通知內容。
	 * @param string              $smseid   追蹤碼。
	 * @param bool                $shipping 是不是物流通知；物流另外有自己的 Verify_key，兩個都試。
	 * @param string              $sent_amount 建立物流單時送出的金額；退過款、分件的單會和訂單總額不同。
	 */
	public static function note( string $kind, \WC_Order $order, array $req, string $smseid, bool $shipping = false, string $sent_amount = '' ): void {
		$sent = self::text( $req, self::FIELD );
		if ( '' === $sent ) {
			self::write( $kind, 'missing' );
			return;
		}
		// 驗證參數只有金流設定裡有；物流和金流一個測試、一個正式時，兩邊不是同一個帳號。
		$mid  = $shipping && ShippingHelper::is_sandbox() !== Helper::is_sandbox() ? '' : Helper::mid();
		$keys = self::label(
			[
				'shipping' => $shipping ? ShippingHelper::verify_key() : '',
				'payment'  => Helper::verify_key(),
			]
		);
		if ( '' === $mid || ! $keys ) {
			self::write( $kind, 'unavailable' );
			return;
		}
		$taipei  = new \DateTimeZone( 'Asia/Taipei' );
		$amounts = self::label(
			[
				'notice'   => self::text( $req, 'Amount' ),
				'shipment' => $sent_amount,
				'order'    => (string) (int) ceil( (float) $order->get_total() ),
				'zero'     => '0',
			]
		);
		$dates   = self::label(
			[
				'notice'    => self::digits( self::text( $req, 'Process_date' ) ),
				'today'     => ( new \DateTimeImmutable( 'now', $taipei ) )->format( 'Ymd' ),
				'yesterday' => ( new \DateTimeImmutable( 'yesterday', $taipei ) )->format( 'Ymd' ),
			]
		);
		foreach ( $keys as $verify_key => $key_from ) {
			foreach ( $amounts as $amount => $amount_from ) {
				foreach ( $dates as $date => $date_from ) {
					if ( hash_equals( self::compute( (string) $verify_key, $mid, $smseid, (string) $amount, (string) $date ), strtoupper( $sent ) ) ) {
						self::write(
							$kind,
							'match',
							[
								'key_from' => $key_from,
								'amount'   => $amount_from,
								'date'     => $date_from,
							]
						);
						return;
					}
				}
			}
		}
		self::write( $kind, 'mismatch' );
	}

	/**
	 * 值 => 名稱，去掉空的；兩種可能的值相同時名稱用等號接起來，才看得出分不出是哪一種。
	 *
	 * @param array<string,string> $values 名稱 => 值。
	 * @return array<int|string,string>
	 */
	private static function label( array $values ): array {
		$out = [];
		foreach ( $values as $name => $value ) {
			if ( '' !== $value ) {
				$out[ $value ] = isset( $out[ $value ] ) ? $out[ $value ] . '=' . $name : $name;
			}
		}
		return $out;
	}

	private static function text( array $req, string $field ): string {
		return isset( $req[ $field ] ) && is_scalar( $req[ $field ] ) ? sanitize_text_field( (string) $req[ $field ] ) : '';
	}

	/** 付款通知的日期是 2026/12/22，計算用八碼。 */
	private static function digits( string $date ): string {
		return preg_match( '~^(\d{4})[/-]?(\d{1,2})[/-]?(\d{1,2})$~', $date, $m ) ? sprintf( '%04d%02d%02d', $m[1], $m[2], $m[3] ) : '';
	}

	/** $which 是對上的是哪一種金鑰、金額、日期。 */
	private static function write( string $kind, string $result, array $which = [] ): void {
		$row   = [
			'kind'   => $kind,
			'result' => $result,
		] + $which;
		$key   = 'moksafowo_smilepay_vc_' . md5( (string) wp_json_encode( $row ) );
		$count = (int) get_transient( $key );
		if ( $count >= self::PER_DAY ) {
			return;
		}
		set_transient( $key, $count + 1, DAY_IN_SECONDS );
		Logger::info( self::SOURCE, 'verify code checked', $row );
	}

	private function __construct() {}
}
