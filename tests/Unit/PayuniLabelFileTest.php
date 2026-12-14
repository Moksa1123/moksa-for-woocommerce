<?php
declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WC_Order' ) ) {
		// 只記 meta 的最小替身，單元測試不載入 WooCommerce。
		class WC_Order {
			private array $meta = [];
			public function get_meta( string $key ) {
				return $this->meta[ $key ] ?? '';
			}
			public function update_meta_data( string $key, $value ): void {
				$this->meta[ $key ] = $value;
			}
		}
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\PayuniShipping\Api\ShippingResponse;
	use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
	use PHPUnit\Framework\TestCase;

	/**
	 * 黑貓標籤檔編號：PAYUNi 只在 24 小時內能下載。
	 * 過期或沒有編號就不能當成可下載，否則訂單頁只剩下載鈕、商家印不出標籤。
	 */
	final class PayuniLabelFileTest extends TestCase {

		public function test_dash_and_empty_are_not_a_file(): void {
			$o = new \WC_Order();
			$o->update_meta_data( OrderMeta::FileNo, '-' );
			self::assertFalse( ShippingResponse::label_file_ready( $o ) );
			$o->update_meta_data( OrderMeta::FileNo, '' );
			self::assertFalse( ShippingResponse::label_file_ready( $o ) );
		}

		public function test_new_file_no_is_ready_and_expires(): void {
			$o = new \WC_Order();
			ShippingResponse::store_file_no( $o, 'F1' );
			self::assertTrue( ShippingResponse::label_file_ready( $o ) );
			$o->update_meta_data( OrderMeta::FileNoAt, (string) ( time() - ShippingResponse::FILE_NO_TTL - 1 ) );
			self::assertFalse( ShippingResponse::label_file_ready( $o ) );
		}

		public function test_same_file_no_again_does_not_extend_the_deadline(): void {
			$o   = new \WC_Order();
			$old = (string) ( time() - ShippingResponse::FILE_NO_TTL - 1 );
			$o->update_meta_data( OrderMeta::FileNo, 'F1' );
			$o->update_meta_data( OrderMeta::FileNoAt, $old );
			ShippingResponse::store_file_no( $o, 'F1' );
			self::assertSame( $old, $o->get_meta( OrderMeta::FileNoAt ) );
			self::assertFalse( ShippingResponse::label_file_ready( $o ) );
			ShippingResponse::store_file_no( $o, 'F2' );
			self::assertTrue( ShippingResponse::label_file_ready( $o ) );
		}

		public function test_older_orders_without_a_time_stay_downloadable(): void {
			$o = new \WC_Order();
			$o->update_meta_data( OrderMeta::FileNo, 'F1' );
			self::assertTrue( ShippingResponse::label_file_ready( $o ) );
		}

		public function test_clearing_removes_time(): void {
			$o = new \WC_Order();
			ShippingResponse::store_file_no( $o, 'F1' );
			ShippingResponse::store_file_no( $o, '' );
			self::assertSame( '', $o->get_meta( OrderMeta::FileNoAt ) );
			self::assertFalse( ShippingResponse::label_file_ready( $o ) );
		}
	}
}
