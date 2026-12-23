<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

use Moksafowo\Crypto\Vault;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Plugin;

defined( 'ABSPATH' ) || exit;

/** 把還以原文存放的金鑰改成加密存放。可以重跑：已加密、空白的不動；加密功能不能用時保留原值，一天最多再試一次。 */
final class SecretSealer {

	/** 'yes' 是全部做完；數字是上次開始嘗試的時間。Plugin::secrets_need_sealing() 看它決定要不要載入本類別。 */
	public const DONE = 'moksafowo_secrets_sealed';

	private const LOCK = 'moksafowo_secrets_seal';

	public static function maybe_run(): void {
		if ( ! Lock::acquire( self::LOCK, 60 ) ) {
			return;
		}
		// 等鎖的時候，別的請求可能剛做完或剛試過。
		wp_cache_delete( 'alloptions', 'options' );
		if ( Plugin::secrets_need_sealing() ) {
			// 先記時間再做：中途出錯也不會每個請求都重跑。
			update_option( self::DONE, (string) time(), true );
			$done = true;
			foreach ( Plugin::ENCRYPTED_OPTIONS as $option ) {
				$done = Vault::seal( $option ) && $done;
			}
			if ( $done ) {
				update_option( self::DONE, 'yes', true );
			}
		}
		Lock::release( self::LOCK );
	}

	private function __construct() {}
}
