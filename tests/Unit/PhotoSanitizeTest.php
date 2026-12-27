<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rookery\Http\HttpError;
use Rookery\Lists\Photos;

final class PhotoSanitizeTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/' . $name);
    }

    public function testStripsExifGpsAndComments(): void
    {
        $in = self::fixture('with-gps.jpg');
        $this->assertStringContainsString('Exif', $in);
        [$out, $w, $h] = Photos::sanitizeJpeg($in);
        $this->assertSame([64, 48], [$w, $h]);
        $this->assertStringNotContainsString('Exif', $out);
        $this->assertStringNotContainsString('TestCam', $out);
        $this->assertStringNotContainsString('FIXTURE-COMMENT', $out);
        $info = getimagesizefromstring($out);
        $this->assertSame([64, 48, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]], 'still a valid JPEG');
        // The compressed image data itself is untouched.
        $this->assertSame(substr($in, strpos($in, "\xFF\xDA")), substr($out, strpos($out, "\xFF\xDA")));
    }

    public function testRejectsNonJpegTruncatedAndGarbage(): void
    {
        foreach ([self::fixture('not-jpeg.png'), substr(self::fixture('plain.jpg'), 0, 40), 'hello', ''] as $bad) {
            try {
                Photos::sanitizeJpeg($bad);
                $this->fail('accepted bad input');
            } catch (HttpError $e) {
                $this->assertSame('bad_photo', $e->errorCode);
            }
        }
    }

    public function testRejectsHugeFiles(): void
    {
        $this->expectException(HttpError::class);
        Photos::sanitizeJpeg(self::fixture('plain.jpg') . str_repeat("\0", Photos::MAX_BYTES));
    }
}
