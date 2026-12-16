<?php
// Front controller. Works in a subdirectory (e.g. /myblog/) via .htaccess
// rewrite, or with PHP's built-in server: php -S localhost:8000 index.php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/markdown.php';

// When used as the built-in server router, serve existing static files.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file) && basename($file) !== 'index.php') {
        return false;
    }
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$bp = base_path();
if ($bp !== '' && str_starts_with($path, $bp)) {
    $path = substr($path, strlen($bp));
}
$path = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---------------------------------------------------------------- API
if (str_starts_with($path, '/api/')) {
    if (!api_authorized()) {
        json_response(['error' => 'unauthorized'], 401);
    }
    try {
        if ($path === '/api/posts' && $method === 'POST') {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) {
                json_response(['error' => 'JSON body required'], 400);
            }
            $post = create_post($data);
            json_response(['ok' => true, 'post' => post_json($post)], 201);
        }
        if (preg_match('#^/api/posts/([a-z0-9-]+)$#', $path, $m)) {
            $post = ctype_digit($m[1]) ? get_post_by_id((int)$m[1]) : get_post_by_slug($m[1]);
            if (!$post) {
                json_response(['error' => 'not found'], 404);
            }
            if ($method === 'GET') {
                json_response(['ok' => true, 'post' => post_json($post) + ['body_md' => $post['body_md']]]);
            }
            if ($method === 'PUT' || $method === 'PATCH') {
                $data = json_decode(file_get_contents('php://input'), true);
                if (!is_array($data)) {
                    json_response(['error' => 'JSON body required'], 400);
                }
                $post = update_post((int)$post['id'], $data);
                json_response(['ok' => true, 'post' => post_json($post)]);
            }
            if ($method === 'DELETE') {
                db()->prepare('DELETE FROM posts WHERE id = ?')->execute([$post['id']]);
                json_response(['ok' => true]);
            }
        }
        if ($path === '/api/images' && $method === 'POST') {
            $file = $_FILES['image'] ?? $_FILES['file'] ?? null;
            if (!$file) {
                json_response(['error' => 'multipart field "image" required'], 400);
            }
            json_response(['ok' => true, 'image' => handle_image_upload($file)], 201);
        }
        json_response(['error' => 'not found'], 404);
    } catch (InvalidArgumentException $ex) {
        json_response(['error' => $ex->getMessage()], 400);
    } catch (Throwable $ex) {
        json_response(['error' => $ex->getMessage()], 500);
    }
}

// ---------------------------------------------------------------- Layout
function layout(string $title, string $content, string $description = ''): void
{
    $site = e(cfg('site_title', 'My Blog'));
    $desc = $description !== '' ? $description : (string)cfg('site_description', '');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . ($title === cfg('site_title', 'My Blog') ? $site : e($title) . ' | ' . $site) . '</title>'
        . ($desc !== '' ? '<meta name="description" content="' . e($desc) . '">' : '')
        . '<link rel="icon" href="' . e(url('/assets/favicon.ico')) . '" sizes="any">'
        . '<link rel="icon" type="image/png" href="' . e(url('/assets/favicon.png')) . '">'
        . '<link rel="apple-touch-icon" href="' . e(url('/assets/apple-touch-icon.png')) . '">'
        . '<meta name="apple-mobile-web-app-title" content="' . $site . '">'
        . '<meta name="theme-color" content="#f7f2e4">'
        . '<link rel="stylesheet" href="' . e(url('/assets/style.css')) . '">'
        . '<link rel="alternate" type="application/rss+xml" title="' . $site . '" href="' . e(url('/feed.xml')) . '">'
        . '</head><body>'
        . '<header class="site-header"><div class="wrap">'
        . '<a class="site-title" href="' . e(url('/')) . '">'
        . '<img class="site-avatar" src="' . e(url('/assets/me.jpg')) . '" alt="">'
        . '<span>' . $site . '</span></a>'
        . '<nav><form class="search" action="' . e(url('/')) . '" method="get">'
        . '<input type="search" name="q" placeholder="検索" value="' . e($_GET['q'] ?? '') . '">'
        . '</form>'
        . '<a href="' . e(url('/feed.xml')) . '">RSS</a>'
        . (is_admin() ? '<a href="' . e(url('/admin')) . '">管理</a>' : '')
        . '</nav></div></header>'
        . '<main class="wrap">' . $content . '</main>'
        . '<footer class="site-footer"><div class="wrap">' . $site . '</div></footer>'
        . '</body></html>';
}

