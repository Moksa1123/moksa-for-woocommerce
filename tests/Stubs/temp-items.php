<?php
// 溫層分單用的訂單、品項、商品替身；只在獨立行程的測試載入。

class WC_Product {
	public function __construct( private int $temp ) {}

	public function get_meta( string $key ) {
		return (string) $this->temp;
	}

	public function get_type(): string {
		return 'simple';
	}

	public function get_weight(): string {
		return '';
	}
}

class WC_Order_Item_Product {
	/** @param WC_Product|false $product */
	public function __construct( private int $id, private string $name, private $product, private int $variation_id = 0, private string $temp = '' ) {}

	public function get_meta( string $key ): string {
		return '_moksafowo_item_temp' === $key ? $this->temp : '';
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_product() {
		return $this->product;
	}

	public function get_variation_id(): int {
		return $this->variation_id;
	}
}

class WC_Order {
	public function __construct( private array $items ) {}

	public function get_items(): array {
		return $this->items;
	}
}

/** 7 號品項存著已被刪除的規格編號。 */
function wc_get_order_item_meta( int $item_id, string $key ) {
	return 7 === $item_id && '_variation_id' === $key ? '99' : '0';
}
