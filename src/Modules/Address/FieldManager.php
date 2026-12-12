<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class FieldManager {

	private const OPTION_LAYOUT = 'moksafowo_tw_address_field_layout';
	/** 只留給遷移讀。 */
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
		// 排序只對古典結帳有效：區塊結帳的 email 在獨立的聯絡資訊步驟，CSS order 搆不到。
		[
			'key'      => 'email',
			'width'    => 100,
			'enabled'  => true,
			'required' => true,
		],
	];

	/** 不經 gettext：get_layout() 可能在 init 之前就被呼叫。 */
	private const FIELD_KEYS = [ 'first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'state', 'city', 'postcode', 'phone', 'email' ];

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

	/** label 不要帶「（選填）」，選填標記交給 WC 自己加。 */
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

			// 上面兩個是設定頁欄位渲染，不能被區塊開關關掉，否則那一區存不回去。
		self::migrate_legacy_toggle();
		if ( self::layout_enabled() ) {
			add_filter( 'woocommerce_default_address_fields', [ __CLASS__, 'apply_to_default_fields' ], 20 );
			add_filter( 'woocommerce_billing_fields', [ __CLASS__, 'apply_to_billing_fields' ], 20 );
			add_filter( 'woocommerce_shipping_fields', [ __CLASS__, 'apply_to_shipping_fields' ], 20 );

			// 區塊結帳不讀 fields filter，要改 WC 的 visibility option 才同步。
			add_filter( 'option_woocommerce_checkout_company_field', [ __CLASS__, 'override_wc_company_visibility' ] );
			add_filter( 'option_woocommerce_checkout_address_2_field', [ __CLASS__, 'override_wc_address_2_visibility' ] );
			add_filter( 'option_woocommerce_checkout_phone_field', [ __CLASS__, 'override_wc_phone_visibility' ] );
		}
	}

	/** 只有一個開關，不要再加第二層：放在別區的開關商家找不到。 */
	public static function layout_enabled(): bool {
		return \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_FIELD_LAYOUT );
	}

	/** 舊勾選搬到區塊開關上，免得從沒用過排序的站突然被套上排序。 */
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

	/** 空字串＝用預設；否則每項 key 是已知欄位且不重複、width 是 50 或 100。 */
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

		$tooltip       = ! empty( $value['desc_tip'] )
			? wc_help_tip( (string) $value['desc_tip'] )
			: '';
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

	/** 區塊結帳不用，它走 CSS order。 */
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

		// 配對只能算畫面上看得到的欄位，被藏的 country 佔位置會讓後面每一格左右錯位。
		if ( TwAddress::hide_country_active() ) {
			$enabled = array_values( array_filter( $enabled, static fn ( array $i ): bool => 'country' !== ( $i['key'] ?? '' ) ) );
		}

		foreach ( $layout as $item ) {
			if ( empty( $item['enabled'] ) ) {
				$key = $prefix . $item['key'];
				unset( $fields[ $key ] );
			}
		}

		$repopulate = self::field_repopulate();
		foreach ( $enabled as $item ) {
			$key = $prefix . $item['key'];
			if ( ! isset( $fields[ $key ] ) && isset( $repopulate[ $item['key'] ] ) ) {
				$fields[ $key ] = $repopulate[ $item['key'] ];
			}
		}

		// 配對只算這張表單裡存在的欄位（運送表單沒有 email）。
		$enabled = array_values(
			array_filter(
				$enabled,
				static fn ( array $i ): bool => isset( $fields[ $prefix . ( $i['key'] ?? '' ) ] )
			)
		);

		// 落單的 50% 撐成整列。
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
			// 這裡的 first/last 只是初始值，欄位事後可能被藏掉，由 moksafowo-tw-field-pairing.js 依實際可見欄位重算。
			$existing[]              = 50 === (int) ( $item['width'] ?? 100 ) ? 'moksafowo-w-50' : 'moksafowo-w-100';
			$fields[ $key ]['class'] = array_values( $existing );
		}

		return $fields;
	}
}
