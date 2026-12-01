<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class FieldManager {

	private const OPTION_LAYOUT = 'moksafowo_tw_address_field_layout';
	/** 舊的第二層開關（已廢除，只留給遷移讀）。 */
	private const LEGACY_TOGGLE = 'moksafowo_tw_address_reorder_fields';

	private const DEFAULT_LAYOUT = [
		[
			'key'      => 'last_name',
			'width'    => 50,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'first_name',
			'width'    => 50,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'company',
			'width'    => 100,
			'enabled'  => false,
			'required' => false,
		],
		[
			'key'      => 'country',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'address_1',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'address_2',
			'width'    => 100,
			'enabled'  => true,
			'required' => false,
		],
		[
			'key'      => 'state',
			'width'    => 50,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'city',
			'width'    => 50,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'postcode',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
		[
			'key'      => 'phone',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
		// Email 只存在於帳單欄位（運送地址沒有 shipping_email）。預設 100 只是保守，
		// 設 50 也可以：apply_layout() 的配對只算該表單存在的欄位，運送那邊不會錯位。
		//
		// ⚠️ 排序只對古典結帳有效。區塊結帳把電子郵件放在獨立的「聯絡資訊」步驟
		// （.wc-block-checkout__contact-fields），它是地址表單的兄弟節點而不是子節點，
		// 所以 block_field_order_css() 的 CSS order 搆不到 —— 那份 $map 刻意不列 email。
		[
			'key'      => 'email',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
	];

	/** 可排版的欄位鍵。驗證用，不經 gettext（get_layout() 可能在 init 之前就被呼叫）。 */
	private const FIELD_KEYS = [ 'first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'state', 'city', 'postcode', 'phone', 'email' ];

	/** 後台欄位管理介面的欄位名稱。要用 gettext，所以不能是常數。 */
	private static function field_labels(): array {
		return [
			'first_name' => __( 'First name', 'moksa-for-woocommerce' ),
			'last_name'  => __( 'Last name', 'moksa-for-woocommerce' ),
			'company'    => __( 'Company', 'moksa-for-woocommerce' ),
			'country'    => __( 'Country / Region', 'moksa-for-woocommerce' ),
			'address_1'  => __( 'Street address', 'moksa-for-woocommerce' ),
			'address_2'  => __( 'Apartment, suite', 'moksa-for-woocommerce' ),
			'state'      => __( 'County / City', 'moksa-for-woocommerce' ),
			'city'       => __( 'Township / District', 'moksa-for-woocommerce' ),
			'postcode'   => __( 'Postcode', 'moksa-for-woocommerce' ),
			'phone'      => __( 'Phone', 'moksa-for-woocommerce' ),
			'email'      => __( 'Email (billing only; a half-width field must sit next to another half-width field; classic checkout only)', 'moksa-for-woocommerce' ),
		];
	}

	/**
	 * WC 設定把欄位藏起來、但商家在這裡打開時補回的欄位定義。
	 * 選填標記交給 WC 自己加，label 不要再帶「（選填）」。
	 */
	private static function field_repopulate(): array {
		return [
			'company'   => [
				'label'        => __( 'Company', 'moksa-for-woocommerce' ),
				'class'        => [ 'form-row-wide' ],
				'autocomplete' => 'organization',
				'required'     => false,
			],
			'address_2' => [
				'label'        => __( 'Apartment, suite, unit, etc.', 'moksa-for-woocommerce' ),
				'class'        => [ 'form-row-wide' ],
				'autocomplete' => 'address-line2',
				'required'     => false,
			],
			'phone'     => [
				'label'        => __( 'Phone', 'moksa-for-woocommerce' ),
				'type'         => 'tel',
				'class'        => [ 'form-row-wide' ],
				'autocomplete' => 'tel',
				'validate'     => [ 'phone' ],
				'required'     => false,
			],
		];
	}

	public static function init(): void {
		add_action( 'woocommerce_admin_field_moksafowo_field_manager', [ __CLASS__, 'render_field' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_pairing_script' ] );

		// 上面兩個 hook 是設定頁的欄位渲染，不能被區塊開關關掉，否則那一區畫不出來也存不回去。
		// 區塊開關只管「有沒有真的套用到結帳欄位」，且關掉時子項一律視為關閉。
		self::migrate_legacy_toggle();
		if ( self::layout_enabled() ) {
			add_filter( 'woocommerce_default_address_fields', [ __CLASS__, 'apply_to_default_fields' ], 20 );
			add_filter( 'woocommerce_billing_fields', [ __CLASS__, 'apply_to_billing_fields' ], 20 );
			add_filter( 'woocommerce_shipping_fields', [ __CLASS__, 'apply_to_shipping_fields' ], 20 );

			// Block 不讀 fields filter，要 override WC core 的 visibility option 才同步。
			add_filter( 'option_woocommerce_checkout_company_field', [ __CLASS__, 'override_wc_company_visibility' ] );
			add_filter( 'option_woocommerce_checkout_address_2_field', [ __CLASS__, 'override_wc_address_2_visibility' ] );
			add_filter( 'option_woocommerce_checkout_phone_field', [ __CLASS__, 'override_wc_phone_visibility' ] );
		}
	}

	/**
	 * 欄位順序與寬度只有一個開關：「台灣欄位順序與寬度」那一區的「啟用這個區塊」。
	 * 不要再加第二層開關：放在別的區塊的開關商家找不到，會以為設定沒生效。
	 */
	public static function layout_enabled(): bool {
		return \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_FIELD_LAYOUT );
	}

	/**
	 * 舊站升級：區塊開關預設是 yes，舊勾選預設是 no。直接廢掉舊勾選的話，
	 * 從沒用過排序的站會突然被套上排序，所以把舊勾選的值搬到區塊開關上，行為不變。
	 */
	private static function migrate_legacy_toggle(): void {
		$legacy = get_option( self::LEGACY_TOGGLE, null );
		if ( null === $legacy ) {
			return;
		}
		update_option(
			\Moksafowo\Settings\AdvancedSections::option( \Moksafowo\Settings\AdvancedSections::TW_FIELD_LAYOUT ),
			'yes' === $legacy ? 'yes' : 'no'
		);
		delete_option( self::LEGACY_TOGGLE );
	}

	public static function override_wc_company_visibility( $value ): string {
		return self::wc_visibility_for( 'company', (string) $value );
	}

	public static function override_wc_address_2_visibility( $value ): string {
		return self::wc_visibility_for( 'address_2', (string) $value );
	}

	public static function override_wc_phone_visibility( $value ): string {
		return self::wc_visibility_for( 'phone', (string) $value );
	}

	private static function wc_visibility_for( string $key, string $original ): string {
		foreach ( self::get_layout() as $item ) {
			if ( $item['key'] !== $key ) {
				continue;
			}
			if ( empty( $item['enabled'] ) ) {
				return 'hidden';
			}
			return ! empty( $item['required'] ) ? 'required' : 'optional';
		}
		return $original;
	}

	/**
	 * 設定頁存檔時檢查改過的版面（存的仍是原本的 JSON 字串）：空字串＝用預設；否則要是欄位清單，
	 * 每項的 key 是已知欄位且不重複、width 是 50 或 100。
	 *
	 * @param mixed $value 清過的值（JSON 字串）。
	 */
	public static function validate_layout( $value ): bool|string {
		if ( ! is_string( $value ) ) {
			return 'bad_format';
		}
		if ( '' === $value ) {
			return true;
		}
		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			return 'bad_format';
		}
		$seen = [];
		foreach ( $decoded as $item ) {
			$key = is_array( $item ) && isset( $item['key'] ) && is_string( $item['key'] ) ? $item['key'] : '';
			if ( ! in_array( $key, self::FIELD_KEYS, true ) || isset( $seen[ $key ] ) ) {
				return 'bad_format';
			}
			if ( isset( $item['width'] ) && ! in_array( $item['width'], [ 50, 100, '50', '100' ], true ) ) {
				return 'bad_format';
			}
			$seen[ $key ] = true;
		}
		return true;
	}

	public static function get_layout(): array {
		$raw = get_option( self::OPTION_LAYOUT, '' );
		if ( empty( $raw ) ) {
			return self::DEFAULT_LAYOUT;
		}
		$decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return self::DEFAULT_LAYOUT;
		}
		$default_required = [];
		foreach ( self::DEFAULT_LAYOUT as $d ) {
			$default_required[ $d['key'] ] = $d['required'];
		}
		$clean = [];
		$seen  = [];
		foreach ( $decoded as $item ) {
			$key = isset( $item['key'] ) ? sanitize_key( (string) $item['key'] ) : '';
			if ( ! in_array( $key, self::FIELD_KEYS, true ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$width        = isset( $item['width'] ) ? (int) $item['width'] : 100;
			$enabled      = ! isset( $item['enabled'] ) || (bool) $item['enabled'];
			$required     = isset( $item['required'] ) ? (bool) $item['required'] : ( $default_required[ $key ] ?? true );
			$clean[]      = [
				'key'      => $key,
				'width'    => 50 === $width ? 50 : 100,
				'enabled'  => $enabled,
				'required' => $required,
			];
		}
		foreach ( self::DEFAULT_LAYOUT as $default_item ) {
			if ( ! isset( $seen[ $default_item['key'] ] ) ) {
				$clean[] = $default_item;
			}
		}
		return empty( $clean ) ? self::DEFAULT_LAYOUT : $clean;
	}

	public static function render_field( array $value ): void {
		$layout = self::get_layout();
		$json   = wp_json_encode( $layout );

		$tooltip = ! empty( $value['desc_tip'] )
			? wc_help_tip( (string) $value['desc_tip'] )
			: '';
		// wc_help_tip() 產生的 span：保留鍵盤可聚焦與提示文字。
		$tooltip_allow = [
			'span' => [
				'class'      => true,
				'tabindex'   => true,
				'aria-label' => true,
				'data-tip'   => true,
			],
		];

		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label><?php echo esc_html( $value['title'] ?? '' ); ?> <?php echo wp_kses( $tooltip, $tooltip_allow ); ?></label>
			</th>
			<td class="forminp">
				<input type="hidden" name="<?php echo esc_attr( self::OPTION_LAYOUT ); ?>" value="<?php echo esc_attr( (string) $json ); ?>" id="moksafowo-tw-field-layout-input" />
				<ul class="moksafowo-tw-field-list" id="moksafowo-tw-field-list">
					<?php
					foreach ( $layout as $item ) :
						$key      = $item['key'];
						$width    = $item['width'];
						$enabled  = ! empty( $item['enabled'] );
						$required = ! empty( $item['required'] );
						$label    = self::field_labels()[ $key ] ?? $key;
						?>
						<li data-key="<?php echo esc_attr( $key ); ?>" class="<?php echo $enabled ? '' : 'is-disabled'; ?>">
							<span class="moksafowo-tw-drag" aria-hidden="true">&#x2630;</span>
							<label class="moksafowo-tw-enable">
								<input type="checkbox" class="moksafowo-tw-enable-checkbox" <?php checked( $enabled ); ?> />
								<span>啟用</span>
							</label>
							<label class="moksafowo-tw-required">
								<input type="checkbox" class="moksafowo-tw-required-checkbox" <?php checked( $required ); ?> />
								<span>必填</span>
							</label>
							<span class="moksafowo-tw-label"><?php echo esc_html( $label ); ?></span>
							<span class="moksafowo-tw-width-options">
								<label>
									<input type="radio" name="moksafowo-tw-w-<?php echo esc_attr( $key ); ?>" value="50" <?php checked( $width, 50 ); ?> /> 50%
								</label>
								<label>
									<input type="radio" name="moksafowo-tw-w-<?php echo esc_attr( $key ); ?>" value="100" <?php checked( $width, 100 ); ?> /> 100%
								</label>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( ! empty( $value['desc'] ) ) : ?>
					<p class="description"><?php echo wp_kses_post( $value['desc'] ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/** 傳統結帳 / 我的帳號地址表單：依可見欄位重算半寬配對。區塊結帳不用（它走 CSS order）。 */
	public static function enqueue_pairing_script(): void {
		if ( ! self::layout_enabled() ) {
			return;
		}
		if ( ! is_checkout() && ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}
		if ( is_checkout() && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', (int) wc_get_page_id( 'checkout' ) ) ) {
			return;
		}
		$path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Address/assets/js/moksafowo-tw-field-pairing.js';
		wp_enqueue_script(
			'moksafowo-tw-field-pairing',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/js/moksafowo-tw-field-pairing.js',
			[ 'jquery' ],
			file_exists( $path ) ? MOKSAFOWO_VERSION . '.' . filemtime( $path ) : MOKSAFOWO_VERSION,
			true
		);
	}

	public static function enqueue_admin_assets( string $hook ): void {
		// 只判斷目前是哪個設定頁，不動任何狀態。
		if ( 'wc-settings' !== Input::get( 'page' ) || 'moksa-for-woocommerce' !== Input::get( 'tab' ) || 'advanced' !== Input::get( 'section' ) ) {
			return;
		}

		wp_enqueue_script(
			'moksafowo-tw-field-manager',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/admin/js/moksafowo-field-manager.js',
			[ 'jquery', 'jquery-ui-sortable' ],
			MOKSAFOWO_VERSION,
			true
		);
		wp_enqueue_style(
			'moksafowo-tw-field-manager',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/admin/css/moksafowo-field-manager.css',
			[],
			MOKSAFOWO_VERSION
		);
	}

	public static function apply_to_default_fields( array $fields ): array {
		return self::apply_layout( $fields, '' );
	}

	public static function apply_to_billing_fields( array $fields ): array {
		return self::apply_layout( $fields, 'billing_' );
	}

	public static function apply_to_shipping_fields( array $fields ): array {
		return self::apply_layout( $fields, 'shipping_' );
	}

	private static function apply_layout( array $fields, string $prefix ): array {
		$layout  = self::get_layout();
		$enabled = array_values( array_filter( $layout, static fn ( array $i ): bool => ! empty( $i['enabled'] ) ) );

		// 半寬配對只能算「畫面上真的看得到」的欄位。「隱藏國家」把 country 藏掉了，
		// 但它在 layout 裡仍是 enabled，若照樣佔一個配對位置，後面每一格的
		// form-row-first / form-row-last 都會錯位：郵遞區號拿到 last 卻排在左邊，
		// 佈景給 last 的左側間距就整個露出來（看起來像那格往右縮了一截）。
		if ( TwAddress::hide_country_active() ) {
			$enabled = array_values( array_filter( $enabled, static fn ( array $i ): bool => 'country' !== ( $i['key'] ?? '' ) ) );
		}

		foreach ( $layout as $item ) {
			if ( empty( $item['enabled'] ) ) {
				$key = $prefix . $item['key'];
				unset( $fields[ $key ] );
			}
		}

		// re-add fields user enabled but WC removed (e.g. company=hidden in WC settings)
		$repopulate = self::field_repopulate();
		foreach ( $enabled as $item ) {
			$key = $prefix . $item['key'];
			if ( ! isset( $fields[ $key ] ) && isset( $repopulate[ $item['key'] ] ) ) {
				$fields[ $key ] = $repopulate[ $item['key'] ];
			}
		}

		// 配對只算「這張表單裡真的存在」的欄位。帳單有 email、運送沒有 shipping_email，
		// 若照 layout 原樣算，email 在運送表單仍佔一格 → 它的搭檔（例如電話）拿到
		// form-row-first 卻沒有 last，跟被藏的 country 是同一種錯位。每張表單各自對齊後，
		// email 設 50% 就安全了：帳單並排、運送落單自動撐滿。
		$enabled = array_values(
			array_filter(
				$enabled,
				static fn ( array $i ): bool => isset( $fields[ $prefix . ( $i['key'] ?? '' ) ] )
			)
		);

		// 半寬配對只在「相鄰兩個 enabled + 50%」成立；落單 50% fallback wide。
		$classes_by_idx = [];
		$total          = count( $enabled );
		$i              = 0;
		while ( $i < $total ) {
			$cur_w  = $enabled[ $i ]['width'];
			$next_w = $enabled[ $i + 1 ]['width'] ?? null;
			if ( 50 === $cur_w && 50 === $next_w ) {
				$classes_by_idx[ $i ]     = 'form-row-first';
				$classes_by_idx[ $i + 1 ] = 'form-row-last';
				$i                       += 2;
				continue;
			}
			$classes_by_idx[ $i ] = 'form-row-wide';
			++$i;
		}

		foreach ( $enabled as $idx => $item ) {
			$key = $prefix . $item['key'];
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$fields[ $key ]['priority'] = ( $idx + 1 ) * 10;
			$fields[ $key ]['required'] = ! empty( $item['required'] );

			$existing = isset( $fields[ $key ]['class'] ) && is_array( $fields[ $key ]['class'] )
				? $fields[ $key ]['class']
				: [];
			$existing = array_diff( $existing, [ 'form-row-first', 'form-row-last', 'form-row-wide', 'moksafowo-w-50', 'moksafowo-w-100' ] );
			if ( isset( $classes_by_idx[ $idx ] ) ) {
				$existing[] = $classes_by_idx[ $idx ];
			}
			// 讓前端知道商家設的寬度。這裡算出的 first/last 只是初始值 —— 欄位會被各種機制
			// 事後藏掉（隱藏國家、超商取貨隱藏帳單地址、WC 自己的設定），PHP 在渲染前
			// 不可能全知道；moksafowo-tw-field-pairing.js 每次 WC 刷新後依「實際看得到的欄位」重算。
			$existing[]              = 50 === (int) ( $item['width'] ?? 100 ) ? 'moksafowo-w-50' : 'moksafowo-w-100';
			$fields[ $key ]['class'] = array_values( $existing );
		}

		return $fields;
	}
}
