# myblog 設置手順

対象環境: Amazon Linux 2023 + Apache (httpd) + MySQL + PHP（既存）。
設置先の例: `https://mochihashi.com/myblog/`
（ドキュメントルート配下の `myblog/` ディレクトリに `app/` の中身を置く）

以下、ドキュメントルートを `/var/www/html` と仮定する。
実際のパスに読み替えること。

## 1. 前提確認

```bash
php -v                 # PHP 8.1 以上を推奨（8.0でも可）
php -m | grep -iE 'pdo_mysql|mbstring|fileinfo'
httpd -v
```

不足モジュールがあれば:

```bash
sudo dnf install -y php-pdo php-mysqlnd php-mbstring
sudo systemctl restart httpd
```

Apache側で `mod_rewrite` が有効で、設置ディレクトリに対して
`AllowOverride All`（最低限 `FileInfo`）が許可されている必要がある。
既存のVirtualHost設定を確認:

```apache
<Directory /var/www/html>
    AllowOverride All
    Require all granted
</Directory>
```

`AllowOverride None` だと `.htaccess` が効かず、記事ページ等の
URL（`/myblog/post/...`）が404になる。

## 2. データベース作成

```sql
CREATE DATABASE myblog CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'myblog'@'localhost' IDENTIFIED BY '強いパスワード';
GRANT ALL PRIVILEGES ON myblog.* TO 'myblog'@'localhost';
FLUSH PRIVILEGES;
```

テーブルは初回アクセス時にアプリが自動作成するので、手作業は不要。
参考までに、作成されるテーブル定義は以下:

```sql
CREATE TABLE posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(191) NOT NULL,
    title VARCHAR(500) NOT NULL,
    body_md MEDIUMTEXT NOT NULL,
    tags VARCHAR(500) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'published',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    published_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_posts_slug (slug),
    KEY idx_posts_status_pub (status, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

## 3. ファイル配置

リポジトリの `app/` の中身を `/var/www/html/myblog/` に置く。

```bash
# 例: サーバー上でcloneした場合
cd /var/www/html
sudo git clone <リポジトリURL> myblog-src
sudo cp -a myblog-src/app/. myblog/
```

またはローカルから rsync / scp で `app/` の中身を転送してもよい。
更新時も同じ要領（`config.php` と `uploads/` は上書きしないこと）。

## 4. 設定ファイル

```bash
cd /var/www/html/myblog
cp config.sample.php config.php
```

`config.php` を編集する:

- `site_title` / `site_description`: ブログ名と説明
- `site_url`: `https://mochihashi.com/myblog`（末尾スラッシュなし）
- `base_path`: `/myblog`（サブディレクトリ名に合わせる）
- `db_dsn` / `db_user` / `db_pass`: 手順2のDB情報
- `admin_password_hash`: 管理画面パスワードのハッシュを生成して設定

  ```bash
  php -r "echo password_hash('管理画面パスワード', PASSWORD_DEFAULT), PHP_EOL;"
  ```

- `api_token_hash`: AI投稿用トークンのSHA-256ハッシュを設定

  ```bash
  # トークン生成（この文字列自体をAI側に渡す。漏らさないこと）
  php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
  # ハッシュ化して config.php に書く
  php -r "echo hash('sha256', '生成したトークン'), PHP_EOL;"
  ```

`config.php` はgitignore対象。リポジトリにコミットしないこと。
権限はWebサーバーが読める範囲で最小に:

```bash
sudo chown root:apache config.php
sudo chmod 640 config.php
```

## 5. uploads ディレクトリの権限

画像アップロード先。Apache（apacheユーザー）が書き込める必要がある。

```bash
sudo chown -R apache:apache /var/www/html/myblog/uploads
sudo chmod 775 /var/www/html/myblog/uploads
```

SELinuxが有効な場合は書き込みコンテキストも付与:

```bash
sudo semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/html/myblog/uploads(/.*)?'
sudo restorecon -R /var/www/html/myblog/uploads
```

（`semanage` が無ければ `sudo dnf install -y policycoreutils-python-utils`）

## 6. 動作確認

1. `https://mochihashi.com/myblog/` を開き、記事一覧（最初は空）が表示される
2. `https://mochihashi.com/myblog/login` から管理画面にログインできる
3. 新規記事を作成して公開し、記事ページ・タグ・検索・RSS（`/feed.xml`）を確認
4. 編集画面から画像をアップロードできる
5. API投稿を試す:

   ```bash
   curl -X POST https://mochihashi.com/myblog/api/posts \
     -H "Authorization: Bearer <トークン>" \
     -H "Content-Type: application/json" \
     -d '{"title":"テスト","body_md":"本文です","status":"draft"}'
   ```

6. `https://mochihashi.com/myblog/config.php` が403/404になること
   （.htaccessで拒否している）

## トラブルシューティング

- **記事ページが404**: `AllowOverride` と `mod_rewrite` を確認（手順1）。
  `base_path` が実際のサブディレクトリと一致しているかも確認。
- **リンク先が `/post/...` になってしまう**: `base_path` 未設定または不一致。
  `/myblog` のように先頭スラッシュ付きで設定する。
- **画像アップロード失敗**: `uploads/` の所有者・権限・SELinux（手順5）。
  PHPの `upload_max_filesize` / `post_max_size`（php.ini）も確認。
- **DB接続エラー**: `db_dsn` のdbname、`db_user`/`db_pass`、
  MySQLユーザーの権限を確認。`php -m` に `pdo_mysql` があるかも確認。
- **文字化け**: DBの文字セットが utf8mb4 か確認（手順2）。

## バックアップ

- DB: `mysqldump -u myblog -p myblog > myblog-$(date +%F).sql`
- 画像: `uploads/` ディレクトリごとコピー
- 設定: `config.php`（パスワード・トークンのハッシュ含むので保管に注意）

> セッションはDB（`sessions`テーブル、初回アクセス時に自動作成）に保存されます。
> サーバーの `session.save_path` が書き込み不可でもログイン／CSRFが壊れません。
