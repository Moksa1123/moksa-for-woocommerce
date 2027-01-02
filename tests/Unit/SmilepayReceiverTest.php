<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Address\ChineseAddress;
use Moksafowo\Modules\SmilepayShipping\Api\ShippingRequest;
use Moksafowo\Modules\SmilepayShipping\Operations\CreateOrder;
use Moksafowo\Modules\SmilepayShipping\Support\Receiver;
use Moksafowo\Order\Meta\Keys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 速買配黑貓：四種宅配方式送出的都是完整的收件地址。
 */
final class SmilepayReceiverTest extends TestCase {

	/** 只測建單內容；鎖和重讀訂單由整合測試負責。 */
	private static function book( $order, bool $checked = false ): array {
		return ( new \ReflectionMethod( CreateOrder::class, 'book' ) )->invoke( null, $order, $checked );
	}

	private const SHIP = [
		'shipping_last_name'  => '王',
		'shipping_first_name' => '小明',
		'shipping_state'      => 'TAICHUNG CITY',
		'shipping_city'       => '西屯區',
		'shipping_address_1'  => '文心路1號',
		'shipping_address_2'  => '5樓',
		'shipping_phone'      => '0987654321',
	];

	private const BILL = [
		'billing_last_name'  => '李',
		'billing_first_name' => '大華',
		'billing_state'      => 'TAIPEI CITY',
		'billing_city'       => '大安區',
		'billing_address_1'  => '復興南路2號',
		'billing_address_2'  => '3樓',
		'billing_phone'      => '0912345678',
	];

