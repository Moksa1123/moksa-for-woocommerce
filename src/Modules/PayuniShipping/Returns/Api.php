<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Returns;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;

defined( 'ABSPATH' ) || exit;

/** 統一金流退貨 API。要商店先申請「物流幕後 API」，沒開通回 DEF05004／HOME01064。 */
final class Api {

	/** 請求可能已送到統一金流，不確定有沒有建立。 */
	public const UNCERTAIN = 'moksafowo_payuni_return_uncertain';

	private static function error_messages(): array {
		return [
			'DEF05004'  => __( 'This PAYUNi store has not been enabled for returns yet. Ask PAYUNi to enable the back-end logistics API (7-ELEVEN returns also need merchant shipping).', 'moksa-for-woocommerce' ),
			'HOME01064' => __( 'This PAYUNi store has not been enabled for T-Cat returns yet. Ask PAYUNi to enable back-end home delivery.', 'moksa-for-woocommerce' ),
			'LGR04004'  => __( 'PAYUNi could not find the original shipment for this return.', 'moksa-for-woocommerce' ),
			'HOME01127' => __( 'The original T-Cat shipment is past the return period.', 'moksa-for-woocommerce' ),
			'HOME01128' => __( 'The original T-Cat shipment cannot be returned in its current status.', 'moksa-for-woocommerce' ),
			'HOME01029' => __( 'PAYUNi could not verify the postcode of the address. Check the address and try again.', 'moksa-for-woocommerce' ),
		];
	}

	/**
	 * @param array{service_type:int, trade_amt:int, ship_amt:int, shopper_name:string, ship_trade_no:string} $args 已檢查過的欄位。
	 */
	public static function create_c2b( array $args ) {
		$info = [
			'MerID'       => PayuniShipping::get_mer_id(),
			'Timestamp'   => time(),
			'GoodsType'   => 1,
			'LgsType'     => 'C2B',
			'ShipType'    => 1,
			'TradeAmt'    => $args['trade_amt'],
			'ServiceType' => $args['service_type'],
			'ShipAmt'     => $args['ship_amt'],
			'ProcessType' => 1,
		];
		if ( '' !== $args['ship_trade_no'] ) {
			$info['ShipTradeNo'] = $args['ship_trade_no'];
		}
		if ( '' !== $args['shopper_name'] ) {
			$info['ShopperName'] = $args['shopper_name'];
		}
		$resp = self::post( '/logistics/refund', $info, '1.0' );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( '' === (string) ( $resp['RefundODNO'] ?? '' ) || '' === (string) ( $resp['ValidationNo'] ?? '' ) ) {
			return new \WP_Error( self::UNCERTAIN, __( 'PAYUNi reported success but did not return a return code.', 'moksa-for-woocommerce' ) );
		}
		return $resp;
	}

	public static function create_home( array $fields ) {
		$info = array_merge(
			[
				'MerID'     => PayuniShipping::get_mer_id(),
				'Timestamp' => time(),
				'LgsType'   => 'HOME',
				'ShipType'  => 2,
			],
			$fields
		);
		$resp = self::post( '/home_delivery/refund', $info, '1.0' );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( '' === (string) ( $resp['ShipTradeNo'] ?? '' ) ) {
			return new \WP_Error( self::UNCERTAIN, __( 'PAYUNi reported success but did not return a shipment number.', 'moksa-for-woocommerce' ) );
		}
		return $resp;
	}

	public static function query( array $record ) {
		$info = [
			'MerID'     => PayuniShipping::get_mer_id(),
			'Timestamp' => time(),
		];
		if ( Store::TYPE_C2B === ( $record['type'] ?? '' ) ) {
			$info['LgsType']    = 'C2B';
			$info['ReturnOdno'] = (string) ( $record['ref'] ?? '' );
		} else {
			$info['LgsType']     = 'HOME';
			$info['TradeType']   = 2;
			$info['ShipTradeNo'] = (string) ( $record['ref'] ?? '' );
		}
		return self::post( '/logistics/query', $info, '1.1' );
	}

	private static function post( string $path, array $info, string $version ) {
		if ( '' === (string) PayuniShipping::get_mer_id() ) {
			return new \WP_Error( 'moksafowo_payuni_return', __( 'The PAYUNi merchant ID is not set.', 'moksa-for-woocommerce' ) );
		}
		try {
			$encrypted = PayuniShipping::encrypt( $info );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'moksafowo_payuni_return', __( 'The request to PAYUNi could not be encrypted. Check the PAYUNi credentials.', 'moksa-for-woocommerce' ) );
		}
		$response = wp_remote_post(
			PayuniShipping::$api_url . $path,
			[
				'timeout' => 45,
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
					'User-Agent'   => 'payuni',
				],
				'body'    => [
					'MerID'       => PayuniShipping::get_mer_id(),
					'Version'     => $version,
					'EncryptInfo' => $encrypted,
					'HashInfo'    => PayuniShipping::hash_info( $encrypted ),
				],
			]
		);
		if ( is_wp_error( $response ) ) {
			PayuniShipping::log( 'PAYUNi return API transport error: ' . $path . ' ' . $response->get_error_message() );
			return new \WP_Error( self::UNCERTAIN, __( 'Could not get a reply from PAYUNi.', 'moksa-for-woocommerce' ) );
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $json ) ) {
			return new \WP_Error( self::UNCERTAIN, __( 'PAYUNi returned an unexpected response.', 'moksa-for-woocommerce' ) );
		}
		$json         = map_deep( $json, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		$encrypt_info = (string) ( $json['EncryptInfo'] ?? '' );
		$hash_info    = (string) ( $json['HashInfo'] ?? '' );
		if ( '' === $encrypt_info ) {
			return self::error( (string) ( $json['Status'] ?? '' ), (string) ( $json['Message'] ?? '' ), $path );
		}
		if ( '' === $hash_info || ! hash_equals( PayuniShipping::hash_info( $encrypt_info ), strtoupper( $hash_info ) ) ) {
			PayuniShipping::log( 'PAYUNi return API response HashInfo mismatch: ' . $path );
			return new \WP_Error( self::UNCERTAIN, __( 'The PAYUNi response could not be verified.', 'moksa-for-woocommerce' ) );
		}
		$decrypted = PayuniShipping::decrypt( $encrypt_info );
		$decrypted = is_array( $decrypted ) ? map_deep( $decrypted, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v ) : [];
		$status    = (string) ( $decrypted['Status'] ?? '' );
		PayuniShipping::log( 'PAYUNi return API ' . $path . ' status=' . $status );
		if ( 'SUCCESS' !== $status ) {
			return self::error( $status, (string) ( $decrypted['Message'] ?? '' ), $path );
		}
		return array_map( 'strval', array_filter( $decrypted, 'is_scalar' ) );
	}

	private static function error( string $code, string $message, string $path ): \WP_Error {
		PayuniShipping::log( 'PAYUNi return API ' . $path . ' failed: ' . $code );
		$known = self::error_messages();
		$text  = $known[ $code ] ?? ( '' !== $message ? $message : __( 'PAYUNi did not accept the request.', 'moksa-for-woocommerce' ) );
		return new \WP_Error(
			'moksafowo_payuni_return',
			'' !== $code ? $text . ' (' . $code . ')' : $text
		);
	}
}
