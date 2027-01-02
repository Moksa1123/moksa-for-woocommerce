<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf;

use Moksafowo\Modules\Sf\Api\Client;
use Moksafowo\Modules\Sf\Api\Payloads;
use Moksafowo\Modules\Sf\Api\Result;
use Moksafowo\Modules\Shipping\Order\PackageShare;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 一張訂單的順豐運單：建單、取消、面單。一張訂單同時只有一張有效運單；換單要先取消。
 *
 * 建單結果不確定（逾時、系統忙）時訂單停在 pending，不自動重建；
 * 店員按「重新送出」時沿用同一個 customerOrderNo，順豐若已收下就接上原本那張。
 */
final class Shipment {

	public const STATUS_PENDING = 'pending';
	public const STATUS_CREATED = 'created';
	public const STATUS_VOIDED  = 'voided';

	private const HISTORY_MAX = 20;

	/** 非同步列印要求的有效時間（秒），過了就重新送一次列印。 */
	private const PRINT_REQ_TTL = 1800;

	/** 同一個列印要求兩次查詢的最短間隔（秒）；沙盒實測隔 20、30 秒都回 302027，隔 60 秒才查得到。 */
	private const PRINT_POLL_GAP = 60;

	/** 查詢結果回這些代碼代表還沒好：302028 處理中、302027 查太頻繁。 */
	private const PRINT_PENDING_CODES = [ '302028', '302027' ];

	/** @var callable():int|null 現在時間（測試換掉）。 */
	public static $clock = null;

	/**
	 * @return array{status:string,waybill:string,order_no:string,created_at:string,label_url:string,tracking:array<string,mixed>|null,history:array<int,array<string,mixed>>,cod:int,insured:int}
	 */
	public static function read( \WC_Order $order ): array {
		$tracking = $order->get_meta( Keys::SF_TRACKING );
		$history  = $order->get_meta( Keys::SF_HISTORY );
		$payload  = $order->get_meta( Keys::SF_PAYLOAD );
		return [
			'status'     => (string) $order->get_meta( Keys::SF_STATUS ),
			'waybill'    => (string) $order->get_meta( Keys::SF_WAYBILL ),
			'order_no'   => (string) $order->get_meta( Keys::SF_ORDER_NO ),
			'created_at' => (string) $order->get_meta( Keys::SF_CREATED_AT ),
			'label_url'  => (string) $order->get_meta( Keys::SF_LABEL_URL ),
			'tracking'   => is_array( $tracking ) && [] !== $tracking ? $tracking : null,
			'history'    => is_array( $history ) ? array_values( array_filter( $history, 'is_array' ) ) : [],
			'cod'        => is_array( $payload ) ? (int) ( $payload['cod'] ?? 0 ) : 0,
			'insured'    => is_array( $payload ) ? (int) ( $payload['insured'] ?? 0 ) : 0,
		];
	}

	public static function has_active( \WC_Order $order ): bool {
		return self::STATUS_CREATED === (string) $order->get_meta( Keys::SF_STATUS ) && '' !== (string) $order->get_meta( Keys::SF_WAYBILL );
	}

	public static function is_pending( \WC_Order $order ): bool {
		return self::STATUS_PENDING === (string) $order->get_meta( Keys::SF_STATUS );
	}