	private static function order( array $data, array $meta = [] ): \WC_Order {
		if ( ! class_exists( 'WC_Order', false ) ) {
			require __DIR__ . '/../Stubs/address-order.php';
		}
		return new \WC_Order( $data, $meta );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uses_full_shipping_address(): void {
		$order = self::order( self::SHIP + self::BILL );
		$this->assertSame( '台中市西屯區文心路1號5樓', Receiver::address( $order ) );
		$this->assertSame( '王小明', Receiver::name( $order ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_falls_back_to_whole_billing_address(): void {
		// 收件只剩縣市時不能拿來配帳單的街道。
		$order = self::order( [ 'shipping_state' => 'TAICHUNG CITY' ] + self::BILL );
		$this->assertSame( '台北市大安區復興南路2號3樓', Receiver::address( $order ) );
		$this->assertSame( '李大華', Receiver::name( $order ) );
		$this->assertSame( '0912345678', Receiver::phone( $order ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_reads_district_saved_by_block_checkout(): void {
		$order = self::order( [ 'shipping_city' => '' ] + self::SHIP, [ '_wc_shipping/moksafowo/district' => '北屯區' ] );
		$this->assertSame( '台中市北屯區文心路1號5樓', Receiver::address( $order ) );
		$order = self::order( [ 'shipping_state' => 'KEELUNG CITY', 'shipping_city' => '' ] + self::SHIP, [ '_wc_shipping/moksafowo/district' => '中山區|KEELUNG CITY' ] );
		$this->assertSame( '基隆市中山區文心路1號5樓', Receiver::address( $order ) );
	}

	/** 兩條建單路徑實際組出來要送的參數。 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_both_create_paths_send_receiver_address(): void {
		$order = self::order( self::SHIP + self::BILL );
		require_once __DIR__ . '/../Stubs/address-request.php';

		$expected = [
			'Address'       => '台中市西屯區文心路1號5樓',
			'Pur_name'      => '王小明',
			'Tel_number'    => '0987654321',
			'Mobile_number' => '0987654321',
		];
		$pick     = static fn( array $sent ): array => array_intersect_key( array_merge( $expected, $sent ), $expected );
		$single   = new \ReflectionMethod( CreateOrder::class, 'do_step1_request_smseid' );
		foreach ( [ 'normal', 'refrige', 'freeze' ] as $temp ) {
			ShippingRequest::$sent = [];
			$single->invoke( null, $order, false, 'moksafowo_smilepay_shipping_tcat_' . $temp );
			$sent = ShippingRequest::$sent;
			$this->assertNotEmpty( $sent, $temp );
			$this->assertSame( $expected, $pick( $sent ), $temp );
		}

		$mixed = new \ReflectionMethod( CreateOrder::class, 'build_smseid_args_for_package' );
		$args  = $mixed->invoke( null, $order, [ 'temp' => 1, 'amount' => 500, 'goods_name' => 'x' ] );
		$this->assertSame( $expected, $pick( $args ) );

		// 超商取貨不送地址，電話照舊用帳單的。
		$store = self::order( self::SHIP + self::BILL, [ Keys::SMILEPAY_SHIPPING_STORE_ID => '1' ] );
		$single->invoke( null, $store, true, 'moksafowo_smilepay_shipping_cvs_711' );
		$sent = ShippingRequest::$sent;
		$this->assertSame( '', $sent['Address'] );
		$this->assertSame( '0912345678', $sent['Tel_number'] );
	}

	private const METHODS = [
		'moksafowo_smilepay_shipping_tcat_normal',
		'moksafowo_smilepay_shipping_tcat_refrige',
		'moksafowo_smilepay_shipping_tcat_freeze',
		'moksafowo_smilepay_shipping_tcat',
	];

	private static function run_order( array $data, array $meta = [], bool $checked = false ): array {
		$order = self::order( $data, $meta );
		require_once __DIR__ . '/../Stubs/address-request.php';
		ShippingRequest::$calls = [];
		return [ self::book( $order, $checked ), $order ];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_incomplete_address_is_stopped_before_any_request(): void {
		foreach ( self::METHODS as $method ) {
			[ $result, $order ] = self::run_order( [ 'method' => $method, 'shipping_city' => '' ] + self::SHIP + self::BILL );
			$this->assertFalse( $result['ok'], $method );
			$this->assertStringContainsString( 'district or township', $result['message'] );
			$this->assertStringNotContainsString( 'city or county', $result['message'] );
			$this->assertSame( [], ShippingRequest::$calls, $method );
			$this->assertStringContainsString( 'district or township', implode( $order->notes ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_successful_shipment_notes_the_sent_address(): void {
		foreach ( self::METHODS as $method ) {
			[ $result, $order ] = self::run_order( [ 'method' => $method ] + self::SHIP + self::BILL );
			$this->assertTrue( $result['ok'], $method );
			$this->assertContains( 'Delivery address sent to SmilePay: 台中市西屯區文心路1號5樓', $order->notes, $method );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_existing_number_with_other_address_needs_confirmation(): void {
		$data = [ 'method' => self::METHODS[0] ] + self::SHIP + self::BILL;

		// 沒有記錄送出地址的單。
		[ $result, $order ] = self::run_order( $data, [ Keys::SMILEPAY_SHIPPING_NO => 'OLD' ] );
		$this->assertSame( 'address', $result['code'] );
		$this->assertFalse( $result['ok'] );
		// 訊息會存進訂單、回給 AI 助手，不能有地址。
		$this->assertStringNotContainsString( '文心路', $result['message'] );
		$this->assertSame( [], ShippingRequest::$calls );

		// 確認後用原序號往下走，不重新取號，也不寫不確定的地址。
		[ $result, $order ] = self::run_order( $data, [ Keys::SMILEPAY_SHIPPING_NO => 'OLD' ], true );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( [ 'confirm:OLD' ], ShippingRequest::$calls );
		$this->assertStringNotContainsString( 'Delivery address sent', implode( $order->notes ) );

		// 送過的地址跟現在相同就不提醒。
		[ $result ] = self::run_order( $data, [ Keys::SMILEPAY_SHIPPING_NO => 'OLD', Keys::SMILEPAY_SHIPPING_SENT_ADDR => '台中市西屯區文心路1號5樓' ] );
		$this->assertTrue( $result['ok'] );

		// 已經有託運單號的不動。
		[ $result ] = self::run_order( $data, [ Keys::SMILEPAY_SHIPPING_NO => 'OLD', Keys::SMILEPAY_SHIPPING_TRACK_NO => 'T0' ] );
		$this->assertTrue( $result['ok'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_address_changed_after_number_was_issued(): void {
		$order = self::order( [ 'method' => self::METHODS[0] ] + self::SHIP + self::BILL );
		require_once __DIR__ . '/../Stubs/address-request.php';
		ShippingRequest::$confirm_ok = false;
		$this->assertFalse( self::book( $order )['ok'] );
		$this->assertSame( '台中市西屯區文心路1號5樓', $order->get_meta( Keys::SMILEPAY_SHIPPING_SENT_ADDR ) );

		// 取號時送出的金額也要留著，驗證碼用它計算。
		$this->assertSame( (string) ShippingRequest::$sent['Amount'], $order->get_meta( Keys::SMILEPAY_SHIPPING_SENT_AMT ) );

		// 地址沒改就直接重試。
		ShippingRequest::$confirm_ok = true;
		$this->assertTrue( self::book( clone $order )['ok'] );

		$edited = self::order(
			[ 'method' => self::METHODS[0], 'shipping_address_1' => '文心路9號' ] + self::SHIP + self::BILL,
			[ Keys::SMILEPAY_SHIPPING_NO => 'S1', Keys::SMILEPAY_SHIPPING_SENT_ADDR => '台中市西屯區文心路1號5樓' ]
		);
		$this->assertSame( 'address', self::book( $edited )['code'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_district_is_copied_only_from_the_same_address(): void {
		$same = [
			'shipping_state'     => 'TAIPEI CITY',
			'shipping_address_1' => '復興南路2號',
			'shipping_address_2' => '3樓',
		];
		$this->assertSame( '台北市大安區復興南路2號3樓', Receiver::address( self::order( $same + self::BILL ) ) );
		$other = [ 'shipping_address_2' => '9樓' ] + $same;
		$this->assertSame( '台北市復興南路2號9樓', Receiver::address( self::order( $other + self::BILL ) ) );
	}

	/** 街道欄寫的縣市鄉鎮跟選的不同：四種黑貓都在送出前停下，說明不含地址。 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_conflicting_address_is_stopped(): void {
		foreach ( self::METHODS as $method ) {
			[ $result ] = self::run_order( [ 'method' => $method, 'shipping_address_1' => '台中市北屯區崇德路1號' ] + self::SHIP + self::BILL );
			$this->assertFalse( $result['ok'], $method );
			$this->assertStringContainsString( 'differs from the one selected', $result['message'] );
			$this->assertStringNotContainsString( '崇德路', $result['message'] );
			$this->assertSame( [], ShippingRequest::$calls );
		}
	}

	#[DataProvider( 'conflict_cases' )]
	public function test_conflicts( bool $expected, string $state, string $district, string $street ): void {
		$this->assertSame( $expected, Receiver::conflicts( $state, $district, $street ) );
	}

	public static function conflict_cases(): array {
		return [
			'鄉鎮不同'           => [ true, 'TAIPEI CITY', '中正區', '台北市中山區民生東路1號' ],
			'縣市不同'           => [ true, 'TAIPEI CITY', '中山區', '基隆市中山區中山一路1號' ],
			'縣市不同、沒選鄉鎮' => [ true, 'TAIPEI CITY', '', '104 台中市西屯區文心路1號' ],
			'縣轄市不同'         => [ true, 'HSINCHU COUNTY', '竹東鎮', '新竹縣竹北市光明路1號' ],
			'相同'               => [ false, 'TAIPEI CITY', '中正區', '100臺北市中正區重慶南路1號' ],
			'縣市存中文'         => [ false, '臺北市', '中正區', '台北市中正區重慶南路1號' ],
			'前鎮區'             => [ false, 'KAOHSIUNG CITY', '前鎮區', '高雄市前鎮區中華路1號' ],
			'那瑪夏區'           => [ false, 'KAOHSIUNG CITY', '那瑪夏區', '高雄市那瑪夏區達卡努瓦里1號' ],
			'路名像鄉鎮'         => [ false, 'NEW TAIPEI CITY', '淡水區', '新北市新市一路1號' ],
			'只有街道'           => [ false, 'TAIPEI CITY', '中正區', '中山北路1號' ],
			'鄉鎮欄跟縣市同名'   => [ false, 'HSINCHU CITY', '新竹市', '新竹市東區光復路1號' ],
			'英文鄉鎮'           => [ false, 'TAIPEI CITY', 'Zhongzheng Dist', '台北市中正區重慶南路1號' ],
			'欄位空白'           => [ false, '', '', '台北市中正區重慶南路1號' ],
		];
	}

	#[DataProvider( 'missing_cases' )]
	public function test_missing( array $expected, string $state, string $district, string $street ): void {
		$this->assertSame( $expected, Receiver::missing( $state, $district, $street ) );
	}

	public static function missing_cases(): array {
		return [
			'欄位齊全'             => [ [], 'TAICHUNG CITY', '西屯區', '文心路1號' ],
			'欄位齊全的英文地址'   => [ [], 'TAICHUNG CITY', 'Xitun Dist', '1 Wenxin Rd' ],
			'整串在街道：新竹東區' => [ [], '', '', '新竹市東區光復路1號' ],
			'整串在街道：嘉義西區' => [ [], '', '', '嘉義市西區中山路1號' ],
			'整串在街道：臺東市'   => [ [], '', '', '臺東縣臺東市中華路1號' ],
			'整串在街道：宜蘭市'   => [ [], '', '', '宜蘭縣宜蘭市中山路1號' ],
			'整串在街道：那瑪夏'   => [ [], '', '', '高雄市那瑪夏區達卡努瓦里1號' ],
			'整串在街道：三民區'   => [ [], '', '', '高雄市三民區三民路1號' ],
			'整串在街道：中區'     => [ [], '', '', '台中市中區中山路1號' ],
			'整串在街道：前鎮區'   => [ [], '', '', '高雄市前鎮區中華路1號' ],
			'有郵遞區號'           => [ [], '', '', '407台中市西屯區文心路1號' ],
			'街道欄只重複縣市鄉鎮' => [ [ 'street' ], 'TAICHUNG CITY', '西屯區', '台中市西屯區' ],
			'只缺鄉鎮'             => [ [ 'district' ], 'TAICHUNG CITY', '', '文心路1號' ],
			'缺縣市鄉鎮'           => [ [ 'state', 'district' ], '', '', '文心路1號' ],
			'前鎮區沒有街道'       => [ [ 'street' ], '', '', '高雄市前鎮區' ],
			'中區沒有街道'         => [ [ 'street' ], 'TAICHUNG CITY', '中區', '' ],
			'全空'                 => [ [ 'state', 'district', 'street' ], '', '', '' ],
		];
	}

	#[DataProvider( 'compose_cases' )]
	public function test_compose( string $expected, string $state, string $district, string $street ): void {
		$this->assertSame( $expected, ChineseAddress::compose( $state, $district, $street ) );
	}

	public static function compose_cases(): array {
		return [
			'代碼換中文'         => [ '新北市板橋區文化路1號', 'NEW TAIPEI CITY', '板橋區', '文化路1號' ],
			'原本就是中文'       => [ '高雄市左營區自由路1號', '高雄市', '左營區', '自由路1號' ],
			'街道已含縣市鄉鎮'   => [ '台北市大安區復興南路2號', 'TAIPEI CITY', '大安區', '台北市大安區復興南路2號' ],
			'街道用臺字'         => [ '台北市大安區復興南路2號', 'TAIPEI CITY', '大安區', '臺北市大安區復興南路2號' ],
			'街道只含縣市'       => [ '台北市大安區復興南路2號', 'TAIPEI CITY', '大安區', '台北市復興南路2號' ],
			'鄉鎮跟縣市同名'     => [ '新竹市中正路1號', 'HSINCHU CITY', '新竹市', '中正路1號' ],
			'路名像鄉鎮名不誤刪' => [ '台北市中正區中正路1號', 'TAIPEI CITY', '中正區', '中正路1號' ],
			'街道有郵遞區號'     => [ '台中市西屯區文心路1號', 'TAICHUNG CITY', '西屯區', '407 台灣臺中市西屯區文心路1號' ],
			'台灣在郵遞區號前'   => [ '台北市中正區重慶南路1號', 'TAIPEI CITY', '中正區', '臺灣100台北市中正區重慶南路1號' ],
			'號碼開頭不誤刪'     => [ '台中市西屯區123巷1號', 'TAICHUNG CITY', '西屯區', '123巷1號' ],
			'沒有縣市欄'         => [ '台南市東區東門路1號', '', '', '台南市東區東門路1號' ],
		];
	}
}
