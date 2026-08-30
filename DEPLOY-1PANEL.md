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

## 日常运维

- 调整 `SYNC_INTERVAL_SECONDS` 后，重建编排以应用新间隔。
- 更新代码后在 1Panel 重建编排；名为 `index-data` 的卷会保留索引。
- 需要完整重新识别已存在图片方向时，在 `sync` 容器执行：`php /var/www/html/sync.php --refresh-orientation`。
