<?php
/**
 * 整合測試（測試站 wp eval-file -）：設定頁交給 moksa-kit 之後，存進資料庫的格式不變。
 *
 * 只讀，不寫任何 option：
 * A. 每一頁每一列有 id 的設定，不是版面列就一定接到 kit，而且是 kit 可寫的型別（沒有漏存的欄位）。
 * B. 原值 → kit 清理 → 原值逐字相同（現值合規的欄位）；不合規的舊值列出來（存檔時不擋，沒改就不驗）。
 *    多選欄位沒存過時讀到空字串，清理後是空清單，兩者都是「沒選」；另外用假的存值（不選、選一個、全選、倒過來）各測一次。
 * C. 把整頁現值原樣送出，drop_unchanged 之後一欄都不剩（表單存檔不會重寫沒改的欄位）。
 * D. 多行文字：表單讀法加上 kit 清理，跟 WooCommerce 的 wp_kses_post( trim() ) 逐字相同。
 * E. 數字清空存空字串、金鑰欄位全部是 secret、顏色 18 欄、總覽只列有卡片的模組。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksa\Kit\Admin\Field;
use Moksa\Kit\Admin\Screen;
use Moksa\Kit\Admin\Store;
use Moksa\Kit\Admin\Validator;
use Moksafowo\Settings\KitScreen;
use Moksafowo\Settings\SecretMap;
use Moksafowo\Settings\SettingsPage;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
KitScreen::register();
$screen = Screen::get( KitScreen::ID );
$ok( null !== $screen, 'kit 已登記 moksafowo' );
if ( null === $screen ) {
	WP_CLI::error( '中止' );
}

$types       = array();
$secrets     = array();
$invalid_old = array();
$pages       = KitScreen::pages();

foreach ( $pages as $page ) {
	// A. 沒有漏接的設定列。
	if ( KitScreen::OVERVIEW !== $page ) {
		$missing = array();
		foreach ( SettingsPage::settings_for_section( $page ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || KitScreen::is_layout_row( $row ) ) {
				continue;
			}
			$converted = KitScreen::convert( $row );
			if ( array() === $converted ) {
				$missing[] = $row['id'] . '(' . ( $row['type'] ?? 'text' ) . ')';
				continue;
			}
			foreach ( $converted as $raw ) {
				$f = Field::normalize( $raw, 'wc' );
				if ( null === $f || ! Field::writable( $f ) ) {
					$missing[] = $raw['id'] . '→' . ( $f['type'] ?? 'null' );
				}
			}
		}
		$ok( array() === $missing, "[$page] 每個設定列都接到 kit" . ( $missing ? '：' . implode( ', ', $missing ) : '' ) );
	}

	$fields  = Screen::fields( $screen, $page );
	$changes = array();
	$bad_rt  = array();
	foreach ( $fields as $id => $field ) {
		if ( ! Field::writable( $field ) ) {
			continue;
		}
		$types[ $field['type'] ] = ( $types[ $field['type'] ] ?? 0 ) + 1;
		if ( 'secret' === $field['type'] ) {
			$secrets[] = $id;
			continue;
		}
		$stored = Store::get( $field, $screen );
		// B. 原值 → kit 清理 → 原值。
		$result = Validator::clean( $field, $stored );
		if ( ! $result['ok'] ) {
			$invalid_old[] = "$page/$id:" . $result['code'];
		} elseif ( 'multiselect' === $field['type'] && '' === $stored ) {
			if ( array() !== $result['value'] ) {
				$bad_rt[] = $id;
			}
		} elseif ( Store::hash( $result['value'] ) !== Store::hash( $stored ) ) {
			$bad_rt[] = $id;
		}
		$changes[ $id ] = $stored;
	}
	$ok( array() === $bad_rt, "[$page] 原值經 kit 清理後逐字相同" . ( $bad_rt ? '：' . implode( ', ', $bad_rt ) : '' ) );

	// C. 現值原樣送出 → 全部當沒改。
	$left = KitScreen::drop_unchanged( $page, $changes );
	$ok( array() === $left, "[$page] 現值原樣送出時沒有欄位要寫（" . count( $changes ) . ' 欄）' . ( $left ? '：' . implode( ', ', array_keys( $left ) ) : '' ) );
}

// B2. 多選欄位存過值的樣子：不靠這個站剛好存了什麼，用 pre_option 假裝存過，不寫資料庫。
$multi     = 0;
$multi_bad = array();
foreach ( $pages as $page ) {
	foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
		if ( 'multiselect' !== $field['type'] ) {
			continue;
		}
		++$multi;
		$all = array_map( 'strval', array_keys( (array) $field['options'] ) );
		foreach ( array( array(), array_slice( $all, 0, 1 ), $all, array_reverse( $all ) ) as $n => $value ) {
			$fake = static fn() => $value;
			add_filter( 'pre_option_' . $id, $fake );
			$stored = Store::get( $field, $screen );
			$result = Validator::clean( $field, $stored );
			$left   = KitScreen::drop_unchanged( $page, array( $id => $stored ) );
			remove_filter( 'pre_option_' . $id, $fake );
			if ( $stored !== $value || ! $result['ok'] || Store::hash( $result['value'] ) !== Store::hash( $value ) || array() !== $left ) {
				$multi_bad[] = "$id#$n";
			}
		}
	}
}
$ok( $multi > 0 && array() === $multi_bad, "多選欄位存過的值清理後逐字相同、原樣送出不重寫（{$multi} 欄 × 4 種）" . ( $multi_bad ? '：' . implode( ', ', $multi_bad ) : '' ) );

// B3. 存過的多選有已下架的選項、順序也不同：表單送回來的是照選項順序、沒有下架選項的樣子，要當沒改；真的改了要寫。
$shown_bad = array();
$shown_n   = 0;
foreach ( $pages as $page ) {
	foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
		$all = array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) );
		if ( 'multiselect' !== $field['type'] || count( $all ) < 2 ) {
			continue;
		}
		++$shown_n;
		$fake = static fn() => array_merge( array( 'gone_option' ), array_reverse( $all ) );
		add_filter( 'pre_option_' . $id, $fake );
		$same = KitScreen::drop_unchanged( $page, array( $id => $all ) );
		$less = KitScreen::drop_unchanged( $page, array( $id => array_slice( $all, 1 ) ) );
		$none = KitScreen::drop_unchanged( $page, array( $id => array() ) );
		remove_filter( 'pre_option_' . $id, $fake );
		if ( array() !== $same || array() === $less || array() === $none ) {
			$shown_bad[] = $id;
		}
	}
}
$ok( $shown_n > 0 && array() === $shown_bad, "多選有下架選項、順序不同：沒改不寫，改了要寫（{$shown_n} 欄）" . ( $shown_bad ? '：' . implode( ', ', $shown_bad ) : '' ) );

// B4. 欄位排版沒存過：表單送回來的是預設排版，要當沒改；改過寬度要寫。
$layout_id = 'moksafowo_tw_address_field_layout';
$fake      = static fn() => '';
add_filter( 'pre_option_' . $layout_id, $fake );
$layout = \Moksafowo\Modules\Address\FieldManager::get_layout();
$same   = KitScreen::drop_unchanged( 'advanced', array( $layout_id => (string) wp_json_encode( $layout ) ) );
$layout[0]['width'] = 50 === (int) $layout[0]['width'] ? 100 : 50;
$edit   = KitScreen::drop_unchanged( 'advanced', array( $layout_id => (string) wp_json_encode( $layout ) ) );
remove_filter( 'pre_option_' . $layout_id, $fake );
$ok( array() === $same && 1 === count( $edit ), '欄位排版沒存過：送回預設排版不寫，改了寬度要寫' );

WP_CLI::log( '型別統計：' . wp_json_encode( $types ) );
if ( $invalid_old ) {
	WP_CLI::log( '現存不合規的舊值（不擋存檔，只列出）：' . implode( ', ', $invalid_old ) );
}

// D. 多行文字的清理跟 WooCommerce 一樣。
$samples = array(
	"  第一行\r\n第二行<b>粗</b><script>x</script>  ",
	"\n\n<p class=\"a\">段落</p>\n",
	'a < b & c > d',
	"<a href=\"https://example.com\" onclick=\"x\">連結</a>\t",
	'',
);
$text_ok = true;
foreach ( $samples as $s ) {
	$wc   = wp_kses_post( trim( $s ) );
	$form = trim( wp_kses_post( $s ) );
	$kit  = KitScreen::clean_textarea( $form );
	if ( $kit !== $wc ) {
		$text_ok = false;
		WP_CLI::log( '  不同：' . wp_json_encode( array( $s, $wc, $kit ) ) );
	}
}
$ok( $text_ok, '多行文字：表單讀法＋kit 清理 = wp_kses_post( trim() )' );

// E. 其他。
$ok( '' === KitScreen::clean_text( '' ) && true === KitScreen::validate_number( '' ), '數字清空存空字串' );
$ok( 'out_of_range' === KitScreen::validate_number( '-1', array( 'min' => 0 ) ) && 'bad_format' === KitScreen::validate_number( 'abc' ), '數字範圍與格式' );
$ok( '1.50' === KitScreen::clean_text( ' 1.50 ' ), '數字照輸入存（不轉成 1.5）' );

$expected_secrets = array();
foreach ( $pages as $page ) {
	foreach ( SettingsPage::settings_for_section( KitScreen::OVERVIEW === $page ? '__none__' : $page ) as $row ) {
		if ( is_array( $row ) && isset( $row['id'] ) && SecretMap::has( (string) $row['id'] ) ) {
			$expected_secrets[] = (string) $row['id'];
		}
	}
}
$expected_secrets = array_values( array_unique( $expected_secrets ) );
sort( $expected_secrets );
$found = array_values( array_unique( $secrets ) );
sort( $found );
$ok( $expected_secrets === $found, '設定頁上的金鑰欄位全部是 secret（' . count( $found ) . ' 個 option）' );
// 不在設定頁上的金鑰：速買配那項是 filter 名稱；TapPay 兩項是舊版存過、現在用查單確認而不再填的；
// site_secret 是外掛自己產生的。多一個或少一個都要回來看是不是漏接。
$not_on_page = array_values( array_diff( SecretMap::OPTIONS, $found ) );
$expected    = array(
	'moksafowo_smilepay_mtmk_send_verify_key',
	'moksafowo_tappay_notify_secret',
	'moksafowo_tappay_sandbox_notify_secret',
	'moksafowo_site_secret',
);
$ok( $expected === $not_on_page, '其他金鑰都在設定頁上（例外：' . implode( ', ', $not_on_page ) . '）' );

$adv    = Screen::fields( $screen, 'advanced' );
$colors = array_filter( array_keys( $adv ), static fn( $id ) => str_starts_with( $id, 'moksafowo_status_color_' ) );
$ok( 18 === count( $colors ), '狀態顏色 18 欄' );
$ok( 'bad_format' === KitScreen::validate_color( '#zzz' ) && 'required' === KitScreen::validate_color( '' ) && true === KitScreen::validate_color( '#1e40af' ), '顏色驗證' );

$ov = array_keys( Screen::fields( $screen, KitScreen::OVERVIEW ) );
$ok( ! in_array( 'moksafowo_order_lookup_enabled', $ov, true ) && count( $ov ) === count( SettingsPage::overview_module_keys() ), '總覽只列有卡片的模組（' . count( $ov ) . ' 個）' );

$ok( true === \Moksafowo\Modules\Address\FieldManager::validate_layout( '' ) && 'bad_format' === \Moksafowo\Modules\Address\FieldManager::validate_layout( '[{"key":"evil"}]' ) && true === \Moksafowo\Modules\Address\FieldManager::validate_layout( '[{"key":"first_name","width":50,"enabled":true,"required":true}]' ), '欄位版面驗證' );

// 下拉選單的預設值（沒寫就是空字串）要在選項裡：option 還沒存過時，畫面選到的就是 kit 的初始值，
// 有 JS 的存檔才不會漏存畫面上看到的值。
$select_bad = array();
foreach ( $pages as $page ) {
	foreach ( KitScreen::fields( $page ) as $raw ) {
		if ( 'select' !== ( $raw['type'] ?? '' ) ) {
			continue;
		}
		$default = (string) ( $raw['default'] ?? '' );
		if ( ! array_key_exists( $default, (array) $raw['options'] ) ) {
			$select_bad[] = "$page/{$raw['id']}=" . ( '' === $default ? '(空)' : $default );
		}
	}
}
$ok( array() === $select_bad, '下拉選單的預設值都在選項裡' . ( $select_bad ? '：' . implode( ', ', $select_bad ) : '' ) );

// 金鑰：換成清理後是空的值要擋（不然等於清掉原本的金鑰）。
$ok(
	'bad_format' === KitScreen::validate_secret( array( 'action' => 'replace', 'value' => '<x>' ) )
	&& true === KitScreen::validate_secret( array( 'action' => 'replace', 'value' => 'Ab12' ) )
	&& true === KitScreen::validate_secret( array( 'action' => 'clear' ) ),
	'金鑰換成清理後為空的值會被擋'
);

// 現值有會被清掉的字元：表單送來的是清理後的樣子，要認得是沒改。
$text_field = null;
$normalized = Screen::fields( $screen, 'advanced' );
foreach ( KitScreen::fields( 'advanced' ) as $raw_field ) {
	if ( 'moksafowo_text' === ( $raw_field['type'] ?? '' ) && isset( $normalized[ $raw_field['id'] ] ) ) {
		$text_field = $normalized[ $raw_field['id'] ];
		break;
	}
}
$ok( null !== $text_field, '進階頁有文字欄可測' );
if ( null !== $text_field ) {
	$fake          = $text_field;
	$fake['id']    = 'moksafowo_kit_test_nonexistent';
	$fake['default'] = 'Hello <b>x</b>%41';
	$ok( KitScreen::unchanged( $fake, sanitize_text_field( 'Hello <b>x</b>%41' ), $screen ), '現值清理後跟送來的一樣：算沒改' );
	$ok( ! KitScreen::unchanged( $fake, 'Hello y', $screen ), '真的改了：算改過' );
}

// 被拒欄位參數：只收登記過的 id 和固定錯誤碼。
$refused = KitScreen::parse_refused( 'moksafowo_ecpay_sandbox_merchant_id:required,moksafowo_nope:required,moksafowo_ecpay_sandbox_enabled:made_up,evil,moksafowo_points_x:required', 'ecpay' );
$ok( array( 'moksafowo_ecpay_sandbox_merchant_id' => 'required' ) === $refused, '被拒參數只收登記欄位與固定錯誤碼：' . wp_json_encode( $refused ) );
$ok( array() === KitScreen::parse_refused( 'moksafowo_ecpay_sandbox_merchant_id:required', 'advanced' ), '被拒參數不收別頁的欄位' );

if ( $fail ) {
	WP_CLI::error( "$fail 項失敗" );
}
WP_CLI::success( '全部通過' );
