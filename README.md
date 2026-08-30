# 随机图 API（S3 兼容存储 / PHP / 数据库索引）
之前的随机图片api因不好维护已经废弃，这是新的随机图片api
## 架构

```text
Cron: sync.php ── ListObjectsV2 ──> S3 / R2 / MinIO
       │                              │
       └── 写入对象键、类型、方向 ───> 数据库索引

访问 /random ── 索引查询 ──> 302 到 CDN 或 S3 临时签名 URL
```

## 运行环境与权限

- PHP 8.1+，启用 `curl`、`SimpleXML` 与对应的 PDO 驱动（`pdo_sqlite`、`pdo_mysql` 或 `pdo_pgsql`）。
- Web 接口只需数据库读取权限。私有桶返回临时 URL 时，还需要 S3 的 `GetObject` 签名凭证。
- `sync.php` 的凭证需要 `ListBucket`；首次同步或使用 `--refresh-orientation` 时还需要 `GetObject`，用于读取图片前 256 KiB 并记录方向。
- Access Key、Secret Key 与数据库密码只配置在服务器环境变量中。

## 1. 创建索引表

SQLite：

```bash
sqlite3 /var/lib/random-image-api/index.sqlite < schema-sqlite.sql
```

MySQL：

```bash
mysql -u your_user -p random_image < schema-mysql.sql
```

PostgreSQL：

```bash
psql -U your_user -d random_image -f schema-postgresql.sql
```

## 2. 配置环境变量

| 变量 | 必需 | 说明 |
| --- | --- | --- |
| `RANDOM_DB_DSN` | 是 | SQLite：`sqlite:/var/lib/random-image-api/index.sqlite`；MySQL：`mysql:host=127.0.0.1;dbname=random_image;charset=utf8mb4`；PostgreSQL：`pgsql:host=postgres;port=5432;dbname=random_image`。 |
| `RANDOM_DB_USER`、`RANDOM_DB_PASSWORD` | MySQL / PostgreSQL 是 | SQLite 留空。 |
| `S3_ENDPOINT` | 是 | S3 API Endpoint，例如 `https://s3.example.com`，不可带路径。 |
| `S3_BUCKET` | 是 | Bucket 名称。 |
| `S3_REGION` | 否 | SigV4 Region，默认 `us-east-1`。按存储商要求设置。 |
| `S3_ACCESS_KEY`、`S3_SECRET_KEY` | 私有桶通常是 | 两者必须同时设置。 |
| `S3_SESSION_TOKEN` | 否 | STS 临时凭证时使用。 |
| `S3_ADDRESSING_STYLE` | 否 | `path`（默认，`endpoint/bucket/key`）或 `virtual`（`bucket.endpoint/key`）。 |
| `S3_PREFIX` | 否 | 只索引此前缀，例如 `wallpapers`。建议配置以限制同步范围。 |
| `S3_PUBLIC_BASE_URL` | 否 | 公共桶或 CDN 基址，如 `https://img.example.com`。未设置时，私有桶返回临时签名 URL。 |
| `S3_PRESIGN_TTL` | 否 | 临时 URL 有效期（秒），默认 `3600`，最大 `604800`。 |
| `S3_LIST_MAX_PAGES` | 否 | 每次同步最多列出页数（每页 1000），默认 `20`。 |
| `S3_REQUEST_TIMEOUT` | 否 | S3 请求超时秒数，默认 `15`。 |

常见地址格式：

```dotenv
# MinIO
S3_ENDPOINT=https://minio.example.com
S3_BUCKET=images
S3_REGION=us-east-1
S3_ADDRESSING_STYLE=path

# Cloudflare R2
S3_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
S3_BUCKET=images
S3_REGION=auto
S3_ADDRESSING_STYLE=virtual
```

## 3. 首次同步与定时更新

在项目目录执行：

```bash
php sync.php
```

首次同步会从 S3 扫描对象并将图片方向写入数据库。对象键不变时，后续同步会复用已保存的方向，避免再次读取图片；对象内容被同名覆盖后，执行：

```bash
php sync.php --refresh-orientation
```

