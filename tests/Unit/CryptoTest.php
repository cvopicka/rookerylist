<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rookery\Security\Crypto;

final class CryptoTest extends TestCase
{
    public function testRoundTripAndPurposeSeparation(): void
    {
        $c = new Crypto(random_bytes(32));
        $blob = $c->encrypt('secret', 'totp');
        $this->assertSame('secret', $c->decrypt($blob, 'totp'));
        $this->expectException(\RuntimeException::class);
        $c->decrypt($blob, 'other-purpose');
    }

    public function testTamperingIsDetected(): void
    {
        $c = new Crypto(random_bytes(32));
        $blob = $c->encrypt('secret', 'totp');
        $blob[strlen($blob) - 1] = chr(ord($blob[strlen($blob) - 1]) ^ 1);
        $this->expectException(\RuntimeException::class);
        $c->decrypt($blob, 'totp');
    }

    public function testBase64Url(): void
    {
        $bin = random_bytes(33);
        $this->assertSame($bin, Crypto::b64urlDecode(Crypto::b64url($bin)));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', Crypto::token());
    }
}
