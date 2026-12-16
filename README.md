# myblog

個人用ブログシステム（PHP + MySQL、外部依存なし）。
日常の疑問をAIに調べてもらった内容を保管して読み返すためのブログ。

- 公開記事のみ。投稿・編集は管理者（本人）のみ、閲覧は誰でも可、コメントなし
- 記事はMarkdown（画像対応）
- AIが直接投稿できるトークン認証API付き（記事作成・更新・画像アップロード）
- サブディレクトリ（例: `https://mochihashi.com/myblog/`）で動作

## 構成

```
myblog/
├── app/     PHPアプリケーション（この中身をWeb公開ディレクトリに置く）
└── docs/    ドキュメント
    ├── README.md   仕様概要・アーキテクチャ・API仕様
    └── INSTALL.md  設置手順（AL2023 + Apache + MySQL + PHP）
```

まず [docs/INSTALL.md](docs/INSTALL.md) を見て設置し、
仕様とAPIの使い方は [docs/README.md](docs/README.md) を参照。
