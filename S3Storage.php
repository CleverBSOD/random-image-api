<?php
declare(strict_types=1);

final class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

final class S3Storage
{
    /** @var array<string, mixed> */
    private array $config;
    private string $endpoint;
    private string $bucket;
    private string $rootPrefix;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $this->config = $config;
        $this->endpoint = rtrim((string) ($config['s3_endpoint'] ?? ''), '/');
        $this->bucket = (string) ($config['s3_bucket'] ?? '');
        if (!filter_var($this->endpoint, FILTER_VALIDATE_URL) || $this->bucket === '') {
            throw new ApiException(500, '请配置 S3_ENDPOINT 和 S3_BUCKET。');
        }
        $endpointPath = (string) (parse_url($this->endpoint, PHP_URL_PATH) ?? '');
        if ($endpointPath !== '' && $endpointPath !== '/') {
            throw new ApiException(500, 'S3_ENDPOINT 只能包含协议和主机，不能包含路径。');
        }
        if (!in_array($this->addressingStyle(), ['path', 'virtual'], true)) {
            throw new ApiException(500, 'S3_ADDRESSING_STYLE 必须为 path 或 virtual。');
        }
        $accessKey = (string) ($config['s3_access_key'] ?? '');
        $secretKey = (string) ($config['s3_secret_key'] ?? '');
        if (($accessKey === '') !== ($secretKey === '')) {
            throw new ApiException(500, 'S3_ACCESS_KEY 和 S3_SECRET_KEY 必须同时配置。');
        }
        $this->rootPrefix = $this->normalisePrefix((string) ($config['s3_prefix'] ?? ''));
    }

    public function prefixForDirectory(string $directory): string
    {
        $directory = trim(str_replace('\\', '/', $directory), '/');
        if ($directory === '') {
            return $this->rootPrefix;
        }
        foreach (explode('/', $directory) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                throw new ApiException(400, 'dir 必须是存储前缀下的相对路径。');
            }
        }
        return $this->rootPrefix . $directory . '/';
    }

    /** @return list<string> */
    public function listKeys(string $prefix): array
    {
        $keys = [];
        $token = null;
        $page = 0;
        do {
            if (++$page > max(1, (int) ($this->config['list_max_pages'] ?? 20))) {
                throw new ApiException(400, '对象数量超过扫描上限；请设置 S3_PREFIX 或提高 S3_LIST_MAX_PAGES。');
            }
            $params = ['list-type' => '2', 'prefix' => $prefix, 'encoding-type' => 'url', 'max-keys' => '1000'];
            if ($token !== null) {
                $params['continuation-token'] = $token;
            }
            [$status, $body] = $this->request('GET', '', $params);
            if ($status < 200 || $status >= 300) {
                throw new ApiException(502, '读取 S3 对象列表失败（HTTP ' . $status . '）。');
            }
            [$pageKeys, $token] = $this->parseListXml($body);
            array_push($keys, ...$pageKeys);
        } while ($token !== null);
        return array_values(array_unique($keys));
    }

    public function getObjectRange(string $key, string $range): string
    {
        [$status, $body] = $this->request('GET', $key, [], ['range' => $range]);
        return ($status === 200 || $status === 206) ? $body : '';
    }

    public function objectPath(string $key): string
    {
        return '/' . $this->encodeKey($key);
    }

    public function objectUrl(string $key): string
    {
        $publicBaseUrl = rtrim((string) ($this->config['public_base_url'] ?? ''), '/');
        if ($publicBaseUrl !== '') {
            if (!filter_var($publicBaseUrl, FILTER_VALIDATE_URL)) {
                throw new ApiException(500, 'S3_PUBLIC_BASE_URL 不是有效 URL。');
            }
            return $publicBaseUrl . $this->objectPath($key);
        }
        return $this->isAuthenticated() ? $this->presignedGetUrl($key) : $this->objectEndpointUrl($key);
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $key, array $params = [], array $extraHeaders = []): array
    {
        $url = $this->objectEndpointUrl($key);
        $query = $this->canonicalQuery($params);
        $headers = [];
        foreach ($extraHeaders as $name => $value) {
            $headers[strtolower($name)] = trim($value);
        }
        if ($this->isAuthenticated()) {
            $now = gmdate('Ymd\\THis\\Z');
            $date = substr($now, 0, 8);
            $headers['host'] = $this->hostHeader($url);
            $headers['x-amz-content-sha256'] = hash('sha256', '');
            $headers['x-amz-date'] = $now;
            $sessionToken = (string) ($this->config['s3_session_token'] ?? '');
            if ($sessionToken !== '') {
                $headers['x-amz-security-token'] = $sessionToken;
            }
            ksort($headers);
            $canonicalHeaders = '';
            foreach ($headers as $name => $value) {
                $canonicalHeaders .= $name . ':' . preg_replace('/\\s+/', ' ', $value) . "\n";
            }
            $signedHeaders = implode(';', array_keys($headers));
            $scope = $date . '/' . $this->region() . '/s3/aws4_request';
            $canonicalRequest = $method . "\n" . $this->canonicalUri($key) . "\n" . $query . "\n"
                . $canonicalHeaders . "\n" . $signedHeaders . "\n" . hash('sha256', '');
            $stringToSign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
            $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));
            $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey() . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        }
        return $this->curl($method, $url . ($query === '' ? '' : '?' . $query), $headers);
    }

    private function presignedGetUrl(string $key): string
    {
        $url = $this->objectEndpointUrl($key);
        $now = gmdate('Ymd\\THis\\Z');
        $date = substr($now, 0, 8);
        $scope = $date . '/' . $this->region() . '/s3/aws4_request';
        $params = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->accessKey() . '/' . $scope,
            'X-Amz-Date' => $now,
            'X-Amz-Expires' => (string) min(604800, max(1, (int) ($this->config['presign_ttl'] ?? 3600))),
            'X-Amz-SignedHeaders' => 'host',
        ];
        $sessionToken = (string) ($this->config['s3_session_token'] ?? '');
        if ($sessionToken !== '') {
            $params['X-Amz-Security-Token'] = $sessionToken;
        }
        $query = $this->canonicalQuery($params);
        $canonicalRequest = "GET\n" . $this->canonicalUri($key) . "\n" . $query . "\n"
            . 'host:' . $this->hostHeader($url) . "\n\nhost\nUNSIGNED-PAYLOAD";
        $stringToSign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));
        return $url . '?' . $query . '&X-Amz-Signature=' . rawurlencode($signature);
    }

    private function objectEndpointUrl(string $key): string
    {
        if ($this->addressingStyle() === 'virtual') {
            $endpoint = preg_replace('~^(https?://)~i', '$1' . $this->bucket . '.', $this->endpoint, 1) ?? $this->endpoint;
            return $endpoint . '/' . $this->encodeKey($key);
        }
        return $this->endpoint . '/' . rawurlencode($this->bucket) . '/' . $this->encodeKey($key);
    }

    private function canonicalUri(string $key): string
    {
        return $this->addressingStyle() === 'virtual'
            ? '/' . $this->encodeKey($key)
            : '/' . rawurlencode($this->bucket) . '/' . $this->encodeKey($key);
    }

    private function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    private function normalisePrefix(string $prefix): string
    {
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        return $prefix === '' ? '' : $prefix . '/';
    }

    private function addressingStyle(): string
    {
        return strtolower((string) ($this->config['s3_addressing_style'] ?? 'path'));
    }

    private function region(): string
    {
        return (string) ($this->config['s3_region'] ?? 'us-east-1');
    }

    private function accessKey(): string
    {
        return (string) $this->config['s3_access_key'];
    }

    private function isAuthenticated(): bool
    {
        return $this->accessKey() !== '';
    }

    private function signingKey(string $date): string
    {
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . (string) $this->config['s3_secret_key'], true);
        $regionKey = hash_hmac('sha256', $this->region(), $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        return hash_hmac('sha256', 'aws4_request', $serviceKey, true);
    }

    private function canonicalQuery(array $params): string
    {
        $entries = [];
        foreach ($params as $name => $value) {
            $entries[] = [rawurlencode((string) $name), rawurlencode((string) $value)];
        }
        usort($entries, static fn (array $a, array $b): int => $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0]);
        return implode('&', array_map(static fn (array $entry): string => $entry[0] . '=' . $entry[1], $entries));
    }

    private function hostHeader(string $url): string
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            throw new ApiException(500, 'S3_ENDPOINT 缺少主机名。');
        }
        return $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** @return array{0:int,1:string} */
    private function curl(string $method, string $url, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new ApiException(500, '此 PHP 环境缺少 cURL 扩展。');
        }
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, (int) ($this->config['request_timeout'] ?? 15))),
            CURLOPT_TIMEOUT => max(1, (int) ($this->config['request_timeout'] ?? 15)),
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($body === false) {
            throw new ApiException(502, '请求 S3 失败：' . ($error === '' ? '网络错误。' : $error));
        }
        return [$status, $body];
    }

    /** @return array{0:list<string>,1:?string} */
    private function parseListXml(string $body): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new ApiException(502, 'S3 返回的对象列表不是有效 XML。');
        }
        $namespaces = $xml->getDocNamespaces(true);
        $root = isset($namespaces['']) ? $xml->children($namespaces['']) : $xml;
        $keys = [];
        foreach ($root->Contents as $contents) {
            $key = rawurldecode((string) $contents->Key);
            if ($key !== '' && !str_ends_with($key, '/')) {
                $keys[] = $key;
            }
        }
        $isTruncated = strtolower((string) $root->IsTruncated) === 'true';
        $token = $isTruncated ? rawurldecode((string) $root->NextContinuationToken) : null;
        if ($isTruncated && ($token === null || $token === '')) {
            throw new ApiException(502, 'S3 列表分页缺少 continuation token。');
        }
        return [$keys, $token];
    }
}
