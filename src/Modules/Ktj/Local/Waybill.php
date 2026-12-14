<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Local;

use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Shared\Invoice\PayOnDelivery;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 本站開單：從訂單和設定組出嘉里大榮託運資料，並檢查長度限制。
 *
 * 託運單 API 收貨人 30 字、地址 100 字；地址標籤只印得出收貨人前 16 字、地址前 60 字、備註約 20 字。
 */
final class Waybill {

	public const REMARK_MAX        = 20;
	public const CONSIGNEE_MAX     = 30;
	public const LABEL_NAME_MAX    = 16;
	public const ADDRESS_MAX       = 100;
	public const LABEL_ADDR_MAX    = 60;
	public const COD_MAX           = 50000;
	public const PHONE_LABEL_MAX   = 20;
	public const PICKUP_NAME_MAX   = 50;
	public const PICKUP_REMARK_MAX = 100;

	/** 訂單預設溫層：照商品溫層（嘉里大榮宅配不收混溫層，所以只會有一種）。 */
	public static function default_temperature( \WC_Order $order ): string {
		$groups = ProductTemp::group_order_items( $order );
		$temps  = array_keys( $groups );
		$temp   = 1 === count( $temps ) ? (int) $temps[0] : ProductTemp::NORMAL;
		return (string) $temp;
	}

	/** 備註預設帶顧客的訂單備註。 */
	public static function default_remark( \WC_Order $order ): string {
		return trim( preg_replace( '/\s+/u', ' ', (string) $order->get_customer_note() ) ?? '' );
	}

	/**
	 * 組出一筆託運資料。
	 *
	 * @param \WC_Order                                                           $order 訂單。
	 * @param string                                                              $bln   託運單號。
	 * @param array{temperature:string,pieces:int,remark:string,ship_date:string} $input 後台表單。
	 * @return array{ok:bool,row?:array<string,string>,warnings?:array<int,string>,error?:string}
	 */
	public static function build( \WC_Order $order, string $bln, array $input ): array {
		$sender = self::sender();
		$voided = $order->get_meta( Keys::KTJ_HISTORY );
		return self::compose( self::receiver( $order ), $sender, $bln, $input, self::cod_amount( $order ), (string) $order->get_order_number(), is_array( $voided ) ? count( $voided ) : 0 );
	}

