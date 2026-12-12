<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\CustomerService;

use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/** 末三碼只有 1000 組，所以再加 email，並以 IP 與訂單雙重節流；任何失敗都回同一個結果，防止枚舉訂單。 */
final class Verify {

	const TOKEN_TTL_MINUTES = 30;

	public static function max_attempts(): int {
		return max( 1, (int) get_option( 'moksafowo_customer_service_max_attempts', 5 ) );
	}

	public static function lockout_seconds(): int {
		return max( 60, (int) get_option( 'moksafowo_customer_service_lockout_minutes', 60 ) * MINUTE_IN_SECONDS );
	}

	public static function max_ip_attempts(): int {
		return max( self::max_attempts() * 4, 30 );
	}

	/** 不分 IP，換 IP 也不會重置。 */
	public static function max_order_attempts(): int {
		return max( self::max_attempts() * 2, 10 );
	}

	/** @return array{ok:bool, token?:string, order_id?:int} */
	public static function attempt( string $order_ref, string $phone3, string $email, string $ip ): array {
		$fail      = array( 'ok' => false );
		$bucket    = self::bucket_key( $ip, $order_ref );
		$ip_bucket = self::ip_bucket_key( $ip );

		// 先佔名額、成功再退回，並發請求才不會讀到同一個計數。
		if ( ! RateLimit::take( $ip_bucket, self::max_ip_attempts(), HOUR_IN_SECONDS ) ) {
			return $fail;
		}
		$count = (int) get_transient( $bucket );
		if ( ! RateLimit::take( $bucket, self::max_attempts(), self::lockout_seconds() ) ) {
			RateLimit::release( $ip_bucket, HOUR_IN_SECONDS );
			return $fail;
		}

		$ok       = false;
		$order_id = self::resolve_order_id( $order_ref );
		if ( $order_id > 0 && self::lock( $order_id ) ) {
			$order_bucket = self::order_bucket_key( $order_id );
			$order_count  = (int) get_transient( $order_bucket );
			// 故意打錯會鎖住真顧客，所以沒在這張單上錯過的 IP 仍給一次機會。
			$blocked = $order_count >= self::max_order_attempts() && $count > 0;
			$order   = $blocked ? null : wc_get_order( $order_id );
			if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
				$phone   = preg_replace( '/\D/', '', (string) $order->get_billing_phone() );
				$in3     = preg_replace( '/\D/', '', $phone3 );
				$billing = strtolower( trim( (string) $order->get_billing_email() ) );
				$given   = strtolower( trim( $email ) );
				if ( strlen( (string) $phone ) >= 3 && 3 === strlen( (string) $in3 )
					&& hash_equals( substr( (string) $phone, -3 ), (string) $in3 )
					&& '' !== $billing && hash_equals( $billing, $given ) ) {
					$ok = true;
				}
			}
			if ( ! $ok && ! $blocked ) {
				set_transient( $order_bucket, $order_count + 1, max( DAY_IN_SECONDS, self::lockout_seconds() ) );
			}
			self::unlock( $order_id );
		}

		if ( ! $ok ) {
			return $fail;
		}
		RateLimit::release( $bucket, self::lockout_seconds() );
		RateLimit::release( $ip_bucket, HOUR_IN_SECONDS );

		$token = wp_generate_password( 40, false );
		set_transient( self::token_key( $token ), $order_id, self::TOKEN_TTL_MINUTES * MINUTE_IN_SECONDS );

		return array(
			'ok'       => true,
			'token'    => $token,
			'order_id' => $order_id,
		);
	}

	/** 0 代表無效或過期。 */
	public static function order_for_token( string $token ): int {
		if ( '' === $token ) {
			return 0;
		}
		$oid = get_transient( self::token_key( $token ) );
		return $oid ? (int) $oid : 0;
	}

	private static function resolve_order_id( string $ref ): int {
		$id = absint( preg_replace( '/\D/', '', $ref ) );
		if ( $id <= 0 ) {
			return 0;
		}
		$order = wc_get_order( $id );
		// 區塊結帳的草稿單不算訂單。
		return ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() && ! $order->has_status( 'checkout-draft' ) ) ? $id : 0;
	}

	/** 超過 30 秒的鎖視為殘留，清掉後重搶。 */
	private static function lock( int $order_id ): bool {
		return Lock::acquire( self::lock_name( $order_id ), 30 );
	}

	private static function unlock( int $order_id ): void {
		Lock::release( self::lock_name( $order_id ) );
	}

	private static function lock_name( int $order_id ): string {
		return 'moksafowo_cs_lock_' . $order_id;
	}

	private static function order_bucket_key( int $order_id ): string {
		return 'moksafowo_cs_ordthr_' . $order_id;
	}

	private static function bucket_key( string $ip, string $ref ): string {
		// 0123 跟 123 是同一張訂單，不能各自一個桶。
		return 'moksafowo_cs_try_' . md5( self::ip_network( $ip ) . '|' . absint( preg_replace( '/\D/', '', $ref ) ) );
	}

	private static function ip_bucket_key( string $ip ): string {
		return 'moksafowo_cs_ipthr_' . md5( self::ip_network( $ip ) );
	}

	/** IPv6 用戶通常拿到整段 /64，以 /64 為單位節流。 */
	private static function ip_network( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$bin = inet_pton( $ip );
		return false === $bin ? $ip : bin2hex( substr( $bin, 0, 8 ) ) . '::/64';
	}

	private static function token_key( string $token ): string {
		return 'moksafowo_cs_tok_' . hash( 'sha256', $token );
	}
}
