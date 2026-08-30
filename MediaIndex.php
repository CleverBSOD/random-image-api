<?php
declare(strict_types=1);

final class MediaIndex
{
    private PDO $pdo;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $dsn = (string) ($config['db_dsn'] ?? '');
        if ($dsn === '') {
            throw new ApiException(500, '请配置 RANDOM_DB_DSN。');
        }
        try {
            $this->pdo = new PDO(
                $dsn,
                (string) ($config['db_user'] ?? ''),
                (string) ($config['db_password'] ?? ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        } catch (PDOException $exception) {
            throw new ApiException(500, '无法连接随机图索引数据库。');
        }
    }

    /** @param list<string> $content */
    public function findRandom(string $prefix, array $content, ?string $orientation): ?array
    {
        [$where, $params] = $this->criteria($prefix, $content, $orientation);
        $token = random_int(0, 2147483647);
        $row = $this->selectOne($where . ' AND random_token >= :random_token', $params + ['random_token' => $token]);
        return $row ?? $this->selectOne($where . ' AND random_token < :random_token', $params + ['random_token' => $token]);
    }

    public function findByKey(string $key): ?array
    {
        $statement = $this->pdo->prepare('SELECT object_key, content, orientation FROM random_media WHERE object_hash = :hash');
        $statement->execute(['hash' => hash('sha256', $key)]);
        return $statement->fetch() ?: null;
    }

    public function begin(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBackIfNeeded(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function upsert(string $key, string $content, ?string $orientation, string $syncToken): void
    {
        $values = [
            'object_hash' => hash('sha256', $key),
            'object_key' => $key,
            'content' => $content,
            'orientation' => $orientation,
            'random_token' => random_int(0, 2147483647),
            'sync_token' => $syncToken,
        ];
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $sql = 'INSERT INTO random_media (object_hash, object_key, content, orientation, random_token, sync_token) '
                . 'VALUES (:object_hash, :object_key, :content, :orientation, :random_token, :sync_token) '
                . 'ON DUPLICATE KEY UPDATE object_key = VALUES(object_key), content = VALUES(content), '
                . 'orientation = COALESCE(VALUES(orientation), orientation), sync_token = VALUES(sync_token), updated_at = CURRENT_TIMESTAMP';
        } else {
            $sql = 'INSERT INTO random_media (object_hash, object_key, content, orientation, random_token, sync_token) '
                . 'VALUES (:object_hash, :object_key, :content, :orientation, :random_token, :sync_token) '
                . 'ON CONFLICT(object_hash) DO UPDATE SET object_key = excluded.object_key, content = excluded.content, '
                . 'orientation = COALESCE(excluded.orientation, random_media.orientation), '
                . 'sync_token = excluded.sync_token, updated_at = CURRENT_TIMESTAMP';
        }
        $this->pdo->prepare($sql)->execute($values);
    }

    public function deleteUnseen(string $prefix, string $syncToken): int
    {
        $statement = $this->pdo->prepare("DELETE FROM random_media WHERE object_key LIKE :prefix ESCAPE '!' AND sync_token <> :sync_token");
        $statement->execute(['prefix' => $this->likePrefix($prefix), 'sync_token' => $syncToken]);
        return $statement->rowCount();
    }

    /** @param list<string> $content @return array{0:string,1:array<string, mixed>} */
    private function criteria(string $prefix, array $content, ?string $orientation): array
    {
        $where = ["object_key LIKE :prefix ESCAPE '!'"];
        $params = ['prefix' => $this->likePrefix($prefix)];
        $placeholders = [];
        foreach ($content as $index => $value) {
            $name = 'content_' . $index;
            $placeholders[] = ':' . $name;
            $params[$name] = $value;
        }
        $where[] = 'content IN (' . implode(', ', $placeholders) . ')';
        if ($orientation !== null) {
            $where[] = 'orientation = :orientation';
            $params['orientation'] = $orientation;
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string, mixed> $params */
    private function selectOne(string $where, array $params): ?array
    {
        $statement = $this->pdo->prepare('SELECT object_key, content, orientation FROM random_media WHERE ' . $where . ' ORDER BY random_token ASC LIMIT 1');
        $statement->execute($params);
        return $statement->fetch() ?: null;
    }

    private function likePrefix(string $prefix): string
    {
        return strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
