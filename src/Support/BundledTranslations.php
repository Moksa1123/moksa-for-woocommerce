<?php

declare( strict_types=1 );

namespace Moksafowo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 外掛自帶的翻譯（languages/）：官方語言包（wp-content/languages/plugins/）優先，自帶的補官方沒翻到的字串；
 * 沒有官方語言包時整份用自帶的。PHP 字串和 JS 字串（.json）都一樣。
 */
final class BundledTranslations {

	public const DOMAIN = 'moksa-for-woocommerce';

	private static bool $loading = false;

	public static function init(): void {
		add_filter( 'lang_dir_for_domain', [ self::class, 'lang_dir' ], 10, 3 );
		add_filter( 'override_load_textdomain', [ self::class, 'load_with_fallback' ], 10, 4 );
		add_filter( 'load_script_translation_file', [ self::class, 'script_file' ], 10, 3 );
	}

	/**
	 * WordPress 要載入官方語言包時，先照常載入官方的，再載入自帶的。同一個網域有多個檔案時，
	 * 先載入的優先，所以官方有的字串用官方譯文，官方還沒翻的字串由自帶的補上。
	 *
	 * @param bool        $override 其他程式是否已經接手。
	 * @param string      $domain   文字網域。
	 * @param string      $mofile   要載入的檔案。
	 * @param string|null $locale   語系。
	 */
	public static function load_with_fallback( $override, $domain, $mofile, $locale = null ): bool {
		if ( $override || self::$loading || self::DOMAIN !== $domain || ! is_string( $mofile ) ) {
			return (bool) $override;
		}
		$locale  = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$bundled = self::bundled_file( $locale );
		if ( null === $bundled || str_starts_with( wp_normalize_path( $mofile ), wp_normalize_path( self::dir() ) ) ) {
			return false;
		}
		self::$loading = true;
		$official      = load_textdomain( $domain, $mofile, $locale );
		$own           = load_textdomain( $domain, $bundled, $locale );
		self::$loading = false;
		return $official || $own;
	}

	/** 自帶的 .mo 路徑；這個語系沒有自帶翻譯時回傳 null。 */
	private static function bundled_file( string $locale ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $locale ) ) {
			return null;
		}
		$base = self::dir() . self::DOMAIN . '-' . $locale;
		return ( is_readable( $base . '.l10n.php' ) || is_readable( $base . '.mo' ) ) ? $base . '.mo' : null;
	}

	public static function dir(): string {
		return trailingslashit( MOKSAFOWO_PLUGIN_DIR . 'languages' );
	}

	/**
	 * WordPress 找不到官方語言包時（$path 是 false）才指到外掛的 languages/。
	 *
	 * @param string|false $path   WordPress 找到的語言檔資料夾。
	 * @param string       $domain 文字網域。
	 * @param string       $locale 語系。
	 * @return string|false
	 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( self::DOMAIN !== $domain || false !== $path || ! is_string( $locale ) ) {
			return $path;
		}
		return null !== self::bundled_file( $locale ) ? self::dir() : $path;
	}

	/**
	 * JS 翻譯：官方的 .json 讀不到時，改讀外掛 languages/ 裡同名的檔案。
	 *
	 * @param string|false $file   WordPress 要讀的 .json 路徑。
	 * @param string       $handle 腳本 handle。
	 * @param string       $domain 文字網域。
	 * @return string|false
	 */
	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || '' === $file || is_readable( $file ) ) {
			return $file;
		}
		$bundled = self::dir() . basename( $file );
		return is_readable( $bundled ) ? $bundled : $file;
	}
}
