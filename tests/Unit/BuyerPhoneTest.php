<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shared\Invoice\BuyerPhone;
use PHPUnit\Framework\TestCase;

final class BuyerPhoneTest extends TestCase {

	public function test_local_numbers_keep_digits_only(): void {
		self::assertSame( '0912345678', BuyerPhone::digits( '0912-345-678' ) );
		self::assertSame( '0223456789', BuyerPhone::digits( '(02) 2345 6789' ) );
	}

	public function test_taiwan_international_format_becomes_local(): void {
		self::assertSame( '0912345678', BuyerPhone::digits( '+886 912 345 678' ) );
		self::assertSame( '0912345678', BuyerPhone::digits( '+886-0912-345-678' ) );
		self::assertSame( '0223456789', BuyerPhone::digits( '886-2-2345-6789' ) );
		self::assertSame( '0912345678', BuyerPhone::digits( '00886912345678' ) );
	}

	public function test_foreign_numbers_only_lose_symbols(): void {
		self::assertSame( '85291234567', BuyerPhone::digits( '+852 9123 4567' ) );
		self::assertSame( '819012345678', BuyerPhone::digits( '+81-90-1234-5678' ) );
	}

	public function test_empty_and_length_limit(): void {
		self::assertSame( '', BuyerPhone::digits( '' ) );
		self::assertSame( '', BuyerPhone::digits( 'n/a' ) );
		self::assertSame( '0912345', BuyerPhone::digits( '0912345678', 7 ) );
	}
}
