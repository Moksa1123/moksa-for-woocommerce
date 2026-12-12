<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Tappay\Api;

use Moksafowo\Http\Request;

defined( 'ABSPATH' ) || exit;

final class Client {

	private const TIMEOUT = 30;


	public static function pay_by_prime( array $payload ): array {
		$result = self::request( Helper::pay_by_prime_url(), $payload );
		$data   = $result['data'];

		$payment_url = '';
		if ( isset( $data['payment_url'] ) && is_string( $data['payment_url'] ) ) {
			$payment_url = (string) $data['payment_url'];
		}

		$needs_3ds = $result['ok'] && '' !== $payment_url;

		return [
			'ok'          => $result['ok'],
			'unknown'     => $result['unknown'],
			'status'      => $result['status'],
			'msg'         => $result['msg'],
			'needs_3ds'   => $needs_3ds,
			'payment_url' => $payment_url,
			'data'        => $data,
		];
	}


	public static function pay_by_token( array $payload ): array {
		return self::request( Helper::pay_by_token_url(), $payload );
	}

	/** TapPay 會刷 1 元驗卡後立即退回。 */
	public static function bind_card( array $payload ): array {
		return self::request( Helper::bind_card_url(), $payload );
	}

	public static function remove_card( string $card_key, string $card_token ): array {
		return self::request(
			Helper::remove_card_url(),
			[
				'partner_key' => Helper::partner_key(),
				'card_key'    => $card_key,
				'card_token'  => $card_token,
			]
		);
	}

	public static function refund( string $rec_trade_id, int $amount ): array {
		return self::request(
			Helper::refund_url(),
			[
				'partner_key'  => Helper::partner_key(),
				'rec_trade_id' => $rec_trade_id,
				'amount'       => $amount,
			]
		);
	}


	public static function query_by_rec_trade_id( string $rec_trade_id ): array {
		return self::request(
			Helper::query_url(),
			[
				'partner_key' => Helper::partner_key(),
				'filters'     => [ 'rec_trade_id' => $rec_trade_id ],
			]
		);
	}

	public static function query_by_order_number( string $order_number ): array {
		return self::request(
			Helper::query_url(),
			[
				'partner_key' => Helper::partner_key(),
				'filters'     => [ 'order_number' => $order_number ],
			]
		);
	}


	/** 不是對帳；請退款結果要用 reconciliation()。 */
	public static function trade_history( string $rec_trade_id ): array {
		return self::request(
			Helper::trade_history_url(),
			[
				'partner_key'  => Helper::partner_key(),
				'rec_trade_id' => $rec_trade_id,
			]
		);
	}

	/** 當日資料 13:00 後才查得到，查不到不代表出錯。 */
	public static function reconciliation( string $rec_trade_id ): array {
		return self::request(
			Helper::reconciliation_url(),
			[
				'partner_key'  => Helper::partner_key(),
				'rec_trade_id' => $rec_trade_id,
			]
		);
	}

	/** 只有關閉自動請款時才需要，正常流程用不到。 */
	public static function cap( string $rec_trade_id ): array {
		return self::request(
			Helper::cap_url(),
			[
				'partner_key'  => Helper::partner_key(),
				'rec_trade_id' => $rec_trade_id,
			]
		);
	}

	private static function request( string $url, array $body ): array {
		$partner_key = Helper::partner_key();
		if ( '' === $partner_key ) {
			return [
				'ok'      => false,
				'unknown' => false,
				'status'  => -1,
				'msg'     => __( 'The TapPay partner key is not set.', 'moksa-for-woocommerce' ),
				'data'    => [],
			];
		}

		try {
			$resp = Request::post(
				$url,
				$body,
				[ 'x-api-key' => $partner_key ],
				'json',
				self::TIMEOUT
			);
		} catch ( \RuntimeException $e ) {
			Helper::log(
				'api transport error',
				[
					'url'   => $url,
					'error' => $e->getMessage(),
				]
			);
			// 請求可能已送到 TapPay：結果不明，不是失敗。
			return [
				'ok'      => false,
				'unknown' => true,
				'status'  => -1,
				'msg'     => $e->getMessage(),
				'data'    => [],
			];
		}

		$decoded = $resp->json();
		$status  = isset( $decoded['status'] ) ? (int) $decoded['status'] : -1;
		$msg     = (string) ( $decoded['msg'] ?? '' );
		$ok      = $resp->ok() && 0 === $status;

		Helper::log(
			'api response',
			[
				'url'    => $url,
				'http'   => $resp->status,
				'status' => $status,
				'msg'    => $msg,
			]
		);

		// 沒有 status（例如 502）同樣當成結果不明。
		return [
			'ok'      => $ok,
			'unknown' => ! isset( $decoded['status'] ),
			'status'  => $status,
			'msg'     => $msg,
			'data'    => is_array( $decoded ) ? $decoded : [],
		];
	}
}
