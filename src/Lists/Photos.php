<?php
declare(strict_types=1);

namespace Rookery\Lists;

use Rookery\Db;
use Rookery\Http\HttpError;

/**
 * Item photos. The browser shrinks photos and re-encodes them as JPEG before upload
 * (which already drops GPS/camera metadata); the server then verifies the file is a
 * real JPEG, strips any metadata segments that remain, and stores it outside the web
 * root under a random name. Files are only served through an access-checked endpoint.
 */
final class Photos
{
    public const MAX_PER_ITEM = 4;
    public const MAX_BYTES = 4 * 1024 * 1024;
    public const MAX_SIDE = 4096;

    public function __construct(private readonly Db $db, private readonly string $dir)
    {
    }

    public static function defaultDir(): string
    {
        return dirname(__DIR__, 2) . '/storage/uploads';
    }

    /**
     * Store a photo for a top-level item. Returns the new photo's view.
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function add(array $item, int $userId, string $bytes, bool $skipSame = false): array
    {
        if ($item['parent_id'] !== null) {
            throw HttpError::badRequest('Photos go on the main item, not on a step.');
        }
        if ($skipSame) {
            // Importing: a photo the item already has (same picture, byte for byte) is not added twice.
            [$clean] = self::sanitizeJpeg($bytes);
            foreach ($this->db->all('SELECT id, path, width, height FROM item_photos WHERE item_id = ?', [$item['id']]) as $p) {
                $file = $this->absolutePath((string) $p['path']);
                if (is_file($file) && hash_file('sha256', $file) === hash('sha256', $clean)) {
                    return self::view($p) + ['duplicate' => true];
                }
            }
        }
        if ((int) $this->db->value('SELECT COUNT(*) FROM item_photos WHERE item_id = ?', [$item['id']]) >= self::MAX_PER_ITEM) {
            throw HttpError::badRequest('An item can have up to ' . self::MAX_PER_ITEM . ' photos.', 'too_many_photos');
        }
        [$clean, $width, $height] = self::sanitizeJpeg($bytes);
        $path = $this->write($clean);
        $pos = (int) $this->db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM item_photos WHERE item_id = ?', [$item['id']]);
        try {
            $this->db->run(
                'INSERT INTO item_photos (item_id, path, bytes, width, height, position, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$item['id'], $path, strlen($clean), $width, $height, $pos, $userId]
            );
        } catch (\Throwable $e) {
            @unlink($this->dir . '/' . $path);
            throw $e;
        }
        $id = $this->db->lastId();
        $this->db->run('UPDATE items SET version = version + 1 WHERE id = ?', [$item['id']]);
        return self::view(['id' => $id, 'width' => $width, 'height' => $height]);
    }

    /** @return array<string, mixed>|null photo row incl. item_id */
    public function find(int $photoId): ?array
    {
        return $this->db->one('SELECT * FROM item_photos WHERE id = ?', [$photoId]);
    }

    public function absolutePath(string $relative): string
    {
        return $this->dir . '/' . $relative;
    }

    /** @param array<string, mixed> $photo */
    public function delete(array $photo): void
    {
        $this->db->run('DELETE FROM item_photos WHERE id = ?', [$photo['id']]);
        $this->db->run('UPDATE items SET version = version + 1 WHERE id = ?', [$photo['item_id']]);
        @unlink($this->absolutePath((string) $photo['path']));
    }