	/**
	 * 建單（或重新送出 pending 的那張）。
	 *
	 * @param \WC_Order                                   $order 訂單（呼叫端已鎖住並重新讀過）。
	 * @param array{cod:int,insured:int,remark:string} $input 表單。
	 * @return array{ok:bool,message:string}
	 */
	public static function create( \WC_Order $order, array $input, ?Client $client = null ): array {
		if ( self::has_active( $order ) ) {
			return self::fail( __( 'This order already has an active SF Express waybill. Cancel it first to create a new one.', 'moksa-for-woocommerce' ) );
		}
		$missing = Config::missing();
		if ( [] !== $missing ) {
			/* translators: %s: list of missing settings */
			return self::fail( sprintf( __( 'Fill in these SF Express settings first: %s', 'moksa-for-woocommerce' ), implode( ', ', $missing ) ) );
		}
		$client   = $client ?? Config::client();
		$pending  = self::is_pending( $order );
		$order_no = $pending ? (string) $order->get_meta( Keys::SF_ORDER_NO ) : '';
		if ( '' === $order_no ) {
			$order_no = Payloads::customer_order_no( (string) $order->get_order_number(), (int) floor( microtime( true ) * 1000 ) );
		}
		if ( $pending ) {
			// 重新送出要和第一次送的一樣，金額沿用當時記下的。
			$saved            = self::read( $order );
			$input['cod']     = $saved['cod'];
			$input['insured'] = $saved['insured'];
		}

		try {
			$body = Payloads::create( self::payload_input( $order, $order_no, $input ) );
		} catch ( \InvalidArgumentException $e ) {
			return self::fail( $e->getMessage() );
		}

		// 送出前先把單號、金額記在訂單上並標成 pending：送出後才中斷（逾時、fatal）時，下次是「重新送出」沿用同一個號碼，
		// 順豐已收下的會被查回接上，不會開第二張。明確退件時下面會清掉。
		$order->update_meta_data( Keys::SF_ORDER_NO, $order_no );
		$order->update_meta_data( Keys::SF_STATUS, self::STATUS_PENDING );
		$order->update_meta_data(
			Keys::SF_PAYLOAD,
			[
				'cod'     => (int) $input['cod'],
				'insured' => (int) $input['insured'],
			]
		);
		$order->save();

		$result = $client->dispatch( 'IUOP_CREATE_ORDER', $body );
		Config::log(
			'create',
			[
				'order'  => $order->get_id(),
				'state'  => $result->state,
				'code'   => $result->code,
				'resend' => $pending,
			]
		);

		$data  = $result->data_array();
		$probe = '';
		if ( ! $result->is_ok() && Result::UNSURE !== $result->state ) {
			// 明確退件時先查一次：重新送出、或兩個人同時按，順豐會說單號重複，其實早就收下了。
			$found = self::query( $client, [ 'customerOrderNo' => $order_no ] );
			$probe = $found['state'];
			if ( null !== $found['data'] ) {
				$data   = $found['data'];
				$result = Result::ok( $found['data'] );
			}
		}

		if ( $result->is_ok() && '' !== (string) ( $data['sfWaybillNo'] ?? '' ) ) {
			self::store_created( $order, (string) $data['sfWaybillNo'], (string) ( $data['labelUrl'] ?? '' ) );
			return [
				'ok'      => true,
				/* translators: %s: waybill number */
				'message' => sprintf( __( 'SF Express waybill %s has been created.', 'moksa-for-woocommerce' ), (string) $data['sfWaybillNo'] ),
			];
		}

		// 重新送出被退件、又確認不了順豐有沒有那張：維持 pending，不換號碼（換了可能開出第二張）。
		$keep_pending = $pending && Result::REJECTED !== $probe;
		if ( $result->is_ok() || Result::UNSURE === $result->state || $keep_pending ) {
			$order->update_meta_data( Keys::SF_STATUS, self::STATUS_PENDING );
			$order->save();
			$order->add_order_note(
				/* translators: %s: customer order number sent to SF Express */
				sprintf( __( 'SF Express did not confirm the waybill for reference %s (no answer or system busy). Use "Send again" on the order page: if SF Express already received it, the existing waybill is linked instead of creating a new one.', 'moksa-for-woocommerce' ), $order_no )
			);
			return self::fail( __( 'SF Express did not confirm the waybill. It has been noted on the order; press "Send again" in a moment.', 'moksa-for-woocommerce' ) );
		}

		// 確定沒受理：清掉 pending，下次重新產生單號。
		$order->delete_meta_data( Keys::SF_ORDER_NO );
		$order->delete_meta_data( Keys::SF_STATUS );
		$order->save();
		return self::fail( self::refusal_message( $result ) );
	}

