<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 一次呼叫順豐的結果。
 *
 * - ok：成功，data 是解密後的 data 欄位。
 * - rejected：業務退件（success=false），訊息是順豐原文，使用者可以改資料再送。
 * - refused：明確沒受理（參數錯、沒權限、金鑰錯）。
 * - unsure：逾時、斷線、5xx、系統忙、回應看不懂；順豐可能已經收下，不能當退件。
 */
final class Result {

	public const OK       = 'ok';
	public const REJECTED = 'rejected';
	public const REFUSED  = 'refused';
	public const UNSURE   = 'unsure';

	/**
	 * @param string $state   OK／REJECTED／REFUSED／UNSURE。
	 * @param mixed  $data    成功時的 data。
	 * @param string $code    順豐的代碼。
	 * @param string $message 順豐的訊息或本地說明。
	 */
	private function __construct(
		public readonly string $state,
		public readonly mixed $data,
		public readonly string $code,
		public readonly string $message
	) {}

	/**
	 * @param mixed $data 解密後的 data。
	 */
	public static function ok( mixed $data ): self {
		return new self( self::OK, $data, '', '' );
	}

	public static function rejected( string $code, string $message ): self {
		return new self( self::REJECTED, null, $code, $message );
	}

	public static function refused( string $code, string $message ): self {
		return new self( self::REFUSED, null, $code, $message );
	}

	public static function unsure( string $code, string $message ): self {
		return new self( self::UNSURE, null, $code, $message );
	}

	public function is_ok(): bool {
		return self::OK === $this->state;
	}

	/** @return array<string,mixed> data 是物件時取出，否則空陣列。 */
	public function data_array(): array {
		return is_array( $this->data ) ? $this->data : [];
	}
}
