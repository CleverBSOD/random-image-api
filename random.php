Exit code: 0
Wall time: 1.2 seconds
Output:
<?php
declare(strict_types=1);

require __DIR__ . '/S3Storage.php';
require __DIR__ . '/MediaIndex.php';

const MEDIA_TYPES = [
    'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'],
    'video' => ['mp4', 'webm', 'ogv', 'mov'],
];

try {
    $storage = new S3Storage(require __DIR__ . '/config.php');
    $index = new MediaIndex(require __DIR__ . '/database.php');
    $content = parseContent((string) ($_GET['content'] ?? 'image'));
    $type = validateChoice('type', (string) ($_GET['type'] ?? 'path'), ['path', 'url', 'img']);
    $form = validateChoice('form', (string) ($_GET['form'] ?? 'json'), ['json', 'text']);
    $orientation = validateChoice('orientation', (string) ($_GET['orientation'] ?? ''), ['', 'landscape', 'portrait', 'square', 'auto']);

    if ($orientation === 'auto') {
        header('Accept-CH: Sec-CH-Viewport-Width, Sec-CH-Viewport-Height');
        header('Vary: Sec-CH-Viewport-Width, Sec-CH-Viewport-Height, User-Agent');
    }

    $prefix = $storage->prefixForDirectory((string) ($_GET['dir'] ?? ''));
    $requestedOrientation = $orientation === 'auto' ? detectOrientation() : ($orientation === '' ? null : $orientation);
    $media = $index->findRandom($prefix, $content, $requestedOrientation);
    // Auto mode falls back to any orientation; manual selection remains strict.
    if ($media === null && $orientation === 'auto') {
        $media = $index->findRandom($prefix, $content, null);
    }
    if ($media === null) {
        throw new ApiException(404, '没有找到符合条件的媒体文件。');
    }

    $key = $media['object_key'];
    if ($type === 'img') {
        header('Cache-Control: no-store');
        header('Location: ' . $storage->objectUrl($key), true, 302);
        exit;
    }
    respondSuccess($type === 'url' ? $storage->objectUrl($key) : $storage->objectPath($key), $form);
} catch (ApiException $exception) {
    respondError($exception->status, $exception->getMessage());
} catch (Throwable $exception) {
    error_log('Random S3 API: ' . $exception->getMessage());
    respondError(500, '服务器处理请求时发生错误。');
}

/** @return list<string> */
function parseContent(string $value): array
{
    $parts = array_values(array_unique(array_filter(array_map(
        static fn (string $item): string => strtolower(trim($item)),
        explode(',', $value)
    ))));
    if ($parts === []) {
        throw new ApiException(400, 'content 不能为空。');
    }
    foreach ($parts as $part) {
        if (!array_key_exists($part, MEDIA_TYPES)) {
            throw new ApiException(400, 'content 仅支持 image 和 video，多个值请用逗号分隔。');
        }
    }
    return $parts;
}

/** @param list<string> $allowed */
function validateChoice(string $name, string $value, array $allowed): string
{
    $value = strtolower(trim($value));
    if (!in_array($value, $allowed, true)) {
        throw new ApiException(400, $name . ' 参数值不受支持。');
    }
    return $value;
}

function detectOrientation(): ?string
{
    $width = clientHintNumber('HTTP_SEC_CH_VIEWPORT_WIDTH');
    $height = clientHintNumber('HTTP_SEC_CH_VIEWPORT_HEIGHT');
    if ($width !== null && $height !== null && $height > 0) {
        $ratio = $width / $height;
        return $ratio > 1.1 ? 'landscape' : ($ratio < 0.9 ? 'portrait' : 'square');
    }
    $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($userAgent === '') {
        return null;
    }
    return preg_match('/Mobi|Android|iPhone|iPad|iPod|Windows Phone/i', $userAgent) === 1 ? 'portrait' : 'landscape';
}

function clientHintNumber(string $key): ?int
{
    $value = (string) ($_SERVER[$key] ?? '');
    return preg_match('/\d+/', $value, $match) === 1 ? (int) $match[0] : null;
}

function respondSuccess(string $url, string $form): never
{
    if ($form === 'text') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $url;
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['url' => $url], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function respondError(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

