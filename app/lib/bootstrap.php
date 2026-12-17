<?php
// Bootstrap: config, DB, helpers, auth, CSRF.

declare(strict_types=1);

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "config.php がありません。config.sample.php をコピーして設定してください。\n";
    echo "See docs/INSTALL.md\n";
    exit;
}
$CONFIG = require $configFile;

function cfg(string $key, $default = null)
{
    global $CONFIG;
    return $CONFIG[$key] ?? $default;
}

// ---- Languages ----
// Japanese is the default (no URL prefix); others use /ko/, /zh/, /en/.
const LANGS = ['ja', 'ko', 'zh', 'en'];
const LANG_NAMES = ['ja' => '日本語', 'ko' => '한국어', 'zh' => '中文', 'en' => 'English'];

function valid_lang($lang): string
{
    return in_array($lang, LANGS, true) ? $lang : 'ja';
}

function lang_prefix(string $lang): string
{
    return $lang === 'ja' ? '' : '/' . $lang;
}

function site_title_for(string $lang): string
{
    $titles = cfg('site_titles', []);
    if (is_array($titles) && !empty($titles[$lang])) {
        return (string)$titles[$lang];
    }
    return (string)cfg('site_title', 'My Blog');
}

function site_description_for(string $lang): string
{
    $descs = cfg('site_descriptions', []);
    if (is_array($descs) && !empty($descs[$lang])) {
        return (string)$descs[$lang];
    }
    return $lang === 'ja' ? (string)cfg('site_description', '') : '';
}

function t(string $key, string $lang): string
{
    static $strings = [
        'search' => ['ja' => '検索', 'ko' => '검색', 'zh' => '搜索', 'en' => 'Search'],
        'tag' => ['ja' => 'タグ', 'ko' => '태그', 'zh' => '标签', 'en' => 'Tag'],
        'search_results' => ['ja' => '検索', 'ko' => '검색', 'zh' => '搜索', 'en' => 'Search'],
        'no_posts' => ['ja' => '記事がありません。', 'ko' => '글이 없습니다.', 'zh' => '暂无文章。', 'en' => 'No posts yet.'],
        'not_found' => ['ja' => '記事が見つかりません', 'ko' => '글을 찾을 수 없습니다', 'zh' => '找不到文章', 'en' => 'Post not found'],
        'page_not_found' => ['ja' => 'ページが見つかりません', 'ko' => '페이지를 찾을 수 없습니다', 'zh' => '找不到页面', 'en' => 'Page not found'],
        'back_to_list' => ['ja' => '← 記事一覧へ', 'ko' => '← 글 목록으로', 'zh' => '← 返回文章列表', 'en' => '← Back to list'],
        'prev_post' => ['ja' => '前の記事', 'ko' => '이전 글', 'zh' => '上一篇', 'en' => 'Previous post'],
        'next_post' => ['ja' => '次の記事', 'ko' => '다음 글', 'zh' => '下一篇', 'en' => 'Next post'],
        'draft' => ['ja' => '下書き', 'ko' => '초안', 'zh' => '草稿', 'en' => 'Draft'],
        'admin' => ['ja' => '管理', 'ko' => '관리', 'zh' => '管理', 'en' => 'Admin'],
    ];
    return $strings[$key][$lang] ?? $strings[$key]['ja'] ?? $key;
}

// ---- Base path (subdirectory support) ----
// config 'base_path' e.g. '/myblog'. Empty = auto-detect from SCRIPT_NAME.
function base_path(): string
{
    $bp = cfg('base_path', '');
    if ($bp !== '' && $bp !== null) {
        return rtrim($bp, '/');
    }
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
    return $dir === '/' ? '' : $dir;
}

function url(string $path = '/'): string
{
    return base_path() . '/' . ltrim($path, '/');
}

