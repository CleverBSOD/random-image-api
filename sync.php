<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.' . PHP_EOL);
}

require __DIR__ . '/S3Storage.php';
require __DIR__ . '/MediaIndex.php';

const SYNC_MEDIA_TYPES = [
    'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'],
    'video' => ['mp4', 'webm', 'ogv', 'mov'],
];

try {
    $refreshOrientation = in_array('--refresh-orientation', $argv, true);
    $storage = new S3Storage(require __DIR__ . '/config.php');
    $index = new MediaIndex(require __DIR__ . '/database.php');
    $prefix = $storage->prefixForDirectory('');
    $keys = $storage->listKeys($prefix);
    $syncToken = bin2hex(random_bytes(16));
    $indexed = 0;
    $index->begin();
    foreach ($keys as $key) {
        $content = contentForKey($key);
        if ($content === null) {
            continue;
        }
        $existing = $index->findByKey($key);
        $orientation = $existing['orientation'] ?? null;
        if ($content === 'image' && ($refreshOrientation || $existing === null || $orientation === null)) {
            $orientation = orientationForKey($storage, $key);
        }
        $index->upsert($key, $content, $orientation, $syncToken);
        ++$indexed;
    }
    $deleted = $index->deleteUnseen($prefix, $syncToken);
    $index->commit();
    fwrite(STDOUT, "同步完成：索引 {$indexed} 个对象，移除 {$deleted} 条过期记录。" . PHP_EOL);
} catch (Throwable $exception) {
    if (isset($index) && $index instanceof MediaIndex) {
        $index->rollBackIfNeeded();
    }
    fwrite(STDERR, '同步失败：' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

function contentForKey(string $key): ?string
{
    $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));
    foreach (SYNC_MEDIA_TYPES as $content => $extensions) {
        if (in_array($extension, $extensions, true)) {
            return $content;
        }
    }
    return null;
}

function orientationForKey(S3Storage $storage, string $key): ?string
{
    $bytes = $storage->getObjectRange($key, 'bytes=0-262143');
    $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
    if ($size === false || !isset($size[0], $size[1]) || $size[0] <= 0 || $size[1] <= 0) {
        return null;
    }
    $ratio = $size[0] / $size[1];
    return $ratio > 1.1 ? 'landscape' : ($ratio < 0.9 ? 'portrait' : 'square');
}
