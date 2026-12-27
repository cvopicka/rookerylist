<?php
declare(strict_types=1);

namespace Rookery\Tests\Support;

/** Marks a PHP string as a CBOR byte string (vs. text string). */
final class CborBytes
{
    public function __construct(public readonly string $bytes)
    {
    }
}
