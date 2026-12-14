<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Api;

use Moksafowo\Http\Request;
use Moksafowo\Http\Response;
use Moksafowo\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * 嘉里大榮 API（HTTP Basic Auth、JSON）。
 *
 * 貨況查詢只有正式網址，沒有測試環境；一次最多 100 筆。
 */
final class Client {

	public const TRACING_BASE = 'https://KerryTracingEDI.kerrytj.com';
	public const TRACING_MAX  = 100;

	public const SHIPMENT_PRODUCTION = 'https://api.kerrytj.com/EDIEntrance';
	public const SHIPMENT_SANDBOX    = 'https://api.kerrytj.com/EDIEntranceTest';
	public const LABEL_A4_MAX        = 6;
	public const DETAIL_MAX          = 100;

	private const PATH_AMBIENT  = '/api/Tracing/BLNListTracing';
	private const PATH_COLD     = '/api/Tracing/ColdBLNListTracing';
	private const PATH_UPLOAD   = '/ShipmentDelivery';
	private const PATH_UPDATE   = '/UpdateShipmentDelivery';
	private const PATH_LABEL    = '/Report/GetLabelPdf';
	private const PATH_LABEL_A4 = '/Report/GetLabelPdfA4';
	private const PATH_DETAIL   = '/Report/GetDetailPdf';
	private const PATH_PICKUP   = '/PickupV2';

	public static function has_credentials(): bool {
		return '' !== self::username() && '' !== self::password();
	}

	/**
	 * 查貨況。
	 *
	 * @param array<int,string> $blns 同一種溫層（常溫或低溫）的單號，最多 100 筆。
	 * @return array{ok:bool,error?:string,body?:array<string,mixed>}
	 */
	public static function tracing( array $blns, bool $cold ): array {
		$blns = array_slice( array_values( array_unique( $blns ) ), 0, self::TRACING_MAX );
		if ( [] === $blns ) {
			return [
				'ok'   => true,
				'body' => [
					'Status' => '1',
					'Result' => [],
				],
			];
		}
		if ( ! self::has_credentials() ) {
			return [
				'ok'    => false,
				'error' => 'missing credentials',
			];
		}
		$payload = array_map( static fn( string $bln ): array => [ 'BLN' => $bln ], $blns );
		$url     = self::TRACING_BASE . ( $cold ? self::PATH_COLD : self::PATH_AMBIENT );

		$resp = self::send( $url, $payload, 30 );
		$body = $resp->json();
		if ( ! $resp->ok() ) {
			Logger::warning(
				'ktj',
				'tracing http error',
				[
					'status' => $resp->status,
					'count'  => count( $blns ),
				]
			);
			return [
				'ok'    => false,
				'error' => 'http ' . $resp->status,
			];
		}
		if ( '1' !== (string) ( $body['Status'] ?? '' ) ) {
			Logger::warning(
				'ktj',
				'tracing failed',
				[
					'error' => (string) ( $body['Error'] ?? '' ),
					'count' => count( $blns ),
				]
			);
			return [
				'ok'    => false,
				'error' => (string) ( $body['Error'] ?? 'unknown' ),
			];
		}
		if ( 'yes' === get_option( 'moksafowo_ktj_debug_log_enabled', 'no' ) ) {
			Logger::debug(
				'ktj',
				'tracing ok',
				[
					'cold'  => $cold,
					'count' => count( $blns ),
				]
			);
		}
		return [
			'ok'   => true,
			'body' => $body,
		];
	}

	/** 託運作業的網址：設定勾「測試環境」時用測試站（帳號、區間也要用測試的）。 */
	public static function shipment_base(): string {
		return self::sandbox() ? self::SHIPMENT_SANDBOX : self::SHIPMENT_PRODUCTION;
	}

	public static function sandbox(): bool {
		return 'yes' === get_option( 'moksafowo_ktj_sandbox', 'no' );
	}

