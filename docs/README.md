# myblog 仕様概要

個人用ブログシステム。PHP + MySQL、Composer等の外部依存なし。
Amazon Linux 2023 + Apache + PHP の既存環境に、サブディレクトリ
（例: `https://mochihashi.com/myblog/`）として設置する想定。

## 機能

### 公開側（誰でも閲覧可）

- 記事一覧（新しい順、ページネーション）
- 記事ページ（`/post/{slug}`）
- タグ絞り込み（`/?tag=文化史`）
- キーワード検索（タイトル・本文、`/?q=鼻緒`）
- RSSフィード（`/feed.xml`、直近20件）
- レスポンシブ、ダークモード対応（OS設定に追従）、外部CDN依存なし

### 管理画面（本人のみ）

- パスワードログイン（`/login` → `/admin`）
- 記事の一覧・新規作成・編集・削除
- 画像アップロード（編集画面から、Markdown記法を本文に自動挿入）
- 下書き（status=draft）は公開一覧に出ず、管理者ログイン時のみ閲覧可

### API（AI投稿用）

Bearerトークン認証。AIが調べた内容を直接投稿・更新できる。

## アーキテクチャ

```
app/
├── index.php          フロントコントローラ（ルーティング＋画面）
├── config.php         設定（gitignore対象。config.sample.phpからコピー）
├── config.sample.php  設定サンプル
├── .htaccess          リライト＋config/lib保護
├── lib/
│   ├── bootstrap.php  設定・DB・認証・CSRF・投稿ロジック
│   └── markdown.php   自前Markdownレンダラー
├── assets/style.css
└── uploads/           アップロード画像（スクリプト実行禁止の.htaccess付き）
```

- DBはPDO経由。MySQLが本番想定、SQLiteもconfig切替で利用可（ローカル検証用）
- テーブルは初回アクセス時に自動作成される（`posts` テーブル1つ）
- Markdownは自前実装：見出し・強調・リンク・画像・リスト・引用・
  コードブロック・水平線・表。生HTMLは常にエスケープされる（XSS対策）
- slugは英数字とハイフン。未指定時はタイトルから生成し、
  日本語タイトル等で空になる場合は `post-YYYYMMDD` 形式＋連番
- セキュリティ：管理パスワードは `password_hash`、APIトークンは
  SHA-256ハッシュのみconfigに保存し `hash_equals` で比較、
  CSRFトークン、セッションcookieは httponly / SameSite=Lax /（HTTPS時）Secure、
  画像はMIME検証＋ランダムファイル名

### posts テーブル

| カラム | 型 | 備考 |
|---|---|---|
| id | BIGINT / INTEGER | 主キー |
| slug | VARCHAR(191) | 一意。URL用 |
| title | VARCHAR(500) | |
| body_md | MEDIUMTEXT / TEXT | Markdown本文 |
| tags | VARCHAR(500) | カンマ区切り |
| status | VARCHAR(20) | `published` / `draft` |
| created_at / updated_at | DATETIME | |
| published_at | DATETIME NULL | 初回公開時刻 |

## API仕様

ベースURLは設置先（例: `https://mochihashi.com/myblog`）。
全エンドポイントで `Authorization: Bearer <トークン>` が必須。
レスポンスはJSON。

### 記事作成 `POST /api/posts`

```bash
curl -X POST https://mochihashi.com/myblog/api/posts \
  -H "Authorization: Bearer $MYBLOG_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "title": "鼻緒型の履き物の文化史",
    "body_md": "## 概要\n\n鼻緒のある履き物は…",
    "tags": ["文化史", "履き物"],
    "status": "draft",
    "slug": "hanao-footwear-history"
  }'
```

- `title`（必須）、`body_md`、`tags`（配列またはカンマ区切り文字列）、
  `status`（`published` 既定 / `draft`）、`slug`（任意）
- AI投稿はまず `draft` で入れて、管理画面で確認してから公開する運用がおすすめ
- レスポンス例（201）:

```json
{
  "ok": true,
  "post": {
    "id": 1,
    "slug": "hanao-footwear-history",
    "title": "鼻緒型の履き物の文化史",
    "tags": ["文化史", "履き物"],
    "status": "draft",
    "url": "https://mochihashi.com/myblog/post/hanao-footwear-history",
    "created_at": "2026-12-16 13:00:00",
    "updated_at": "2026-12-16 13:00:00",
    "published_at": null
  }
}
```

### 記事取得 `GET /api/posts/{idまたはslug}`

`post` に加えて `body_md` も返す。

### 記事更新 `PUT` / `PATCH /api/posts/{idまたはslug}`

送ったフィールドだけ更新される。公開する場合は `{"status": "published"}`。

```bash
curl -X PATCH https://mochihashi.com/myblog/api/posts/hanao-footwear-history \
  -H "Authorization: Bearer $MYBLOG_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"status": "published"}'
```

### 記事削除 `DELETE /api/posts/{idまたはslug}`

### 画像アップロード `POST /api/images`

multipart/form-data、フィールド名 `image`（JPEG/PNG/GIF/WebP、上限はconfig）。

```bash
curl -X POST https://mochihashi.com/myblog/api/images \
  -H "Authorization: Bearer $MYBLOG_TOKEN" \
  -F "image=@photo.jpg"
```

レスポンスの `image.markdown`（例: `![](/myblog/uploads/20261216-xxxx.jpg)`）
を本文に貼れば画像が表示される。`image.url` は絶対URL。

### エラー

- 401: トークン不正・未指定
- 400: 入力エラー（`{"error": "..."}`）
- 404: 記事なし

## ローカルでの動作確認

SQLiteで手軽に試せる。

```bash
cd app
cp config.sample.php config.php
# config.php を編集: db_dsn を sqlite に、base_path と site_url を空に、
# admin_password_hash と api_token_hash を生成して設定
php -S localhost:8000 index.php
# http://localhost:8000/ を開く
```