	/**
	 * 純組裝與檢查（不碰資料庫），單元測試直接測。
	 *
	 * @param array{name:string,post:string,address:string,phone:string}                    $receiver     收貨人。
	 * @param array{customer_no:string,name:string,post:string,address:string,phone:string} $sender       寄貨人與客戶編號。
	 * @param string                                                                        $bln          託運單號。
	 * @param array{temperature:string,pieces:int,remark:string,ship_date:string}           $input        後台表單。
	 * @param int                                                                           $cod          代收貨款金額（0＝不代收）。
	 * @param string                                                                        $order_number 訂單編號（當出貨單號）。
	 * @param int                                                                           $voided       這張訂單作廢過幾張託運單；重開時出貨單號加「-2」這類後綴，不和舊單相同。
	 * @return array{ok:bool,row?:array<string,string>,warnings?:array<int,string>,error?:string}
	 */
	public static function compose( array $receiver, array $sender, string $bln, array $input, int $cod, string $order_number, int $voided = 0 ): array {
		$temperature = (string) $input['temperature'];
		$remark      = trim( (string) $input['remark'] );
		$pieces      = (int) $input['pieces'];
		$ship_date   = (string) $input['ship_date'];

		$missing = [];
		foreach ( [ 'customer_no', 'name', 'post', 'address', 'phone' ] as $field ) {
			if ( '' === (string) ( $sender[ $field ] ?? '' ) ) {
				$missing[] = $field;
			}
		}
		if ( [] !== $missing ) {
			return self::fail( __( 'Fill in the customer number and the sender name, phone, postcode and address in the Kerry TJ settings first.', 'moksa-for-woocommerce' ) );
		}
		if ( '' === $receiver['name'] || '' === $receiver['address'] || '' === $receiver['phone'] ) {
			return self::fail( __( 'The order is missing the recipient name, address or phone.', 'moksa-for-woocommerce' ) );
		}
		if ( 1 !== preg_match( '/^[0-9]{3}$/', $receiver['post'] ) ) {
			return self::fail( __( 'The order needs a 3-digit (or longer) Taiwan postcode for the shipping address.', 'moksa-for-woocommerce' ) );
		}
		if ( ! Bln::is_valid( $bln, $temperature ) ) {
			return self::fail( __( 'The waybill number does not match the temperature.', 'moksa-for-woocommerce' ) );
		}
		if ( $pieces < 1 || $pieces > 999 ) {
			return self::fail( __( 'pieces must be a whole number from 1 to 999.', 'moksa-for-woocommerce' ) );
		}
		if ( 1 !== preg_match( '/^([0-9]{4})([0-9]{2})([0-9]{2})$/', $ship_date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return self::fail( __( 'ship_date must be a date in yyyyMMdd format.', 'moksa-for-woocommerce' ) );
		}
		if ( mb_strlen( $remark ) > self::REMARK_MAX ) {
			return self::fail( __( 'The label can only print about 20 characters of the note. Please shorten it.', 'moksa-for-woocommerce' ) );
		}
		if ( mb_strlen( $receiver['name'] ) > self::CONSIGNEE_MAX ) {
			return self::fail( __( 'The recipient name is longer than 30 characters, which Kerry TJ does not accept. Please shorten it on the order.', 'moksa-for-woocommerce' ) );
		}
		if ( mb_strlen( $receiver['address'] ) > self::ADDRESS_MAX ) {
			return self::fail( __( 'The shipping address is longer than 100 characters, which Kerry TJ does not accept. Please shorten it on the order.', 'moksa-for-woocommerce' ) );
		}
		if ( $cod > self::COD_MAX ) {
			return self::fail( __( 'Kerry TJ collects at most NT$50,000 on delivery; this order is over that amount.', 'moksa-for-woocommerce' ) );
		}

		$warnings = [];
		if ( mb_strlen( $receiver['name'] ) > self::LABEL_NAME_MAX ) {
			$warnings[] = __( 'The label only prints the first 16 characters of the recipient name.', 'moksa-for-woocommerce' );
		}
		if ( mb_strlen( $receiver['address'] ) > self::LABEL_ADDR_MAX ) {
			$warnings[] = __( 'The label only prints the first 60 characters of the address.', 'moksa-for-woocommerce' );
		}

		$con    = preg_replace( '/[^A-Za-z0-9_-]/', '', $order_number ) ?? '';
		$max    = Bln::is_cold( $temperature ) ? 10 : 12;
		$suffix = $voided > 0 ? '-' . ( $voided + 1 ) : '';
		$con    = substr( $con, 0, $max - strlen( $suffix ) ) . $suffix;

		$row = [
			'ShipDate'       => $ship_date,
			'CustomerNo'     => $sender['customer_no'],
			'Consignee'      => $receiver['name'],
			'ConsigneePost'  => $receiver['post'],
			'ConsigneeAdd'   => $receiver['address'],
			'ConsigneePhone' => $receiver['phone'],
			'BLN'            => $bln,
			'Weight'         => '',
			'Volume'         => '',
			'Shipper'        => mb_substr( $sender['name'], 0, self::CONSIGNEE_MAX ),
			'ShipperPost'    => substr( $sender['post'], 0, 3 ),
			'ShipperAdd'     => mb_substr( $sender['address'], 0, self::ADDRESS_MAX ),
			'ShipperTel'     => $sender['phone'],
			'CON'            => $con,
			'AC'             => $cod > 0 ? (string) $cod : '',
			'PickupTime'     => '',
			'ETA'            => '',
			'Remark'         => $remark,
			'Temperature'    => $temperature,
			'Piece'          => (string) $pieces,
		];
		return [
			'ok'       => true,
			'row'      => $row,
			'warnings' => $warnings,
		];
	}

	/**
	 * 退貨取件資料：司機到顧客的配送地址（取件人）取貨，送回商店（收貨人）。不碰資料庫，單元測試直接測。
	 *
	 * @param array{name:string,post:string,address:string,phone:string}                    $customer 顧客（原收貨人）。
	 * @param array{customer_no:string,name:string,post:string,address:string,phone:string} $store    商店（寄件人設定）。
	 * @param string                                                                        $bln      取件用的常溫託運單號。
	 * @param int                                                                           $pieces   件數。
	 * @param string                                                                        $remark   備註。
	 * @return array{ok:bool,row?:array<string,string>,error?:string}
	 */
	public static function pickup_compose( array $customer, array $store, string $bln, int $pieces, string $remark ): array {
		foreach ( [ 'customer_no', 'name', 'post', 'address', 'phone' ] as $field ) {
			if ( '' === (string) ( $store[ $field ] ?? '' ) ) {
				return self::fail( __( 'Fill in the customer number and the sender name, phone, postcode and address in the Kerry TJ settings first.', 'moksa-for-woocommerce' ) );
			}
		}
		if ( '' === $customer['name'] || '' === $customer['address'] || '' === $customer['phone'] || 1 !== preg_match( '/^[0-9]{3}$/', $customer['post'] ) ) {
			return self::fail( __( 'The order is missing the recipient name, address, phone or postcode.', 'moksa-for-woocommerce' ) );
		}
		if ( ! Bln::is_valid( $bln, (string) ProductTemp::NORMAL ) ) {
			return self::fail( __( 'Kerry TJ only picks up ambient parcels for returns.', 'moksa-for-woocommerce' ) );
		}
		if ( $pieces < 1 || $pieces > 999 ) {
			return self::fail( __( 'pieces must be a whole number from 1 to 999.', 'moksa-for-woocommerce' ) );
		}
		$remark = trim( $remark );
		if ( mb_strlen( $remark ) > self::PICKUP_REMARK_MAX ) {
			return self::fail( __( 'The pickup note can be at most 100 characters.', 'moksa-for-woocommerce' ) );
		}
		return [
			'ok'  => true,
			'row' => [
				'BLN'           => $bln,
				'PickupNo'      => '',
				'CustomerNo'    => $store['customer_no'],
				'Consignee'     => mb_substr( $store['name'], 0, self::PICKUP_NAME_MAX ),
				'ConsigneeTel1' => $store['phone'],
				'ConsigneePost' => substr( $store['post'], 0, 3 ),
				'ConsigneeAdd'  => mb_substr( $store['address'], 0, self::ADDRESS_MAX ),
				'Shipper'       => mb_substr( $customer['name'], 0, self::PICKUP_NAME_MAX ),
				'ShipperTel1'   => $customer['phone'],
				'ShipperPost'   => $customer['post'],
				'ShipperAdd'    => mb_substr( $customer['address'], 0, self::ADDRESS_MAX ),
				'Remark'        => $remark,
				'Piece'         => (string) $pieces,
			],
		];
	}

	/**
	 * 地址標籤用的欄位（長度比託運單短，超過的截掉）。
	 *
	 * @param array<string,string> $row 開單時送出的託運資料。
	 * @return array<string,string>
	 */
	public static function label_row( array $row ): array {
		$out = [];
		$map = [
			'ShipDate'       => 8,
			'CustomerNo'     => 8,
			'Consignee'      => self::LABEL_NAME_MAX,
			'ConsigneePost'  => 3,
			'ConsigneeAdd'   => self::LABEL_ADDR_MAX,
			'ConsigneePhone' => self::PHONE_LABEL_MAX,
			'BLN'            => 11,
			'Shipper'        => self::LABEL_NAME_MAX,
			'ShipperPost'    => 3,
			'ShipperAdd'     => self::LABEL_ADDR_MAX,
			'ShipperTel'     => self::PHONE_LABEL_MAX,
			'Piece'          => 3,
			'CON'            => 12,
			'AC'             => 6,
			'Remark'         => 60,
			'Temperature'    => 1,
		];
		foreach ( $map as $field => $max ) {
			$out[ $field ] = mb_substr( (string) ( $row[ $field ] ?? '' ), 0, $max );
		}
		return $out;
	}

	/** 取貨付款（貨到付款）時，嘉里大榮代收的金額；其他付款方式 0。 */
	public static function cod_amount( \WC_Order $order ): int {
		if ( ! PayOnDelivery::is_pay_on_delivery( $order ) ) {
			return 0;
		}
		return max( 0, (int) round( (float) $order->get_total() - (float) $order->get_total_refunded() ) );
	}

	/** @return array{name:string,post:string,address:string,phone:string} */
	public static function receiver( \WC_Order $order ): array {
		$name = trim( $order->get_shipping_last_name() . $order->get_shipping_first_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_last_name() . $order->get_billing_first_name() );
		}
		$phone = '' !== (string) $order->get_shipping_phone() ? (string) $order->get_shipping_phone() : (string) $order->get_billing_phone();
		$phone = preg_replace( '/[^0-9#+-]/', '', $phone ) ?? '';

		$state  = (string) $order->get_shipping_state();
		$states = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'TW' ) : [];
		if ( '' !== $state && isset( $states[ $state ] ) ) {
			$state = (string) $states[ $state ];
		}
		$address = trim( $state . $order->get_shipping_city() . $order->get_shipping_address_1() . $order->get_shipping_address_2() );
		$post    = substr( preg_replace( '/\D/', '', (string) $order->get_shipping_postcode() ) ?? '', 0, 3 );

