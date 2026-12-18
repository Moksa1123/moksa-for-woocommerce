<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Api {
	/** 只給這支測試用的設定值；同名空間內的 get_option 會先於全域被呼叫。 */
	function get_option( $name, $default = false ) {
		return $GLOBALS['moksafowo_test_nwp_options'][ $name ] ?? $default;
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\NewebpayShipping\Api\Helper;
	use Moksafowo\Modules\NewebpayShipping\Api\ShippingRequest;
	use PHPUnit\Framework\TestCase;

	/**
	 * 藍新物流 EncryptData_ 的明文要是 JSON（官方範例 json_encode），query string 會被回 4104。
	 */
	final class NewebpayShippingEncryptTest extends TestCase {

		private const KEY = '12345678901234567890123456789012';
		private const IV  = '1234567890123456';

		protected function setUp(): void {
			$GLOBALS['moksafowo_test_nwp_options'] = array(
				'moksafowo_newebpay_shipping_sandbox_enabled'     => 'yes',
				'moksafowo_newebpay_shipping_sandbox_merchant_id' => 'MS0000000',
				'moksafowo_newebpay_shipping_sandbox_hash_key'    => self::KEY,
				'moksafowo_newebpay_shipping_sandbox_hash_iv'     => self::IV,
			);
		}

		protected function tearDown(): void {
			unset( $GLOBALS['moksafowo_test_nwp_options'] );
		}

		private function decrypt( string $hex ): string {
			return (string) openssl_decrypt( (string) hex2bin( $hex ), 'aes-256-cbc', self::KEY, OPENSSL_RAW_DATA, self::IV );
		}

		public function test_store_map_plaintext_is_json(): void {
			$r = ShippingRequest::open_store_map(
				array(
					'MerchantOrderNo' => 'T123',
					'LgsType'         => 'C2C',
					'ShipType'        => '1',
					'ReturnURL'       => 'https://example.test/?wc-api=x',
				)
			);
			self::assertTrue( $r['ok'] );
			self::assertStringEndsWith( '/API/Logistic/storeMap', $r['api_url'] );
			$form = $r['form_data'];
			self::assertSame( 'MS0000000', $form['UID_'] );
			self::assertSame( '1.0', $form['Version_'] );
			self::assertSame( 'JSON', $form['RespondType_'] );

			$data = json_decode( $this->decrypt( $form['EncryptData_'] ), true );
			self::assertIsArray( $data );
			self::assertSame( 'T123', $data['MerchantOrderNo'] );
			self::assertSame( 'C2C', $data['LgsType'] );
			self::assertSame( 'https://example.test/?wc-api=x', $data['ReturnURL'] );
			self::assertArrayHasKey( 'TimeStamp', $data );

			$hash = strtoupper( hash( 'sha256', 'HashKey=' . self::KEY . '&' . $form['EncryptData_'] . '&HashIV=' . self::IV ) );
			self::assertSame( $hash, $form['HashData_'] );
		}

		public function test_order_number_list_stays_a_json_array(): void {
			$r    = ShippingRequest::print_label( array( 'A1', 'A2' ), 'C2C', '1' );
			$data = json_decode( $this->decrypt( $r['form_data']['EncryptData_'] ), true );
			self::assertSame( array( 'A1', 'A2' ), $data['MerchantOrderNo'] );
		}

		public function test_response_decrypt_reads_json(): void {
			$plain = '{"MerchantOrderNo":"T123","StoreID":"123456"}';
			$hex   = bin2hex( (string) openssl_encrypt( $plain, 'aes-256-cbc', self::KEY, OPENSSL_RAW_DATA, self::IV ) );
			self::assertSame( array( 'MerchantOrderNo' => 'T123', 'StoreID' => '123456' ), Helper::decrypt_trade_info( $hex ) );
		}

		public function test_response_decrypt_strips_32_byte_block_padding(): void {
			$plain  = '{"MerchantOrderNo":"T123","StoreID":"993041"}';
			$pad    = 32 - ( strlen( $plain ) % 32 );
			$padded = $plain . str_repeat( chr( $pad ), $pad );
			self::assertGreaterThan( 16, $pad );
			$hex = bin2hex( (string) openssl_encrypt( $padded, 'aes-256-cbc', self::KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::IV ) );
			self::assertSame( array( 'MerchantOrderNo' => 'T123', 'StoreID' => '993041' ), Helper::decrypt_trade_info( $hex ) );
		}

		public function test_response_decrypt_keeps_text_when_padding_bytes_disagree(): void {
			$plain  = '{"MerchantOrderNo":"T123","StoreID":"993041"}';
			$pad    = 32 - ( strlen( $plain ) % 32 );
			$padded = $plain . str_repeat( 'x', $pad - 1 ) . chr( $pad );
			$hex    = bin2hex( (string) openssl_encrypt( $padded, 'aes-256-cbc', self::KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::IV ) );
			self::assertNull( Helper::decrypt_trade_info( $hex ) );
		}
	}
}
