<?php
// 記下要送給速買配的參數，不連線；只在獨立行程的測試載入。

namespace Moksafowo\Modules\SmilepayShipping\Api {
	final class ShippingRequest {
		public static array $sent = [];
		/** 依序記下打了哪些請求。 */
		public static array $calls     = [];
		public static bool $confirm_ok = true;

		public static function request_smseid( array $args ): array {
			self::$sent    = $args;
			self::$calls[] = 'request';
			return [
				'ok'     => true,
				'smseid' => 'S' . count( self::$calls ),
			];
		}

		public static function confirm_tcat( string $smseid, string $temperature ): array {
			self::$calls[] = 'confirm:' . $smseid;
			return self::$confirm_ok
				? [
					'ok'        => true,
					'track_num' => 'T1',
				]
				: [
					'ok'      => false,
					'message' => 'x',
				];
		}
	}

	final class Helper {
		public static function sandbox_missing(): bool {
			return false;
		}

		public static function sender_info(): array {
			return [
				'name'  => 'a',
				'phone' => 'b',
			];
		}

		public static function keyed_roturl( $order ): string {
			return 'https://example.test/';
		}

		public static function cvs_service_type(): string {
			return 'C2C';
		}
	}
}

namespace Moksafowo\Modules\Shipping\Order {
	final class SplitByTemp {
		public static function unknown_message(): string {
			return '';
		}

		public static function for_order(): array {
			return [
				[
					'temp'       => 1,
					'amount'     => 300,
					'goods_name' => 'a',
				],
				[
					'temp'       => 3,
					'amount'     => 200,
					'goods_name' => 'b',
				],
			];
		}
	}
}

namespace Moksafowo\Modules\SmilepayShipping {
	final class Module {
		public static function method_map(): array {
			return [];
		}
	}
}

namespace {
	if ( ! function_exists( 'current_time' ) ) {
		function current_time(): string {
			return '2026-01-01 00:00:00';
		}
	}
}
