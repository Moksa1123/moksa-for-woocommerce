<?php
// 貨態轉換用的訂單替身和 WordPress 函式；只在獨立行程的測試載入。

class WC_Order {
	public string $status = 'moksa-shipped';
	/** @var string[] 每次真的變更狀態都記一筆：加回庫存和寄信都由狀態變更觸發。 */
	public array $changes = array();
	/** @var string[] */
	public array $notes = array();
	/** @var array<string,mixed> */
	public array $meta = array();
	public string $payment_method = 'cod';

	public function get_id(): int {
		return 1;
	}

	public function get_status(): string {
		return $this->status;
	}

	public function update_status( string $status, string $note = '' ): bool {
		if ( $status !== $this->status ) {
			$this->status    = $status;
			$this->changes[] = $status;
		}
		$this->notes[] = $note;
		return true;
	}

	public function add_order_note( string $note ): int {
		$this->notes[] = $note;
		return count( $this->notes );
	}

	public function get_meta( string $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function save(): int {
		return 1;
	}

	public function get_payment_method(): string {
		return $this->payment_method;
	}

	public function get_shipping_methods(): array {
		return array( 'one' );
	}
}

function apply_filters( $hook, $value ) {
	return $value;
}

function do_action( $hook, ...$args ) {}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function get_option( $name, $fallback = false ) {
	return $fallback;
}

function wc_get_order_statuses(): array {
	return array_fill_keys( array( 'wc-processing', 'wc-completed', 'wc-failed', 'wc-cancelled', 'wc-moksa-shipped', 'wc-moksa-cvs-arrived', 'wc-moksa-unclaimed', 'wc-moksa-store-closed' ), 'x' );
}

function wc_get_order_status_name( $slug ) {
	return $slug;
}
