<?php

declare( strict_types=1 );

namespace Moksafowo\Support;

defined( 'ABSPATH' ) || exit;

/** 自帶翻譯：官方語言包優先，自帶補官方沒翻到的字串（PHP 與 JS 都是）。 */
final class BundledTranslations {

	public const DOMAIN = 'moksa-for-woocommerce';

	private static bool $loading = false;

	public static function init(): void {
		add_filter( 'lang_dir_for_domain', [ self::class, 'lang_dir' ], 10, 3 );
		add_filter( 'override_load_textdomain', [ self::class, 'load_with_fallback' ], 10, 4 );
		add_filter( 'load_script_translation_file', [ self::class, 'script_file' ], 10, 3 );
		add_filter( 'load_script_translations', [ self::class, 'script_with_fallback' ], 10, 4 );
	}

	/** 同網域先載入的優先，所以先載官方、再載自帶。 */
	public static function load_with_fallback( $override, $domain, $mofile, $locale = null ): bool {
		if ( $override || self::$loading || self::DOMAIN !== $domain || ! is_string( $mofile ) ) {
			return (bool) $override;
		}
		$locale  = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$bundled = self::bundled_file( $locale );
		if ( null === $bundled || str_starts_with( wp_normalize_path( $mofile ), wp_normalize_path( self::dir() ) ) ) {
			return false;
		}
		global $wp_textdomain_registry;
		self::$loading = true;
		$official      = load_textdomain( $domain, $mofile, $locale );
		// load_textdomain 會改掉網域的語言資料夾，載完自帶要改回官方的，JS 才會先找官方 .json。
		$official_dir  = $official ? $wp_textdomain_registry->get( $domain, $locale ) : false;
		$own           = load_textdomain( $domain, $bundled, $locale );
		self::$loading = false;
		if ( is_string( $official_dir ) && '' !== $official_dir ) {
			$wp_textdomain_registry->set( $domain, $locale, $official_dir );
		}
		return $official || $own;
	}

	public static function script_with_fallback( $translations, $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $translations ) || ! is_string( $file ) ) {
			return $translations;
		}
		$bundled_file = self::dir() . basename( $file );
		if ( wp_normalize_path( $bundled_file ) === wp_normalize_path( $file ) || ! is_readable( $bundled_file ) ) {
			return $translations;
		}
		$official = json_decode( $translations, true );
		$bundled  = wp_json_file_decode( $bundled_file, [ 'associative' => true ] );
		if ( ! is_array( $official ) ) {
			// 官方檔空的或壞的就整份用自帶的。
			$raw = is_array( $bundled ) ? wp_json_encode( $bundled, JSON_UNESCAPED_UNICODE ) : false;
			return is_string( $raw ) ? $raw : $translations;
		}
		$key    = isset( $official['locale_data'][ $domain ] ) ? $domain : 'messages';
		$theirs = $official['locale_data'][ $key ] ?? null;
		$ours   = is_array( $bundled ) ? ( $bundled['locale_data'][ $domain ] ?? $bundled['locale_data']['messages'] ?? null ) : null;
		if ( ! is_array( $theirs ) || ! is_array( $ours ) ) {
			return $translations;
		}
		$official['locale_data'][ $key ] = $theirs + $ours;
		$merged                          = wp_json_encode( $official, JSON_UNESCAPED_UNICODE );
		return is_string( $merged ) ? $merged : $translations;
	}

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

	/** 找不到官方語言包時才指到外掛的 languages/。 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( self::DOMAIN !== $domain || false !== $path || ! is_string( $locale ) ) {
			return $path;
		}
		return null !== self::bundled_file( $locale ) ? self::dir() : $path;
	}

	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || '' === $file || is_readable( $file ) ) {
			return $file;
		}
		$bundled = self::dir() . basename( $file );
		return is_readable( $bundled ) ? $bundled : $file;
	}
}