每 10 分钟同步一次的 Cron 示例：

```cron
*/10 * * * * cd /var/www/random-image-api && /usr/bin/php sync.php >> /var/log/random-image-sync.log 2>&1
```

## API

- 端点：`GET /random`；Apache 未启用重写时使用 `/random.php`。
- 项目中的 `.htaccess` 会将 `/random` 重写到 `random.php`。
- `dir` 会直接转为 `S3_PREFIX` 下的对象前缀；数据库索引会查询该前缀及其全部子前缀。

| 参数名 | 类型 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `content` | string | `image` | `image`、`video`，多个值用逗号分隔。 |
| `type` | string | `path` | `path` 返回对象路径；`url` 返回完整 CDN/临时签名 URL；`img` 302 跳转至原始对象。 |
| `form` | string | `json` | `json` 或 `text`；`type=img` 时无效。 |
| `dir` | string | — | `S3_PREFIX` 下的相对对象前缀，禁止 `..`。 |
| `orientation` | string | — | `landscape`、`portrait`、`square` 或 `auto`。 |

示例：

```bash
curl 'https://your.domain/random?type=url&form=text'
curl 'https://your.domain/random?dir=wallpaper&orientation=portrait'
curl -L 'https://your.domain/random?type=img&orientation=landscape' --output random-image.jpg
```

```html
<img src="https://your.domain/random?type=img&orientation=landscape" alt="随机背景">
```

`orientation=auto` 优先使用 Client Hints 判定横竖比，缺少时根据 User-Agent 判断设备方向；不存在匹配方向时会降级为任意媒体。手动方向筛选没有匹配项时返回 `404`。

# 通过 1Panel 部署

这套文件默认使用 SQLite 索引，运行时由三个容器组成：`web`（Apache + PHP）、`sync` 和一次性的 `init-db`。媒体文件仍保留在 S3、R2 或 MinIO；Docker 卷只保存索引数据库。

## 在服务器准备项目

将整个项目目录上传到服务器，例如：

```bash
mkdir -p /opt/1panel/apps/random-image-api
# 上传项目文件到此目录
cd /opt/1panel/apps/random-image-api
cp .env.example .env
chmod 600 .env
```

编辑 `.env`，填写 S3 凭证、桶名称和 Endpoint。密钥只应存在于服务器上的 `.env` 或 1Panel 的环境变量配置中。

## 在 1Panel 创建编排

1. 打开 **容器 → 编排 → 创建编排**。
2. 名称填写 `random-image-api`，构建目录选择项目目录，Compose 内容使用 `docker-compose.yml`。
3. 确认 `.env` 已在构建目录中，再点击 **确认**。编排只依赖项目根目录的 `Dockerfile` 和源码来构建 PHP 镜像，**不会**拉取 `random-image-api:latest`；首次创建会初始化 `index.sqlite`。
4. 打开编排日志，确认 `sync` 服务输出“同步完成”。首轮同步可能需要较长时间。

编排只将 Web 容器绑定到 `127.0.0.1:8080`。若 `8080` 已被占用，请修改 `.env` 的 `HTTP_PORT`。

## 配置域名与 HTTPS

1. 在 **网站 → 网站 → 创建网站** 中建立域名，例如 `random.example.com`。
2. 在该网站的 **反向代理** 中，代理到 `http://127.0.0.1:8080`。
3. 申请并启用 HTTPS 证书，设置 HTTP 自动跳转 HTTPS。

测试：

```bash
curl https://random.example.com/healthz
curl 'https://random.example.com/random?type=url&form=text'
curl -L 'https://random.example.com/random?type=img&orientation=landscape' -o random-image
```

## 使用 MySQL 或 PostgreSQL（可选）

将 `RANDOM_DB_DSN` 改为对应连接串，并设置 `RANDOM_DB_USER` 和 `RANDOM_DB_PASSWORD`。然后先在 1Panel 数据库中导入 `schema-mysql.sql` 或 `schema-postgresql.sql`，再启动编排。`init-db` 检测到外部数据库时不会创建表。


