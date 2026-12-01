<?php
/**
 * 設定頁交給 moksa-kit：有 JS 時經 REST 只存改過的欄位（未存提醒、版本衝突 409）；沒有 JS 時表單照
 * WooCommerce 原本送出，由 SettingsPage::save() 呼叫本類用同一套規則存。
 *
 * 規則（兩條路一樣）：
 *  - 跟現值一樣的欄位當沒改，不驗證，所以舊的不合規值不會擋住存檔。
 *  - 改過的欄位有任何一個不合規，整批不寫，指出是哪些欄位。
 *  - option 名稱和存進資料庫的格式照 WooCommerce 原本的寫法：文字 wc_clean、多行文字
 *    wp_kses_post( trim() )、勾選 yes／no、autoload 跟 WC_Admin_Settings::save_fields() 一樣。
 *  - REST 存檔不觸發 WooCommerce 的設定 hook（woocommerce_update_options_*、woocommerce_settings_saved）；
 *    表單存檔成功時照 WooCommerce 原流程觸發。mowp 需要的副作用都掛在 option 層級的 hook 上。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Settings;

use Moksa\Kit\Admin\Field;
use Moksa\Kit\Admin\Screen;
use Moksa\Kit\Admin\Store;
use Moksa\Kit\Admin\Validator;
use Moksafowo\Http\Input;
use Moksafowo\Modules\Address\FieldManager;
use Moksafowo\Modules\Shipping\Statuses\Registrar;
use Moksafowo\Plugin;

defined( 'ABSPATH' ) || exit;

final class KitScreen {

	public const ID = 'moksafowo';

	public const NS = 'moksa-for-woocommerce/v1';

	public const CAP = 'manage_woocommerce';

	/** 總覽（WC 的空白 section）在 kit 裡的頁名。 */
	public const OVERVIEW = 'overview';

	/** 表單存檔被拒時，導回網址帶的參數（欄位 id:錯誤碼，逗號分隔）。 */
	public const REFUSED_ARG = 'moksafowo_refused';

	/** 存檔元件沒載入、表單沒存時，導回網址帶的參數。 */
	public const UNAVAILABLE_ARG = 'moksafowo_save_unavailable';

	/** 導回網址只接受這些錯誤碼。 */
	public const CODES = array( 'required', 'invalid_choice', 'out_of_range', 'too_long', 'bad_format', 'no_permission', 'unknown_field' );

	/** 版面列、只顯示的列：不是 option，不經 kit 寫。 */
	private const LAYOUT_TYPES = array( 'title', 'sectionend', 'info', 'moksafowo_card_open', 'moksafowo_card_close', 'moksafowo_order_index_status', 'moksafowo_payuni_embed_test' );

	/** WC_Admin_Settings::save_fields() 走 wc_clean() 的型別。 */
	private const CLEAN_TYPES = array( 'text', 'password', 'number', 'email', 'url', 'color', 'tel', 'date', 'datetime', 'datetime-local', 'month', 'time', 'week' );

	/** @var array<string,array<int,array<string,mixed>>> 頁名 => 欄位（同一個請求內）。 */
	private static $fields_cache = array();

	/** 多行文字的長度上限（字元）。 */
	private const TEXTAREA_MAX = 100000;

	/** 單行文字的長度上限（字元）。 */
	private const TEXT_MAX = 10000;

	/** 後台頁面才登記（admin-ajax 不用）。 */
	public static function register_admin(): void {
		if ( wp_doing_ajax() ) {
			return;
		}
		self::register();
	}

	/** REST 只在請求的是本設定頁的路由時登記（Store API 等其他請求不用）。 */
	public static function register_rest(): void {
		if ( ! class_exists( Screen::class ) || null !== Screen::get( self::ID ) ) {
			return;
		}
		$route = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP && isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		if ( '' === $route ) {
			$route = sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) );
		}
		if ( false === strpos( $route, '/' . self::NS . '/settings/' ) ) {
			return;
		}
		self::register();
	}

	/**
	 * 登記設定畫面。後台頁面與 REST 用同一個條件（WooCommerce 的 WC_Settings_Page 檔案讀得到），
	 * 不會發生頁面接手了、REST 卻沒有路由的情況。REST 路由、資產都由 kit 依登記決定。
	 */
	public static function register(): void {
		if ( ! class_exists( Screen::class ) || ! self::load_wc_settings_page() ) {
			return;
		}
		Screen::register(
			array(
				'api'        => 1,
				'id'         => self::ID,
				'prefix'     => 'moksafowo_',
				'rest_ns'    => self::NS,
				'capability' => self::CAP,
				'format'     => 'wc',
				'pages'      => self::pages(),
				'fields'     => array( self::class, 'fields' ),
				'current'    => array( self::class, 'current_page' ),
				'messages'   => self::messages(),
				'store_set'  => array( self::class, 'store_set' ),
			)
		);
		add_filter( 'rest_request_before_callbacks', array( self::class, 'rest_drop_unchanged' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'mark_form' ), 20 );
	}

	/** 設定頁已交給 kit（kit 有載入、已登記）。 */
	public static function ready(): bool {
		return class_exists( Screen::class ) && null !== Screen::get( self::ID );
	}

	/**
	 * SettingsPage 繼承 WC_Settings_Page；WooCommerce 只在設定頁載入這個類別，REST 請求要自己載。
	 */
	private static function load_wc_settings_page(): bool {
		if ( ! defined( 'WC_ABSPATH' ) ) {
			return false;
		}
		$file = WC_ABSPATH . 'includes/admin/settings/class-wc-settings-page.php';
		if ( ! is_readable( $file ) ) {
			return false;
		}
		if ( ! class_exists( '\WC_Settings_Page', false ) ) {
			include_once $file;
		}
		return class_exists( '\WC_Settings_Page', false );
	}

	/**
	 * kit 的頁：總覽、進階、每個模組區段。固定清單，不讀 option。
	 *
	 * @return string[]
	 */
	public static function pages(): array {
		return array_merge( array( self::OVERVIEW ), SettingsPage::kit_sections() );
	}

	/** WC 的 section → kit 的頁名。 */
	public static function page_for_section( string $section ): string {
		return '' === $section ? self::OVERVIEW : $section;
	}

	/** 目前後台畫面是哪一頁；不是本設定頁籤回 ''。 */
	public static function current_page(): string {
		if ( ! is_admin() || 'wc-settings' !== sanitize_key( Input::get( 'page' ) ) || SettingsTab::TAB_ID !== sanitize_key( Input::get( 'tab' ) ) ) {
			return '';
		}
		$page = self::page_for_section( sanitize_key( Input::get( 'section' ) ) );
		return in_array( $page, self::pages(), true ) ? $page : '';
	}

	/**
	 * 一頁的欄位，交給 kit（format=wc）。畫面照舊由 WooCommerce 依原本的設定陣列畫，這裡只轉換。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function fields( string $page ): array {
		// 一次存檔 kit 與本類會問好幾次同一頁；設定陣列在同一個請求裡不會變，建一次就好。
		if ( isset( self::$fields_cache[ $page ] ) ) {
			return self::$fields_cache[ $page ];
		}
		if ( self::OVERVIEW === $page ) {
			$out = self::overview_fields();
		} else {
			$out = array();
			foreach ( SettingsPage::settings_for_section( $page ) as $row ) {
				foreach ( self::convert( is_array( $row ) ? $row : array() ) as $field ) {
					$out[] = $field;
				}
			}
		}
		self::$fields_cache[ $page ] = $out;
		return $out;
	}

	/**
	 * 一列 WooCommerce 設定 → 零到多個 kit 欄位。不認得的型別一律不收（單元測試會擋新型別漏接）。
	 *
	 * @param array<string,mixed> $row WooCommerce 設定列。
	 * @return array<int,array<string,mixed>>
	 */
	public static function convert( array $row ): array {
		$id   = isset( $row['id'] ) ? (string) $row['id'] : '';
		$type = isset( $row['type'] ) ? (string) $row['type'] : 'text';
		if ( '' === $id || in_array( $type, self::LAYOUT_TYPES, true ) || ( isset( $row['is_option'] ) && false === $row['is_option'] ) ) {
			return array();
		}
		if ( 'moksafowo_status_color_grid' === $type ) {
			return self::color_fields();
		}

		$field = array(
			'id'       => $id,
			'title'    => isset( $row['title'] ) ? wp_strip_all_tags( (string) $row['title'] ) : '',
			'default'  => $row['default'] ?? '',
			// WC_Admin_Settings::save_fields() 沒寫 autoload 的欄位一律 autoload。
			'autoload' => isset( $row['autoload'] ) ? (bool) $row['autoload'] : true,
		);

		if ( SecretMap::has( $id ) ) {
			// kit 的 wc 格式把 password 當金鑰（secret）。
			$field['type']     = 'password';
			$field['validate'] = array( self::class, 'validate_secret' );
			return array( $field );
		}

		switch ( $type ) {
			case 'checkbox':
				$field['type'] = 'checkbox';
				break;
			case 'select':
			case 'multiselect':
				$field['type']    = $type;
				$field['options'] = isset( $row['options'] ) && is_array( $row['options'] ) ? self::flat_options( $row['options'] ) : array();
				break;
			case 'textarea':
				$field['type']     = 'moksafowo_textarea';
				$field['sanitize'] = array( self::class, 'clean_textarea' );
				$field['validate'] = array( self::class, 'validate_textarea' );
				break;
			case 'moksafowo_field_manager':
				$field['type']     = 'moksafowo_field_manager';
				$field['sanitize'] = array( self::class, 'clean_text' );
				$field['validate'] = array( FieldManager::class, 'validate_layout' );
				break;
			default:
				if ( ! in_array( $type, self::CLEAN_TYPES, true ) ) {
					return array();
				}
				$field['type']              = 'moksafowo_' . $type;
				$field['sanitize']          = array( self::class, 'clean_text' );
				$field['validate']          = self::validator_for( $type );
				$field['custom_attributes'] = isset( $row['custom_attributes'] ) && is_array( $row['custom_attributes'] ) ? $row['custom_attributes'] : array();
		}
		return array( $field );
	}

	/** 版面列、只顯示的列（測試用來確認其他有 id 的列都有接到）。 */
	public static function is_layout_row( array $row ): bool {
		$type = isset( $row['type'] ) ? (string) $row['type'] : 'text';
		return in_array( $type, self::LAYOUT_TYPES, true ) || ( isset( $row['is_option'] ) && false === $row['is_option'] );
	}

	/**
	 * 選項有群組時攤平成一層（WooCommerce 的 optgroup 寫法）。
	 *
	 * @param array<mixed> $options 原本的選項。
	 * @return array<string,string>
	 */
	private static function flat_options( array $options ): array {
		$out = array();
		foreach ( $options as $key => $label ) {
			if ( is_array( $label ) ) {
				foreach ( $label as $sub_key => $sub_label ) {
					$out[ (string) $sub_key ] = is_scalar( $sub_label ) ? (string) $sub_label : '';
				}
				continue;
			}
			$out[ (string) $key ] = is_scalar( $label ) ? (string) $label : '';
		}
		return $out;
	}

	/** @return callable */
	private static function validator_for( string $type ): callable {
		if ( 'number' === $type ) {
			return array( self::class, 'validate_number' );
		}
		if ( 'email' === $type ) {
			return array( self::class, 'validate_email' );
		}
		return array( self::class, 'validate_text' );
	}

	/**
	 * 總覽：各模組開關。不放卡片的模組不列，所以存檔不會把它關掉。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function overview_fields(): array {
		$out = array();
		foreach ( SettingsPage::overview_module_keys() as $key ) {
			$out[] = array(
				'id'         => sprintf( 'moksafowo_%s_enabled', $key ),
				'type'       => 'checkbox',
				'default'    => 'no',
				// 原本總覽用 update_option() 不帶 autoload。
				'autoload'   => null,
				// 開關模組會多出或少掉設定區段。
				'after_save' => 'reload',
			);
		}
		return $out;
	}

	/**
	 * 狀態顏色表的 18 個 option。原本用 update_option() 不帶 autoload 寫。
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function color_fields(): array {
		$out      = array();
		$defaults = Registrar::color_status_defaults();
		$sides    = array(
			'_bg' => __( 'Background', 'moksa-for-woocommerce' ),
			'_fg' => __( 'Text', 'moksa-for-woocommerce' ),
		);
		foreach ( Registrar::color_status_labels() as $slug => $label ) {
			$key   = 'moksafowo_status_color_' . str_replace( '-', '_', $slug );
			$index = 0;
			foreach ( $sides as $suffix => $side ) {
				$out[] = array(
					'id'       => $key . $suffix,
					'type'     => 'moksafowo_status_color',
					'title'    => $label . ' · ' . $side,
					'default'  => (string) ( $defaults[ $slug ][ $index++ ] ?? '' ),
					'autoload' => null,
					'sanitize' => array( self::class, 'clean_text' ),
					'validate' => array( self::class, 'validate_color' ),
				);
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ 清理與驗證 */

	/**
	 * 跟 WC_Admin_Settings::save_fields() 的預設分支一樣：wc_clean()。
	 *
	 * @param mixed $value 送來的值。
	 * @return mixed
	 */
	public static function clean_text( $value ) {
		return is_scalar( $value ) ? wc_clean( (string) $value ) : $value;
	}

	/**
	 * 跟 WC_Admin_Settings::save_fields() 的 textarea 一樣：wp_kses_post( trim() )。
	 *
	 * @param mixed $value 送來的值。
	 * @return mixed
	 */
	public static function clean_textarea( $value ) {
		return is_scalar( $value ) ? wp_kses_post( trim( (string) $value ) ) : $value;
	}

	/** @param mixed $value 清過的值。 */
	public static function validate_text( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		return mb_strlen( (string) $value, 'UTF-8' ) > self::TEXT_MAX ? 'too_long' : true;
	}

	/** @param mixed $value 清過的值。 */
	public static function validate_textarea( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		return mb_strlen( (string) $value, 'UTF-8' ) > self::TEXTAREA_MAX ? 'too_long' : true;
	}

	/**
	 * 數字：可以留空（存空字串，跟原本一樣）；有填就要是數字，並在 min／max 內。
	 *
	 * @param mixed               $value 清過的值。
	 * @param array<string,mixed> $field kit 正規化後的欄位（min／max 來自 custom_attributes）。
	 */
	public static function validate_number( $value, array $field = array() ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return true;
		}
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			return 'bad_format';
		}
		$min = $field['min'] ?? null;
		$max = $field['max'] ?? null;
		if ( ( is_numeric( $min ) && (float) $value < (float) $min ) || ( is_numeric( $max ) && (float) $value > (float) $max ) ) {
			return 'out_of_range';
		}
		return true;
	}

	/** @param mixed $value 清過的值。 */
	public static function validate_email( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		$value = (string) $value;
		return '' === $value || is_email( $value ) ? true : 'bad_format';
	}

	/**
	 * 顏色：要是 #rgb／#rrggbb。原本空的或不合規的值會被略過不存；現在改成指出這一欄。
	 *
	 * @param mixed $value 清過的值。
	 */
	public static function validate_color( $value ): bool|string {
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return 'required';
		}
		return sanitize_hex_color( (string) $value ) === (string) $value ? true : 'bad_format';
	}

	/**
	 * 金鑰：換成新值時，照存檔的清理（wc_clean）後不能變成空的，不然等於把原本的金鑰清掉。
	 *
	 * @param mixed $value kit 清過的值（array( action, value )）。
	 */
	public static function validate_secret( $value ): bool|string {
		if ( is_array( $value ) && 'replace' === ( $value['action'] ?? '' ) && '' === wc_clean( (string) ( $value['value'] ?? '' ) ) ) {
			return 'bad_format';
		}
		return true;
	}

	/* ------------------------------------------------------------ 寫入 */

	/**
	 * 寫一個 option。金鑰照原本 WooCommerce 存檔的清理（wc_clean）和 autoload（kit 預設會改成不
	 * autoload）；加密由 Crypto\Vault 掛在 pre_update_option 上照舊處理。
	 *
	 * @param array<string,mixed> $field kit 正規化後的欄位。
	 * @param mixed               $value 清過的值（金鑰是要存的字串，清除時是空字串）。
	 */
	public static function store_set( array $field, $value ): void {
		$id = (string) $field['id'];
		if ( 'secret' === $field['type'] ) {
			update_option( $id, wc_clean( (string) $value ), true );
			return;
		}
		if ( null === $field['autoload'] ) {
			update_option( $id, $value );
			return;
		}
		update_option( $id, $value, (bool) $field['autoload'] );
	}

	/* ------------------------------------------------------------ 沒改的欄位 */

	/**
	 * 送來的值是不是現值：原樣相同、送來的值清理後等於現值，或送來的值等於現值清理後的樣子
	 * （表單讀 $_POST 時已先清理過，現值裡有會被清掉的字元時也要認得是沒改）。
	 *
	 * @param array<string,mixed> $field  kit 正規化後的欄位。
	 * @param mixed               $raw    送來的值。
	 * @param array<string,mixed> $screen kit 的登記。
	 */
	public static function unchanged( array $field, $raw, array $screen ): bool {
		$stored = Store::get( $field, $screen );
		if ( Store::hash( $raw ) === Store::hash( $stored ) ) {
			return true;
		}
		$result = Validator::clean( $field, $raw );
		if ( $result['ok'] && Store::hash( $result['value'] ) === Store::hash( $stored ) ) {
			return true;
		}
		$stored_clean = Validator::clean( $field, $stored );
		return $stored_clean['ok'] && Store::hash( $stored_clean['value'] ) === Store::hash( $raw );
	}

	/**
	 * 丟掉跟現值一樣的欄位。金鑰一律算改過；沒權限的留著讓 kit 擋。
	 *
	 * @param string              $page    kit 的頁名。
	 * @param array<string,mixed> $changes id => 送來的值。
	 * @return array<string,mixed>
	 */
	public static function drop_unchanged( string $page, array $changes ): array {
		$screen = Screen::get( self::ID );
		if ( null === $screen ) {
			return $changes;
		}
		$fields = Screen::fields( $screen, $page );
		foreach ( $changes as $id => $raw ) {
			$field = $fields[ (string) $id ] ?? null;
			if ( null === $field || ! Field::writable( $field ) || 'secret' === $field['type'] ) {
				continue;
			}
			if ( current_user_can( '' !== $field['cap'] ? $field['cap'] : $screen['capability'] ) && self::unchanged( $field, $raw, $screen ) ) {
				unset( $changes[ $id ] );
			}
		}
		return $changes;
	}

	/**
	 * REST 存檔前丟掉跟現值一樣的欄位（跟表單同一條規則）。權限、版本、驗證仍由 kit 做。
	 *
	 * @param mixed            $response 目前的回應。
	 * @param array            $handler  路由。
	 * @param \WP_REST_Request $request  請求。
	 * @return mixed
	 */
	public static function rest_drop_unchanged( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || ! current_user_can( self::CAP ) ) {
			return $response;
		}
		if ( 1 !== preg_match( '#^/' . preg_quote( self::NS, '#' ) . '/settings/([a-z0-9_-]+)$#', (string) $request->get_route(), $m ) ) {
			return $response;
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['changes'] ) || ! is_array( $body['changes'] ) ) {
			return $response;
		}
		$kept = self::drop_unchanged( $m[1], $body['changes'] );
		if ( count( $kept ) !== count( $body['changes'] ) ) {
			$body['changes'] = (object) $kept;
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return $response;
	}

	/* ------------------------------------------------------------ 表單存檔（沒有 JS） */

	/**
	 * 表單存檔。WooCommerce 已驗過設定頁 nonce 和 manage_woocommerce。成功就回去讓 WooCommerce
	 * 走完原流程；出錯就導回本頁、列出被拒的欄位，然後結束（什麼都沒寫，也不顯示「已儲存」）。
	 *
	 * @param string              $section WooCommerce 的 section（總覽是空字串）。
	 * @param array<string,mixed> $posted  本頁欄位送來的值（已 unslash、清理）與 <id>__clear。
	 */
	public static function save_form( string $section, array $posted ): void {
		$page   = self::page_for_section( $section );
		$screen = Screen::get( self::ID );
		if ( null === $screen || ! in_array( $page, $screen['pages'], true ) ) {
			return;
		}
		$changes = self::drop_unchanged( $page, self::posted_changes( $page, $posted ) );
		$result  = Screen::save( $screen, $page, $changes, array(), array_keys( $changes ), 'ui' );
		if ( ! is_wp_error( $result ) ) {
			return;
		}

		$data    = (array) $result->get_error_data();
		$refused = array();
		foreach ( (array) ( $data['errors'] ?? array() ) as $id => $code ) {
			$refused[] = sanitize_key( (string) $id ) . ':' . sanitize_key( (string) $code );
		}
		if ( isset( $data['field'] ) ) {
			$code      = 403 === (int) ( $data['status'] ?? 0 ) ? 'no_permission' : 'unknown_field';
			$refused[] = sanitize_key( (string) $data['field'] ) . ':' . $code;
		}
		wp_safe_redirect( self::section_url( $section, array( self::REFUSED_ARG => implode( ',', $refused ) ) ) );
		exit;
	}

	/**
	 * 存檔元件沒載入時：什麼都不寫，導回本頁說明沒有儲存，然後結束。
	 *
	 * @param string $section WooCommerce 的 section（總覽是空字串）。
	 */
	public static function fail_unavailable( string $section ): void {
		wp_safe_redirect( self::section_url( $section, array( self::UNAVAILABLE_ARG => '1' ) ) );
		exit;
	}

	/**
	 * 本設定頁某個 section 的網址。
	 *
	 * @param string               $section WooCommerce 的 section。
	 * @param array<string,string> $args    另外帶的參數。
	 */
	private static function section_url( string $section, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'    => 'wc-settings',
					'tab'     => SettingsTab::TAB_ID,
					'section' => $section,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * 表單送來的值換成 kit 的 changes：沒送的勾選框是 no、沒送的多選是空、金鑰有填才換、勾「移除」才清。
	 *
	 * @param string              $page   kit 的頁名。
	 * @param array<string,mixed> $posted id => 送來的值。
	 * @return array<string,mixed>
	 */
	private static function posted_changes( string $page, array $posted ): array {
		$screen = Screen::get( self::ID );
		if ( null === $screen ) {
			return array();
		}
		$changes = array();
		foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) || ! current_user_can( '' !== $field['cap'] ? $field['cap'] : $screen['capability'] ) ) {
				continue;
			}
			switch ( $field['type'] ) {
				case 'toggle':
					$changes[ $id ] = isset( $posted[ $id ] ) && in_array( $posted[ $id ], array( 'yes', '1' ), true ) ? 'yes' : 'no';
					break;
				case 'multiselect':
					$changes[ $id ] = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? array_values( $posted[ $id ] ) : array();
					break;
				case 'secret':
					if ( ! empty( $posted[ $id . '__clear' ] ) ) {
						$changes[ $id ] = array( 'action' => 'clear' );
					} elseif ( isset( $posted[ $id ] ) && is_string( $posted[ $id ] ) && '' !== trim( $posted[ $id ] ) ) {
						$changes[ $id ] = array(
							'action' => 'replace',
							'value'  => $posted[ $id ],
						);
					}
					break;
				default:
					if ( array_key_exists( $id, $posted ) ) {
						$changes[ $id ] = $posted[ $id ];
					}
			}
		}
		return $changes;
	}

	/**
	 * 本頁可寫的欄位怎麼讀 $_POST（給 SettingsPage::save() 用）：secret、textarea 或 text。
	 *
	 * @return array<string,string> id => 讀法
	 */
	public static function writable_types( string $section ): array {
		$screen = Screen::get( self::ID );
		if ( null === $screen ) {
			return array();
		}
		$page = self::page_for_section( $section );
		$raw  = array();
		foreach ( self::fields( $page ) as $row ) {
			$raw[ (string) $row['id'] ] = (string) ( $row['type'] ?? '' );
		}
		$out = array();
		foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) ) {
				continue;
			}
			if ( 'secret' === $field['type'] ) {
				$out[ $id ] = 'secret';
			} elseif ( 'moksafowo_textarea' === ( $raw[ $id ] ?? '' ) ) {
				$out[ $id ] = 'textarea';
			} else {
				$out[ $id ] = 'text';
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ 被拒的欄位 */

	/**
	 * 上一次表單存檔被拒的欄位（只收本頁登記過的 id 和固定的錯誤碼）。
	 *
	 * @return array<string,string> id => 錯誤碼
	 */
	public static function refused( string $section ): array {
		return self::parse_refused( sanitize_text_field( Input::get( self::REFUSED_ARG ) ), $section );
	}

	/**
	 * 解析被拒欄位參數：只收本頁登記過的 id 和固定的錯誤碼，其他丟掉。
	 *
	 * @param string $raw     參數值（id:錯誤碼，逗號分隔）。
	 * @param string $section WooCommerce 的 section。
	 * @return array<string,string> id => 錯誤碼
	 */
	public static function parse_refused( string $raw, string $section ): array {
		if ( '' === $raw || ! class_exists( Screen::class ) ) {
			return array();
		}
		$screen = Screen::get( self::ID );
		if ( null === $screen ) {
			return array();
		}
		$fields = Screen::fields( $screen, self::page_for_section( $section ) );
		$out    = array();
		foreach ( array_slice( explode( ',', $raw ), 0, 50 ) as $pair ) {
			if ( 1 === preg_match( '/^(moksafowo_[a-z0-9_]+):([a-z_]+)$/', $pair, $m ) && isset( $fields[ $m[1] ] ) && in_array( $m[2], self::CODES, true ) ) {
				$out[ $m[1] ] = $m[2];
			}
		}
		return $out;
	}

	/** 本頁上方列出被拒的欄位，並把那幾欄標紅。 */
	public static function render_refused( string $section ): void {
		if ( '1' === Input::get( self::UNAVAILABLE_ARG ) ) {
			echo '<div class="notice notice-error inline moksafowo-refused"><p>' . esc_html__( 'Nothing was saved: the settings saver did not load. Reload the page and try again; if it keeps happening, reinstall the plugin.', 'moksa-for-woocommerce' ) . '</p></div>';
			return;
		}
		$refused = self::refused( $section );
		if ( array() === $refused ) {
			return;
		}
		$titles   = self::titles( $section );
		$messages = self::error_messages();
		echo '<div class="notice notice-error inline moksafowo-refused"><p>' . esc_html__( 'Nothing was saved. Fix these settings and save again:', 'moksa-for-woocommerce' ) . '</p><ul>';
		foreach ( $refused as $id => $code ) {
			$label = '' !== ( $titles[ $id ] ?? '' ) ? $titles[ $id ] : $id;
			printf(
				'<li><a href="#%1$s">%2$s</a> — %3$s</li>',
				esc_attr( $id ),
				esc_html( $label ),
				esc_html( (string) ( $messages[ $code ] ?? $code ) )
			);
		}
		echo '</ul></div>';

		$selectors = array();
		foreach ( array_keys( $refused ) as $id ) {
			$selectors[] = '#' . $id . ',[name=' . $id . ']';
		}
		echo '<style>' . esc_html( implode( ',', $selectors ) ) . '{outline:2px solid #d63638;outline-offset:2px;}</style>';
	}

	/**
	 * 欄位 id → 畫面上的名稱（錯誤清單用）。
	 *
	 * @return array<string,string>
	 */
	private static function titles( string $section ): array {
		$page = self::page_for_section( $section );
		$out  = array();
		foreach ( self::fields( $page ) as $field ) {
			$out[ (string) $field['id'] ] = (string) ( $field['title'] ?? '' );
		}
		if ( self::OVERVIEW === $page ) {
			foreach ( SettingsPage::overview_module_names() as $key => $name ) {
				$out[ sprintf( 'moksafowo_%s_enabled', $key ) ] = $name;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ 畫面 */

	/**
	 * WooCommerce 的設定表單沒有加屬性的 filter：在本頁籤由 kit 的 JS 之前補上，kit 才接手送出。
	 * 其他頁籤、別的外掛的頁籤不加，照 WooCommerce 原本送出。
	 */
	public static function mark_form(): void {
		if ( '' === self::current_page() || ! wp_script_is( \Moksa\Kit\Admin\Assets::HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_add_inline_script(
			\Moksa\Kit\Admin\Assets::HANDLE,
			'(function(){var f=document.getElementById("mainform");if(f){f.setAttribute("data-moksa-screen",' . wp_json_encode( self::ID ) . ');}}());',
			'before'
		);
	}

	/**
	 * 瀏覽器顯示的句子（kit 不帶可翻譯字串）。key 是 kit 的 JS 讀的那幾個。
	 *
	 * @return array<string,mixed>
	 */
	public static function messages(): array {
		return array(
			'saved'           => __( 'Settings saved.', 'moksa-for-woocommerce' ),
			'saved_reload'    => __( 'Settings saved. Reload the page to see every change.', 'moksa-for-woocommerce' ),
			'reload'          => __( 'Reload', 'moksa-for-woocommerce' ),
			'unsaved_one'     => __( '1 unsaved change', 'moksa-for-woocommerce' ),
			/* translators: %d: number of settings with unsaved changes (two or more). */
			'unsaved_many'    => __( '%d unsaved changes', 'moksa-for-woocommerce' ),
			'invalid'         => __( 'Some values were not accepted. Check the highlighted settings; nothing was saved.', 'moksa-for-woocommerce' ),
			'conflict_title'  => __( 'These settings were changed by someone else', 'moksa-for-woocommerce' ),
			'conflict_desc'   => __( 'They were saved after you opened this page. Nothing has been saved yet.', 'moksa-for-woocommerce' ),
			'theirs'          => __( 'now saved as:', 'moksa-for-woocommerce' ),
			'on'              => __( 'On', 'moksa-for-woocommerce' ),
			'off'             => __( 'Off', 'moksa-for-woocommerce' ),
			'empty'           => __( '(empty)', 'moksa-for-woocommerce' ),
			'secret_changed'  => __( 'replaced by someone else', 'moksa-for-woocommerce' ),
			'use_mine'        => __( 'Keep my changes', 'moksa-for-woocommerce' ),
			'use_theirs'      => __( 'Use the saved values', 'moksa-for-woocommerce' ),
			'cancel'          => __( 'Cancel', 'moksa-for-woocommerce' ),
			'session_expired' => __( 'Your login has expired. Log in again, then save; your changes are still on this page.', 'moksa-for-woocommerce' ),
			'network_error'   => __( 'Could not save. Check your connection and try again.', 'moksa-for-woocommerce' ),
			'retry'           => __( 'Try again', 'moksa-for-woocommerce' ),
			/* translators: %s: time of day the settings were saved, e.g. 12:03. */
			'saved_at'        => __( 'Saved · %s', 'moksa-for-woocommerce' ),
			'loading'         => __( 'Loading…', 'moksa-for-woocommerce' ),
			'load_failed'     => __( 'Could not load this section.', 'moksa-for-woocommerce' ),
			'errors'          => self::error_messages(),
		);
	}

	/**
	 * 錯誤碼 → 句子（REST 與表單存檔共用）。
	 *
	 * @return array<string,string>
	 */
	public static function error_messages(): array {
		return array(
			'required'       => __( 'This setting cannot be empty.', 'moksa-for-woocommerce' ),
			'invalid_choice' => __( 'Choose one of the listed options.', 'moksa-for-woocommerce' ),
			'out_of_range'   => __( 'The value is out of the allowed range.', 'moksa-for-woocommerce' ),
			'too_long'       => __( 'The value is too long.', 'moksa-for-woocommerce' ),
			'bad_format'     => __( 'The value is not in a valid format.', 'moksa-for-woocommerce' ),
			'no_permission'  => __( 'You do not have permission to change this setting.', 'moksa-for-woocommerce' ),
			'unknown_field'  => __( 'This setting cannot be saved here.', 'moksa-for-woocommerce' ),
		);
	}

	private function __construct() {}
}
