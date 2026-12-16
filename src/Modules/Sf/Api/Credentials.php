<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 呼叫順豐開放平台要用的應用資料。appSecret、AES 密鑰不進 log。
 */
final class Credentials {

	public const URL_SANDBOX    = 'https://api-ifsp-sit.sf.global';
	public const URL_PRODUCTION = 'https://api-ifsp.sf.global';

	public function __construct(
		public readonly bool $production,
		public readonly string $app_key,
		public readonly string $app_secret,
		public readonly string $aes_key
	) {}

	public function base_url(): string {
		return $this->production ? self::URL_PRODUCTION : self::URL_SANDBOX;
	}

	public function is_complete(): bool {
		return '' !== $this->app_key && '' !== $this->app_secret && Crypto::is_valid_aes_key( $this->aes_key );
	}
}
