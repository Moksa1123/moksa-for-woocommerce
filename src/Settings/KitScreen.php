<?php
/**
 * 設定頁交給 moksa-kit：跟現值一樣的欄位當沒改；改過的有任何不合規整批不寫；REST 存檔不觸發 WC 的設定 hook。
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

	public const OVERVIEW = 'overview';

	/** 欄位 id:錯誤碼，逗號分隔。 */
	public const REFUSED_ARG = 'moksafowo_refused';

	public const UNAVAILABLE_ARG = 'moksafowo_save_unavailable';

	public const CODES = array( 'required', 'invalid_choice', 'out_of_range', 'too_long', 'bad_format', 'no_permission', 'unknown_field' );

	private const LAYOUT_TYPES = array( 'title', 'sectionend', 'info', 'moksafowo_card_open', 'moksafowo_card_close', 'moksafowo_order_index_status', 'moksafowo_payuni_embed_test' );

	private const CLEAN_TYPES = array( 'text', 'password', 'number', 'email', 'url', 'color', 'tel', 'date', 'datetime', 'datetime-local', 'month', 'time', 'week' );

	/** @var array<string,array<int,array<string,mixed>>> */
	private static $fields_cache = array();

	private const TEXTAREA_MAX = 100000;

	private const TEXT_MAX = 10000;

	public static function register_admin(): void {
		if ( wp_doing_ajax() ) {
			return;
		}
		self::register();
	}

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

	/** 後台與 REST 用同一個條件登記，不會頁面接手了 REST 卻沒有路由。 */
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

	public static function ready(): bool {
		return class_exists( Screen::class ) && null !== Screen::get( self::ID );
	}

	/** WooCommerce 只在設定頁載入 WC_Settings_Page，REST 請求要自己載。 */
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

	/** @return string[] */
	public static function pages(): array {
		return array_merge( array( self::OVERVIEW ), SettingsPage::kit_sections() );
	}

	public static function page_for_section( string $section ): string {
		return '' === $section ? self::OVERVIEW : $section;
	}

	public static function current_page(): string {
		if ( ! is_admin() || 'wc-settings' !== sanitize_key( Input::get( 'page' ) ) || SettingsTab::TAB_ID !== sanitize_key( Input::get( 'tab' ) ) ) {
			return '';
		}
		$page = self::page_for_section( sanitize_key( Input::get( 'section' ) ) );
		return in_array( $page, self::pages(), true ) ? $page : '';
	}

	/** @return array<int,array<string,mixed>> */
	public static function fields( string $page ): array {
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

	/** 不認得的型別一律不收（單元測試會擋新型別漏接）。 */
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
			'autoload' => isset( $row['autoload'] ) ? (bool) $row['autoload'] : true,
		);

		if ( SecretMap::has( $id ) ) {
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

	public static function is_layout_row( array $row ): bool {
		$type = isset( $row['type'] ) ? (string) $row['type'] : 'text';
		return in_array( $type, self::LAYOUT_TYPES, true ) || ( isset( $row['is_option'] ) && false === $row['is_option'] );
	}

	/** @return array<string,string> */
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

	/** 不放卡片的模組不列，存檔才不會把它關掉。 */
	private static function overview_fields(): array {
		$out = array();
		foreach ( SettingsPage::overview_module_keys() as $key ) {
			$out[] = array(
				'id'         => sprintf( 'moksafowo_%s_enabled', $key ),
				'type'       => 'checkbox',
				'default'    => 'no',
				'autoload'   => null,
				'after_save' => 'reload',
			);
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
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

	public static function clean_text( $value ) {
		return is_scalar( $value ) ? wc_clean( (string) $value ) : $value;
	}

	public static function clean_textarea( $value ) {
		return is_scalar( $value ) ? wp_kses_post( trim( (string) $value ) ) : $value;
	}

	public static function validate_text( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		return mb_strlen( (string) $value, 'UTF-8' ) > self::TEXT_MAX ? 'too_long' : true;
	}

	public static function validate_textarea( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		return mb_strlen( (string) $value, 'UTF-8' ) > self::TEXTAREA_MAX ? 'too_long' : true;
	}

	/** min／max 來自 custom_attributes。 */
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

	public static function validate_email( $value ): bool|string {
		if ( ! is_scalar( $value ) ) {
			return 'bad_format';
		}
		$value = (string) $value;
		return '' === $value || is_email( $value ) ? true : 'bad_format';
	}

	public static function validate_color( $value ): bool|string {
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return 'required';
		}
		return sanitize_hex_color( (string) $value ) === (string) $value ? true : 'bad_format';
	}

	/** 清理後變成空的等於把原本的金鑰清掉，要擋。 */
	public static function validate_secret( $value ): bool|string {
		if ( is_array( $value ) && 'replace' === ( $value['action'] ?? '' ) && '' === wc_clean( (string) ( $value['value'] ?? '' ) ) ) {
			return 'bad_format';
		}
		return true;
	}

	/** 金鑰照 WC 原本的清理和 autoload；加密由 Crypto\Vault 在 pre_update_option 處理。 */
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

	/** 表單送回來的是畫面上的樣子：多選照選項的順序、沒有已下架的選項；欄位排版沒存過時是預設排版。 */
	private static function as_shown( array $field, $stored ) {
		if ( 'multiselect' === $field['type'] ) {
			$picked = is_array( $stored ) ? array_map( 'strval', array_filter( $stored, 'is_scalar' ) ) : array();
			return array_values( array_intersect( array_map( 'strval', array_keys( Validator::options( $field ) ) ), $picked ) );
		}
		return FieldManager::OPTION_LAYOUT === $field['id'] ? (string) wp_json_encode( FieldManager::get_layout() ) : $stored;
	}

	/** 表單讀 $_POST 時已先清理過，所以清理前後任一邊等於現值都算沒改。 */
	public static function unchanged( array $field, $raw, array $screen ): bool {
		$stored = Store::get( $field, $screen );
		if ( Store::hash( $raw ) === Store::hash( self::as_shown( $field, $stored ) ) ) {
			return true;
		}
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

	/** 金鑰一律算改過；沒權限的留著讓 kit 擋。 */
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

	/** WooCommerce 已驗過 nonce 和權限；出錯就導回本頁列出被拒的欄位並結束，不顯示「已儲存」。 */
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

	public static function fail_unavailable( string $section ): void {
		wp_safe_redirect( self::section_url( $section, array( self::UNAVAILABLE_ARG => '1' ) ) );
		exit;
	}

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

	/** 沒送的勾選框是 no、沒送的多選是空、金鑰有填才換、勾「移除」才清。 */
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

	/** @return array<string,string> id => 讀法 */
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

	/** @return array<string,string> id => 錯誤碼 */
	public static function refused( string $section ): array {
		return self::parse_refused( sanitize_text_field( Input::get( self::REFUSED_ARG ) ), $section );
	}

	/** 只收本頁登記過的 id 和固定的錯誤碼。 */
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

	/** @return array<string,string> */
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

	/** WC 設定表單沒有加屬性的 filter，要在 kit 的 JS 之前補上，kit 才接手送出。 */
	public static function mark_form(): void {
		if ( '' === self::current_page() || ! wp_script_is( \Moksa\Kit\Admin\Assets::HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_add_inline_script(
			\Moksa\Kit\Admin\Assets::HANDLE,
			'(function(){var f=document.getElementById("mainform");if(f){f.setAttribute("data-moksa-screen",' . wp_json_encode( self::ID ) . ');}}());',
			'before'
		);
		wp_add_inline_script( \Moksa\Kit\Admin\Assets::HANDLE, self::after_save_script(), 'after' );
	}

	/**
	 * kit 存檔不換頁，下面兩件事 WooCommerce 原本靠換頁完成，這裡補上：
	 * - WooCommerce 按下儲存就把按鈕加上 is-busy（轉圈動畫），存完要拿掉。
	 * - 金鑰欄位存好後 kit 會清空輸入框；改成跟重新載入後一樣，顯示「已設定」，輸入框收進「更換」。
	 */
	private static function after_save_script(): string {
		$labels = wp_json_encode(
			array(
				'saved'   => __( 'Saved', 'moksa-for-woocommerce' ),
				'replace' => __( 'Replace', 'moksa-for-woocommerce' ),
			)
		);
		return '(function(){var f=document.getElementById("mainform");if(!f||!window.MutationObserver){return;}'
			. 'var L=' . $labels . ',filled=[],was=false;'
			. 'function secrets(){return Array.prototype.slice.call(f.querySelectorAll("input[type=password]")).filter(function(el){return!el.closest("details");});}'
			. 'function mark(el){var td=el.parentNode;var ok=document.createElement("span");ok.className="moksafowo-secret-set";ok.style.cssText="display:inline-block;margin-right:12px;color:#007017;font-weight:600;";ok.textContent="✓ "+L.saved;'
			. 'var d=document.createElement("details");d.style.cssText="display:inline-block;vertical-align:top;margin-right:12px;";var s=document.createElement("summary");s.style.cssText="cursor:pointer;color:#2271b1;";s.textContent=L.replace;d.appendChild(s);'
			. 'td.insertBefore(ok,el);td.insertBefore(d,el);el.style.marginTop="6px";d.appendChild(el);}'
			. 'new MutationObserver(function(){var now=f.classList.contains("moksa-is-saving");'
			. 'if(now&&!was){filled=secrets().filter(function(el){return""!==el.value;});}'
			. 'if(!now&&was){Array.prototype.forEach.call(f.querySelectorAll(".woocommerce-save-button.is-busy"),function(b){b.classList.remove("is-busy");});'
			. 'filled.forEach(function(el){if(""===el.value){mark(el);}});filled=[];}'
			. 'was=now;}).observe(f,{attributes:true,attributeFilter:["class"]});}());';
	}

	/** kit 不帶可翻譯字串，句子由這裡給。 */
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

	/** @return array<string,string> */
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