function tag_links(array $post): string
{
    $out = [];
    foreach (tags_array($post) as $t) {
        $out[] = '<a class="tag" href="' . e(url('/?tag=' . rawurlencode($t))) . '">' . e($t) . '</a>';
    }
    return implode(' ', $out);
}

function post_date(array $post): string
{
    $d = $post['published_at'] ?: $post['created_at'];
    return date('Y年n月j日', strtotime($d));
}

// ---------------------------------------------------------------- Public
if ($path === '/' && $method === 'GET') {
    $perPage = max(1, (int)cfg('posts_per_page', 10));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $tag = trim((string)($_GET['tag'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));

    $where = ["status = 'published'"];
    $args = [];
    if ($tag !== '') {
        $where[] = "(tags = ? OR tags LIKE ? OR tags LIKE ? OR tags LIKE ?)";
        array_push($args, $tag, $tag . ',%', '%,' . $tag, '%,' . $tag . ',%');
    }
    if ($q !== '') {
        $where[] = "(title LIKE ? OR body_md LIKE ?)";
        array_push($args, '%' . $q . '%', '%' . $q . '%');
    }
    $whereSql = implode(' AND ', $where);

    $st = db()->prepare("SELECT COUNT(*) FROM posts WHERE {$whereSql}");
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);

    $st = db()->prepare(
        "SELECT * FROM posts WHERE {$whereSql}
         ORDER BY COALESCE(published_at, created_at) DESC, id DESC
         LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage)
    );
    $st->execute($args);
    $posts = $st->fetchAll();

    $html = '';
    if ($tag !== '') {
        $html .= '<h1 class="page-title">タグ: ' . e($tag) . '</h1>';
    } elseif ($q !== '') {
        $html .= '<h1 class="page-title">検索: ' . e($q) . '</h1>';
    }
    if (!$posts) {
        $html .= '<p class="empty">記事がありません。</p>';
    }
    foreach ($posts as $post) {
        $thumb = first_image($post['body_md']);
        $html .= '<article class="post-summary"><div class="post-summary-text">'
            . '<h2><a href="' . e(url('/post/' . $post['slug'])) . '">' . e($post['title']) . '</a></h2>'
            . '<div class="meta"><time>' . e(post_date($post)) . '</time> ' . tag_links($post) . '</div>'
            . '<p>' . e(excerpt($post['body_md'])) . '</p>'
            . '</div>'
            . ($thumb !== null
                ? '<a class="post-thumb" href="' . e(url('/post/' . $post['slug'])) . '">'
                  . '<img src="' . e($thumb) . '" alt="" loading="lazy"></a>'
                : '')
            . '</article>';
    }
    if ($pages > 1) {
        $qs = array_filter(['tag' => $tag, 'q' => $q]);
        $html .= '<nav class="pagination">';
        for ($p = 1; $p <= $pages; $p++) {
            $link = url('/?' . http_build_query($qs + ['page' => $p]));
            $html .= $p === $page
                ? '<span class="current">' . $p . '</span>'
                : '<a href="' . e($link) . '">' . $p . '</a>';
        }
        $html .= '</nav>';
    }
    layout((string)cfg('site_title', 'My Blog'), $html);
    exit;
}

if (preg_match('#^/post/([a-z0-9-]+)$#', $path, $m) && $method === 'GET') {
    $post = get_post_by_slug($m[1]);
    if (!$post || ($post['status'] !== 'published' && !is_admin())) {
        http_response_code(404);
        layout('404', '<h1 class="page-title">記事が見つかりません</h1>');
        exit;
    }
    $draft = $post['status'] === 'draft' ? ' <span class="badge">下書き</span>' : '';
    $html = '<article class="post">'
        . '<h1>' . e($post['title']) . $draft . '</h1>'
        . '<div class="meta"><time>' . e(post_date($post)) . '</time> ' . tag_links($post) . '</div>'
        . '<div class="post-body">' . render_markdown($post['body_md']) . '</div>'
        . '</article>'
        . '<p class="back"><a href="' . e(url('/')) . '">← 記事一覧へ</a></p>';
    layout($post['title'], $html, excerpt($post['body_md']));
    exit;
}

