<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 付款與運送方式的對照表直接寫 ID 字串（讀類別常數會載入每個類別檔）。
 * 這裡讀原始碼，確認對照表的字串和每個類別自己宣告的 ID 一致。
 */
final class GatewayIdLiteralTest extends TestCase {

	private const SRC = __DIR__ . '/../../src/';

	/** 寫著「ID 字串 => 類別」對照表的檔案。 */
	private const MAP_FILES = [
		'Modules/Ecpay/Module.php',
		'Modules/Payuni/PayuniPayment.php',
		'Modules/PayuniShipping/PayuniShipping.php',
	];

	/** 對照表外，直接拿來比對的單一字串：檔案、字串、宣告它的類別檔。 */
	private const SINGLE = [
		[ 'Modules/Ecpay/Module.php', 'moksafowo_ecpay_unified', 'Modules/Ecpay/Gateways/Unified.php' ],
		[ 'Modules/Ecpay/Module.php', 'moksafowo_ecpay_credit_bind', 'Modules/Ecpay/Gateways/CreditBind.php' ],
	];

	public function test_map_literals_match_declared_ids(): void {
		$verified = 0;
		foreach ( self::MAP_FILES as $rel ) {
			$src = (string) file_get_contents( self::SRC . $rel );
			preg_match( '/^namespace\s+([^;]+);/m', $src, $ns );
			$uses = [];
			preg_match_all( '/^use\s+([^;\s]+)(?:\s+as\s+(\w+))?;/m', $src, $u, PREG_SET_ORDER );
			foreach ( $u as $row ) {
				$alias          = $row[2] ?? '';
				$alias          = '' !== $alias ? $alias : substr( (string) strrchr( '\\' . $row[1], '\\' ), 1 );
				$uses[ $alias ] = $row[1];
			}
			// 兩種寫法：'ID' => 類別（陣列常值）與 $methods['ID'] = 類別::class（逐筆指定）。
			preg_match_all( "/'(moksafowo_[a-z0-9_]+)'\s*=>\s*(?:'\\\\?([\\\\\\w]+)'|([\\\\\\w]+)::class)/", $src, $m, PREG_SET_ORDER );
			preg_match_all( "/\\\$\w+\['(moksafowo_[a-z0-9_]+)'\]\s*=\s*()([\\\\\\w]+)::class/", $src, $m2, PREG_SET_ORDER );
			$rows = array_merge( $m, $m2 );
			$this->assertNotEmpty( $rows, $rel );
			foreach ( $rows as $row ) {
				$id    = $row[1];
				$class = '' !== ( $row[2] ?? '' ) ? $row[2] : $this->resolve( (string) ( $row[3] ?? '' ), $ns[1] ?? '', $uses );
				$file  = self::SRC . str_replace( '\\', '/', preg_replace( '/^Moksafowo\\\\/', '', ltrim( $class, '\\' ) ) ) . '.php';
				$this->assertFileExists( $file, $rel . ' 的 ' . $id . ' 對到的類別檔不存在' );
				$declared = $this->declared_id( (string) file_get_contents( $file ) );
				$this->assertNotNull( $declared, basename( $file ) . ' 讀不到宣告的 ID（改成繼承或別的寫法時，這個測試要跟著改）' );
				$this->assertSame( $declared, $id, $rel . ' 的字串和 ' . basename( $file ) . ' 宣告的 ID 不同' );
				++$verified;
			}
		}
		$this->assertGreaterThanOrEqual( 50, $verified );
	}

	public function test_single_literals_match_declared_ids(): void {
		foreach ( self::SINGLE as [ $rel, $id, $class_file ] ) {
			$this->assertStringContainsString( "'" . $id . "'", (string) file_get_contents( self::SRC . $rel ) );
			$this->assertSame( $id, $this->declared_id( (string) file_get_contents( self::SRC . $class_file ) ) );
		}
	}

	/**
	 * 類別名稱照檔案的 namespace 與 use 還原成完整名稱。
	 *
	 * @param array<string,string> $uses 別名 => 完整名稱。
	 */
	private function resolve( string $name, string $ns, array $uses ): string {
		if ( str_starts_with( $name, '\\' ) ) {
			return ltrim( $name, '\\' );
		}
		$first = explode( '\\', $name )[0];
		if ( isset( $uses[ $first ] ) ) {
			return $uses[ $first ] . substr( $name, strlen( $first ) );
		}
		return $ns . '\\' . $name;
	}

	private function declared_id( string $src ): ?string {
		if ( preg_match( "/const\s+(?:GATEWAY_ID|ID|METHOD_ID)\s*=\s*'([^']+)'/", $src, $m ) ) {
			return $m[1];
		}
		if ( preg_match( "/\\\$this->id\s*=\s*'([^']+)'/", $src, $m ) ) {
			return $m[1];
		}
		return null;
	}
}
