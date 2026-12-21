<?php
declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WC_Order' ) ) {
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

	use Moksafowo\Modules\Shipping\Emails\ShippedEmailOnce;
	use Moksafowo\Modules\Shipping\Module;
	use Moksafowo\Order\Meta\Keys;
	use PHPUnit\Framework\TestCase;

	/**
	 * 已出貨信：訂單一進已出貨就寄、每張只寄一次；舊外掛狀態批次轉來的不寄。
	 */
	final class ShippedEmailOnceTest extends TestCase {

		public function test_new_order_is_not_done(): void {
			$this->assertFalse( ShippedEmailOnce::done( new \WC_Order() ) );
		}

		public function test_sent_order_is_done(): void {
			$order = new \WC_Order();
			ShippedEmailOnce::mark( $order );
			$this->assertTrue( ShippedEmailOnce::done( $order ) );
			$this->assertSame( 'sent', $order->get_meta( Keys::SHIPPED_EMAIL_SENT ) );
		}

		public function test_legacy_conversion_is_done_without_sending(): void {
			$order = new \WC_Order();
			ShippedEmailOnce::mark( $order, ShippedEmailOnce::LEGACY );
			$this->assertTrue( ShippedEmailOnce::done( $order ) );
			$this->assertSame( 'legacy', $order->get_meta( Keys::SHIPPED_EMAIL_SENT ) );
		}

		public function test_status_change_goes_through_woocommerce_email_flow_once(): void {
			$actions = Module::email_actions( [ 'woocommerce_order_status_completed', 'woocommerce_order_status_moksa-shipped' ] );
			$this->assertSame( 1, count( array_keys( $actions, 'woocommerce_order_status_moksa-shipped', true ) ) );
			$this->assertContains( 'woocommerce_order_status_completed', $actions );
		}

		/** 物流通知另外發的貨態事件不能也觸發已出貨信，否則同一次更新寄兩封。 */
		public function test_shipped_email_listens_to_status_hook_only(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Shipping/Emails/EmailShipped.php' );
			$this->assertStringContainsString( "'woocommerce_order_status_moksa-shipped_notification'", $src );
			$this->assertStringNotContainsString( 'moksafowo_shipping_status_', $src );
		}

		public function test_legacy_bulk_conversion_marks_before_status_change(): void {
			$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Shipping/Statuses/LegacyStatuses.php' );
			$mark = strpos( $src, 'ShippedEmailOnce::LEGACY' );
			$move = strpos( $src, '$order->update_status(' );
			$this->assertNotFalse( $mark );
			$this->assertNotFalse( $move );
			$this->assertLessThan( $move, $mark );
		}
	}
}