if ($path === '/feed.xml' && $method === 'GET') {
    $st = db()->query(
        "SELECT * FROM posts WHERE status = 'published'
         ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT 20"
    );
    header('Content-Type: application/rss+xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>'
        . '<title>' . e(cfg('site_title', 'My Blog')) . '</title>'
        . '<link>' . e(site_url('/')) . '</link>'
        . '<description>' . e(cfg('site_description', '')) . '</description>'
        . '<language>ja</language>';
    foreach ($st->fetchAll() as $post) {
        $link = site_url('/post/' . $post['slug']);
        echo '<item>'
            . '<title>' . e($post['title']) . '</title>'
            . '<link>' . e($link) . '</link>'
            . '<guid isPermaLink="true">' . e($link) . '</guid>'
            . '<pubDate>' . date('r', strtotime($post['published_at'] ?: $post['created_at'])) . '</pubDate>'
            . '<description>' . e(excerpt($post['body_md'], 300)) . '</description>'
            . '</item>';
    }
    echo '</channel></rss>';
    exit;
}

// ---------------------------------------------------------------- Auth
if ($path === '/login') {
    if ($method === 'POST') {
        csrf_check();
        $pw = (string)($_POST['password'] ?? '');
        $hash = (string)cfg('admin_password_hash', '');
        if ($hash !== '' && password_verify($pw, $hash)) {
            start_session();
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            redirect('/admin');
        }
        $error = 'パスワードが違います。';
    }
    $html = '<h1 class="page-title">ログイン</h1>'
        . (!empty($error) ? '<p class="error">' . e($error) . '</p>' : '')
        . '<form method="post" action="' . e(url('/login')) . '" class="form">'
        . csrf_field()
        . '<label>パスワード <input type="password" name="password" required autofocus></label>'
        . '<button type="submit">ログイン</button></form>';
    layout('ログイン', $html);
    exit;
}

if ($path === '/logout' && $method === 'POST') {
    csrf_check();
    start_session();
    $_SESSION = [];
    session_destroy();
    redirect('/');
}

// ---------------------------------------------------------------- Admin
if (str_starts_with($path, '/admin')) {
    require_admin();

    if ($path === '/admin' && $method === 'GET') {
        $posts = db()->query('SELECT * FROM posts ORDER BY updated_at DESC, id DESC')->fetchAll();
        $html = '<h1 class="page-title">記事管理</h1>'
            . '<p><a class="button" href="' . e(url('/admin/new')) . '">新規記事</a> '
            . '<form method="post" action="' . e(url('/logout')) . '" class="inline">'
            . csrf_field() . '<button type="submit">ログアウト</button></form></p>'
            . '<table class="admin-table"><thead><tr><th>タイトル</th><th>状態</th><th>更新</th><th></th></tr></thead><tbody>';
        foreach ($posts as $post) {
            $html .= '<tr><td><a href="' . e(url('/post/' . $post['slug'])) . '">' . e($post['title']) . '</a></td>'
                . '<td>' . ($post['status'] === 'draft' ? '下書き' : '公開') . '</td>'
                . '<td>' . e(substr($post['updated_at'], 0, 16)) . '</td>'
                . '<td><a href="' . e(url('/admin/edit?id=' . $post['id'])) . '">編集</a> '
                . '<form method="post" action="' . e(url('/admin/delete')) . '" class="inline"'
                . ' onsubmit="return confirm(\'削除しますか？\')">'
                . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$post['id'] . '">'
                . '<button type="submit">削除</button></form></td></tr>';
        }
        $html .= '</tbody></table>';
        layout('記事管理', $html);
        exit;
    }

    if (($path === '/admin/new' || $path === '/admin/edit') && $method === 'GET') {
        $post = null;
        if ($path === '/admin/edit') {
            $post = get_post_by_id((int)($_GET['id'] ?? 0));
            if (!$post) {
                http_response_code(404);
                layout('404', '<p>記事が見つかりません。</p>');
                exit;
            }
        }
        $v = fn($k) => e($post[$k] ?? '');
        $status = $post['status'] ?? 'published';
        $html = '<h1 class="page-title">' . ($post ? '記事編集' : '新規記事') . '</h1>'
            . '<form method="post" action="' . e(url('/admin/save')) . '" class="form editor">'
            . csrf_field()
            . ($post ? '<input type="hidden" name="id" value="' . (int)$post['id'] . '">' : '')
            . '<label>タイトル <input type="text" name="title" value="' . $v('title') . '" required></label>'
            . '<label>slug（空欄で自動） <input type="text" name="slug" value="' . $v('slug') . '"></label>'
            . '<label>タグ（カンマ区切り） <input type="text" name="tags" value="' . $v('tags') . '"></label>'
            . '<label>状態 <select name="status">'
            . '<option value="published"' . ($status === 'published' ? ' selected' : '') . '>公開</option>'
            . '<option value="draft"' . ($status === 'draft' ? ' selected' : '') . '>下書き</option>'
            . '</select></label>'
            . '<label>本文（Markdown） <textarea name="body_md" rows="24">' . $v('body_md') . '</textarea></label>'
            . '<div class="upload"><label>画像アップロード '
            . '<input type="file" id="imgfile" accept="image/jpeg,image/png,image/gif,image/webp"></label> '
            . '<button type="button" id="imgbtn">アップロードして本文に挿入</button>'
            . '<span id="imgmsg"></span></div>'
            . '<button type="submit">保存</button>'
            . '</form>'
            . '<script>
document.getElementById("imgbtn").addEventListener("click", async () => {
  const f = document.getElementById("imgfile").files[0];
  const msg = document.getElementById("imgmsg");
  if (!f) { msg.textContent = "ファイルを選んでください"; return; }
  const fd = new FormData();
  fd.append("image", f);
  fd.append("_csrf", ' . json_encode(csrf_token()) . ');
  msg.textContent = "アップロード中…";
  const res = await fetch(' . json_encode(url('/admin/upload')) . ', {method: "POST", body: fd});
  const data = await res.json();
  if (data.ok) {
    const ta = document.querySelector("textarea[name=body_md]");
    ta.value += "\n\n" + data.image.markdown + "\n";
    msg.textContent = "挿入しました";
  } else {
    msg.textContent = data.error || "失敗しました";
  }
});
</script>';
        layout($post ? '記事編集' : '新規記事', $html);
        exit;
    }

    if ($path === '/admin/save' && $method === 'POST') {
        csrf_check();
        try {
            $data = [
                'title' => $_POST['title'] ?? '',
                'body_md' => $_POST['body_md'] ?? '',
                'tags' => $_POST['tags'] ?? '',
                'status' => $_POST['status'] ?? 'published',
                'slug' => $_POST['slug'] ?? '',
            ];
            if (!empty($_POST['id'])) {
                $post = update_post((int)$_POST['id'], $data);
            } else {
                $post = create_post($data);
            }
            redirect('/post/' . $post['slug']);
        } catch (Throwable $ex) {
            layout('エラー', '<p class="error">' . e($ex->getMessage()) . '</p>'
                . '<p><a href="' . e(url('/admin')) . '">戻る</a></p>');
            exit;
        }
    }

    if ($path === '/admin/delete' && $method === 'POST') {
        csrf_check();
        db()->prepare('DELETE FROM posts WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
        redirect('/admin');
    }

    if ($path === '/admin/upload' && $method === 'POST') {
        csrf_check();
        try {
            $file = $_FILES['image'] ?? null;
            if (!$file) {
                json_response(['ok' => false, 'error' => 'ファイルがありません'], 400);
            }
            json_response(['ok' => true, 'image' => handle_image_upload($file)]);
        } catch (Throwable $ex) {
            json_response(['ok' => false, 'error' => $ex->getMessage()], 400);
        }
    }
}

// ---------------------------------------------------------------- 404
http_response_code(404);
layout('404', '<h1 class="page-title">ページが見つかりません</h1>');
