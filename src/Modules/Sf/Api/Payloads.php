<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 組順豐業務報文。只做資料轉換，不碰 WordPress，方便單元測試。
 *
 * 寄件人、收件人：['name','company','phone','postcode','address']。
 */
final class Payloads {

	/** 自建系統填固定值。 */
	private const ERP_CODE = '0000';

	/** 本站開的單 customerOrderNo 開頭加 W，和其他系統開的單分開。 */
	public const ORDER_PREFIX = 'W';

	/** 一次查路由最多幾張。 */
	public const TRACK_BATCH = 10;

	/**
	 * customerOrderNo：W + 訂單號（英數與 -）+ - + 建單時間 36 進位，最長 64。
	 * 建單時算一次存起來，重新送出沿用；作廢重開才換新的。
	 *
	 * @param string $order_number 訂單號。
	 * @param int    $now_ms       建單時間（毫秒）。
	 */
	public static function customer_order_no( string $order_number, int $now_ms ): string {
		$ref = substr( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $order_number ), 0, 40 );
		return self::ORDER_PREFIX . ( '' !== $ref ? $ref . '-' : '' ) . strtoupper( base_convert( (string) $now_ms, 10, 36 ) );
	}

	/**
	 * 建單報文。
	 *
	 * @param array<string,mixed> $input 建單資料：
	 *   customer_order_no、order_number、customer_code、monthly_card、product_code、goods_name、
	 *   sender、receiver、cod（整數，0＝不代收）、insured（整數，0＝不保價）、remark。
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException 資料不完整（訊息可直接給店員看）.
	 */
	public static function create( array $input ): array {
		$cod     = (int) ( $input['cod'] ?? 0 );
		$insured = (int) ( $input['insured'] ?? 0 );
		if ( $cod < 0 || $insured < 0 ) {
			throw new \InvalidArgumentException( esc_html__( 'Cash on delivery and insured amounts must be zero or more.', 'moksa-for-woocommerce' ) );
		}
		$card = (string) ( $input['monthly_card'] ?? '' );
		$list = [];
		if ( $cod > 0 ) {
			$list[] = [
				'serviceCode' => 'IN01',
				'value'       => (string) $cod,
				'valueOne'    => $card,
			];
		}
		if ( $insured > 0 ) {
			$list[] = [
				'serviceCode' => 'IN02',
				'value'       => (string) $insured,
			];
		}
		$order_number = (string) ( $input['order_number'] ?? '' );

		$body = [
			'customerCode'     => (string) ( $input['customer_code'] ?? '' ),
			'orderOperateType' => 1,
			'customerOrderNo'  => (string) $input['customer_order_no'],
			'erpCode'          => self::ERP_CODE,
			'erpName'          => self::ERP_CODE,
			'interProductCode' => (string) ( $input['product_code'] ?? '' ),
			'parcelQuantity'   => 1,
			'declaredCurrency' => 'TWD',
			'pickupType'       => '0',
			'remark'           => self::clip( (string) ( $input['remark'] ?? '' ), 200 ),
			'paymentInfo'      => [
				'payMethod'    => '1',
				'payMonthCard' => $card,
				'taxPayMethod' => '2',
			],
			'senderInfo'       => self::party( (array) ( $input['sender'] ?? [] ), true ),
			'receiverInfo'     => self::party( (array) ( $input['receiver'] ?? [] ), false ),
			'parcelInfoList'   => [
				[
					'name'          => self::clip( (string) ( $input['goods_name'] ?? '' ), 100 ),
					'unit'          => '件',
					// 保價金額不能大於申報價值：有保價時申報價值等於保價金額，沒有就報 1。
					'amount'        => $insured > 0 ? $insured : 1,
					'quantity'      => 1,
					'originCountry' => 'TW',
				],
			],
			'labelModeSize'    => 1,
		];
		if ( '' !== $order_number ) {
			$body['customerOrderNoTwo'] = self::clip( $order_number, 64 );
		}
		if ( [] !== $list ) {
			$body['addServiceInfoList'] = $list;
		}
		return $body;
	}

	/**
	 * @param array<string,mixed> $p      姓名、公司、電話、郵遞區號、地址。
	 * @param bool                $sender 寄件人（公司件，要帶公司名）。
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException 資料不完整.
	 */
	private static function party( array $p, bool $sender ): array {
		$name    = trim( (string) ( $p['name'] ?? '' ) );
		$phone   = self::digits( (string) ( $p['phone'] ?? '' ) );
		$address = trim( (string) ( $p['address'] ?? '' ) );
		$post    = (string) preg_replace( '/\D/', '', (string) ( $p['postcode'] ?? '' ) );
		$who     = $sender ? __( 'Sender', 'moksa-for-woocommerce' ) : __( 'Recipient', 'moksa-for-woocommerce' );

		if ( '' === $name || '' === $phone || '' === $address ) {
			/* translators: %s: Sender or Recipient. */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s name, phone and address are required.', 'moksa-for-woocommerce' ), $who ) ) );
		}
		$split = Address::split( $address );
		if ( null === $split ) {
			/* translators: %s: Sender or Recipient. */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s address must start with the city or county and the district, for example 臺北市大安區.', 'moksa-for-woocommerce' ), $who ) ) );
		}
		if ( strlen( $post ) < 3 ) {
			/* translators: %s: Sender or Recipient. */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s postcode must have at least 3 digits.', 'moksa-for-woocommerce' ), $who ) ) );
		}

		$out = [
			'contact'      => self::clip( $name, 100 ),
			'country'      => 'TW',
			'postCode'     => substr( $post, 0, 3 ),
			'regionFirst'  => $split['city'],
			'regionSecond' => $split['district'],
			'address'      => self::clip( $address, 200 ),
		];
		if ( 1 === preg_match( '/^09\d{8}$/', $phone ) ) {
			$out['phoneNo'] = $phone;
		} else {
			$out['telNo'] = $phone;
		}
		if ( $sender ) {
			$company          = trim( (string) ( $p['company'] ?? '' ) );
			$out['cargoType'] = 2;
			$out['company']   = self::clip( '' !== $company ? $company : $name, 100 );
		}
		return $out;
	}

	/** 只留數字；886 開頭換回 0。 */
	public static function digits( string $phone ): string {
		$d = (string) preg_replace( '/\D/', '', $phone );
		return str_starts_with( $d, '886' ) ? '0' . substr( $d, 3 ) : $d;
	}

	/** 依字數截斷（中文一字算一字），空白收成一個。 */
	public static function clip( string $value, int $max ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		return mb_strlen( $value ) > $max ? mb_substr( $value, 0, $max ) : $value;
	}
}
