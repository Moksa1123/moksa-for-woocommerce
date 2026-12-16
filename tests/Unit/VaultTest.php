<?php
declare( strict_types=1 );

namespace {
	// 最小的 option／filter 環境：get_option 會套 option_{name} filter，跟 WordPress 一樣。
	$GLOBALS['moksafowo_test_options'] = array();
	$GLOBALS['moksafowo_test_filters'] = array();
	$GLOBALS['moksafowo_test_notices'] = array();

	if ( ! defined( 'MOKSAFOWO_VAULT_KEY' ) ) {
		define( 'MOKSAFOWO_VAULT_KEY', 'unit-test-site-key' );
	}
	if ( ! defined( 'WC_LOG_DIR' ) ) {
		define( 'WC_LOG_DIR', __DIR__ . '/no-such-log-dir' );
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
			$GLOBALS['moksafowo_test_filters'][ $hook ][] = array( $callback, $args );
			return true;
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default_value = false ) {
			if ( ! array_key_exists( $name, $GLOBALS['moksafowo_test_options'] ) ) {
				return $default_value;
			}
			$value = $GLOBALS['moksafowo_test_options'][ $name ];
			foreach ( $GLOBALS['moksafowo_test_filters'][ 'option_' . $name ] ?? array() as list( $cb, $args ) ) {
				$value = 2 <= $args ? $cb( $value, $name ) : $cb( $value );
			}
			return $value;
		}
	}
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $name, $value, $autoload = null ) {
			$GLOBALS['moksafowo_test_options'][ $name ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'delete_option' ) ) {
		function delete_option( $name ) {
			unset( $GLOBALS['moksafowo_test_options'][ $name ] );
			return true;
		}
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! function_exists( 'get_transient' ) ) {
		function get_transient( $name ) {
			return $GLOBALS['moksafowo_test_transients'][ $name ] ?? false;
		}
	}
	if ( ! function_exists( 'set_transient' ) ) {
		function set_transient( $name, $value, $expiration = 0 ) {
			$GLOBALS['moksafowo_test_transients'][ $name ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'wp_trigger_error' ) ) {
		function wp_trigger_error( $function_name, $message, $error_level = E_USER_NOTICE ) {
			$GLOBALS['moksafowo_test_notices'][] = (string) $message;
		}
	}
	if ( ! function_exists( 'wp_generate_password' ) ) {
		function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
			return substr( bin2hex( random_bytes( $length ) ), 0, $length );
		}
	}
	if ( ! function_exists( 'wc_string_to_bool' ) ) {
		function wc_string_to_bool( $value ) {
			return is_bool( $value ) ? $value : ( 'yes' === strtolower( (string) $value ) || 1 === $value || 'true' === strtolower( (string) $value ) || '1' === $value );
		}
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Crypto\Vault;
	use Moksafowo\Modules\Payuni\Credentials;
	use Moksafowo\Modules\PayuniShipping\Api\Crypto as ShippingCrypto;
	use PHPUnit\Framework\TestCase;

	/**
	 * 主金鑰變了（換主機、重產 salt）存著的金鑰解不開時：讀到空字串、記進清單、log 不帶密文，
	 * PAYUNi 的通知驗證因為金鑰是空的而拒絕。
	 */
	final class VaultTest extends TestCase {

		private const KEY = 'moksafowo_payuni_payment_hashkey';
		private const IV  = 'moksafowo_payuni_payment_hashiv';

		protected function setUp(): void {
			$GLOBALS['moksafowo_test_options']    = array();
			$GLOBALS['moksafowo_test_notices']    = array();
			$GLOBALS['moksafowo_test_transients'] = array();
			Vault::reset_request_state();
			Vault::wrap_option( self::KEY );
			Vault::wrap_option( self::IV );
		}

		/** 用另一把主金鑰加密的密文（模擬換主機前存的值）。 */
		private static function foreign( string $plaintext ): string {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', hash( 'sha256', 'old-host-key', true ), OPENSSL_RAW_DATA, $iv, $tag );
			return 'MOWPv1:' . base64_encode( $iv . $tag . $ct );
		}

		public function test_readable_value_decrypts(): void {
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = Vault::encrypt( 'plain-key-12345678901234567890ab' );
			self::assertSame( 'plain-key-12345678901234567890ab', get_option( self::KEY ) );
			self::assertSame( array(), Vault::unreadable() );
		}

		public function test_wrong_master_key_reads_empty_and_is_listed(): void {
			$cipher = self::foreign( 'old-secret-0123456789abcdef0123' );
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = $cipher;

			self::assertSame( '', get_option( self::KEY ) );
			self::assertSame( '', get_option( self::KEY ), '同一請求第二次讀也是空字串' );
			self::assertSame( array( self::KEY ), Vault::unreadable() );

			$log = implode( "\n", $GLOBALS['moksafowo_test_notices'] );
			self::assertCount( 1, $GLOBALS['moksafowo_test_notices'], '同一個 option 一個請求只記一次' );
			self::assertStringContainsString( self::KEY, $log );
			self::assertStringNotContainsString( $cipher, $log );
			self::assertStringNotContainsString( 'MOWPv1:', $log );
		}

		public function test_callbacks_registered_without_wrap_option_are_listed_once_read(): void {
			Vault::reset_request_state();
			$cipher = self::foreign( 'old-secret-0123456789abcdef0123' );
			self::assertSame( '', Vault::on_read( $cipher, 'moksafowo_sf_app_secret' ) );
			self::assertSame( array( 'moksafowo_sf_app_secret' ), Vault::unreadable() );
		}

		public function test_sf_secrets_are_encrypted_on_first_save_and_read_back(): void {
			foreach ( \Moksafowo\Modules\Sf\Module::SECRET_OPTIONS as $option ) {
				unset( $GLOBALS['moksafowo_test_filters'][ 'pre_update_option_' . $option ], $GLOBALS['moksafowo_test_filters'][ 'option_' . $option ] );
			}
			\Moksafowo\Modules\Sf\Module::wrap_secrets();
			foreach ( \Moksafowo\Modules\Sf\Module::SECRET_OPTIONS as $option ) {
				$save = $GLOBALS['moksafowo_test_filters'][ 'pre_update_option_' . $option ] ?? array();
				self::assertCount( 1, $save, $option );
				// 登記的是類別名稱字串：Vault 不必先載入，存值時才由 autoload 載入。
				self::assertSame( array( Vault::class, 'on_update' ), $save[0][0] );
				self::assertSame( 3, $save[0][1] );

				$stored = call_user_func( $save[0][0], 'secret-for-' . $option, '', $option );
				self::assertStringStartsWith( 'MOWPv1:', $stored, $option . ' 第一次存值就要加密' );
				self::assertStringNotContainsString( 'secret-for-', $stored );

				$GLOBALS['moksafowo_test_options'][ $option ] = $stored;
				self::assertSame( 'secret-for-' . $option, get_option( $option ) );
			}
		}

		public function test_resaving_clears_the_list(): void {
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = self::foreign( 'old-secret-0123456789abcdef0123' );
			get_option( self::KEY );
			self::assertSame( array( self::KEY ), Vault::unreadable() );

			$stored = Vault::on_update( 'new-secret-0123456789abcdef0123', '', self::KEY );
			self::assertStringStartsWith( 'MOWPv1:', $stored );
			self::assertSame( array(), Vault::unreadable() );
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = $stored;
			self::assertSame( 'new-secret-0123456789abcdef0123', get_option( self::KEY ) );
		}

		public function test_log_once_per_day_across_requests(): void {
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = self::foreign( 'old-secret-0123456789abcdef0123' );
			get_option( self::KEY );
			self::assertCount( 1, $GLOBALS['moksafowo_test_notices'] );

			Vault::reset_request_state(); // 下一個請求：還在清單上、一天內記過，不再記。
			get_option( self::KEY );
			self::assertCount( 1, $GLOBALS['moksafowo_test_notices'] );

			Vault::reset_request_state(); // 過了一天。
			$GLOBALS['moksafowo_test_transients'] = array();
			get_option( self::KEY );
			self::assertCount( 2, $GLOBALS['moksafowo_test_notices'] );
		}

		public function test_saving_empty_removes_unreadable_ciphertext(): void {
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = self::foreign( 'old-secret-0123456789abcdef0123' );
			get_option( self::KEY );
			self::assertSame( array( self::KEY ), Vault::unreadable() );

			Vault::on_update( '', '', self::KEY );
			self::assertArrayNotHasKey( self::KEY, $GLOBALS['moksafowo_test_options'] );
			self::assertSame( array(), Vault::unreadable() );
		}

		public function test_payuni_rejects_notifications_when_key_unreadable(): void {
			$GLOBALS['moksafowo_test_options'][ self::KEY ] = self::foreign( '12345678901234567890123456789012' );
			$GLOBALS['moksafowo_test_options'][ self::IV ]  = self::foreign( '1234567890123456' );

			$GLOBALS['moksafowo_test_options']['moksafowo_payuni_payment_merchant_id'] = 'S01234567';

			self::assertSame( '', Credentials::hashkey() );
			self::assertFalse( Credentials::complete(), '付款方式、物流方式靠它決定要不要顯示' );
			self::assertSame( '', ShippingCrypto::encrypt( array( 'a' => 'b' ) ), '金鑰空時不加密、不丟例外' );
			self::assertSame( array(), ShippingCrypto::decrypt( bin2hex( 'anything:::' . base64_encode( 'tag' ) ) ) );
			$expected = strtoupper( hash( 'sha256', 'encrypted-body' ) );
			self::assertStringStartsWith( 'NO-CREDENTIALS-', ShippingCrypto::hash_info( 'encrypted-body' ) );
			self::assertNotSame( $expected, ShippingCrypto::hash_info( 'encrypted-body' ) );
		}
	}
}
