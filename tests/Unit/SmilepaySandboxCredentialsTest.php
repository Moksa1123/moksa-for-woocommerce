<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Smilepay\Api {
	/** 只給這支測試用的設定值；同名空間內的 get_option 會先於全域被呼叫。 */
	function get_option( $name, $default = false ) {
		return $GLOBALS['moksafowo_test_sp_options'][ $name ] ?? $default;
	}
}

namespace Moksafowo\Modules\SmilepayShipping\Api {
	function get_option( $name, $default = false ) {
		return $GLOBALS['moksafowo_test_sp_options'][ $name ] ?? $default;
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\Smilepay\Api\Helper as PayHelper;
	use Moksafowo\Modules\SmilepayShipping\Api\Helper as ShipHelper;
	use PHPUnit\Framework\TestCase;

	/**
	 * 速買配沒有公開測試帳號：測試模式只讀商家填的測試帳號，沒填就停下，不能退回任何寫死的帳號。
	 */
	final class SmilepaySandboxCredentialsTest extends TestCase {

		protected function setUp(): void {
			$GLOBALS['moksafowo_test_sp_options'] = [];
		}

		private static function set( array $options ): void {
			$GLOBALS['moksafowo_test_sp_options'] = $options;
		}

		public function test_payment_sandbox_without_test_credentials_is_paused(): void {
			self::set(
				[
					'moksafowo_smilepay_sandbox_enabled' => 'yes',
					'moksafowo_smilepay_dcvc'            => 'LIVE-DCVC',
					'moksafowo_smilepay_rvg2c'           => 'LIVE-RVG2C',
					'moksafowo_smilepay_verify_key'      => 'LIVE-KEY',
				]
			);
			$this->assertSame( '', PayHelper::dcvc(), '測試模式不能讀正式帳號' );
			$this->assertSame( '', PayHelper::verify_key() );
			$this->assertFalse( PayHelper::has_credentials() );
			$this->assertTrue( PayHelper::sandbox_missing() );
		}

		public function test_payment_sandbox_reads_test_fields(): void {
			self::set(
				[
					'moksafowo_smilepay_sandbox_enabled'    => 'yes',
					'moksafowo_smilepay_sandbox_dcvc'       => ' T-DCVC ',
					'moksafowo_smilepay_sandbox_rvg2c'      => 'T-RVG2C',
					'moksafowo_smilepay_sandbox_verify_key' => 'T-KEY',
					'moksafowo_smilepay_sandbox_mid'        => 'T-MID',
				]
			);
			$this->assertSame( 'T-DCVC', PayHelper::dcvc() );
			$this->assertSame( 'T-RVG2C', PayHelper::rvg2c() );
			$this->assertSame( 'T-KEY', PayHelper::verify_key() );
			$this->assertSame( 'T-MID', PayHelper::mid() );
			$this->assertTrue( PayHelper::has_credentials() );
			$this->assertFalse( PayHelper::sandbox_missing() );
		}

		public function test_payment_partial_test_fields_still_paused(): void {
			self::set(
				[
					'moksafowo_smilepay_sandbox_enabled' => 'yes',
					'moksafowo_smilepay_sandbox_dcvc'    => 'T-DCVC',
					'moksafowo_smilepay_sandbox_rvg2c'   => 'T-RVG2C',
				]
			);
			$this->assertTrue( PayHelper::sandbox_missing() );
		}

		public function test_payment_live_reads_live_fields_and_is_never_paused(): void {
			self::set(
				[
					'moksafowo_smilepay_sandbox_dcvc' => 'T-DCVC',
					'moksafowo_smilepay_dcvc'         => 'LIVE-DCVC',
				]
			);
			$this->assertSame( 'LIVE-DCVC', PayHelper::dcvc() );
			$this->assertFalse( PayHelper::sandbox_missing(), '正式模式缺帳號照舊由 has_credentials 處理，不顯示測試提示' );
		}

		public function test_shipping_sandbox_without_test_credentials_is_paused(): void {
			self::set(
				[
					'moksafowo_smilepay_shipping_sandbox_enabled' => 'yes',
					'moksafowo_smilepay_shipping_dcvc'            => 'LIVE-DCVC',
					'moksafowo_smilepay_shipping_rvg2c'           => 'LIVE-RVG2C',
					'moksafowo_smilepay_shipping_verify_key'      => 'LIVE-KEY',
				]
			);
			$this->assertSame( '', ShipHelper::dcvc() );
			$this->assertSame( '', ShipHelper::verify_key() );
			$this->assertTrue( ShipHelper::sandbox_missing() );
		}

		public function test_shipping_sandbox_reads_test_fields(): void {
			self::set(
				[
					'moksafowo_smilepay_shipping_sandbox_enabled'    => 'yes',
					'moksafowo_smilepay_shipping_sandbox_dcvc'       => 'T-DCVC',
					'moksafowo_smilepay_shipping_sandbox_rvg2c'      => 'T-RVG2C',
					'moksafowo_smilepay_shipping_sandbox_verify_key' => 'T-KEY',
				]
			);
			$this->assertSame( 'T-DCVC', ShipHelper::dcvc() );
			$this->assertSame( 'T-RVG2C', ShipHelper::rvg2c() );
			$this->assertSame( 'T-KEY', ShipHelper::verify_key() );
			$this->assertFalse( ShipHelper::sandbox_missing() );
		}

		public function test_shipping_live_is_never_paused(): void {
			self::set( [ 'moksafowo_smilepay_shipping_dcvc' => 'LIVE-DCVC' ] );
			$this->assertSame( 'LIVE-DCVC', ShipHelper::dcvc() );
			$this->assertFalse( ShipHelper::sandbox_missing() );
		}

		/** 舊的公開測試帳號不能留在程式裡。 */
		public function test_no_hardcoded_public_test_account(): void {
			$root = dirname( __DIR__, 2 ) . '/src/Modules';
			foreach ( [ 'Smilepay/Api/Helper.php', 'SmilepayShipping/Api/Helper.php' ] as $file ) {
				$src = (string) file_get_contents( $root . '/' . $file );
				$this->assertStringNotContainsString( "'107'", $src, $file );
				$this->assertStringNotContainsString( 'const SANDBOX_', $src, $file );
			}
		}
	}
}