function site_url(string $path = '/'): string
{
    $base = rtrim((string)cfg('site_url', ''), '/');
    if ($base !== '') {
        return $base . '/' . ltrim($path, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . url($path);
}

function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

// ---- Database ----
function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dsn = (string)cfg('db_dsn');
    $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if (str_starts_with($dsn, 'sqlite:')) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT NOT NULL,
            lang TEXT NOT NULL DEFAULT 'ja',
            title TEXT NOT NULL,
            body_md TEXT NOT NULL,
            tags TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'published',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            published_at TEXT
        )");
        // Migration for existing SQLite DBs: add lang, relax slug uniqueness.
        $cols = array_column($pdo->query("PRAGMA table_info(posts)")->fetchAll(), 'name');
        if (!in_array('lang', $cols, true)) {
            $pdo->exec("ALTER TABLE posts ADD COLUMN lang TEXT NOT NULL DEFAULT 'ja'");
        }
        $tableSql = (string)$pdo->query(
            "SELECT sql FROM sqlite_master WHERE type='table' AND name='posts'"
        )->fetchColumn();
        if (str_contains($tableSql, 'slug TEXT NOT NULL UNIQUE')) {
            $pdo->exec("ALTER TABLE posts RENAME TO posts_old");
            $pdo->exec("CREATE TABLE posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL,
                lang TEXT NOT NULL DEFAULT 'ja',
                title TEXT NOT NULL,
                body_md TEXT NOT NULL,
                tags TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                published_at TEXT
            )");
            $pdo->exec("INSERT INTO posts (id, slug, lang, title, body_md, tags, status, created_at, updated_at, published_at)
                        SELECT id, slug, lang, title, body_md, tags, status, created_at, updated_at, published_at FROM posts_old");
            $pdo->exec("DROP TABLE posts_old");
        }
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_posts_slug_lang ON posts(slug, lang)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
            id TEXT PRIMARY KEY,
            data TEXT NOT NULL,
            expires_at INTEGER NOT NULL
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS posts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(191) NOT NULL,
            lang VARCHAR(5) NOT NULL DEFAULT 'ja',
            title VARCHAR(500) NOT NULL,
            body_md MEDIUMTEXT NOT NULL,
            tags VARCHAR(500) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'published',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            published_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_posts_slug_lang (slug, lang),
            KEY idx_posts_status_pub (status, published_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Migration for existing MySQL DBs: add lang, slug unique per language.
        $cols = array_column(
            $pdo->query("SHOW COLUMNS FROM posts")->fetchAll(), 'Field'
        );
        if (!in_array('lang', $cols, true)) {
            $pdo->exec("ALTER TABLE posts ADD COLUMN lang VARCHAR(5) NOT NULL DEFAULT 'ja' AFTER slug");
            $idx = $pdo->query("SHOW INDEX FROM posts WHERE Key_name = 'uq_posts_slug'")->fetchAll();
            if ($idx) {
                $pdo->exec("ALTER TABLE posts DROP INDEX uq_posts_slug");
            }
            $pdo->exec("ALTER TABLE posts ADD UNIQUE KEY uq_posts_slug_lang (slug, lang)");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
            id VARCHAR(128) NOT NULL,
            data MEDIUMTEXT NOT NULL,
            expires_at BIGINT NOT NULL,
            PRIMARY KEY (id),
            KEY idx_sessions_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    return $pdo;
}

// ---- Posts ----
function normalize_tags($tags): string
{
    if (is_array($tags)) {
        $tags = implode(',', $tags);
    }
    $parts = array_filter(array_map('trim', explode(',', (string)$tags)), fn($t) => $t !== '');
    return implode(',', array_values(array_unique($parts)));
}

function tags_array(array $post): array
{
    return array_values(array_filter(array_map('trim', explode(',', $post['tags'] ?? ''))));
}

function slugify(string $title): string
{
    $s = strtolower($title);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    return $s;
}

function unique_slug(string $base, ?int $excludeId = null, string $lang = 'ja'): string
{
    if ($base === '') {
        $base = 'post-' . date('Ymd');
    }
    $slug = $base;
    $i = 2;
    while (true) {
        $sql = 'SELECT id FROM posts WHERE slug = ? AND lang = ?';
        $args = [$slug, $lang];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $args[] = $excludeId;
        }
        $st = db()->prepare($sql);
        $st->execute($args);
        if (!$st->fetch()) {
            return $slug;
        }
        $slug = $base . '-' . $i++;
    }
}

function validate_slug(string $slug): ?string
{
    if ($slug === '') {
        return null;
    }
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,190}$/', $slug)) {
        throw new InvalidArgumentException('slug は小文字英数字とハイフンのみで指定してください');
    }
    return $slug;
}

