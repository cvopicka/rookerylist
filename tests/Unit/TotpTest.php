<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rookery\Security\Totp;

final class TotpTest extends TestCase
{
    /** RFC 6238 Appendix B SHA-1 vectors (last 6 of the 8 published digits). */
    public static function vectors(): array
    {
        return [[59, '287082'], [1111111109, '081804'], [1111111111, '050471'], [1234567890, '005924'], [2000000000, '279037']];
    }

    #[DataProvider('vectors')]
    public function testRfcVectors(int $time, string $expected): void
    {
        $this->assertSame($expected, Totp::code('12345678901234567890', intdiv($time, 30)));
    }

    public function testVerifyAcceptsDriftAndBlocksReplay(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_700_000_000;
        $step = intdiv($now, 30);
        $this->assertSame($step, Totp::verify($secret, Totp::code($secret, $step), null, $now));
        $this->assertSame($step - 1, Totp::verify($secret, Totp::code($secret, $step - 1), null, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step - 2), null, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step), $step, $now), 'replay must fail');
        $this->assertNull(Totp::verify($secret, 'abcdef', null, $now));
    }

    public function testBase32KnownValue(): void
    {
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::base32('12345678901234567890'));
    }
}
