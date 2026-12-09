<?php
/**
 * 設定頁的金鑰欄位：不把金鑰印進 HTML，改顯示「已設定」＋「更換」；留空存檔＝不變。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce 的 text 欄位會把值原樣印在頁面原始碼裡，所以這裡把 SecretMap 列的金鑰欄位
 * 換成自己的欄位型別（輸出時呼叫 mask()）。存檔由 KitScreen 經 moksa-kit 處理：
 * - 留空 → 不變。
 * - 勾「移除」（<id>__clear）→ 存空字串。
 * - 有填 → 存新值。
 * 下面的 sanitize 篩選留給還經 WC_Admin_Settings::save_fields() 存這些 option 的程式：留空一樣不變。
 */
final class SecretFields {

	public const TYPE = 'moksafowo_secret';

	/** 「清除」勾選框送出的值（跟金鑰欄位同名）。 */
	public const CLEAR = '__moksafowo_clear__';

	public static function boot(): void {
		add_action( 'woocommerce_admin_field_' . self::TYPE, array( self::class, 'render' ) );
		foreach ( SecretMap::OPTIONS as $option ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . $option, array( self::class, 'sanitize' ), 10, 3 );
		}
	}

	/**
	 * 設定陣列裡的金鑰欄位換成本欄位型別（輸出前呼叫）。
	 *
	 * @param array<int,array<string,mixed>> $settings WooCommerce 設定陣列。
	 * @return array<int,array<string,mixed>>
	 */
	public static function mask( array $settings ): array {
		foreach ( $settings as $i => $field ) {
			if ( is_array( $field ) && isset( $field['id'], $field['type'] ) && in_array( $field['type'], array( 'text', 'password' ), true ) && SecretMap::has( (string) $field['id'] ) ) {
				$settings[ $i ]['type'] = self::TYPE;
			}
		}
		return $settings;
	}

	/**
	 * 輸出欄位：有值只顯示「已設定」，不印值。
	 *
	 * @param array<string,mixed> $field 欄位設定。
	 */
	public static function render( array $field ): void {
		$id    = (string) ( $field['id'] ?? '' );
		$title = (string) ( $field['title'] ?? '' );
		$desc  = (string) ( $field['desc'] ?? '' );
		$has   = '' !== (string) get_option( $id, '' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></label></th>
			<td class="forminp forminp-text">
				<?php if ( $has ) : ?>
					<span class="moksafowo-secret-set" style="display:inline-block;margin-right:12px;color:#007017;font-weight:600;">&#10003; <?php esc_html_e( 'Saved', 'moksa-for-woocommerce' ); ?></span>
					<details style="display:inline-block;vertical-align:top;margin-right:12px;">
						<summary style="cursor:pointer;color:#2271b1;"><?php esc_html_e( 'Replace', 'moksa-for-woocommerce' ); ?></summary>
						<input type="password" name="<?php echo esc_attr( $id ); ?>" id="<?php echo esc_attr( $id ); ?>" value="" autocomplete="new-password" class="regular-text" style="margin-top:6px;" placeholder="<?php esc_attr_e( 'Enter the new value', 'moksa-for-woocommerce' ); ?>" />
					</details>
					<?php // <id>__clear：moksa-kit 的 REST 存檔和表單存檔都讀這個名稱。 ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $id . '__clear' ); ?>" value="1" /> <?php esc_html_e( 'Remove', 'moksa-for-woocommerce' ); ?></label>
					<p class="description"><?php esc_html_e( 'For security the saved value is not shown. Leave it as is to keep it.', 'moksa-for-woocommerce' ); ?></p>
				<?php else : ?>
					<input type="password" name="<?php echo esc_attr( $id ); ?>" id="<?php echo esc_attr( $id ); ?>" value="" autocomplete="new-password" class="regular-text" />
					<?php if ( in_array( $id, \Moksafowo\Crypto\Vault::unreadable(), true ) ) : ?>
						<label style="margin-left:12px;"><input type="checkbox" name="<?php echo esc_attr( $id . '__clear' ); ?>" value="1" /> <?php esc_html_e( 'Remove', 'moksa-for-woocommerce' ); ?></label>
						<p class="description" style="color:#b32d2e;"><?php esc_html_e( 'The saved value can no longer be decrypted (the security keys in wp-config.php have changed). Enter it again, or tick Remove to delete it.', 'moksa-for-woocommerce' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( '' !== $desc ) : ?>
					<p class="description"><?php echo wp_kses_post( $desc ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * 存檔：留空不變、勾清除存空字串、有填存新值。WooCommerce 已在呼叫前驗過設定頁 nonce。
	 *
	 * @param mixed               $value     WooCommerce 清過的值。
	 * @param array<string,mixed> $option    欄位設定。
	 * @param mixed               $raw_value 原始輸入。
	 * @return string|null null＝不存（維持原值）。
	 */
	public static function sanitize( $value, $option = array(), $raw_value = null ) {
		if ( self::CLEAR === ( is_string( $raw_value ) ? $raw_value : '' ) ) {
			return '';
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		return '' === $value ? null : $value;
	}
}