	/**
	 * 取消運單（pending 的也可以：順豐可能收下了）。
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function cancel( \WC_Order $order, ?Client $client = null ): array {
		$s = self::read( $order );
		if ( ! self::has_active( $order ) && ! self::is_pending( $order ) ) {
			return self::fail( __( 'This order has no SF Express waybill to cancel.', 'moksa-for-woocommerce' ) );
		}
		$missing = Config::missing();
		if ( [] !== $missing ) {
			/* translators: %s: list of missing settings */
			return self::fail( sprintf( __( 'Fill in these SF Express settings first: %s', 'moksa-for-woocommerce' ), implode( ', ', $missing ) ) );
		}
		$client = $client ?? Config::client();
		$code   = Config::shipping()['customer_code'];
		$key    = '' !== $s['waybill'] ? [ 'sfWaybillNo' => $s['waybill'] ] : [ 'customerOrderNo' => $s['order_no'] ];

		$result = $client->dispatch( 'IUOP_CANCEL_ORDER', array_merge( [ 'customerCode' => $code ], $key ) );
		Config::log(
			'cancel',
			[
				'order' => $order->get_id(),
				'state' => $result->state,
				'code'  => $result->code,
			]
		);
		if ( ! $result->is_ok() ) {
			if ( Result::REJECTED !== $result->state ) {
				return self::fail( self::refusal_message( $result ) );
			}
			// 取消被拒：查得到＝真的不能取消（例如已收件）；查單也被拒（查無此單）＝順豐沒有這張，可以在本站作廢。
			$probe = self::probe( $client, $key );
			if ( 'absent' !== $probe ) {
				return self::fail(
					'found' === $probe
						/* translators: %s: message from SF Express */
						? sprintf( __( 'SF Express did not cancel the waybill (it may already have been picked up): %s', 'moksa-for-woocommerce' ), $result->message )
						: __( 'SF Express could not be reached to confirm the cancellation. Please try again later.', 'moksa-for-woocommerce' )
				);
			}
		}

		$history   = $s['history'];
		$history[] = [
			'waybill'   => $s['waybill'],
			'order_no'  => $s['order_no'],
			'voided_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];
		$order->update_meta_data( Keys::SF_HISTORY, array_slice( $history, -self::HISTORY_MAX ) );
		$order->update_meta_data( Keys::SF_STATUS, self::STATUS_VOIDED );
		foreach ( [ Keys::SF_WAYBILL, Keys::SF_ORDER_NO, Keys::SF_LABEL_URL, Keys::SF_TRACKING, Keys::SF_CREATED_AT, Keys::SF_PRINT_REQ ] as $meta ) {
			$order->delete_meta_data( $meta );
		}
		$order->save();
		$order->add_order_note(
			'' !== $s['waybill']
				/* translators: %s: waybill number */
				? sprintf( __( 'SF Express waybill %s was cancelled.', 'moksa-for-woocommerce' ), $s['waybill'] )
				/* translators: %s: customer order number */
				: sprintf( __( 'The unconfirmed SF Express request %s was cancelled.', 'moksa-for-woocommerce' ), $s['order_no'] )
		);
		return [
			'ok'      => true,
			'message' => __( 'The SF Express waybill has been cancelled.', 'moksa-for-woocommerce' ),
		];
	}

	/**
	 * 面單 PDF：先用建單回的網址；拿不到就送非同步列印，把要求記在訂單上，之後再按時才查結果（不在同一個請求裡等）。
	 *
	 * @return array{ok:bool,message:string,pdf?:string}
	 */
	public static function label( \WC_Order $order, ?Client $client = null ): array {
		if ( ! self::has_active( $order ) ) {
			return self::fail( __( 'This order has no active SF Express waybill.', 'moksa-for-woocommerce' ) );
		}
		$client = $client ?? Config::client();
		$s      = self::read( $order );
		if ( '' !== $s['label_url'] ) {
			$pdf = $client->download_pdf( $s['label_url'] );
			if ( null !== $pdf ) {
				return [
					'ok'      => true,
					'message' => '',
					'pdf'     => $pdf,
				];
			}
		}
		$code = Config::shipping()['customer_code'];
		$now  = self::now();
		$prev = $order->get_meta( Keys::SF_PRINT_REQ );
		$prev = is_array( $prev ) && ( $prev['waybill'] ?? '' ) === $s['waybill'] && $now - (int) ( $prev['at'] ?? 0 ) < self::PRINT_REQ_TTL ? $prev : null;
		if ( null !== $prev ) {
			// 順豐查詢結果約要 1～2 分鐘，查太密會被擋（302027），所以同一個列印要求至少隔 PRINT_POLL_GAP 秒才再查。
			if ( $now - (int) ( $prev['polled_at'] ?? 0 ) < self::PRINT_POLL_GAP ) {
				return self::fail( __( 'SF Express is still preparing the label. Please try again in a minute.', 'moksa-for-woocommerce' ) );
			}
			$r   = $client->dispatch(
				'IUOP_ASYN_PRINT_RESULT',
				[
					'customerCode'   => $code,
					'requestId'      => str_replace( '-', '', wp_generate_uuid4() ),
					'printRequestId' => (string) $prev['id'],
				]
			);
			$url = (string) ( $r->data_array()['url'] ?? '' );
			if ( $r->is_ok() && '' !== $url ) {
				$order->delete_meta_data( Keys::SF_PRINT_REQ );
				$order->update_meta_data( Keys::SF_LABEL_URL, $url );
				$order->save();
				$pdf = $client->download_pdf( $url );
				if ( null === $pdf ) {
					return self::fail( __( 'The SF Express label could not be downloaded.', 'moksa-for-woocommerce' ) );
				}
				return [
					'ok'      => true,
					'message' => '',
					'pdf'     => $pdf,
				];
			}
			if ( Result::REJECTED === $r->state && in_array( $r->code, self::PRINT_PENDING_CODES, true ) ) {
				$prev['polled_at'] = $now;
				$order->update_meta_data( Keys::SF_PRINT_REQ, $prev );
				$order->save();
				return self::fail( __( 'SF Express is still preparing the label. Please try again in a minute.', 'moksa-for-woocommerce' ) );
			}
			$order->delete_meta_data( Keys::SF_PRINT_REQ );
			$order->save();
			return self::fail( self::refusal_message( $r ) );
		}
		$req      = $client->dispatch(
			'IUOP_ASYN_PRINT_ORDER',
			[
				'customerCode'          => $code,
				'requestId'             => str_replace( '-', '', wp_generate_uuid4() ),
				'labelModeSize'         => 1,
				'printType'             => '1',
				'printWaybillNoDtoList' => [
					[
						'sfWaybillNo'      => $s['waybill'],
						'isPrintSubParent' => 1,
					],
				],
			]
		);
		$print_id = (string) ( $req->data_array()['printRequestId'] ?? '' );
		if ( ! $req->is_ok() || '' === $print_id ) {
			return self::fail( self::refusal_message( $req ) );
		}
		$order->update_meta_data(
			Keys::SF_PRINT_REQ,
			[
				'id'        => $print_id,
				'waybill'   => $s['waybill'],
				'at'        => $now,
				'polled_at' => $now,
			]
		);
		$order->save();
		return self::fail( __( 'SF Express is still preparing the label. Please try again in a minute.', 'moksa-for-woocommerce' ) );
	}

	/** 現在時間（UNIX 秒；測試換掉）。 */
	private static function now(): int {
		return null !== self::$clock ? (int) ( self::$clock )() : time();
	}

	/**
	 * 用 customerOrderNo 或運單號查單。
	 *
	 * @param Client               $client 順豐 client。
	 * @param array<string,string> $key    查詢條件。
	 * @return array{state:string,data:array<string,mixed>|null} data 只有查到運單號才有。
	 */
	private static function query( Client $client, array $key ): array {
		$r = $client->dispatch( 'IUOP_QUERY_ORDER', array_merge( [ 'customerCode' => Config::shipping()['customer_code'] ], $key ) );
		$d = $r->data_array();
		return [
			'state' => $r->state,
			'data'  => $r->is_ok() && '' !== (string) ( $d['sfWaybillNo'] ?? '' ) ? $d : null,
		];
	}

	/**
	 * 查單結果：found 查得到、absent 業務層明確查無、unknown 連不上等（不能當沒有）。
	 *
	 * @param Client               $client 順豐 client。
	 * @param array<string,string> $key    查詢條件。
	 */
	private static function probe( Client $client, array $key ): string {
		$r = $client->dispatch( 'IUOP_QUERY_ORDER', array_merge( [ 'customerCode' => Config::shipping()['customer_code'] ], $key ) );
		if ( $r->is_ok() ) {
			return '' !== (string) ( $r->data_array()['sfWaybillNo'] ?? '' ) ? 'found' : 'unknown';
		}
		return Result::REJECTED === $r->state ? 'absent' : 'unknown';
	}

	private static function store_created( \WC_Order $order, string $waybill, string $label_url ): void {
		$order->update_meta_data( Keys::SF_STATUS, self::STATUS_CREATED );
		$order->update_meta_data( Keys::SF_WAYBILL, $waybill );
		$order->update_meta_data( Keys::SF_CREATED_AT, gmdate( 'Y-m-d\TH:i:s\Z' ) );
		if ( '' !== $label_url ) {
			$order->update_meta_data( Keys::SF_LABEL_URL, $label_url );
		} else {
			$order->delete_meta_data( Keys::SF_LABEL_URL );
		}
		$order->delete_meta_data( Keys::SF_TRACKING );
		$order->save();
		/* translators: %s: waybill number */
		$order->add_order_note( sprintf( __( 'SF Express waybill %s was created.', 'moksa-for-woocommerce' ), $waybill ) );
	}

	/**
	 * 訂單 → Payloads::create() 的輸入。
	 *
	 * @param \WC_Order                                $order    訂單。
	 * @param string                                   $order_no customerOrderNo。
	 * @param array{cod:int,insured:int,remark:string} $input    表單。
	 * @return array<string,mixed>
	 */
	private static function payload_input( \WC_Order $order, string $order_no, array $input ): array {
		$cfg   = Config::shipping();
		$name  = trim( $order->get_shipping_last_name() . $order->get_shipping_first_name() );
		$phone = method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';
		$addr  = \Moksafowo\Modules\Address\ChineseAddress::shipping( $order );
		return [
			'customer_order_no' => $order_no,
			'order_number'      => (string) $order->get_order_number(),
			'customer_code'     => $cfg['customer_code'],
			'monthly_card'      => $cfg['monthly_card'],
			'product_code'      => $cfg['product_code'],
			'goods_name'        => $cfg['goods_name'],
			'sender'            => $cfg['sender'],
			'receiver'          => [
				'name'     => '' !== $name ? $name : trim( $order->get_billing_last_name() . $order->get_billing_first_name() ),
				'phone'    => '' !== $phone ? $phone : (string) $order->get_billing_phone(),
				'postcode' => (string) $order->get_shipping_postcode(),
				'address'  => $addr,
			],
			'cod'               => max( 0, (int) $input['cod'] ),
			'insured'           => max( 0, (int) $input['insured'] ),
			/* translators: %s: order number */
			'remark'            => trim( sprintf( __( 'Order %s', 'moksa-for-woocommerce' ), $order->get_order_number() ) . ' ' . $input['remark'] ),
		];
	}

	/** 代收金額預設：貨到付款的訂單收訂單總額（整數）；有多種運送方式時只收順豐這一包，算不出來就留 0 由店家填。 */
	public static function default_cod( \WC_Order $order ): int {
		$share = PackageShare::for_provider( $order, Methods\Home::ID );
		if ( null !== $share ) {
			return $share['amount'];
		}
		return 'cod' === $order->get_payment_method() ? (int) round( (float) $order->get_total() ) : 0;
	}

	private static function refusal_message( Result $result ): string {
		if ( Result::UNSURE === $result->state ) {
			return __( 'SF Express could not be reached or did not answer. Please try again later.', 'moksa-for-woocommerce' );
		}
		if ( 'config' === $result->code ) {
			return __( 'The SF Express API credentials are incomplete or not valid. Please check the settings.', 'moksa-for-woocommerce' );
		}
		$detail = '' !== $result->message ? $result->message : $result->code;
		/* translators: %s: message or code from SF Express */
		return sprintf( __( 'SF Express did not accept the request: %s', 'moksa-for-woocommerce' ), $detail );
	}

	/**
	 * @return array{ok:false,message:string}
	 */
	private static function fail( string $message ): array {
		return [
			'ok'      => false,
			'message' => $message,
		];
	}

	private function __construct() {}
}
