<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Frontend;

defined( 'ABSPATH' ) || exit;

final class CvsStoreAssets {

	const STYLE  = 'moksafowo-cvs-store';
	const SCRIPT = 'moksafowo-cvs-store-card';
	const FIELDS = 'moksafowo-cvs-checkout-fields';

	public static function enqueue(): void {
		$base = 'src/Modules/Shared/Frontend/assets/';

		$css = MOKSAFOWO_PLUGIN_DIR . $base . 'css/cvs-store.css';
		wp_enqueue_style(
			self::STYLE,
			MOKSAFOWO_PLUGIN_URL . $base . 'css/cvs-store.css',
			[],
			file_exists( $css ) ? (string) filemtime( $css ) : MOKSAFOWO_VERSION
		);

		// 欄位保存要先於卡片 helper 載入（submitForm() 會呼叫）；jQuery 只為聽 updated_checkout，沒有也能運作。
		$fields = MOKSAFOWO_PLUGIN_DIR . $base . 'js/cvs-checkout-fields.js';
		if ( ! wp_script_is( self::FIELDS, 'registered' ) ) {
			wp_register_script(
				self::FIELDS,
				MOKSAFOWO_PLUGIN_URL . $base . 'js/cvs-checkout-fields.js',
				[ 'jquery' ],
				file_exists( $fields ) ? (string) filemtime( $fields ) : MOKSAFOWO_VERSION,
				true
			);
		}
		wp_enqueue_script( self::FIELDS );

		$js = MOKSAFOWO_PLUGIN_DIR . $base . 'js/cvs-store-card.js';
		if ( ! wp_script_is( self::SCRIPT, 'registered' ) ) {
			wp_register_script(
				self::SCRIPT,
				MOKSAFOWO_PLUGIN_URL . $base . 'js/cvs-store-card.js',
				[ self::FIELDS ],
				file_exists( $js ) ? (string) filemtime( $js ) : MOKSAFOWO_VERSION,
				true
			);
		}
		wp_enqueue_script( self::SCRIPT );
	}
}
