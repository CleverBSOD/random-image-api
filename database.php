<?php
declare(strict_types=1);

/* SQLite example:     sqlite:/var/lib/random-image-api/index.sqlite
 * MySQL example:      mysql:host=127.0.0.1;dbname=random_image;charset=utf8mb4
 * PostgreSQL example: pgsql:host=postgres;port=5432;dbname=random_image
 */
return [
    'db_dsn' => getenv('RANDOM_DB_DSN') ?: '',
    'db_user' => getenv('RANDOM_DB_USER') ?: '',
    'db_password' => getenv('RANDOM_DB_PASSWORD') ?: '',
];
