<?php
declare(strict_types=1);

namespace Rookery\Tests\Integration;

final class PhotosTest extends IntegrationTestCase
{
    private static function jpeg(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/with-gps.jpg');
    }

    private function setUpItem(string $email = 'pat@example.com'): array
    {
        [$c] = $this->signUp($email);
        $list = $c->post('/api/lists', ['name' => 'Costco'])['json']['list']['id'];
        $item = $c->post("/api/lists/$list/items", ['title' => 'Torani chocolate'])['json']['item'];
        return [$c, $list, $item];
    }

    private function upload($c, int $itemId): array
    {
        return $c->raw('POST', "/api/items/$itemId/photos", self::jpeg(), 'image/jpeg');
    }

    private static function fileCount(): int
    {
        return count(glob(self::uploadDir() . '/*/*.jpg') ?: []);
    }

    public function testUploadServeAndMetadataStripped(): void
    {
        [$c, $list, $item] = $this->setUpItem();
        $r = $this->upload($c, $item['id']);
        $this->assertSame(201, $r['status'], json_encode($r['json']) ?: '');
        $photo = $r['json']['photo'];
        $this->assertSame([64, 48], [$photo['width'], $photo['height']]);

        $listed = $c->get("/api/lists/$list")['json']['items'][0]['photos'];
        $this->assertSame([$photo['id']], array_column($listed, 'id'));

        $img = $c->fetch($photo['url']);
        $this->assertSame(200, $img['status']);
        $this->assertSame('image/jpeg', $img['headers']['Content-Type']);
        $this->assertStringContainsString('private', $img['headers']['Cache-Control']);
        $this->assertStringNotContainsString('Exif', $img['body'], 'GPS/EXIF stripped on the server');
        $this->assertNotFalse(getimagesizefromstring($img['body']));
    }

    public function testPhotosArePrivate(): void
    {
        [, , $item] = $this->setUpItem();
        $photo = $this->upload($this->client(), $item['id']); // anonymous
        $this->assertSame(401, $photo['status'], 'not signed in');

        [$alice, , $aItem] = $this->setUpItem('alice@example.com');
        $pid = $this->upload($alice, $aItem['id'])['json']['photo']['id'];
        [$bob] = $this->signUp('bob@example.com');
        $this->assertSame(404, $bob->fetch("/api/photos/$pid")['status']);
        $this->assertSame(404, $bob->call('DELETE', "/api/photos/$pid")['status']);
        $this->assertSame(404, $this->upload($bob, $aItem['id'])['status']);
        $this->assertSame(401, $this->client()->fetch("/api/photos/$pid")['status']);
    }

    public function testLimitsAndValidation(): void
    {
        [$c, , $item] = $this->setUpItem();
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(201, $this->upload($c, $item['id'])['status']);
        }
        $this->assertSame('too_many_photos', $this->upload($c, $item['id'])['json']['error']);

        $png = (string) file_get_contents(dirname(__DIR__) . '/fixtures/not-jpeg.png');
        $other = $c->post('/api/lists', ['name' => 'B'])['json']['list']['id'];
        $it2 = $c->post("/api/lists/$other/items", ['title' => 'x'])['json']['item'];
        $this->assertSame('bad_photo', $c->raw('POST', "/api/items/{$it2['id']}/photos", $png, 'image/jpeg')['json']['error']);
        $this->assertSame('bad_photo', $c->raw('POST', "/api/items/{$it2['id']}/photos", self::jpeg(), 'image/png')['json']['error']);

        $step = $c->post("/api/items/{$it2['id']}/steps", ['title' => 's'])['json']['step'];
        $this->assertSame(400, $this->upload($c, $step['id'])['status'], 'no photos on steps');
    }

    public function testDeleteRemovesFile(): void
    {
        [$c, , $item] = $this->setUpItem();
        $before = self::fileCount();
        $pid = $this->upload($c, $item['id'])['json']['photo']['id'];
        $this->assertSame($before + 1, self::fileCount());
        $this->assertSame(204, $c->call('DELETE', "/api/photos/$pid")['status']);
        $this->assertSame($before, self::fileCount());
        $this->assertSame(404, $c->fetch("/api/photos/$pid")['status']);
    }

    public function testCopyDuplicatesAndPurgeCleansUp(): void
    {
        [$c, $list, $item] = $this->setUpItem();
        $before = self::fileCount();
        $this->upload($c, $item['id']);
        $other = $c->post('/api/lists', ['name' => 'Cash and Carry'])['json']['list']['id'];
        $copy = $c->post("/api/lists/$list/items/{$item['id']}/copy", ['toListId' => $other])['json']['item'];
        $this->assertCount(1, $copy['photos']);
        $this->assertSame($before + 2, self::fileCount(), 'copy has its own file');

        // Trashed: photo kept (restorable). Purged: file deleted.
        $c->call('DELETE', "/api/lists/$list/items/{$item['id']}");
        $this->assertSame($before + 2, self::fileCount());
        $c->call('DELETE', "/api/lists/$list/trash/{$item['id']}");
        $this->assertSame($before + 1, self::fileCount(), 'purged item photo deleted from disk');
        $this->assertSame(200, $c->fetch($copy['photos'][0]['url'])['status'], 'copy unaffected');
    }
}