	/**
	 * 上傳託運資料（開單）。
	 *
	 * @param array<string,string> $row 一筆託運資料。
	 * @return array{ok:bool,error?:string,duplicate?:bool,uncertain?:bool,body?:array<string,mixed>}
	 */
	public static function upload( array $row ): array {
		return self::shipment_call( self::PATH_UPLOAD, $row );
	}

	/**
	 * 修改託運資料（司機收貨前才能改）。
	 *
	 * @param array<string,string> $row 一筆託運資料。
	 * @return array{ok:bool,error?:string,duplicate?:bool,uncertain?:bool,body?:array<string,mixed>}
	 */
	public static function update( array $row ): array {
		return self::shipment_call( self::PATH_UPDATE, $row );
	}

	/**
	 * 常溫三方取件（退貨）：請司機到原配送地址取回貨品。中午 12 點後送出的隔天派車。
	 *
	 * @param array<string,string> $row 一筆取件資料。
	 * @return array{ok:bool,error?:string,duplicate?:bool,uncertain?:bool,body?:array<string,mixed>}
	 */
	public static function pickup( array $row ): array {
		return self::shipment_call( self::PATH_PICKUP, $row );
	}

	/**
	 * 地址標籤 PDF：10x10 一張一筆、A4 一張最多 6 筆。
	 *
	 * @param array<int,array<string,string>> $rows 託運資料（標籤欄位）。
	 * @param bool                            $a4   A4（3x2）或 10x10。
	 * @return array{ok:bool,error?:string,pdf?:string}
	 */
	public static function label( array $rows, bool $a4 ): array {
		$rows = array_values( $rows );
		if ( [] === $rows || ( ! $a4 && count( $rows ) > 1 ) || count( $rows ) > self::LABEL_A4_MAX ) {
			return [
				'ok'    => false,
				'error' => 'invalid label request',
			];
		}
		return self::pdf( $a4 ? self::PATH_LABEL_A4 : self::PATH_LABEL, $a4 ? $rows : $rows[0] );
	}

	/**
	 * 託運明細表 PDF（隨貨或存查），一次最多 DETAIL_MAX 筆。
	 *
	 * @param array<int,array<string,string>> $rows 託運資料（標籤欄位）。
	 * @return array{ok:bool,error?:string,pdf?:string}
	 */
	public static function detail( array $rows ): array {
		$rows = array_values( $rows );
		if ( [] === $rows || count( $rows ) > self::DETAIL_MAX ) {
			return [
				'ok'    => false,
				'error' => 'invalid detail request',
			];
		}
		return self::pdf( self::PATH_DETAIL, $rows );
	}

	/**
	 * 成功回 application/pdf，失敗回 JSON（ModelState）。
	 *
	 * @param string                                               $path    API 路徑。
	 * @param array<string,string>|array<int,array<string,string>> $payload 送出的資料。
	 * @return array{ok:bool,error?:string,pdf?:string}
	 */
	private static function pdf( string $path, array $payload ): array {
		if ( ! self::has_credentials() ) {
			return [
				'ok'    => false,
				'error' => __( 'Enter the Kerry TJ API account and password in the settings first.', 'moksa-for-woocommerce' ),
			];
		}
		$resp = self::send( self::shipment_base() . $path, $payload, 25 );
		if ( $resp->ok() && str_starts_with( $resp->body, '%PDF' ) ) {
			return [
				'ok'  => true,
				'pdf' => $resp->body,
			];
		}
		$error = self::model_state_error( $resp->json() );
		Logger::warning(
			'ktj',
			'pdf request failed',
			[
				'path'   => $path,
				'status' => $resp->status,
				'error'  => $error,
			]
		);
		return [
			'ok'    => false,
			'error' => '' !== $error ? $error : 'http ' . $resp->status,
		];
	}

