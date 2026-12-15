<?php
/**
 * 金鑰欄位不把值印進 HTML，改顯示「已設定」；留空存檔＝不變。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/** WC 的 text 欄位會把值印在原始碼裡，所以換成自己的欄位型別。 */
final class SecretFields {

	public const TYPE = 'moksafowo_secret';

	public const CLEAR = '__moksafowo_clear__';

	/**
	 * 掛在 WC 存設定時每個欄位都會跑的 woocommerce_admin_settings_sanitize_option：
	 * 只有存設定的請求才會載入這個類別，不必在每個請求替每個金鑰各掛一個 filter。
	 *
	 * @param mixed $value     消毒後的值。
	 * @param mixed $option    欄位設定。
	 * @param mixed $raw_value 送出的原始值。
	 * @return mixed
	 */
	public static function sanitize_any( $value, $option = array(), $raw_value = null ) {
		$id = is_array( $option ) ? (string) ( $option['id'] ?? '' ) : '';
		if ( '' === $id || ! SecretMap::has( $id ) ) {
			return $value;
		}
		return self::sanitize( $value, $option, $raw_value );
	}

	public static function mask( array $settings ): array {
		foreach ( $settings as $i => $field ) {
			if ( is_array( $field ) && isset( $field['id'], $field['type'] ) && in_array( $field['type'], array( 'text', 'password' ), true ) && SecretMap::has( (string) $field['id'] ) ) {
				$settings[ $i ]['type'] = self::TYPE;
			}
		}
		return $settings;
	}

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

	/** @return string|null null＝不存（維持原值）。 */
	public static function sanitize( $value, $option = array(), $raw_value = null ) {
		if ( self::CLEAR === ( is_string( $raw_value ) ? $raw_value : '' ) ) {
			return '';
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		return '' === $value ? null : $value;
	}
}