    /**
     * Photos for many items at once.
     * @param list<int> $itemIds
     * @return array<int, list<array<string, mixed>>> keyed by item id
     */
    public function forItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($itemIds), '?'));
        $out = [];
        foreach ($this->db->all("SELECT id, item_id, width, height FROM item_photos WHERE item_id IN ($in) ORDER BY position, id", $itemIds) as $p) {
            $out[(int) $p['item_id']][] = self::view($p);
        }
        return $out;
    }

    /** Duplicate all photos of one item onto another (independent files). */
    public function copyAll(int $fromItemId, int $toItemId, int $userId): void
    {
        foreach ($this->db->all('SELECT * FROM item_photos WHERE item_id = ? ORDER BY position, id', [$fromItemId]) as $p) {
            $src = $this->absolutePath((string) $p['path']);
            if (!is_file($src)) {
                continue;
            }
            $path = $this->write((string) file_get_contents($src));
            $this->db->run(
                'INSERT INTO item_photos (item_id, path, bytes, width, height, position, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$toItemId, $path, $p['bytes'], $p['width'], $p['height'], $p['position'], $userId]
            );
        }
    }

    /**
     * Paths of photos belonging to the given items: collect BEFORE deleting the items
     * (the rows cascade away), then pass to unlinkFiles() after the delete commits.
     * @param list<int> $itemIds
     * @return list<string>
     */
    public function pathsForItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($itemIds), '?'));
        return array_map('strval', array_column($this->db->all("SELECT path FROM item_photos WHERE item_id IN ($in)", $itemIds), 'path'));
    }

    /** @param list<string> $paths */
    public function unlinkFiles(array $paths): void
    {
        foreach ($paths as $p) {
            if (preg_match('#^[0-9a-f]{2}/[0-9a-f]{40}\.jpg$#', $p)) {
                @unlink($this->absolutePath($p));
            }
        }
    }

    private function write(string $bytes): string
    {
        $name = bin2hex(random_bytes(20));
        $sub = substr($name, 0, 2);
        $dir = $this->dir . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create upload directory');
        }
        $rel = "$sub/$name.jpg";
        if (file_put_contents($this->dir . '/' . $rel, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new \RuntimeException('Cannot write upload');
        }
        @chmod($this->dir . '/' . $rel, 0640);
        return $rel;
    }

    /**
     * @param array<string, mixed> $p
     * @return array{id: int, url: string, width: int, height: int}
     */
    private static function view(array $p): array
    {
        return ['id' => (int) $p['id'], 'url' => '/api/photos/' . (int) $p['id'], 'width' => (int) $p['width'], 'height' => (int) $p['height']];
    }

    /**
     * Validate a JPEG and drop every metadata segment (APP1–APP15: EXIF/GPS, XMP,
     * ICC…, and comments). Image data is copied untouched, so no GD/Imagick needed.
     * @return array{string, int, int} [clean bytes, width, height]
     */
    public static function sanitizeJpeg(string $bytes): array
    {
        $len = strlen($bytes);
        if ($len === 0 || $len > self::MAX_BYTES) {
            throw HttpError::badRequest('Photos must be smaller than ' . (self::MAX_BYTES >> 20) . ' MB.', 'bad_photo');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1
            || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw HttpError::badRequest('That file is not a photo we can use (JPEG, up to ' . self::MAX_SIDE . ' px).', 'bad_photo');
        }
        if (substr($bytes, 0, 2) !== "\xFF\xD8") {
            throw HttpError::badRequest('That photo looks damaged.', 'bad_photo');
        }
        $out = "\xFF\xD8";
        $i = 2;
        while ($i + 4 <= $len) {
            if ($bytes[$i] !== "\xFF") {
                throw HttpError::badRequest('That photo looks damaged.', 'bad_photo');
            }
            $marker = ord($bytes[$i + 1]);
            if ($marker === 0xFF) { // fill byte
                $i++;
                continue;
            }
            if ($marker === 0xD9) { // end of image
                break;
            }
            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) { // no length
                $out .= substr($bytes, $i, 2);
                $i += 2;
                continue;
            }
            $segLen = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
            if ($segLen < 2 || $i + 2 + $segLen > $len) {
                throw HttpError::badRequest('That photo looks damaged.', 'bad_photo');
            }
            if ($marker === 0xDA) { // start of scan: the rest is image data
                $out .= substr($bytes, $i);
                return [$out, (int) $info[0], (int) $info[1]];
            }
            $isMeta = ($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE;
            if (!$isMeta) {
                $out .= substr($bytes, $i, 2 + $segLen);
            }
            $i += 2 + $segLen;
        }
        throw HttpError::badRequest('That photo looks damaged.', 'bad_photo');
    }
}
