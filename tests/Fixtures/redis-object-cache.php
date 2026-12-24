<?php
/**
 * 測試用的 WordPress 物件快取：放到 wp-content/object-cache.php，連到 mowp-test-redis:6379。
 *
 * 只給本機測試站用，不需要 PHP 的 Redis 擴充。行為和常見的快取外掛相同：每個請求先看自己記憶體裡的，沒有才問 Redis。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

class WP_Object_Cache {
	private $sock;
	private array $local = array();
	private array $request_only = array( 'counts' => 1, 'plugins' => 1, 'theme_json' => 1 );
	public int $hits = 0;

	public function __construct() {
		$this->sock = stream_socket_client( 'tcp://mowp-test-redis:6379', $no, $msg, 3 );
		if ( ! $this->sock ) {
			throw new RuntimeException( 'Redis 連不上：' . $msg );
		}
	}

	public function command( ...$args ) {
		$out = '*' . count( $args ) . "\r\n";
		foreach ( $args as $arg ) {
			$out .= '$' . strlen( (string) $arg ) . "\r\n" . $arg . "\r\n";
		}
		while ( '' !== $out ) {
			$sent = fwrite( $this->sock, $out );
			if ( ! $sent ) {
				throw new RuntimeException( 'Redis 寫入失敗' );
			}
			$out = substr( $out, $sent );
		}
		return $this->reply();
	}

	private function reply() {
		$line = fgets( $this->sock );
		if ( false === $line ) {
			throw new RuntimeException( 'Redis 沒回應' );
		}
		$rest = substr( rtrim( $line, "\r\n" ), 1 );
		switch ( $line[0] ) {
			case '+':
				return $rest;
			case ':':
				return (int) $rest;
			case '$':
				if ( '-1' === $rest ) {
					return null;
				}
				$left = (int) $rest + 2;
				$data = '';
				while ( $left > 0 ) {
					$part  = fread( $this->sock, $left );
					$data .= $part;
					$left -= strlen( $part );
				}
				return substr( $data, 0, -2 );
		}
		throw new RuntimeException( 'Redis：' . $line );
	}

	private function key( $key, $group ): string {
		return ( $group ? $group : 'default' ) . ':' . $key;
	}

	private function copy( $value ) {
		return is_object( $value ) ? clone $value : $value;
	}

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$k = $this->key( $key, $group );
		if ( ! $force && array_key_exists( $k, $this->local ) ) {
			$found = true;
			++$this->hits;
			return $this->copy( $this->local[ $k ] );
		}
		$raw   = isset( $this->request_only[ $group ] ) ? null : $this->command( 'GET', $k );
		$found = null !== $raw;
		if ( ! $found ) {
			return false;
		}
		$this->local[ $k ] = unserialize( $raw );
		return $this->copy( $this->local[ $k ] );
	}

	public function set( $key, $value, $group = 'default', $expire = 0, string $only = '' ): bool {
		$k = $this->key( $key, $group );
		if ( ! isset( $this->request_only[ $group ] ) ) {
			$args = array( 'SET', $k, serialize( $value ) );
			if ( $expire > 0 ) {
				array_push( $args, 'EX', (int) $expire );
			}
			if ( '' !== $only ) {
				$args[] = $only;
			}
			if ( null === $this->command( ...$args ) ) {
				return false;
			}
		} elseif ( ( 'NX' === $only ) === array_key_exists( $k, $this->local ) && '' !== $only ) {
			return false;
		}
		$this->local[ $k ] = $this->copy( $value );
		return true;
	}

	public function delete( $key, $group = 'default' ): bool {
		$k   = $this->key( $key, $group );
		$had = array_key_exists( $k, $this->local );
		unset( $this->local[ $k ] );
		return isset( $this->request_only[ $group ] ) ? $had : 0 < $this->command( 'DEL', $k );
	}

	public function add_to( $key, $by, $group ) {
		$value = $this->get( $key, $group, true, $found );
		if ( ! $found ) {
			return false;
		}
		$value = max( 0, (int) $value + (int) $by );
		$this->set( $key, $value, $group );
		return $value;
	}

	public function flush(): bool {
		$this->local = array();
		return 'OK' === $this->command( 'FLUSHDB' );
	}

	public function flush_local(): bool {
		$this->local = array();
		return true;
	}

	public function request_only( $groups ): void {
		$this->request_only += array_fill_keys( (array) $groups, 1 );
	}
}

function wp_cache_init() {
	$GLOBALS['wp_object_cache'] = new WP_Object_Cache();
}
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found );
}
function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
	$out = array();
	foreach ( $keys as $key ) {
		$out[ $key ] = wp_cache_get( $key, $group, $force );
	}
	return $out;
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->set( $key, $data, $group, $expire );
}
function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
	return wp_suspend_cache_addition() ? false : $GLOBALS['wp_object_cache']->set( $key, $data, $group, $expire, 'NX' );
}
function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->set( $key, $data, $group, $expire, 'XX' );
}
function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
	$out = array();
	foreach ( $data as $key => $value ) {
		$out[ $key ] = wp_cache_set( $key, $value, $group, $expire );
	}
	return $out;
}
function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
	$out = array();
	foreach ( $data as $key => $value ) {
		$out[ $key ] = wp_cache_add( $key, $value, $group, $expire );
	}
	return $out;
}
function wp_cache_delete( $key, $group = '' ) {
	return $GLOBALS['wp_object_cache']->delete( $key, $group );
}
function wp_cache_delete_multiple( array $keys, $group = '' ) {
	$out = array();
	foreach ( $keys as $key ) {
		$out[ $key ] = wp_cache_delete( $key, $group );
	}
	return $out;
}
function wp_cache_incr( $key, $offset = 1, $group = '' ) {
	return $GLOBALS['wp_object_cache']->add_to( $key, $offset, $group );
}
function wp_cache_decr( $key, $offset = 1, $group = '' ) {
	return $GLOBALS['wp_object_cache']->add_to( $key, -$offset, $group );
}
function wp_cache_flush() {
	return $GLOBALS['wp_object_cache']->flush();
}
function wp_cache_flush_runtime() {
	return $GLOBALS['wp_object_cache']->flush_local();
}
function wp_cache_supports( $feature ) {
	return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime' ), true );
}
function wp_cache_close() {
	return true;
}
function wp_cache_add_global_groups( $groups ) {}
function wp_cache_add_non_persistent_groups( $groups ) {
	$GLOBALS['wp_object_cache']->request_only( $groups );
}
function wp_cache_switch_to_blog( $blog_id ) {}
