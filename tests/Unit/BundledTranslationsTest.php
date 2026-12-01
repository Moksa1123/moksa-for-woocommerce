<?php
/**
 * 自帶翻譯的載入順序：官方語言包優先，沒有才用外掛 languages/。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Support\BundledTranslations;
use PHPUnit\Framework\TestCase;

final class BundledTranslationsTest extends TestCase {

	private static string $root;

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'MOKSAFOWO_PLUGIN_DIR' ) ) {
			self::$root = sys_get_temp_dir() . '/moksafowo-i18n-' . getmypid() . '/';
			define( 'MOKSAFOWO_PLUGIN_DIR', self::$root );
		} else {
			self::$root = MOKSAFOWO_PLUGIN_DIR;
		}
		if ( ! is_dir( self::$root . 'languages' ) ) {
			mkdir( self::$root . 'languages', 0777, true );
		}
		file_put_contents( self::$root . 'languages/moksa-for-woocommerce-zh_TW.mo', 'x' );
		file_put_contents( self::$root . 'languages/moksa-for-woocommerce-zh_TW-abc123.json', '{}' );
	}

	public function test_official_pack_wins(): void {
		$this->assertSame( '/wp/languages/plugins/', BundledTranslations::lang_dir( '/wp/languages/plugins/', 'moksa-for-woocommerce', 'zh_TW' ) );
	}

	public function test_bundled_used_when_no_official_pack(): void {
		$this->assertSame( self::$root . 'languages/', BundledTranslations::lang_dir( false, 'moksa-for-woocommerce', 'zh_TW' ) );
	}

	public function test_no_bundled_file_for_locale_or_other_domain(): void {
		$this->assertFalse( BundledTranslations::lang_dir( false, 'moksa-for-woocommerce', 'ja' ) );
		$this->assertFalse( BundledTranslations::lang_dir( false, 'woocommerce', 'zh_TW' ) );
	}

	public function test_official_pack_loaded_first_then_bundled_fills_gaps(): void {
		$GLOBALS['moksafowo_test_loaded'] = array();
		$registry                         = new class() {
			/** @var array<string,string> */
			public array $paths = array();
			public function set( $domain, $locale, $path ): void {
				$this->paths[ $domain . '|' . $locale ] = $path;
			}
			public function get( $domain, $locale ) {
				return $this->paths[ $domain . '|' . $locale ] ?? false;
			}
		};
		$GLOBALS['wp_textdomain_registry'] = $registry;
		$official                          = '/wp/languages/plugins/moksa-for-woocommerce-zh_TW.mo';
		$this->assertTrue( BundledTranslations::load_with_fallback( false, 'moksa-for-woocommerce', $official, 'zh_TW' ) );
		$this->assertSame(
			array(
				array( 'moksa-for-woocommerce', $official, 'zh_TW' ),
				array( 'moksa-for-woocommerce', self::$root . 'languages/moksa-for-woocommerce-zh_TW.mo', 'zh_TW' ),
			),
			$GLOBALS['moksafowo_test_loaded']
		);
		// 兩份都載完後，網域的語言資料夾要停在官方（JS 翻譯才會先讀官方的 .json），不是最後載入的自帶資料夾。
		$this->assertSame( '/wp/languages/plugins/', $registry->get( 'moksa-for-woocommerce', 'zh_TW' ) );
		unset( $GLOBALS['wp_textdomain_registry'] );
	}

	public function test_script_json_broken_official_uses_bundled(): void {
		$name = 'moksa-for-woocommerce-zh_TW-merge2.json';
		file_put_contents( self::$root . 'languages/' . $name, (string) json_encode( array( 'locale_data' => array( 'messages' => array( 'Pay' => array( '付款（自帶）' ) ) ) ) ) );
		$out = json_decode( (string) BundledTranslations::script_with_fallback( '', '/wp/languages/plugins/' . $name, 'h', 'moksa-for-woocommerce' ), true );
		$this->assertSame( array( '付款（自帶）' ), $out['locale_data']['messages']['Pay'] );
	}

	public function test_script_json_official_wins_bundled_fills(): void {
		$name = 'moksa-for-woocommerce-zh_TW-merge1.json';
		file_put_contents(
			self::$root . 'languages/' . $name,
			(string) json_encode(
				array(
					'locale_data' => array(
						'messages' => array(
							''       => array( 'domain' => 'messages' ),
							'Pay'    => array( '付款（自帶）' ),
							'Cancel' => array( '取消（自帶）' ),
						),
					),
				)
			)
		);
		$official = (string) json_encode(
			array(
				'locale_data' => array(
					'messages' => array(
						''    => array( 'domain' => 'messages' ),
						'Pay' => array( '付款（官方）' ),
					),
				),
			)
		);
		$merged = json_decode( (string) BundledTranslations::script_with_fallback( $official, '/wp/languages/plugins/' . $name, 'h', 'moksa-for-woocommerce' ), true );
		$this->assertSame( array( '付款（官方）' ), $merged['locale_data']['messages']['Pay'] );
		$this->assertSame( array( '取消（自帶）' ), $merged['locale_data']['messages']['Cancel'] );

		// 讀的本來就是自帶檔、別的網域、官方沒有對應的自帶檔：原樣不動。
		$this->assertSame( $official, BundledTranslations::script_with_fallback( $official, self::$root . 'languages/' . $name, 'h', 'moksa-for-woocommerce' ) );
		$this->assertSame( $official, BundledTranslations::script_with_fallback( $official, '/wp/languages/plugins/' . $name, 'h', 'woocommerce' ) );
		$this->assertSame( $official, BundledTranslations::script_with_fallback( $official, '/wp/languages/plugins/none.json', 'h', 'moksa-for-woocommerce' ) );
	}

	public function test_fallback_does_not_step_in_when_not_needed(): void {
		$GLOBALS['moksafowo_test_loaded'] = array();
		// 載入的已經是自帶的檔案。
		$this->assertFalse( BundledTranslations::load_with_fallback( false, 'moksa-for-woocommerce', self::$root . 'languages/moksa-for-woocommerce-zh_TW.mo', 'zh_TW' ) );
		// 別的網域、沒有自帶翻譯的語系、怪的語系字串、別人已經接手。
		$this->assertFalse( BundledTranslations::load_with_fallback( false, 'woocommerce', '/wp/x.mo', 'zh_TW' ) );
		$this->assertFalse( BundledTranslations::load_with_fallback( false, 'moksa-for-woocommerce', '/wp/x.mo', 'ja' ) );
		$this->assertFalse( BundledTranslations::load_with_fallback( false, 'moksa-for-woocommerce', '/wp/x.mo', '../zh_TW' ) );
		$this->assertTrue( BundledTranslations::load_with_fallback( true, 'moksa-for-woocommerce', '/wp/x.mo', 'zh_TW' ) );
		$this->assertSame( array(), $GLOBALS['moksafowo_test_loaded'] );
	}

	public function test_script_json(): void {
		$official_missing = '/nowhere/languages/plugins/moksa-for-woocommerce-zh_TW-abc123.json';
		$this->assertSame(
			self::$root . 'languages/moksa-for-woocommerce-zh_TW-abc123.json',
			BundledTranslations::script_file( $official_missing, 'h', 'moksa-for-woocommerce' )
		);
		// 官方檔讀得到就用官方的。
		$official = self::$root . 'languages/moksa-for-woocommerce-zh_TW.mo';
		$this->assertSame( $official, BundledTranslations::script_file( $official, 'h', 'moksa-for-woocommerce' ) );
		// 別的網域不動。
		$this->assertSame( $official_missing, BundledTranslations::script_file( $official_missing, 'h', 'woocommerce' ) );
	}
}
