<?php
// check-static-calls.php 的測試材料，不會執行。要被抓到的那一行結尾寫「NG 種類」，其他行都不能報。

namespace Demo;

use Outside\Thing;

abstract class Base {
	public static function open() {}
	protected static function guarded() {}
	private static function secret() {
		self::secret();
		static::secret();
		array_map( [ self::class, 'secret' ], [] );
		array_map( static fn() => self::secret(), [] );
		$x = self::secret( ... );
	}
	protected static function shared() {}
	public function instance() {}
}

final class Child extends Base {
	public static function run() {
		self::guarded();
		parent::guarded();
		Base::guarded();
		Sibling::shared();
		self::secret(); // NG private
		parent::instance();
		Base::instance();
	}
	protected static function shared() {}
}

final class Sibling extends Base {
	protected static function shared() {}
	protected static function own() {}
}

final class Stranger {
	public static function run() {
		Base::open();
		Base::secret(); // NG private
		Base::guarded(); // NG protected
		Child::shared(); // NG protected
		Base::nothing(); // NG missing
		Base::instance(); // NG nonstatic
		Thing::anything();
		Magic::anything();
		Magic::hidden();
		Suit::cases();
		Suit::from( 1 );
		self::mine();
		call_user_func( [ self::class, 'mine' ] );
		call_user_func( [ Base::class, 'secret' ] ); // NG private
		add_action( 'a', [ self::class, 'run' ] );
		add_action( 'a', [ self::class, 'mine' ] ); // NG hook
		add_filter( 'a', [ __CLASS__, 'mine' ] ); // NG hook
		add_filter( 'a', [ Base::class, 'guarded' ] ); // NG hook
		add_action( 'a', 'Demo\Stranger::mine' ); // NG hook
		add_action( 'a', [ Base::class, 'instance' ] ); // NG nonstatic
		add_action( 'a', static function () {
			self::mine();
			array_map( [ self::class, 'mine' ], [] );
		} );
		register_rest_route(
			'x',
			'y',
			[
				'callback'            => [ self::class, 'run' ],
				'permission_callback' => [ self::class, 'mine' ], // NG hook
				'args'                => array_map( [ self::class, 'mine' ], [] ),
			]
		);
		$o = new class() extends Base {
			public static function go() {
				self::guarded();
				Stranger::mine(); // NG private
			}
		};
		self::mine();
	}
	private static function mine() {}
	public function boot() {
		add_action( 'a', [ $this, 'boot' ] );
		add_action( 'a', [ $this, 'quiet' ] ); // NG hook
	}
	private function quiet() {}
}

trait Helper {
	private static function tool() {
		self::tool();
		self::from_user();
		UsesHelper::from_user();
	}
	public static function shown() {}
}

final class UsesHelper {
	use Helper {
		shown as private hidden;
	}
	private static function from_user() {
		self::tool();
		self::hidden();
	}
}

final class Table {
	public const HOOKS = [
		[ 'init', [ Base::class, 'instance' ] ],
		[ 'init', [ Base::class, 'instanec' ] ], // NG missing
	];
	public static function run() {
		$table = [ Base::class, 'instance' ];
		call_user_func( [ Base::class, 'instance' ] ); // NG nonstatic
		[ Base::class, 'instance' ](); // NG nonstatic
	}
}

final class Outsider {
	public static function run() {
		UsesHelper::shown();
		UsesHelper::tool(); // NG private
		UsesHelper::hidden(); // NG private
	}
}

final class Magic {
	public static function __callStatic( $n, $a ) {}
	private static function hidden() {}
}

enum Suit: int {
	case A = 1;
}

final class External extends Thing {
	public static function run() {
		self::inherited();
		parent::inherited();
	}
}

Stranger::mine(); // NG private
Stranger::run();
