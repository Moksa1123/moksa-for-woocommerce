<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class Ui {

	/** settings-polish.js 寫入，內容是卡片代號的 JSON 陣列。 */
	public const COLLAPSED_COOKIE = 'moksafowo_settings_collapsed';

	/** 保留給既有呼叫端，no-op。 */
	public static function print_styles(): void {
	}

	public static function open_shell(): void {
		self::print_styles();
		echo '<div class="moksafowo-shell">';
	}

	public static function close_shell(): void {
		// WC 的存檔鈕要它自己的 JS 才會啟用；沒開 JS 時改用這顆送出。
		echo '<noscript><p class="submit"><button type="submit" name="save" value="1" class="button button-primary">'
			. esc_html__( 'Save changes', 'moksa-for-woocommerce' )
			. '</button></p></noscript>';
		echo '</div>';
	}

	/** 只在輸出時插入卡片開頭與結尾，頁面一出來就是卡片；插入的欄位沒有 id，WC 儲存會略過。 */
	public static function as_cards( array $settings ): array {
		if ( ! has_action( 'woocommerce_admin_field_moksafowo_card_open', [ __CLASS__, 'render_card_open' ] ) ) {
			add_action( 'woocommerce_admin_field_moksafowo_card_open', [ __CLASS__, 'render_card_open' ] );
			add_action( 'woocommerce_admin_field_moksafowo_card_close', [ __CLASS__, 'render_card_close' ] );
		}
		$out  = [];
		$open = [];
		foreach ( array_values( $settings ) as $field ) {
			$type = $field['type'] ?? '';
			if ( 'title' === $type ) {
				$card   = '' !== (string) ( $field['title'] ?? '' );
				$open[] = $card;
				if ( $card ) {
					$out[] = [
						'type' => 'moksafowo_card_open',
						'key'  => self::card_key( (string) $field['title'] ),
					];
				}
				$out[] = $field;
				continue;
			}
			$out[] = $field;
			if ( 'sectionend' === $type && array_pop( $open ) ) {
				$out[] = [ 'type' => 'moksafowo_card_close' ];
			}
		}
		return $out;
	}

	/** 收合 cookie 只存標題的雜湊，不存整段標題。 */
	private static function card_key( string $title ): string {
		return substr( md5( trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ) ) ), 0, 10 );
	}

	/** 收合過的卡片直接輸出成收合的樣子，不會先展開再收起。 */
	public static function render_card_open( array $field = [] ): void {
		$key       = (string) ( $field['key'] ?? '' );
		$collapsed = '' !== $key && in_array( $key, self::collapsed_keys(), true );
		printf(
			'<div class="moksafowo-section-card%1$s" data-moksafowo-key="%2$s">',
			$collapsed ? ' is-collapsed' : '',
			esc_attr( $key )
		);
	}

	/** @return string[] */
	private static function collapsed_keys(): array {
		static $keys = null;
		if ( null !== $keys ) {
			return $keys;
		}
		$keys = [];
		$raw  = Input::cookie( self::COLLAPSED_COOKIE );
		$list = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( is_array( $list ) ) {
			// 只收卡片代號的格式；只拿來比對，不會輸出。
			foreach ( $list as $item ) {
				if ( is_string( $item ) && 1 === preg_match( '/^[a-f0-9]{10}$/', $item ) ) {
					$keys[] = $item;
				}
			}
		}
		return $keys;
	}

	public static function render_card_close(): void {
		echo '</div>';
	}

	public static function intro( string $title, string $description ): void {
		?>
		<div class="moksafowo-intro">
			<h2><?php echo esc_html( $title ); ?></h2>
			<?php if ( $description !== '' ) : ?>
				<p><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function category_group( string $title, array $cards ): void {
		if ( $cards === [] ) {
			return;
		}
		?>
		<section class="moksafowo-category">
			<h3 class="moksafowo-category__title"><?php echo esc_html( $title ); ?></h3>
			<div class="moksafowo-list">
				<?php
				foreach ( $cards as $card ) {
					self::card( $card );
				}
				?>
			</div>
		</section>
		<?php
	}

	public static function card( array $card ): void {
		$name         = (string) ( $card['name'] ?? '' );
		$tagline      = (string) ( $card['tagline'] ?? '' );
		$methods      = (array) ( $card['methods'] ?? [] );
		$enabled      = (bool) ( $card['enabled'] ?? false );
		$toggle_name  = (string) ( $card['toggle_name'] ?? '' );
		$settings_url = (string) ( $card['settings_url'] ?? '' );
		?>
		<div class="moksafowo-card<?php echo $enabled ? ' is-on' : ''; ?>">
			<div class="moksafowo-card__main">
				<div class="moksafowo-card__head">
					<span class="moksafowo-card__name"><?php echo esc_html( $name ); ?></span>
					<?php if ( $tagline !== '' ) : ?>
						<span class="moksafowo-card__tagline"><?php echo esc_html( $tagline ); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( $methods !== [] ) : ?>
					<div class="moksafowo-card__methods">
						<?php foreach ( $methods as $method ) : ?>
							<span class="moksafowo-chip"><?php echo esc_html( (string) $method ); ?></span>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
			<div class="moksafowo-card__action">
				<?php if ( $enabled && $settings_url !== '' ) : ?>
					<a class="moksafowo-link" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Settings →', 'moksa-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<?php if ( $toggle_name !== '' ) : ?>
					<label class="moksafowo-toggle">
						<input type="checkbox" id="<?php echo esc_attr( $toggle_name ); ?>" name="<?php echo esc_attr( $toggle_name ); ?>" value="yes"<?php checked( $enabled ); ?> />
						<span class="moksafowo-toggle__slider"></span>
					</label>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function subsection_banner( string $name, bool $enabled, string $back_url ): void {
		self::print_styles();
		unset( $back_url );
		?>
		<div class="moksafowo-subsection-banner">
			<div class="moksafowo-subsection-banner__head">
				<h2 class="moksafowo-subsection-banner__title"><?php echo esc_html( $name ); ?></h2>
				<?php if ( $enabled ) : ?>
					<span class="moksafowo-subsection-banner__status is-on">✓ <?php esc_html_e( 'Enabled', 'moksa-for-woocommerce' ); ?></span>
				<?php else : ?>
					<span class="moksafowo-subsection-banner__status is-off">✗ <?php esc_html_e( 'Disabled', 'moksa-for-woocommerce' ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
