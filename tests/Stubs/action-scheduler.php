<?php
// 排程替身：只記下排了什麼；只在獨立行程的測試載入。

final class ActionScheduler_Store {
	public const STATUS_PENDING = 'pending';
	public const STATUS_RUNNING = 'in-progress';

	/** @var array<int,array{hook:string,args:array,status:string,time:int}> */
	public static array $rows = [];
}

function as_schedule_single_action( int $time, string $hook, array $args, string $group ): int {
	unset( $group );
	ActionScheduler_Store::$rows[] = [
		'hook'   => $hook,
		'args'   => $args,
		'status' => ActionScheduler_Store::STATUS_PENDING,
		'time'   => $time,
	];
	return count( ActionScheduler_Store::$rows );
}

function as_get_scheduled_actions( array $query, string $format ): array {
	unset( $format );
	return array_keys(
		array_filter(
			ActionScheduler_Store::$rows,
			static fn( array $row ): bool => $row['hook'] === $query['hook'] && $row['args'] === $query['args'] && ( ! isset( $query['status'] ) || $row['status'] === $query['status'] )
		)
	);
}