		return [
			'name'    => $name,
			'post'    => $post,
			'address' => $address,
			'phone'   => $phone,
		];
	}

	/**
	 * 寄件人：沒填的欄位改用 WooCommerce「一般」設定的商店名稱、郵遞區號、地址（電話一定要填）。
	 *
	 * @return array{customer_no:string,name:string,post:string,address:string,phone:string}
	 */
	public static function sender(): array {
		$name = trim( (string) get_option( 'moksafowo_ktj_sender_name', '' ) );
		if ( '' === $name ) {
			$name = trim( (string) get_bloginfo( 'name' ) );
		}
		$post = preg_replace( '/\D/', '', (string) get_option( 'moksafowo_ktj_sender_postcode', '' ) ) ?? '';
		if ( '' === $post ) {
			$post = preg_replace( '/\D/', '', (string) get_option( 'woocommerce_store_postcode', '' ) ) ?? '';
		}
		$address = trim( (string) get_option( 'moksafowo_ktj_sender_address', '' ) );
		if ( '' === $address ) {
			$address = self::store_address();
		}
		return [
			'customer_no' => trim( (string) get_option( 'moksafowo_ktj_customer_no', '' ) ),
			'name'        => $name,
			'post'        => substr( $post, 0, 3 ),
			'address'     => $address,
			'phone'       => preg_replace( '/[^0-9#+-]/', '', (string) get_option( 'moksafowo_ktj_sender_phone', '' ) ) ?? '',
		];
	}

	/** WooCommerce「一般」設定裡的商店地址（縣市＋鄉鎮＋地址）。 */
	private static function store_address(): string {
		$country = (string) get_option( 'woocommerce_default_country', '' );
		$state   = str_contains( $country, ':' ) ? substr( $country, (int) strpos( $country, ':' ) + 1 ) : '';
		$states  = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'TW' ) : [];
		if ( '' !== $state && isset( $states[ $state ] ) ) {
			$state = (string) $states[ $state ];
		}
		return trim( $state . get_option( 'woocommerce_store_city', '' ) . get_option( 'woocommerce_store_address', '' ) . get_option( 'woocommerce_store_address_2', '' ) );
	}

	/** @return array{ok:false,error:string} */
	private static function fail( string $error ): array {
		return [
			'ok'    => false,
			'error' => $error,
		];
	}

	private function __construct() {}
}
