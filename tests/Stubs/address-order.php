<?php
// 有地址欄位的訂單替身；只在獨立行程的測試載入。

class WC_Order {
	public array $notes = [];

	public function __construct( private array $data = [], private array $meta = [] ) {}

	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	public function save(): void {}

	public function get_shipping_methods(): array {
		$id = $this->data['method'] ?? '';
		return [
			new class( $id ) {
				public function __construct( private string $id ) {}
				public function get_method_id(): string {
					return $this->id;
				}
				public function get_instance_id(): int {
					return 0;
				}
			},
		];
	}

	public function __call( string $name, array $args ) {
		return $this->data[ substr( $name, 4 ) ] ?? '';
	}

	public function get_id(): int {
		return 1;
	}

	public function get_items(): array {
		return [];
	}

	public function get_total(): string {
		return '500';
	}

	public function get_total_refunded(): string {
		return '0';
	}

	public function get_meta( string $key ) {
		return $this->meta[ $key ] ?? '';
	}
}

class WC_Shipping_Method {}
