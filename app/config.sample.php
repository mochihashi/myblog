<?php
// Copy this file to config.php and edit. config.php is gitignored.

return [
    // Site
    'site_title' => 'My Blog',
    'site_description' => '日常の疑問を調べた記録',
    // Per-language site names/descriptions (ja is the default, no URL prefix).
    'site_titles' => [
        'ja' => '日輪ノート',
        'ko' => '히노와 노트',
        'zh' => '日轮笔记',
        'en' => 'Hinowa Notes',
    ],
    'site_descriptions' => [
        'ja' => '日常の疑問を調べた記録',
        'ko' => '일상의 궁금증을조사한 기록',
        'zh' => '日常疑问的调查记录',
        'en' => 'Notes on everyday questions, researched',
    ],
    // Absolute base URL including subdirectory, no trailing slash.
    // Used for RSS / API responses. Leave empty to auto-detect.
    'site_url' => 'https://mochihashi.com/myblog',
    // Subdirectory path. '/myblog' when installed under /myblog/.
    // Leave empty to auto-detect from SCRIPT_NAME.
    'base_path' => '/myblog',
    'posts_per_page' => 10,

    // Database (MySQL)
    'db_dsn' => 'mysql:host=localhost;dbname=myblog;charset=utf8mb4',
    'db_user' => 'myblog',
    'db_pass' => 'CHANGE_ME',
    // For local testing with SQLite instead:
    // 'db_dsn' => 'sqlite:' . __DIR__ . '/data.sqlite3',
    // 'db_user' => null,
    // 'db_pass' => null,

    // Admin login password hash.
    // Generate: php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
    'admin_password_hash' => '$2y$10$CHANGE_ME_GENERATE_WITH_password_hash',

    // API token hash (SHA-256 of the bearer token).
    // Generate a token:  php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    // Then hash it:      php -r "echo hash('sha256', 'THE_TOKEN'), PHP_EOL;"
    // Keep the token itself secret; only the hash goes here.
    'api_token_hash' => 'CHANGE_ME_SHA256_HEX',

    'max_upload_bytes' => 10 * 1024 * 1024,
];
