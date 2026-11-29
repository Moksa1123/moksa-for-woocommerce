<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\CustomerService;

defined( 'ABSPATH' ) || exit;

/**
 * 客服對話 / 訊息存取層，資料存在 ThreadPosts（私有 CPT + 留言）。
 *
 * 帶 id 的操作先用 get_thread() 解析：舊網址上的舊對話 id 也對得到搬過來的文章。
 */
final class Threads {

	public static function open_or_get( int $order_id, string $customer_ref ): int {
		return ThreadPosts::open_or_get( $order_id, $customer_ref );
	}

	public static function add_message( int $thread_id, string $sender, string $body ): int {
		return ThreadPosts::add_message( $thread_id, $sender, $body );
	}

	public static function set_status( int $thread_id, string $status ): void {
		$row = ThreadPosts::get_thread( $thread_id );
		if ( null !== $row ) {
			ThreadPosts::set_status( (int) $row['id'], $status );
		}
	}

	/**
	 * @return array<int, array<string,mixed>>
	 */
	public static function get_messages( int $thread_id ): array {
		$row = ThreadPosts::get_thread( $thread_id );
		return null !== $row ? ThreadPosts::get_messages( (int) $row['id'] ) : array();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_thread( int $id ): ?array {
		return ThreadPosts::get_thread( $id );
	}

	public static function thread_id_for_order( int $order_id ): int {
		return ThreadPosts::thread_id_for_order( $order_id );
	}

	/**
	 * @return array<int, array<string,mixed>>
	 */
	public static function list_threads( int $limit = 50 ): array {
		return ThreadPosts::list_threads( $limit );
	}

	public static function count_unread(): int {
		return ThreadPosts::count_unread();
	}

	public static function mark_staff_read( int $id ): void {
		ThreadPosts::mark_staff_read( $id );
	}

	private function __construct() {}
}