function now_str(): string
{
    return date('Y-m-d H:i:s');
}

function create_post(array $data): array
{
    $title = trim((string)($data['title'] ?? ''));
    $body = (string)($data['body_md'] ?? '');
    if ($title === '') {
        throw new InvalidArgumentException('title は必須です');
    }
    $status = ($data['status'] ?? 'published') === 'draft' ? 'draft' : 'published';
    $lang = valid_lang($data['lang'] ?? 'ja');
    $slug = validate_slug(trim((string)($data['slug'] ?? '')))
        ?? unique_slug(slugify($title), null, $lang);
    $slug = unique_slug($slug, null, $lang);
    $now = now_str();
    $st = db()->prepare(
        'INSERT INTO posts (slug, lang, title, body_md, tags, status, created_at, updated_at, published_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->execute([
        $slug, $lang, $title, $body, normalize_tags($data['tags'] ?? ''), $status,
        $now, $now, $status === 'published' ? $now : null,
    ]);
    return get_post_by_id((int)db()->lastInsertId());
}

function update_post(int $id, array $data): array
{
    $post = get_post_by_id($id);
    if (!$post) {
        throw new InvalidArgumentException('記事が見つかりません');
    }
    $title = array_key_exists('title', $data) ? trim((string)$data['title']) : $post['title'];
    if ($title === '') {
        throw new InvalidArgumentException('title は必須です');
    }
    $body = array_key_exists('body_md', $data) ? (string)$data['body_md'] : $post['body_md'];
    $tags = array_key_exists('tags', $data) ? normalize_tags($data['tags']) : $post['tags'];
    $status = $post['status'];
    if (isset($data['status'])) {
        $status = $data['status'] === 'draft' ? 'draft' : 'published';
    }
    $lang = isset($data['lang']) ? valid_lang($data['lang']) : ($post['lang'] ?? 'ja');
    $slug = $post['slug'];
    if (isset($data['slug']) && trim((string)$data['slug']) !== '') {
        $slug = unique_slug(validate_slug(trim((string)$data['slug'])), $id, $lang);
    }
    $publishedAt = $post['published_at'];
    if ($status === 'published' && empty($publishedAt)) {
        $publishedAt = now_str();
    }
    $st = db()->prepare(
        'UPDATE posts SET slug=?, lang=?, title=?, body_md=?, tags=?, status=?, updated_at=?, published_at=? WHERE id=?'
    );
    $st->execute([$slug, $lang, $title, $body, $tags, $status, now_str(), $publishedAt, $id]);
    return get_post_by_id($id);
}

function get_post_by_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM posts WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function get_post_by_slug(string $slug, string $lang = 'ja'): ?array
{
    $st = db()->prepare('SELECT * FROM posts WHERE slug = ? AND lang = ?');
    $st->execute([$slug, $lang]);
    return $st->fetch() ?: null;
}

// Published translations of a slug: [lang => post]
function post_translations(string $slug): array
{
    $st = db()->prepare("SELECT * FROM posts WHERE slug = ? AND status = 'published'");
    $st->execute([$slug]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[$row['lang'] ?? 'ja'] = $row;
    }
    return $out;
}

function first_image(string $bodyMd): ?string
{
    if (preg_match('/!\[[^\]]*\]\(([^)\s]+)\)/', $bodyMd, $m)) {
        return $m[1];
    }
    return null;
}

