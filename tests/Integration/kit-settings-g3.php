<?php
/**
 * 整合測試（測試站 wp eval-file -）：設定頁 kit 存檔的權限、竄改、衝突與寫入次數（G3）。
 *
 * 會暫時改這幾個 mowp option，跑完原樣還原（值和 autoload 照原始資料列寫回，測試中新增的 _rev 刪掉）：
 * 進階頁的「出貨後補查」開關與等待時數、「已出貨」狀態名稱、處理中狀態顏色、LINE Pay 沙箱 Channel Secret。
 *
 * REST 用 rest_do_request（不經 cookie，所以不測 nonce；nonce 由瀏覽器實測）。
 * 表單存檔照 WooCommerce 的 WC_Admin_Settings::save() 跑，nonce 是真的。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksa\Kit\Admin\Screen;
use Moksa\Kit\Admin\Store;
use Moksafowo\Modules\Shipping\Statuses\StatusNames;
use Moksafowo\Settings\KitScreen;

global $wpdb;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$toggle = 'moksafowo_shipping_reconcile_enabled';
$number = 'moksafowo_shipping_reconcile_min_hours';
$text   = StatusNames::option( 'moksa-shipped' );
$color  = 'moksafowo_status_color_processing_bg';
$secret = 'moksafowo_linepay_sandbox_channel_secret';
$touch  = array( $toggle, $number, $text, $color, $secret );

// 原始資料列（值、autoload），還原用。
$backup = array();
foreach ( array_merge( $touch, array( $secret . '_rev' ) ) as $name ) {
	$backup[ $name ] = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
}

$restore = static function () use ( $backup, $wpdb ): void {
	foreach ( $backup as $name => $row ) {
		if ( null === $row ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		} else {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( $exists ) {
				$wpdb->update( $wpdb->options, $row, array( 'option_name' => $name ) );
			} else {
				$wpdb->insert( $wpdb->options, array_merge( $row, array( 'option_name' => $name ) ) );
			}
		}
		wp_cache_delete( $name, 'options' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
};

// 寫入次數與 WooCommerce hook 次數。
$writes = array();
add_action(
	'updated_option',
	static function ( $name ) use ( &$writes ) {
		$writes[ $name ] = ( $writes[ $name ] ?? 0 ) + 1;
	}
);
add_action(
	'added_option',
	static function ( $name ) use ( &$writes ) {
		$writes[ $name ] = ( $writes[ $name ] ?? 0 ) + 1;
	}
);
$wc_hooks = array();
foreach ( array( 'woocommerce_update_options_' . \Moksafowo\Settings\SettingsTab::TAB_ID, 'woocommerce_update_options', 'woocommerce_settings_saved', 'woocommerce_settings_save_' . \Moksafowo\Settings\SettingsTab::TAB_ID ) as $hook ) {
	add_action(
		$hook,
		static function () use ( &$wc_hooks, $hook ) {
			$wc_hooks[ $hook ] = ( $wc_hooks[ $hook ] ?? 0 ) + 1;
		},
		1
	);
}
$mowp_writes = static function () use ( &$writes ): array {
	// MCP 工具世代號、option 名稱清單（第一次建立某個 option 時登記）是連帶寫入，不算設定欄位。
	return array_filter( $writes, static fn( $n ) => str_starts_with( (string) $n, 'moksafowo_' ) && ! in_array( $n, array( 'moksafowo_mcp_tools_gen', \Moksafowo\Settings\OptionRegistry::OPTION ), true ), ARRAY_FILTER_USE_KEY );
};

$admins   = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$admin    = (int) ( $admins[0] ?? 0 );
$customer = get_users( array( 'role' => 'customer', 'number' => 1, 'fields' => 'ID' ) );
$customer = (int) ( $customer[0] ?? 0 );

$rest = static function ( string $method, string $page, ?array $body, int $user ) {
	wp_set_current_user( $user );
	$req = new WP_REST_Request( $method, '/' . KitScreen::NS . '/settings/' . $page );
	if ( null !== $body ) {
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
	}
	return rest_do_request( $req );
};

try {
	// 真的請求只有打到設定路由時才登記（KitScreen::register_rest）；CLI 沒有那個網址，先自己登記。
	KitScreen::register();
	// WP-CLI 啟動時可能已經跑過 rest_api_init，再跑一次讓 kit 的路由註冊進去。
	do_action( 'rest_api_init', rest_get_server() );
	wp_set_current_user( $admin );
	$screen = Screen::get( KitScreen::ID );
	$ok( null !== $screen, 'kit 已登記' );

	// 1. 權限。
	$ok( 401 === $rest( 'GET', 'advanced', null, 0 )->get_status(), '未登入讀取 401' );
	$ok( 401 === $rest( 'POST', 'advanced', array( 'changes' => array( $toggle => 'no' ) ), 0 )->get_status(), '未登入存檔 401' );
	$ok( $customer > 0 && 403 === $rest( 'GET', 'advanced', null, $customer )->get_status(), '顧客讀取 403' );
	$ok( 403 === $rest( 'POST', 'advanced', array( 'changes' => array( $toggle => 'no' ) ), $customer )->get_status(), '顧客存檔 403' );
	$ok( 404 === $rest( 'GET', 'nope', null, $admin )->get_status(), '不存在的頁 404' );

	// 2. 讀取：金鑰不帶明文。
	$res  = $rest( 'GET', 'linepay', null, $admin );
	$data = $res->get_data();
	$json = (string) wp_json_encode( $data );
	$sec  = (string) get_option( $secret, '' );
	$ok( 200 === $res->get_status() && isset( $data['fields'][ $secret ] ) && array( 'set' => '' !== $sec ) === $data['fields'][ $secret ]['value'], '讀取 200，金鑰只回 set' );
	$ok( '' === $sec || false === strpos( $json, $sec ), '讀取回應沒有金鑰明文' );

	$fields = $rest( 'GET', 'advanced', null, $admin )->get_data()['fields'];
	$base   = static function ( string $id ) use ( &$fields ): string {
		return (string) ( $fields[ $id ]['base'] ?? '' );
	};
	$writes = array();

	// 3. 竄改：沒登記的欄位、別人的 option、不合規的值、過期版本 → 都不寫。
	$r = $rest( 'POST', 'advanced', array( 'changes' => array( 'moksafowo_nope' => 'x', $toggle => 'no' ) ), $admin );
	$ok( 400 === $r->get_status(), '沒登記的欄位 400' );
	$r = $rest( 'POST', 'advanced', array( 'changes' => array( 'woocommerce_currency' => 'USD' ) ), $admin );
	$ok( 400 === $r->get_status(), '別的外掛的 option 400' );
	$r = $rest( 'POST', 'advanced', array( 'changes' => array( $toggle => array( 'a' => array( 'b' ) ) ) ), $admin );
	$ok( 400 === $r->get_status(), '巢狀值 400' );
	$r    = $rest( 'POST', 'advanced', array( 'changes' => array( $number => '999', $toggle => 'yes' === get_option( $toggle, 'yes' ) ? 'no' : 'yes' ) ), $admin );
	$errs = $r->get_data()['data']['errors'] ?? array();
	$ok( 422 === $r->get_status() && 'out_of_range' === ( $errs[ $number ] ?? '' ) && ! isset( $errs[ $toggle ] ), '超出範圍 422，指出那一欄：' . wp_json_encode( $errs ) );
	$r = $rest( 'POST', 'advanced', array( 'changes' => array( $color => 'red;}' ) ), $admin );
	$ok( 422 === $r->get_status(), '顏色格式不對 422' );
	$r = $rest(
		'POST',
		'advanced',
		array(
			'changes' => array( $number => '12' ),
			'base'    => array( $number => 'stale0000000' ),
		),
		$admin
	);
	$ok( 409 === $r->get_status(), '版本過期 409' );
	$ok( array() === $mowp_writes(), '上面被拒的請求一個 option 都沒寫：' . wp_json_encode( $mowp_writes() ) );

	// 4. 成功：只寫改過的欄位，每欄一次；不觸發 WooCommerce 設定 hook。
	$wc_hooks   = array();
	$writes     = array();
	$new_toggle = 'yes' === get_option( $toggle, 'yes' ) ? 'no' : 'yes';
	$r          = $rest(
		'POST',
		'advanced',
		array(
			'changes' => array(
				$number => '13',
				$toggle => $new_toggle,
				$text   => (string) get_option( $text, '' ),
			),
			'base'    => array(
				$number => $base( $number ),
				$toggle => $base( $toggle ),
				$text   => $base( $text ),
			),
		),
		$admin
	);
	$w          = $mowp_writes();
	$ok( 200 === $r->get_status(), 'REST 存檔 200' );
	$ok( array( $number => 1, $toggle => 1 ) == $w, 'REST：改過的兩欄各寫 1 次、沒改的 0 次：' . wp_json_encode( $w ) );
	$ok( '13' === get_option( $number ) && $new_toggle === get_option( $toggle ), 'REST：值存成字串 13 與 ' . $new_toggle );
	$ok( array() === $wc_hooks, 'REST：沒有觸發 WooCommerce 設定 hook：' . wp_json_encode( $wc_hooks ) );

	// 5. 沒改的舊不合規值不擋存檔。
	update_option( $number, '999' );
	$writes = array();
	$fields = $rest( 'GET', 'advanced', null, $admin )->get_data()['fields'];
	$r      = $rest(
		'POST',
		'advanced',
		array(
			'changes' => array(
				$number => '999',
				$toggle => 'yes' === get_option( $toggle ) ? 'no' : 'yes',
			),
			'base'    => array(
				$number => $base( $number ),
				$toggle => $base( $toggle ),
			),
		),
		$admin
	);
	$ok( 200 === $r->get_status() && '999' === get_option( $number ) && array( $toggle => 1 ) == $mowp_writes(), '舊的不合規值沒改：不擋存檔、原封不動：' . wp_json_encode( $mowp_writes() ) );

	// 6. 金鑰：換掉、加密格式與 autoload 不變、回應沒有明文、清除。
	// 加解密由 LINE Pay 模組啟動時掛上；這個站沒開 LINE Pay 時自己掛，測的是模組開著的情況。
	\Moksafowo\Crypto\Vault::wrap_option( $secret );
	$before_autoload = $backup[ $secret ]['autoload'] ?? null;
	$sfields         = $rest( 'GET', 'linepay', null, $admin )->get_data()['fields'];
	$writes          = array();
	$plain           = 'MowpG3Test' . wp_generate_password( 8, false );
	$r               = $rest(
		'POST',
		'linepay',
		array(
			'changes' => array(
				$secret => array(
					'action' => 'replace',
					'value'  => $plain,
				),
			),
			'base'    => array( $secret => (string) ( $sfields[ $secret ]['base'] ?? '0' ) ),
		),
		$admin
	);
	$raw             = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $secret ), ARRAY_A );
	$ok( 200 === $r->get_status() && array( 'set' => true ) === ( $r->get_data()['saved'][ $secret ] ?? null ), '金鑰換掉 200，回應只說 set' );
	$ok( false === strpos( (string) wp_json_encode( $r->get_data() ), $plain ), '存檔回應沒有金鑰明文' );
	$ok( str_starts_with( (string) $raw['option_value'], 'MOWPv1:' ) && $plain === get_option( $secret ), '資料庫是 MOWPv1 加密格式，讀回是新值' );
	$ok( null === $before_autoload || $before_autoload === $raw['autoload'], 'autoload 不變（' . ( $before_autoload ?? '原本沒有' ) . ' → ' . $raw['autoload'] . '）' );
	$ok( '' !== (string) get_option( $secret . '_rev', '' ), '新增版本 ' . $secret . '_rev' );
	$r = $rest(
		'POST',
		'linepay',
		array(
			'changes' => array( $secret => array( 'action' => 'replace', 'value' => 'x' ) ),
			'base'    => array( $secret => (string) ( $sfields[ $secret ]['base'] ?? '0' ) ),
		),
		$admin
	);
	$ok( 409 === $r->get_status() && array( $secret ) === ( $r->get_data()['data']['secret_changed'] ?? null ) && false === strpos( (string) wp_json_encode( $r->get_data() ), $plain ), '金鑰被別人換過 409 secret_changed，不帶值' );
	$restore();

	// 7. 表單存檔（沒有 JS）：照 WooCommerce 原流程，nonce 是真的。
	if ( ! class_exists( 'WC_Admin_Settings', false ) ) {
		include_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
	}
	WC_Admin_Settings::get_settings_pages();
	$form = static function ( string $section, array $edits ) use ( $screen ) {
		global $current_tab, $current_section;
		$current_tab     = \Moksafowo\Settings\SettingsTab::TAB_ID;
		$current_section = $section;
		$_POST           = array();
		// 瀏覽器會送出的整頁表單：每欄現值，勾選框沒勾就不送，金鑰留空。
		foreach ( Screen::fields( $screen, KitScreen::page_for_section( $section ) ) as $id => $field ) {
			$value = Store::get( $field, $screen );
			if ( 'toggle' === $field['type'] ) {
				if ( 'yes' === $value ) {
					$_POST[ $id ] = '1';
				}
			} elseif ( 'secret' === $field['type'] ) {
				$_POST[ $id ] = '';
			} elseif ( is_array( $value ) ) {
				$_POST[ $id ] = $value;
			} else {
				$_POST[ $id ] = wp_slash( (string) $value );
			}
		}
		foreach ( $edits as $id => $value ) {
			if ( null === $value ) {
				unset( $_POST[ $id ] );
			} else {
				$_POST[ $id ] = $value;
			}
		}
		$_POST['_wpnonce']    = wp_create_nonce( 'woocommerce-settings' );
		$_REQUEST             = $_POST;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$redirect             = null;
		$catch                = static function ( $location ) {
			throw new RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $catch, 1 );
		try {
			WC_Admin_Settings::save();
		} catch ( RuntimeException $e ) {
			$redirect = $e->getMessage();
		}
		remove_filter( 'wp_redirect', $catch, 1 );
		$_POST    = array();
		$_REQUEST = array();
		return $redirect;
	};

	wp_set_current_user( $admin );
	$writes     = array();
	$wc_hooks   = array();
	$new_toggle = 'yes' === get_option( $toggle, 'yes' ) ? null : '1';
	$redirect   = $form( 'advanced', array( $number => '14', $toggle => $new_toggle ) );
	$w          = $mowp_writes();
	$ok( null === $redirect, '表單存檔成功（沒有導回錯誤）' );
	$ok( array( $number => 1, $toggle => 1 ) == $w, '表單：改過的兩欄各寫 1 次、沒改的 0 次：' . wp_json_encode( $w ) );
	$ok( '14' === get_option( $number ), '表單：值存成字串 14' );
	$ok( 1 === ( $wc_hooks[ 'woocommerce_update_options_' . \Moksafowo\Settings\SettingsTab::TAB_ID ] ?? 0 ) && 1 === ( $wc_hooks['woocommerce_settings_saved'] ?? 0 ), '表單：照 WooCommerce 原流程觸發 hook：' . wp_json_encode( $wc_hooks ) );

	$writes   = array();
	$wc_hooks = array();
	$redirect = $form( 'advanced', array( $number => '0', $color => '#12345' ) );
	$ok( null !== $redirect && false !== strpos( (string) $redirect, KitScreen::REFUSED_ARG . '=' ), '表單：不合規就導回並帶被拒欄位' );
	$query = array();
	wp_parse_str( (string) wp_parse_url( (string) $redirect, PHP_URL_QUERY ), $query );
	$ok( array( $number => 'out_of_range', $color => 'bad_format' ) == KitScreen::parse_refused( (string) ( $query[ KitScreen::REFUSED_ARG ] ?? '' ), 'advanced' ), '表單：指出兩個被拒的欄位：' . ( $query[ KitScreen::REFUSED_ARG ] ?? '' ) );
	$ok( array() === $mowp_writes() && ! isset( $wc_hooks['woocommerce_settings_saved'] ), '表單被拒：什麼都沒寫、沒有觸發「已儲存」' );

	$writes   = array();
	$redirect = $form( '', array() );
	$ok( null === $redirect && array() === $mowp_writes(), '總覽原樣送出：沒有寫任何 option' );

	// 金鑰經表單：留空不變、勾移除清空。
	$writes   = array();
	$redirect = $form( 'linepay', array( $secret . '__clear' => '1' ) );
	$ok( null === $redirect && '' === get_option( $secret, 'x' ) && array( $secret => 1, $secret . '_rev' => 1 ) == $mowp_writes(), '表單勾移除：金鑰清空：' . wp_json_encode( $mowp_writes() ) );
} finally {
	$restore();
	wp_set_current_user( 0 );
}

// 還原檢查。
$same = true;
foreach ( $backup as $name => $row ) {
	$now = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
	if ( $now !== $row ) {
		$same = false;
		WP_CLI::log( '  沒還原：' . $name );
	}
}
$ok( $same, '測試動到的 option 都已原樣還原' );

if ( $fail ) {
	WP_CLI::error( "$fail 項失敗" );
}
WP_CLI::success( '全部通過' );