	/**
	 * @param string               $path API 路徑。
	 * @param array<string,string> $row  一筆託運資料。
	 * @return array{ok:bool,error?:string,duplicate?:bool,uncertain?:bool,body?:array<string,mixed>}
	 */
	private static function shipment_call( string $path, array $row ): array {
		if ( ! self::has_credentials() ) {
			return [
				'ok'    => false,
				'error' => __( 'Enter the Kerry TJ API account and password in the settings first.', 'moksa-for-woocommerce' ),
			];
		}
		$resp = self::send( self::shipment_base() . $path, [ $row ], 30 );
		$body = $resp->json();
		$out  = self::shipment_result( $resp->status, $body );
		if ( ! $out['ok'] ) {
			Logger::warning(
				'ktj',
				'shipment call failed',
				[
					'path'   => $path,
					'status' => $resp->status,
					'error'  => (string) ( $out['error'] ?? '' ),
				]
			);
		}
		return $out;
	}

	/**
	 * 解讀開單／修改的回應。不碰網路，單元測試直接測。
	 *
	 * 回應 Result：01 全部成功、02 部分成功、03 錯誤；失敗原因在 Data[].Error。
	 *
	 * @param int                 $status HTTP 狀態碼。
	 * @param array<string,mixed> $body   回應 JSON。
	 * @return array{ok:bool,error?:string,duplicate?:bool,uncertain?:bool,body?:array<string,mixed>}
	 */
	public static function shipment_result( int $status, array $body ): array {
		$result = (string) ( $body['Result'] ?? '' );
		if ( $status >= 200 && $status < 300 && '01' === $result ) {
			return [
				'ok'   => true,
				'body' => $body,
			];
		}
		$errors = [];
		foreach ( (array) ( $body['Data'] ?? [] ) as $item ) {
			if ( is_array( $item ) && '' !== (string) ( $item['Error'] ?? '' ) ) {
				$errors[] = sanitize_text_field( (string) $item['Error'] );
			}
		}
		$model = self::model_state_error( $body );
		if ( '' !== $model ) {
			$errors[] = $model;
		}
		$error = implode( '；', $errors );
		if ( '' === $error ) {
			$error = 401 === $status
				? __( 'Kerry TJ rejected the API account or password.', 'moksa-for-woocommerce' )
				/* translators: %d: HTTP status code */
				: sprintf( __( 'Kerry TJ did not accept the waybill (HTTP %d).', 'moksa-for-woocommerce' ), $status );
		}
		return [
			'ok'        => false,
			'error'     => $error,
			// 只有託運單號重複才換號重試；出貨單號等其他欄位重複換號也沒用。
			'duplicate' => 1 === preg_match( '/託運單號[^；]*重複/u', $error ),
			// 沒收到回應或嘉里大榮出錯時，對方可能其實已收下。
			'uncertain' => 0 === $status || $status >= 500,
		];
	}

	/** @param array<string,mixed> $body 錯誤回應。 */
	private static function model_state_error( array $body ): string {
		$out = [];
		foreach ( (array) ( $body['ModelState'] ?? [] ) as $messages ) {
			foreach ( (array) $messages as $m ) {
				if ( is_string( $m ) && '' !== $m ) {
					$out[] = sanitize_text_field( $m );
				}
			}
		}
		return implode( '；', $out );
	}

	/**
	 * 送出請求。連不上或逾時回狀態碼 0（不丟例外）；帶帳密的請求不跟隨轉址。
	 *
	 * @param string                                               $url     網址。
	 * @param array<string,string>|array<int,array<string,string>> $payload JSON 內容。
	 * @param int                                                  $timeout 逾時秒數。
	 */
	private static function send( string $url, array $payload, int $timeout ): Response {
		try {
			return Request::post( $url, $payload, self::auth_header(), 'json', $timeout, 0 );
		} catch ( \RuntimeException $e ) {
			Logger::warning( 'ktj', 'transport error', [ 'path' => (string) wp_parse_url( $url, PHP_URL_PATH ) ] );
			return new Response( 0, '', [] );
		}
	}

	/** @return array<string,string> */
	private static function auth_header(): array {
		return [
			'Authorization' => 'Basic ' . base64_encode( self::username() . ':' . self::password() ),
		];
	}

	private static function username(): string {
		return trim( (string) get_option( 'moksafowo_ktj_username', '' ) );
	}

	private static function password(): string {
		return (string) get_option( 'moksafowo_ktj_password', '' );
	}

	private function __construct() {}
}