function excerpt(string $bodyMd, int $len = 140): string
{
    $text = preg_replace('/```.*?```/s', ' ', $bodyMd);
    $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $text);
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
    $text = preg_replace('/[#>*`~|-]+/', ' ', $text);
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($text) > $len) {
        $text = mb_substr($text, 0, $len) . '…';
    }
    return $text;
}

// ---- Session / auth / CSRF ----

// Sessions are stored in the DB: some hosts (e.g. AL2023 php-fpm) have an
// unwritable session.save_path, which silently breaks login/CSRF.
class DbSessionHandler implements SessionHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false
    {
        $st = db()->prepare('SELECT data FROM sessions WHERE id = ? AND expires_at > ?');
        $st->execute([$id, time()]);
        $row = $st->fetch();
        return $row ? (string)$row['data'] : '';
    }
    public function write(string $id, string $data): bool
    {
        $exp = time() + 60 * 60 * 24 * 30;
        $sql = str_starts_with((string)cfg('db_dsn'), 'sqlite:')
            ? 'INSERT INTO sessions (id, data, expires_at) VALUES (?, ?, ?)
               ON CONFLICT(id) DO UPDATE SET data = excluded.data, expires_at = excluded.expires_at'
            : 'INSERT INTO sessions (id, data, expires_at) VALUES (?, ?, ?)
               ON DUPLICATE KEY UPDATE data = VALUES(data), expires_at = VALUES(expires_at)';
        return db()->prepare($sql)->execute([$id, $data, $exp]);
    }
    public function destroy(string $id): bool
    {
        return db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
    }
    public function gc(int $max_lifetime): int|false
    {
        $st = db()->prepare('DELETE FROM sessions WHERE expires_at <= ?');
        $st->execute([time()]);
        return $st->rowCount();
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path() . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $https,
    ]);
    session_set_save_handler(new DbSessionHandler(), true);
    session_start();
}

function is_admin(): bool
{
    start_session();
    return !empty($_SESSION['admin']);
}

function require_admin(): void
{
    if (!is_admin()) {
        redirect('/login');
    }
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    start_session();
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        http_response_code(400);
        exit('CSRF token mismatch');
    }
}

// ---- API auth ----
function api_authorized(): bool
{
    $hash = (string)cfg('api_token_hash', '');
    if ($hash === '') {
        return false;
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/', $header, $m)) {
        return false;
    }
    return hash_equals(strtolower($hash), hash('sha256', trim($m[1])));
}

function json_response($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function post_json(array $post): array
{
    return [
        'id' => (int)$post['id'],
        'slug' => $post['slug'],
        'lang' => $post['lang'] ?? 'ja',
        'title' => $post['title'],
        'tags' => tags_array($post),
        'status' => $post['status'],
        'url' => site_url(lang_prefix($post['lang'] ?? 'ja') . '/post/' . $post['slug']),
        'created_at' => $post['created_at'],
        'updated_at' => $post['updated_at'],
        'published_at' => $post['published_at'],
    ];
}

// ---- Image upload ----
function handle_image_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('アップロードに失敗しました (error=' . ($file['error'] ?? '?') . ')');
    }
    $max = (int)cfg('max_upload_bytes', 10 * 1024 * 1024);
    if (($file['size'] ?? 0) > $max) {
        throw new InvalidArgumentException('ファイルサイズが上限を超えています');
    }
    $mime = mime_content_type($file['tmp_name']);
    $exts = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($exts[$mime])) {
        throw new InvalidArgumentException('対応していない画像形式です: ' . $mime);
    }
    $dir = dirname(__DIR__) . '/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $name = date('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $exts[$mime];
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        // Fallback for CLI/test contexts where the file is not a real upload.
        if (!@rename($file['tmp_name'], $dest) && !@copy($file['tmp_name'], $dest)) {
            throw new RuntimeException('ファイルの保存に失敗しました。uploads/ の権限を確認してください');
        }
    }
    return [
        'filename' => $name,
        'url' => site_url('/uploads/' . $name),
        'path' => url('/uploads/' . $name),
        'markdown' => '![](' . url('/uploads/' . $name) . ')',
    ];
}
