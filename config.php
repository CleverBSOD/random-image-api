<?php
declare(strict_types=1);

/*
 * All secrets must be configured as server-side environment variables.
 * Do not put this file or its values in browser JavaScript.
 */
return [
    // Required, e.g. https://s3.example.com or https://<account>.r2.cloudflarestorage.com
    's3_endpoint' => getenv('S3_ENDPOINT') ?: '',
    's3_bucket' => getenv('S3_BUCKET') ?: '',
    's3_region' => getenv('S3_REGION') ?: 'us-east-1',
    's3_access_key' => getenv('S3_ACCESS_KEY') ?: '',
    's3_secret_key' => getenv('S3_SECRET_KEY') ?: '',
    's3_session_token' => getenv('S3_SESSION_TOKEN') ?: '',

    // path: https://endpoint/bucket/key; virtual: https://bucket.endpoint/key
    's3_addressing_style' => getenv('S3_ADDRESSING_STYLE') ?: 'path',
    // Only objects under this prefix are considered. Leave empty for the bucket root.
    's3_prefix' => getenv('S3_PREFIX') ?: '',

    // Optional public bucket/CDN base URL. Example: https://img.example.com
    // When unset, authenticated requests return a temporary SigV4 URL instead.
    'public_base_url' => getenv('S3_PUBLIC_BASE_URL') ?: '',
    'presign_ttl' => (int) (getenv('S3_PRESIGN_TTL') ?: 3600),

    // Used by sync.php only. Use s3_prefix to keep offline synchronization bounded.
    'list_max_pages' => (int) (getenv('S3_LIST_MAX_PAGES') ?: 20),
    'request_timeout' => (int) (getenv('S3_REQUEST_TIMEOUT') ?: 15),
];
