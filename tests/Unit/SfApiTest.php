<?php
declare( strict_types=1 );

namespace {
	if ( ! function_exists( 'map_deep' ) ) {
		function map_deep( $value, $callback ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $k => $v ) {
					$value[ $k ] = map_deep( $v, $callback );
				}
				return $value;
			}
			return call_user_func( $callback, $value );
		}
	}
	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $str ) {
			return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $str ) ) );
		}
	}
	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( $url, $protocols = null ) {
			return (string) $url;
		}
	}
	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) {
			return parse_url( $url, $component );
		}
	}
	if ( ! function_exists( 'wp_generate_uuid4' ) ) {
		function wp_generate_uuid4() {
			return 'uuid-' . bin2hex( random_bytes( 4 ) );
		}
	}
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\Sf\Api\Address;
	use Moksafowo\Modules\Sf\Api\Client;
	use Moksafowo\Modules\Sf\Api\Credentials;
	use Moksafowo\Modules\Sf\Api\Crypto;
	use Moksafowo\Modules\Sf\Api\Payloads;
	use Moksafowo\Modules\Sf\Api\Result;
	use Moksafowo\Modules\Sf\Api\RouteCodes;
	use PHPUnit\Framework\TestCase;

	/**
	 * 順豐 IUOP API 層。加密對照值是用另一套已對過官方範例的實作，以合成金鑰算出來的（不含任何真實金鑰）。
	 */
	final class SfApiTest extends TestCase {

		private const AES_KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';
		private const APP_KEY = 'testAppKey123';
		private const PLAIN   = '{"customerCode":"X","中文":"順豐","n":1}';
		private const CIPHER  = 'vyx3HuuV3UaeH6CffeASr7+MKykulJoqZ7LjHZCUFUNCuHUV0Id1zIlAsbxL9eUA+toNOOhUx6ddSe/7INLuS6OcC00YL5OeUBfF/5xjoXXngemglEZqid4R46xS+0Th';

		public function test_encrypt_matches_reference(): void {
			$this->assertSame( self::CIPHER, Crypto::encrypt( self::PLAIN, self::AES_KEY, self::APP_KEY, 'ABCDEFGHIJKLMNOP' ) );
		}

		public function test_decrypt_reference_and_round_trip(): void {
			$this->assertSame( self::PLAIN, Crypto::decrypt( self::CIPHER, self::AES_KEY, self::APP_KEY ) );
			$enc = Crypto::encrypt( 'hello 世界', self::AES_KEY, self::APP_KEY );
			$this->assertSame( 0, strlen( (string) base64_decode( $enc, true ) ) % 32 );
			$this->assertSame( 'hello 世界', Crypto::decrypt( $enc, self::AES_KEY, self::APP_KEY ) );
		}

		public function test_decrypt_rejects_other_app_key(): void {
			$this->expectException( \RuntimeException::class );
			Crypto::decrypt( self::CIPHER, self::AES_KEY, 'otherKey' );
		}

		public function test_decrypt_rejects_garbage(): void {
			$this->expectException( \RuntimeException::class );
			Crypto::decrypt( 'not-base64!!', self::AES_KEY, self::APP_KEY );
		}

		public function test_aes_key_format(): void {
			$this->assertTrue( Crypto::is_valid_aes_key( self::AES_KEY ) );
			$this->assertFalse( Crypto::is_valid_aes_key( substr( self::AES_KEY, 0, 42 ) ) );
			$this->assertFalse( Crypto::is_valid_aes_key( '' ) );
		}

		public function test_signatures_match_reference(): void {
			$this->assertSame( 'fb6bf9b1e9160f8ce21f5bbeb075ccfd9b04f97768f4eb33867c85e356249a6e', Crypto::signature( 'tok', '1700000000000', 'nonce-1', self::CIPHER ) );
			$this->assertSame( 'R4HArnIwqfjyvDwnFkRJwg==', Crypto::push_sign( '[{"a":1}]', 'k1' ) );
		}

		/** @dataProvider addresses */
		public function test_address_split( string $address, ?array $expected ): void {
			$this->assertSame( $expected, Address::split( $address ) );
		}

		public static function addresses(): array {
			return [
				'normal'         => [ '106臺北市大安區復興南路一段1號', [ 'city' => '臺北市', 'district' => '大安區', 'rest' => '復興南路一段1號' ] ],
				'taiwan prefix'  => [ '台灣 台中市西屯區台灣大道', [ 'city' => '台中市', 'district' => '西屯區', 'rest' => '台灣大道' ] ],
				'pingzhen'       => [ '桃園市平鎮區中豐路', [ 'city' => '桃園市', 'district' => '平鎮區', 'rest' => '中豐路' ] ],
				'qianzhen'       => [ '高雄市前鎮區中山二路', [ 'city' => '高雄市', 'district' => '前鎮區', 'rest' => '中山二路' ] ],
				'xinshi'         => [ '臺南市新市區中興街', [ 'city' => '臺南市', 'district' => '新市區', 'rest' => '中興街' ] ],
				'county city'    => [ '新竹縣竹北市區運路', [ 'city' => '新竹縣', 'district' => '竹北市', 'rest' => '區運路' ] ],
				'missing region' => [ '復興南路一段1號', null ],
			];
		}

		public function test_customer_order_no(): void {
			$this->assertSame( 'W1234-' . strtoupper( base_convert( '1700000000000', 10, 36 ) ), Payloads::customer_order_no( '#1234', 1700000000000 ) );
			$this->assertLessThanOrEqual( 64, strlen( Payloads::customer_order_no( str_repeat( 'A', 100 ), 1700000000000 ) ) );
		}

		private function create_input( array $over = [] ): array {
			return array_merge(
				[
					'customer_order_no' => 'W1-ABC',
					'order_number'      => '1',
					'customer_code'     => 'CUST',
					'monthly_card'      => '1234567890',
					'product_code'      => 'INT0005',
					'goods_name'        => '商品',
					'sender'            => [
						'name'     => '王小明',
						'company'  => '',
						'phone'    => '04-2222-3333',
						'postcode' => '403',
						'address'  => '臺中市西區民權路1號',
					],
					'receiver'          => [
						'name'     => '李小華',
						'phone'    => '+886 912-345-678',
						'postcode' => '10617',
						'address'  => '臺北市大安區羅斯福路四段1號',
					],
				],
				$over
			);
		}

		public function test_create_payload_basics(): void {
			$body = Payloads::create( $this->create_input() );
			$this->assertSame( 'W1-ABC', $body['customerOrderNo'] );
			$this->assertSame( '1', $body['customerOrderNoTwo'] );
			$this->assertSame( 'INT0005', $body['interProductCode'] );
			$this->assertSame( 1, $body['parcelQuantity'] );
			$this->assertSame( 2, $body['senderInfo']['cargoType'] );
			$this->assertSame( '王小明', $body['senderInfo']['company'], 'company falls back to the sender name' );
			$this->assertSame( '0422223333', $body['senderInfo']['telNo'] );
			$this->assertSame( '0912345678', $body['receiverInfo']['phoneNo'] );
			$this->assertSame( '106', $body['receiverInfo']['postCode'] );
			$this->assertSame( '大安區', $body['receiverInfo']['regionSecond'] );
			$this->assertArrayNotHasKey( 'cargoType', $body['receiverInfo'] );
			$this->assertArrayNotHasKey( 'addServiceInfoList', $body );
			$this->assertSame( 1, $body['parcelInfoList'][0]['amount'] );
		}

		public function test_create_payload_cod_and_insurance(): void {
			$body = Payloads::create( $this->create_input( [ 'cod' => 1500, 'insured' => 3000 ] ) );
			$this->assertSame(
				[
					[ 'serviceCode' => 'IN01', 'value' => '1500', 'valueOne' => '1234567890' ],
					[ 'serviceCode' => 'IN02', 'value' => '3000' ],
				],
				$body['addServiceInfoList']
			);
			$this->assertSame( 3000, $body['parcelInfoList'][0]['amount'] );
		}

		public function test_create_payload_rejects_bad_address(): void {
			$input                        = $this->create_input();
			$input['receiver']['address'] = '羅斯福路四段1號';
			$this->expectException( \InvalidArgumentException::class );
			Payloads::create( $input );
		}

		public function test_route_codes(): void {
			$this->assertSame( RouteCodes::DELIVERED, RouteCodes::status( 80 ) );
			$this->assertSame( RouteCodes::PICKED_UP, RouteCodes::status( '50' ) );
			$this->assertSame( RouteCodes::RETURNING, RouteCodes::status( '99', '4' ) );
			$this->assertSame( RouteCodes::IN_TRANSIT, RouteCodes::status( '99', 45 ) );
			$this->assertSame( RouteCodes::UNKNOWN, RouteCodes::status( '99' ) );
			$this->assertSame( RouteCodes::UNKNOWN, RouteCodes::status( '12345' ) );
			$this->assertSame( RouteCodes::HISTORY, RouteCodes::status( 8000 ) );
		}

		/**
		 * 假順豐：回 token、解開請求、照腳本回應。
		 *
		 * @param array<int,callable> $script 每次 dispatch 的回應產生器（收到解密後的報文）。
		 */
		private function client( array &$calls, array $script, array &$store ): Client {
			$creds = new Credentials( false, self::APP_KEY, 'secret', self::AES_KEY );
			$i     = 0;
			return new Client(
				$creds,
				function ( string $method, string $url, array $headers, string $body ) use ( &$calls, $script, &$i ): array {
					$calls[] = [ $method, $url, $headers ];
					if ( str_contains( $url, '/openapi/api/token' ) ) {
						return [ 'status' => 200, 'body' => json_encode( [ 'apiResultCode' => 0, 'apiResultData' => [ 'accessToken' => 'T' . count( $calls ), 'expireIn' => 7200 ] ] ) ];
					}
					$this->assertSame( Crypto::signature( $headers['token'], $headers['timestamp'], $headers['nonce'], $body ), $headers['signature'] );
					$plain = json_decode( Crypto::decrypt( $body, self::AES_KEY, self::APP_KEY ), true );
					$step  = $script[ $i++ ] ?? null;
					$this->assertNotNull( $step, 'unexpected extra call' );
					return $step( $plain, $headers );
				},
				function ( string $key ) use ( &$store ) {
					return $store[ $key ] ?? false;
				},
				function ( string $key, string $token, int $ttl ) use ( &$store ): void {
					$store[ $key ] = $token;
				},
				function ( string $key ) use ( &$store ): void {
					unset( $store[ $key ] );
				},
				static fn(): int => 1700000000000
			);
		}

		private static function ok_body( array $biz ): array {
			return [ 'status' => 200, 'body' => json_encode( [ 'apiResultCode' => 0, 'apiResultData' => Crypto::encrypt( (string) json_encode( $biz ), self::AES_KEY, self::APP_KEY ) ] ) ];
		}

		public function test_client_success_and_token_cache(): void {
			$calls  = [];
			$store  = [];
			$client = $this->client(
				$calls,
				[
					fn( array $p ) => self::ok_body( [ 'success' => true, 'data' => [ 'sfWaybillNo' => 'SF1', 'echo' => $p['x'] ] ] ),
					fn( array $p ) => self::ok_body( [ 'success' => true, 'data' => [ 'sfWaybillNo' => 'SF2' ] ] ),
				],
				$store
			);
			$r = $client->dispatch( 'IUOP_CREATE_ORDER', [ 'x' => '<b>y</b>' ] );
			$this->assertTrue( $r->is_ok() );
			$this->assertSame( 'SF1', $r->data_array()['sfWaybillNo'] );
			$client->dispatch( 'IUOP_QUERY_ORDER', [] );
			$this->assertCount( 3, $calls, 'token fetched once, then two dispatches' );
			$this->assertSame( 'IUOP_QUERY_ORDER', $calls[2][2]['msgType'] );
		}

		public function test_client_business_rejection(): void {
			$calls  = [];
			$store  = [];
			$client = $this->client( $calls, [ fn() => self::ok_body( [ 'success' => false, 'code' => '124011', 'msg' => '寄件方公司名必填' ] ) ], $store );
			$r      = $client->dispatch( 'IUOP_CREATE_ORDER', [] );
			$this->assertSame( Result::REJECTED, $r->state );
			$this->assertSame( '124011', $r->code );
			$this->assertSame( '寄件方公司名必填', $r->message );
		}

		public function test_client_outer_codes(): void {
			$calls  = [];
			$store  = [];
			$outer  = static fn( $code, $msg ) => static fn() => [ 'status' => 200, 'body' => json_encode( [ 'apiResultCode' => $code, 'apiErrorMsg' => $msg ] ) ];
			$client = $this->client( $calls, [ $outer( '504', 'busy' ), $outer( 502, 'bad param' ), static fn() => [ 'status' => 502, 'body' => '' ], static fn() => [ 'status' => 200, 'body' => 'oops' ] ], $store );
			$this->assertSame( Result::UNSURE, $client->dispatch( 'A', [] )->state );
			$this->assertSame( Result::REFUSED, $client->dispatch( 'A', [] )->state );
			$this->assertSame( Result::UNSURE, $client->dispatch( 'A', [] )->state );
			$this->assertSame( Result::UNSURE, $client->dispatch( 'A', [] )->state );
		}

		public function test_client_retries_once_on_token_invalid(): void {
			$calls  = [];
			$store  = [];
			$client = $this->client(
				$calls,
				[
					static fn() => [ 'status' => 200, 'body' => json_encode( [ 'apiResultCode' => '500', 'apiErrorMsg' => 'token invalid' ] ) ],
					fn() => self::ok_body( [ 'success' => true, 'data' => null ] ),
				],
				$store
			);
			$this->assertTrue( $client->dispatch( 'A', [] )->is_ok() );
			$tokens = array_filter( $calls, static fn( $c ) => str_contains( $c[1], '/token' ) );
			$this->assertCount( 2, $tokens );
		}

		/** 只有順豐網域帶非標準埠才放行該埠；其他主機、標準埠一律回 0。 */
		public function test_sf_extra_port_only_for_sf_domains(): void {
			$this->assertSame( 9000, Client::sf_extra_port( 'http://iuop-uat.sit.sf-express.com:9000/x.pdf' ) );
			$this->assertSame( 8443, Client::sf_extra_port( 'https://api.sf.global:8443/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'https://api-ifsp.sf.global/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'http://sf-express.com:80/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'http://evil-sf-express.com:9000/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'http://sf-express.com.evil.test:9000/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'http://127.0.0.1:9000/a' ) );
			$this->assertSame( 0, Client::sf_extra_port( 'not a url' ) );
		}

		/** 別的系統用同一組 appKey 換了 token：重換一次再送；第二次還是失效就停，不再重試。 */
		public function test_client_token_replaced_twice_stops_after_one_retry(): void {
			$calls   = [];
			$store   = [];
			$invalid = static fn() => [ 'status' => 200, 'body' => json_encode( [ 'apiResultCode' => '500', 'apiErrorMsg' => 'token invalid' ] ) ];
			$client  = $this->client( $calls, [ $invalid, $invalid ], $store );
			$result  = $client->dispatch( 'A', [] );
			$this->assertSame( Result::UNSURE, $result->state );
			$tokens   = array_filter( $calls, static fn( $c ) => str_contains( $c[1], '/token' ) );
			$dispatch = array_filter( $calls, static fn( $c ) => str_contains( $c[1], '/dispatch' ) );
			$this->assertCount( 2, $tokens, '只重換一次 token' );
			$this->assertCount( 2, $dispatch, '只重送一次' );
			$sent = array_values( array_map( static fn( $c ) => $c[2]['token'], $dispatch ) );
			$this->assertNotSame( $sent[0], $sent[1], '重送用的是新 token' );
		}

		public function test_client_transport_failure_is_unsure(): void {
			$store  = [ ( new Client( new Credentials( false, self::APP_KEY, 's', self::AES_KEY ) ) )->token_cache_key() => 'cached' ];
			$client = new Client(
				new Credentials( false, self::APP_KEY, 's', self::AES_KEY ),
				static function () {
					throw new \RuntimeException( 'timeout' );
				},
				static fn( string $k ) => $store[ $k ] ?? false,
				static function () {},
				static function () {}
			);
			$this->assertSame( Result::UNSURE, $client->dispatch( 'A', [] )->state );
		}

		public function test_client_refuses_incomplete_credentials(): void {
			$client = new Client( new Credentials( false, '', '', '' ), static function () {
				throw new \LogicException( 'must not be called' );
			} );
			$this->assertSame( Result::REFUSED, $client->dispatch( 'A', [] )->state );
		}

		public function test_download_pdf_checks_magic_bytes(): void {
			$creds  = new Credentials( true, self::APP_KEY, 's', self::AES_KEY );
			$client = new Client(
				$creds,
				static fn( string $m, string $url ) => str_contains( $url, 'good' ) ? [ 'status' => 200, 'body' => '%PDF-1.4 x' ] : [ 'status' => 200, 'body' => '<html>login</html>' ]
			);
			$this->assertSame( '%PDF-1.4 x', $client->download_pdf( 'https://x/good.pdf' ) );
			$this->assertNull( $client->download_pdf( 'https://x/bad.pdf' ) );
			$this->assertNull( $client->download_pdf( 'http://x/good.pdf' ), 'production only downloads over https' );
			$this->assertNull( $client->download_pdf( 'file:///etc/passwd' ) );
		}
	}
}
