<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shipping\Order\SplitByTemp;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 訂單裡的商品已被刪除：不當掉，也不把查不到的溫層當成常溫建單。
 */
final class UnknownTempTest extends TestCase {

	private const ALL = [ ProductTemp::NORMAL, ProductTemp::REFRIGERATED, ProductTemp::FROZEN ];

	/** 結帳時記過溫層的品項：商品刪了或改了溫層，都照記下的分。 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_temperature_kept_on_the_item_wins(): void {
		require __DIR__ . '/../Stubs/temp-items.php';
		$gone    = new \WC_Order_Item_Product( 1, '已刪', false, 0, '3' );
		$lost    = new \WC_Order_Item_Product( 7, '規格已刪', new \WC_Product( 1 ), 0, '2' );
		$changed = new \WC_Order_Item_Product( 3, '改過溫層', new \WC_Product( 1 ), 0, '3' );
		$invalid = new \WC_Order_Item_Product( 4, '記錯', new \WC_Product( 2 ), 0, '9' );
		$order   = new \WC_Order( [ $gone, $lost, $changed, $invalid ] );

		$this->assertSame( [], ProductTemp::unknown_items( $order ) );
		$this->assertSame( '', SplitByTemp::unknown_message( $order, self::ALL ) );
		$groups = ProductTemp::group_order_items( $order );
		$this->assertSame( [ 2, 3 ], array_keys( $groups ) );
		$this->assertCount( 2, $groups[2] );
		$this->assertCount( 2, $groups[3] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_deleted_product_is_named_instead_of_guessed(): void {
		require __DIR__ . '/../Stubs/temp-items.php';
		$frozen = new \WC_Order_Item_Product( 1, '冰淇淋', new \WC_Product( 3 ) );
		$gone   = new \WC_Order_Item_Product( 2, '已刪商品', false );
		// 規格被刪：拿到的是主商品，規格編號讀成 0。
		$lost   = new \WC_Order_Item_Product( 7, '已刪規格', new \WC_Product( 1 ) );
		$exists = new \WC_Order_Item_Product( 7, '規格還在', new \WC_Product( 2 ), 99 );

		$this->assertSame( [], ProductTemp::unknown_items( new \WC_Order( [ $frozen, $exists ] ) ) );
		$order = new \WC_Order( [ $frozen, $gone, $lost ] );
		$this->assertSame( [ '已刪商品', '已刪規格' ], ProductTemp::unknown_items( $order ) );

		$message = SplitByTemp::unknown_message( $order, self::ALL );
		$this->assertStringContainsString( '已刪商品, 已刪規格', $message );
		$this->assertStringNotContainsString( '冰淇淋', $message );
		// 只有一種溫層就不用問。
		$this->assertSame( '', SplitByTemp::unknown_message( $order, [ ProductTemp::FROZEN ] ) );
		$this->assertSame( '', SplitByTemp::unknown_message( new \WC_Order( [ $frozen ] ), self::ALL ) );

		// 顯示用的分組照樣能跑，不會當掉。
		$this->assertSame( [ 1, 3 ], array_keys( ProductTemp::group_order_items( $order ) ) );
	}
}
