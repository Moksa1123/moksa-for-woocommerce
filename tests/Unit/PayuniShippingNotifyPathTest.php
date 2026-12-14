<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\PayuniShipping\Api\ShippingResponse;
use PHPUnit\Framework\TestCase;

/**
 * 統一物流通知網址：商戶後台多貼一層 /wc-api/ 時，WC 收到的 wc-api 值會是
 * 「wc-api/payuni_shipping_tcat_notify」，沒人接就回 400；要照樣交給同一個處理器。
 * 另外確認訂單頁按鈕不會送出整張訂單、列印分頁不會被重新載入。
 */
final class PayuniShippingNotifyPathTest extends TestCase {

	public function test_doubled_tcat_path_goes_to_tcat_handler(): void {
		self::assertSame( 'moksafowo_payuni_tcat_receive_update', ShippingResponse::doubled_path_handler( 'wc-api/payuni_shipping_tcat_notify' ) );
		self::assertSame( 'moksafowo_payuni_tcat_receive_update', ShippingResponse::doubled_path_handler( 'wc-api/moksafowo_payuni_shipping_tcat_notify' ) );
		self::assertSame( 'moksafowo_payuni_tcat_receive_update', ShippingResponse::doubled_path_handler( 'wc-api/wc-api/moksafowo_payuni_shipping_tcat_notify/' ) );
	}

	public function test_doubled_711_path_goes_to_711_handler(): void {
		self::assertSame( 'moksafowo_payuni_711_receive_update', ShippingResponse::doubled_path_handler( 'wc-api/payuni_shipping_711_notify' ) );
		self::assertSame( 'moksafowo_payuni_711_receive_update', ShippingResponse::doubled_path_handler( 'WC-API/MOKSAFOWO_PAYUNI_SHIPPING_711_NOTIFY' ) );
	}

	public function test_other_paths_are_left_alone(): void {
		// 正確網址已有自己的 hook，不重複掛。
		self::assertSame( '', ShippingResponse::doubled_path_handler( 'moksafowo_payuni_shipping_tcat_notify' ) );
		self::assertSame( '', ShippingResponse::doubled_path_handler( 'wc-api/moksafowo_payuni_payment' ) );
		self::assertSame( '', ShippingResponse::doubled_path_handler( 'wc-api/payuni_shipping_tcat_notify_x' ) );
		self::assertSame( '', ShippingResponse::doubled_path_handler( 'evil/wc-api/payuni_shipping_tcat_notify' ) );
		self::assertSame( '', ShippingResponse::doubled_path_handler( '' ) );
	}

	public function test_order_page_buttons_do_not_submit_the_order_form(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/PayuniShipping/Admin/OrderMetaBox.php' );
		self::assertStringContainsString( '<button type="button" class="button print-label"', $src );
		self::assertStringContainsString( '<button type="button" class="button update-delivery-status"', $src );
		self::assertDoesNotMatchRegularExpression( '/<button class="/', $src );
	}

	public function test_label_tab_is_not_reloaded(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/PayuniShipping/assets/js/scripts-admin.js' );
		self::assertStringNotContainsString( 'newTab.location.reload', $js );
		self::assertMatchesRegularExpression( "/on\\('click', '\\.print-label', function\\(event\\)\\{\\s*event\\.preventDefault\\(\\);/", $js );
	}
}
